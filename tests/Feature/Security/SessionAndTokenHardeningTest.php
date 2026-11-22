<?php

namespace Tests\Feature\Security;

use App\Utility\VerificationCode;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * SEC-32..SEC-38, SEC-40: cookies, sessions, tokens, login and headers.
 */
class SessionAndTokenHardeningTest extends TestCase
{
    use DatabaseTransactions;

    // ---- SEC-37 cookies & session ---------------------------------------

    public function test_web_login_still_works_and_session_cookie_is_encrypted(): void
    {
        $user = $this->makeUser('customer');

        $response = $this->post('/login', ['email' => $user->email, 'password' => 'Password123!']);

        $this->assertAuthenticatedAs($user);
        $cookie = $response->getCookie(config('session.cookie'), false);
        $this->assertNotNull($cookie);
        $this->assertNotSame(session()->getId(), $cookie->getValue(), 'Session cookie must be encrypted');
    }

    public function test_session_cookie_defaults(): void
    {
        $this->assertSame('lax', config('session.same_site'));
        $this->assertTrue(config('session.http_only'));
        $this->assertContains(\Illuminate\Session\Middleware\AuthenticateSession::class, app(\App\Http\Kernel::class)->getMiddlewareGroups()['web']);
    }

    public function test_web_login_is_throttled(): void
    {
        $user = $this->makeUser('customer');

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => $user->email, 'password' => 'wrong']);
        }
        $this->post('/login', ['email' => $user->email, 'password' => 'Password123!']);

        $this->assertGuest();
    }

    public function test_web_login_captcha_action_cannot_be_chosen_by_client(): void
    {
        $source = file_get_contents(app_path('Http/Controllers/Auth/LoginController.php'));
        $this->assertStringNotContainsString("get_setting(\$request['recaptcha_action'])", $source);
    }

    // ---- SEC-32 API login ------------------------------------------------

    private function apiLogin(string $email, string $password)
    {
        Cache::forever('app-activation', 'yes'); // vendor licence gate

        return $this->postJson('/api/v2/auth/login', [
            'email' => $email, 'password' => $password, 'login_by' => 'email', 'identity_matrix' => 'test',
        ], $this->apiHeaders());
    }

    public function test_api_login_does_not_reveal_whether_account_exists(): void
    {
        $user = $this->makeUser('customer');

        $unknown = $this->apiLogin('nobody-' . uniqid() . '@example.test', 'whatever')->json('message');
        $wrongPassword = $this->apiLogin($user->email, 'wrong-password')->json('message');

        $this->assertSame($unknown, $wrongPassword);
    }

    public function test_banned_status_is_not_revealed_without_password(): void
    {
        $user = $this->makeUser('customer', ['banned' => 1]);

        $this->assertStringNotContainsStringIgnoringCase('banned', (string) $this->apiLogin($user->email, 'wrong')->json('message'));
    }

    public function test_api_login_is_rate_limited(): void
    {
        $user = $this->makeUser('customer');

        $statuses = [];
        for ($i = 0; $i < 7; $i++) {
            $statuses[] = $this->apiLogin($user->email, 'wrong')->getStatusCode();
        }

        $this->assertContains(429, $statuses);
    }

    // ---- SEC-33 hidden attributes ---------------------------------------

    public function test_auth_user_endpoint_does_not_leak_secrets(): void
    {
        $user = $this->makeUser('customer', [
            'verification_code' => '123456',
            'new_email_verificiation_code' => 'abcdef',
            'device_token' => 'push-token',
            'access_token' => 'oauth-token',
        ]);
        Sanctum::actingAs($user);

        $json = $this->getJson('/api/v2/auth/user', $this->apiHeaders())->assertOk()->json();

        foreach (['password', 'verification_code', 'new_email_verificiation_code', 'device_token', 'access_token', 'refresh_token'] as $key) {
            $this->assertArrayNotHasKey($key, $json);
        }
    }

    public function test_confirm_code_rejects_empty_code(): void
    {
        $user = $this->makeUser('customer', ['verification_code' => null, 'email_verified_at' => null]);
        Sanctum::actingAs($user);

        $this->postJson('/api/v2/auth/confirm_code', ['verification_code' => ''], $this->apiHeaders());

        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_generated_codes_are_six_digits(): void
    {
        $this->assertMatchesRegularExpression('/^\d{6}$/', VerificationCode::generate());
    }

    // ---- SEC-34 tokens --------------------------------------------------

    public function test_tokens_expire(): void
    {
        $this->assertNotNull(config('sanctum.expiration'));
    }

    public function test_password_change_requires_current_password_and_revokes_other_tokens(): void
    {
        $user = $this->makeUser('customer');
        $user->createToken('other-device');
        $current = $user->createToken('this-device');

        $headers = $this->apiHeaders(['Authorization' => 'Bearer ' . $current->plainTextToken]);

        $this->postJson('/api/v2/profile/update', ['password' => 'NewPass123!'], $headers)->assertStatus(422);
        $this->assertTrue(Hash::check('Password123!', $user->fresh()->password));

        $this->postJson('/api/v2/profile/update', ['password' => 'NewPass123!', 'current_password' => 'Password123!'], $headers)
            ->assertJson(['result' => true]);

        $this->assertTrue(Hash::check('NewPass123!', $user->fresh()->password));
        $this->assertSame(['this-device'], $user->tokens()->pluck('name')->all());
    }

    // ---- SEC-36 banned users --------------------------------------------

    public function test_banned_user_token_is_rejected_on_any_api_route(): void
    {
        Sanctum::actingAs($this->makeUser('customer', ['banned' => 1]));

        $this->postJson('/api/v2/cart-count', [], $this->apiHeaders())->assertStatus(403)->assertJson(['status' => 'banned']);
    }

    // ---- SEC-35 / SEC-40 ------------------------------------------------

    public function test_wrong_system_key_is_rejected(): void
    {
        $this->getJson('/api/v2/business-settings', ['System-Key' => 'wrong'])->assertJson(['result' => false]);
    }

    public function test_security_headers_are_sent(): void
    {
        $this->get('/')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }
}
