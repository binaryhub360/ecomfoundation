<?php

namespace Modules\PosSync\Services;

/**
 * Request signing for the POS <-> ecom sync bridge.
 *
 * KEEP IN STEP WITH pos/Modules/EcomSync/Utils/SyncSigner.php: both copies
 * must produce identical signatures (Modules/PosSync/Tests/Feature/SyncSignerTest.php
 * and the POS module share the same test vectors).
 *
 *   canonical = METHOD "\n" ENDPOINT "?" SORTED_QUERY "\n" TIMESTAMP "\n" NONCE "\n" sha256_hex(BODY)
 *   signature = base64(HMAC-SHA256(secret, canonical))
 *
 * ENDPOINT is the path relative to the API root (e.g. "/handshake" for
 * /api/sync/v1/handshake), so installs in a sub-folder or behind a proxy
 * still verify.
 */
final class SyncSigner
{
    public const HEADER_KEY = 'X-Sync-Key';
    public const HEADER_TIMESTAMP = 'X-Sync-Timestamp';
    public const HEADER_NONCE = 'X-Sync-Nonce';
    public const HEADER_SIGNATURE = 'X-Sync-Signature';
    public const HEADER_ORIGIN = 'X-Sync-Origin';

    /** Route prefix of this store's sync API. */
    public const API_PREFIX = 'api/sync/v1';

    public static function canonical(string $method, string $endpoint, array $query, string $timestamp, string $nonce, string $body): string
    {
        $endpoint = '/' . trim($endpoint, '/');

        return implode("\n", [
            strtoupper($method),
            $endpoint . '?' . self::canonicalQuery($query),
            $timestamp,
            $nonce,
            hash('sha256', $body),
        ]);
    }

    public static function sign(string $secret, string $canonical): string
    {
        return base64_encode(hash_hmac('sha256', $canonical, $secret, true));
    }

    public static function verify(string $secret, string $canonical, string $signature): bool
    {
        return hash_equals(self::sign($secret, $canonical), $signature);
    }

    /**
     * Headers for an outgoing signed request.
     */
    public static function headers(string $key, string $secret, string $method, string $endpoint, array $query, string $body, string $origin, ?string $timestamp = null, ?string $nonce = null): array
    {
        $timestamp = $timestamp ?? (string) time();
        $nonce = $nonce ?? self::nonce();

        return [
            self::HEADER_KEY => $key,
            self::HEADER_TIMESTAMP => $timestamp,
            self::HEADER_NONCE => $nonce,
            self::HEADER_ORIGIN => $origin,
            self::HEADER_SIGNATURE => self::sign($secret, self::canonical($method, $endpoint, $query, $timestamp, $nonce, $body)),
        ];
    }

    /** Random UUID v4. */
    public static function nonce(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    public static function canonicalQuery(array $query): string
    {
        return http_build_query(self::sortRecursive($query), '', '&', PHP_QUERY_RFC3986);
    }

    private static function sortRecursive(array $value): array
    {
        ksort($value, SORT_STRING);
        foreach ($value as $k => $v) {
            if (is_array($v)) {
                $value[$k] = self::sortRecursive($v);
            }
        }

        return $value;
    }
}
