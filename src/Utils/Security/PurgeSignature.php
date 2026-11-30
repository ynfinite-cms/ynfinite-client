<?php

namespace App\Utils\Security;

/**
 * Who may empty this site's stored pages (/yn-cache/invalidate, /yn-cache/invalidateAll; bug B39, 2026-11-27).
 *
 * Before, anyone could call these endpoints. Now a call needs either
 *   - the Ynfinite cacheservice's signature: header ynfinite-signature: <unix seconds>.<HMAC-SHA256 hex> of
 *     "<seconds>\n<host><path>\n<cache keys, sorted, comma separated>" with this site's API key, at most 10 minutes
 *     old; or
 *   - this site's API key in the header ynfinite-api-key (for emptying the cache by hand).
 * Older clients ignore the header; the cacheservice signs every call.
 */
final class PurgeSignature
{
    public const HEADER = 'HTTP_YNFINITE_SIGNATURE';
    private const MAX_AGE_SECONDS = 600;

    public static function message(int $seconds, string $host, string $path, array $cacheKeys): string
    {
        $keys = array_map('strval', $cacheKeys);
        sort($keys, SORT_STRING);
        return $seconds . "\n" . strtolower($host) . $path . "\n" . implode(',', $keys);
    }

    public static function allowed(array $server, array $cacheKeys, ?string $apiKey, ?int $now = null): bool
    {
        if (!$apiKey) {
            return false;
        }
        $given = $server['HTTP_YNFINITE_API_KEY'] ?? '';
        if ($given !== '' && hash_equals($apiKey, $given)) {
            return true;
        }
        $header = $server[self::HEADER] ?? '';
        if (!preg_match('/^(\d{9,11})\.([0-9a-f]{64})$/', $header, $match)) {
            return false;
        }
        $seconds = (int) $match[1];
        if (abs(($now ?? time()) - $seconds) > self::MAX_AGE_SECONDS) {
            return false;
        }
        $path = strtok($server['REQUEST_URI'] ?? '', '?');
        $expected = hash_hmac('sha256', self::message($seconds, $server['HTTP_HOST'] ?? '', (string) $path, $cacheKeys), $apiKey);
        return hash_equals($expected, $match[2]);
    }
}
