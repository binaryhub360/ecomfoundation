<?php

namespace Tests\Feature\Security;

use App\Models\User;
use App\Utility\VerificationCode;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

/**
 * SEC-09 (web reset), SEC-10 (API reset), SEC-11 (API social login),
 * SEC-51 (email-change callback).
 */
class AccountTakeoverTest extends TestCase
{
    use DatabaseTransactions;

    private function assertPasswordUnchanged(User $user): void
    {
        $this->assertTrue(Hash::check('Password123!', $user->fresh()->password), 'Password must not change');
    }

    // ---- SEC-09: web password reset -------------------------------------

    public function test_web_reset_with_empty_code_does_not_touch_admin(): void
    {
        $admin = $this->makeUser('admin', ['verification_code' => null]);

        $this->post('/password/reset/email/submit', [
            'email' => $admin->email,
            'code' => '',
            'password' => 'Attacker123!',
            'password_confirmation' => 'Attacker123!',
        ]);

        $this->assertPasswordUnchanged($admin);
        $this->assertGuest();
    }

    public function test_web_reset_with_wrong_code_fails(): void
    {
        $user = $this->makeUser('customer', ['verification_code' => '123456']);

        $this->post('/password/reset/email/submit', [
            'email' => $user->email,
            'code' => '654321',
            'password' => 'NewPass123!',
            'password_confirmation' => 'NewPass123!',
        ]);

        $this->assertPasswordUnchanged($user);
        $this->assertGuest();
    }

    public function test_web_reset_with_correct_code_still_works(): void
    {
        $user = $this->makeUser('customer', ['verification_code' => '123456']);

        $this->post('/password/reset/email/submit', [
            'email' => $user->email,
            'code' => '123456',
            'password' => 'NewPass123!',
            'password_confirmation' => 'NewPass123!',
        ])->assertRedirect();

        $this->assertTrue(Hash::check('NewPass123!', $user->fresh()->password));
        $this->assertNull($user->fresh()->verification_code, 'Code must be single-use');
    }

    public function test_web_reset_is_throttled(): void
    {
        $user = $this->makeUser('customer', ['verification_code' => '123456']);

        for ($i = 0; $i < VerificationCode::MAX_ATTEMPTS; $i++) {
            $this->post('/password/reset/email/submit', [
                'email' => $user->email, 'code' => '000000',
                'password' => 'NewPass123!', 'password_confirmation' => 'NewPass123!',
            ]);
        }

        // Even the correct code is refused once the limit is reached.
        $this->post('/password/reset/email/submit', [
            'email' => $user->email, 'code' => '123456',
            'password' => 'NewPass123!', 'password_confirmation' => 'NewPass123!',
        ]);

        $this->assertPasswordUnchanged($user);
    }

    // ---- SEC-51: email change callback ----------------------------------

    public function test_email_change_with_empty_code_does_not_hijack_admin(): void
    {
        $admin = $this->makeUser('admin', ['new_email_verificiation_code' => null]);
        $originalEmail = $admin->email;

        $this->get('/email-change/callback?new_email_verificiation_code=&email=attacker@example.test');

        $this->assertSame($originalEmail, $admin->fresh()->email);
        $this->assertGuest();
    }

    public function test_email_change_with_valid_code_still_works(): void
    {
        $user = $this->makeUser('customer', ['new_email_verificiation_code' => 'abc123xyz']);

        $this->get('/email-change/callback?new_email_verificiation_code=abc123xyz&email=new-address@example.test')
            ->assertRedirect();

        $this->assertSame('new-address@example.test', $user->fresh()->email);
        $this->assertNull($user->fresh()->new_email_verificiation_code);
    }

    // ---- SEC-10: API password reset -------------------------------------

    public function test_api_reset_without_code_changes_nothing(): void
    {
        $admin = $this->makeUser('admin', ['verification_code' => null]);

        $this->postJson('/api/v2/auth/password/confirm_reset', ['password' => 'Attacker123!'], $this->apiHeaders())
            ->assertStatus(422);

        $this->assertPasswordUnchanged($admin);
    }

    public function test_api_reset_requires_identifier_by_default(): void
    {
        $user = $this->makeUser('customer', ['verification_code' => '123456']);

        $this->postJson('/api/v2/auth/password/confirm_reset', [
            'verification_code' => '123456', 'password' => 'NewPass123!',
        ], $this->apiHeaders())->assertStatus(422);

        $this->assertPasswordUnchanged($user);
    }

    public function test_api_reset_code_of_one_user_cannot_reset_another(): void
    {
        $victim = $this->makeUser('customer', ['verification_code' => '111111']);
        $attacker = $this->makeUser('customer', ['verification_code' => '222222']);

        $this->postJson('/api/v2/auth/password/confirm_reset', [
            'email_or_phone' => $victim->email, 'verification_code' => '222222', 'password' => 'NewPass123!',
        ], $this->apiHeaders())->assertJson(['result' => false]);

        $this->assertPasswordUnchanged($victim);
    }

    public function test_api_reset_with_identifier_and_code_works_and_revokes_tokens(): void
    {
        $user = $this->makeUser('customer', ['verification_code' => '123456']);
        $user->createToken('old-device');

        $this->postJson('/api/v2/auth/password/confirm_reset', [
            'email_or_phone' => $user->email, 'verification_code' => '123456', 'password' => 'NewPass123!',
        ], $this->apiHeaders())->assertJson(['result' => true]);

        $this->assertTrue(Hash::check('NewPass123!', $user->fresh()->password));
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_api_reset_legacy_mode_still_rejects_empty_code(): void
    {
        config(['auth.api_password_reset_legacy' => true]);
        $admin = $this->makeUser('admin', ['verification_code' => null]);

        $this->postJson('/api/v2/auth/password/confirm_reset', ['verification_code' => '', 'password' => 'Attacker123!'], $this->apiHeaders())
            ->assertStatus(422);

        $this->assertPasswordUnchanged($admin);
    }

    // ---- SEC-11: API social login ---------------------------------------

    private function fakeGoogleUser(string $id, string $email): void
    {
        $socialUser = (new SocialiteUser())->map(['id' => $id, 'email' => $email, 'name' => 'Social Person'])->setToken('provider-token');

        $provider = Mockery::mock();
        $provider->shouldReceive('scopes')->andReturnSelf();
        $provider->shouldReceive('userFromToken')->andReturn($socialUser);

        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
    }

    public function test_social_login_ignores_client_supplied_provider_id(): void
    {
        $victim = $this->makeUser('customer', ['provider_id' => 'victim-google-id']);
        $this->fakeGoogleUser('attacker-google-id', 'attacker-social@example.test');

        $response = $this->postJson('/api/v2/auth/social-login', [
            'social_provider' => 'google',
            'provider' => 'victim-google-id',
            'access_token' => 'attacker-valid-token',
        ], $this->apiHeaders());

        $this->assertNotEquals($victim->id, $response->json('user.id'));
        $this->assertSame(0, $victim->tokens()->count());
    }

    public function test_social_login_returns_the_verified_account(): void
    {
        $user = $this->makeUser('customer', ['provider_id' => 'real-google-id']);
        $this->fakeGoogleUser('real-google-id', $user->email);

        $this->postJson('/api/v2/auth/social-login', [
            'social_provider' => 'google',
            'provider' => 'real-google-id',
            'access_token' => 'valid-token',
        ], $this->apiHeaders())->assertJson(['result' => true, 'user' => ['id' => $user->id]]);
    }

    public function test_social_login_does_not_link_to_admin_by_email(): void
    {
        $admin = $this->makeUser('admin');
        $this->fakeGoogleUser('new-google-id', $admin->email);

        $this->postJson('/api/v2/auth/social-login', [
            'social_provider' => 'google',
            'provider' => 'new-google-id',
            'access_token' => 'valid-token',
        ], $this->apiHeaders())->assertJson(['result' => false]);

        $this->assertSame(0, $admin->tokens()->count());
    }
}
