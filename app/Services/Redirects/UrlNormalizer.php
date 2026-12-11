<?php

declare(strict_types=1);

namespace App\Services\Redirects;

/**
 * The canonical form of a public path (1.4.0). Pure: no settings, no
 * database, so every rule here is unit-tested.
 *
 *   //a//b         → /a/b
 *   /index.php     → /
 *   /index.php/x   → /x
 *   /About/        → /about        (trailing slash 'remove', lowercase on)
 *
 * Lower-casing touches ASCII letters only, never a %XX escape (a Unicode
 * slug is sent as %D8%A7…, and changing those hex digits would change
 * nothing but the cache key) and never anything after a '?'.
 *
 * key() is what rules and history are matched on: the normalized path,
 * lower case, no trailing slash, query dropped. Two spellings of one
 * address always give the same key.
 */
final class UrlNormalizer
{
    public const SLASH_REMOVE = 'remove';
    public const SLASH_IGNORE = 'ignore';

    /** Normalize a path (no query). Returns '/' for an empty path. */
    public static function path(string $path, string $slash = self::SLASH_REMOVE, bool $lowercase = false): string
    {
        $path = '/' . ltrim($path, '/');
        $path = (string) preg_replace('#/{2,}#', '/', $path);
        if ($path === '/index.php' || $path === '/index.php/') {
            $path = '/';
        } elseif (str_starts_with($path, '/index.php/')) {
            $path = substr($path, 10);
        }
        if ($slash === self::SLASH_REMOVE && $path !== '/') {
            $path = rtrim($path, '/');
            if ($path === '') $path = '/';
        }
        if ($lowercase) {
            $path = self::lowerAscii($path);
        }
        return $path;
    }

    /** The matching key: normalized, lower case, no trailing slash, no query. */
    public static function key(string $pathOrUrl): string
    {
        $p = $pathOrUrl;
        if (preg_match('#^https?://[^/]*(/.*)?$#i', $p, $m)) $p = $m[1] ?? '/';
        $q = strpos($p, '?');
        if ($q !== false) $p = substr($p, 0, $q);
        $h = strpos($p, '#');
        if ($h !== false) $p = substr($p, 0, $h);
        // %41 and A are the same address; decode unreserved escapes only.
        $p = (string) preg_replace_callback('/%([0-9A-Fa-f]{2})/', static function ($m) {
            $c = chr(hexdec($m[1]));
            return preg_match('/[A-Za-z0-9\-._~]/', $c) ? $c : '%' . strtoupper($m[1]);
        }, $p);
        return self::path($p, self::SLASH_REMOVE, true);
    }

    public static function hash(string $key): string
    {
        return sha1($key);
    }

    /** Lower-case ASCII letters, leaving %XX escapes as they are. */
    public static function lowerAscii(string $path): string
    {
        return (string) preg_replace_callback('/(%[0-9A-Fa-f]{2})|([A-Z]+)/', static function ($m) {
            return ($m[1] ?? '') !== '' ? $m[1] : strtolower($m[2]);
        }, $path);
    }

    /** Has the path an ASCII capital outside %XX escapes? */
    public static function hasUpper(string $path): bool
    {
        return (bool) preg_match('/[A-Z]/', (string) preg_replace('/%[0-9A-Fa-f]{2}/', '', $path));
    }
}
