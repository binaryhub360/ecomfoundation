<?php

namespace App\Utility;

use Illuminate\Support\Facades\RateLimiter;

/**
 * Shared, safe handling of the 6-digit codes stored in users.verification_code
 * and users.new_email_verificiation_code.
 *
 * Security (SEC-09/SEC-10/SEC-51): lookups such as
 * where('verification_code', $request->code) turned an empty or missing code
 * into "IS NULL" (ConvertEmptyStringsToNull), matching every account with no
 * pending code, including the admin. Codes were also generated with rand().
 */
class VerificationCode
{
    public const MAX_ATTEMPTS = 5;
    public const DECAY_SECONDS = 600;

    /** Cryptographically secure 6-digit code. */
    public static function generate(): string
    {
        return (string) random_int(100000, 999999);
    }

    /** True only for a non-empty stored code that equals the given code. */
    public static function matches($stored, $given): bool
    {
        $stored = trim((string) $stored);
        $given = trim((string) $given);

        if ($stored === '' || $given === '') {
            return false;
        }

        return hash_equals($stored, $given);
    }

    /** A code value is usable for a lookup only if it is a non-empty string. */
    public static function isPresent($value): bool
    {
        return is_scalar($value) && trim((string) $value) !== '';
    }

    public static function tooManyAttempts(string $key): bool
    {
        return RateLimiter::tooManyAttempts(self::key($key), self::MAX_ATTEMPTS);
    }

    public static function hit(string $key): void
    {
        RateLimiter::hit(self::key($key), self::DECAY_SECONDS);
    }

    public static function clear(string $key): void
    {
        RateLimiter::clear(self::key($key));
    }

    private static function key(string $key): string
    {
        return 'verification-code:' . sha1($key);
    }
}
