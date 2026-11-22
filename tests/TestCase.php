<?php

namespace Tests;

use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function setUp(): void
    {
        // getBaseURL() and other helpers read these directly from $_SERVER.
        $_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $_SERVER['SERVER_NAME'] = $_SERVER['SERVER_NAME'] ?? 'localhost';

        parent::setUp();

        // No test may talk to the vendor licence server or a payment gateway.
        Http::preventStrayRequests();
    }

    /**
     * Create a user of the given type. Use with DatabaseTransactions so the
     * row is rolled back after the test.
     */
    protected function makeUser(string $type = 'customer', array $attributes = []): User
    {
        return User::forceCreate(array_merge([
            'name' => ucfirst($type) . ' ' . Str::random(6),
            'email' => Str::lower(Str::random(12)) . '@example.test',
            'password' => Hash::make('Password123!'),
            'user_type' => $type,
            'email_verified_at' => now(),
        ], $attributes));
    }

    /** Headers the mobile API requires (see EnsureSystemKey middleware). */
    protected function apiHeaders(array $extra = []): array
    {
        return array_merge([
            'System-Key' => 'test-system-key',
            'Accept' => 'application/json',
        ], $extra);
    }
}
