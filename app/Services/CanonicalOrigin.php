<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Env;
use App\Core\Request;

/**
 * The one public origin of the site: scheme + host (+ install base), for
 * every URL meant for the outside world (1.3.2).
 *
 * Before 1.3.2 the canonical tag, og:url, JSON-LD, feeds and robots.txt each
 * built their origin from the request's Host header. Every host that reached
 * PHP therefore declared itself the canonical one: the bare domain before a
 * www redirect existed, a cPanel alias such as example.com.cpanel-user.com,
 * the server's IP. Search engines indexed those as separate sites.
 *
 * Now the origin comes from APP_URL, adjusted by the Permalinks choice
 * (with / without www, always HTTPS). It is used only once CanonicalHost has
 * verified it: the site fetched that origin and the request reached this same
 * install under that host. Until then, and on local installs, the request's
 * own origin is used, exactly as before, so a wrong APP_URL can never send
 * canonical tags (or redirects) to an address that does not serve this site.
 */
final class CanonicalOrigin
{
    /** @var array{origin:?string, host:?string, scheme:string}|null */
    private static ?array $configured = null;
    private static ?string $state = null;

    /** Forget what this request worked out (tests, and after a settings change). */
    public static function reset(): void
    {
        self::$configured = null;
        self::$state = null;
    }

    /**
     * The origin to put in public URLs: the configured one once verified,
     * otherwise this request's, as before 1.3.2. Always without a trailing
     * slash; includes the install base path.
     */
    public static function forPublicUrls(): string
    {
        $c = self::configured();
        if ($c['origin'] !== null && self::verified()) {
            return $c['origin'] . self::base();
        }
        return self::requestOrigin() . self::base();
    }

    /** Has the configured origin been verified to serve this install? */
    public static function verified(): bool
    {
        if (self::$state === null) {
            // The check counts only for the host it checked: after APP_URL or
            // the choice changes, nothing is enforced until it is checked again.
            $chk = self::check();
            $host = self::configured()['host'];
            self::$state = ($host !== null && ($chk['host'] ?? null) === $host) ? (string) ($chk['state'] ?? '') : '';
        }
        return self::$state === 'ok';
    }

    /**
     * What APP_URL and the Permalinks settings say, verified or not.
     *
     * @return array{origin:?string, host:?string, scheme:string}
     */
    public static function configured(): array
    {
        if (self::$configured !== null) return self::$configured;
        $pref = 'none';
        $force = false;
        try {
            $s = self::settings();
            $pref = (string) $s->get('permalinks', 'canonical_host', 'none');
            $force = (bool) $s->get('permalinks', 'force_https', false);
        } catch (\Throwable) {
        }
        $app = '';
        try { $app = (string) (Env::get('APP_URL', '') ?? ''); } catch (\Throwable) {}
        return self::$configured = self::compute($app, $pref, $force);
    }

    /**
     * Pure: the canonical origin for an APP_URL and the two Permalinks
     * settings. Null origin = unknown or a local install (nothing enforced).
     *
     *  - The host is APP_URL's host. "Without www" strips a leading www.
     *    "With www" adds one only to a registrable name: example.com, or
     *    example.com.pk / example.co.uk (a known two-part suffix). A
     *    subdomain site such as blog.example.com keeps its name, as the
     *    .htaccess rule always has.
     *  - HTTPS when APP_URL is https or "Always use HTTPS" is on.
     *  - An APP_URL with a port, an IP address or a local name gives null.
     *
     * @return array{origin:?string, host:?string, scheme:string}
     */
    public static function compute(string $appUrl, string $pref, bool $forceHttps): array
    {
        $none = ['origin' => null, 'host' => null, 'scheme' => 'http'];
        $p = parse_url(trim($appUrl));
        if (!is_array($p) || empty($p['host']) || !in_array(strtolower((string) ($p['scheme'] ?? '')), ['http', 'https'], true)) {
            return $none;
        }
        if (isset($p['port'])) return $none;
        $host = strtolower(rtrim((string) $p['host'], '.'));
        if (self::isLocal($host) || !preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $host)) {
            return $none;
        }
        if ($pref === 'root' && str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        } elseif ($pref === 'www' && !str_starts_with($host, 'www.') && self::isRegistrable($host)) {
            $host = 'www.' . $host;
        }
        $scheme = ($forceHttps || strtolower((string) $p['scheme']) === 'https') ? 'https' : 'http';
        return ['origin' => $scheme . '://' . $host, 'host' => $host, 'scheme' => $scheme];
    }

    /**
     * Second-level suffixes under which a name has three labels but is still
     * a registrable domain (example.com.pk). Not the full public-suffix list:
     * the common ones, so "with www" works there too. A name not covered
     * keeps its host as typed in APP_URL, which is the safe choice.
     */
    private const TWO_PART_SUFFIXES = [
        'com.pk', 'net.pk', 'org.pk', 'edu.pk', 'gov.pk', 'web.pk',
        'co.uk', 'org.uk', 'me.uk', 'ac.uk', 'com.au', 'net.au', 'org.au',
        'co.nz', 'co.za', 'co.in', 'net.in', 'org.in', 'co.jp', 'co.kr',
        'com.br', 'com.mx', 'com.ar', 'com.tr', 'com.sa', 'com.eg', 'com.bd',
        'com.my', 'com.sg', 'com.ph', 'com.ng', 'com.cn', 'com.hk', 'com.tw', 'co.id',
    ];

    public static function isRegistrable(string $host): bool
    {
        $labels = explode('.', $host);
        if (count($labels) === 2) return true;
        if (count($labels) === 3) {
            return in_array($labels[1] . '.' . $labels[2], self::TWO_PART_SUFFIXES, true);
        }
        return false;
    }

    /** localhost, loopback, private development names, bare IP addresses. */
    public static function isLocal(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));
        if ($host === '' || $host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP)) return true;
        if (!str_contains($host, '.')) return true;
        foreach (['.localhost', '.test', '.local', '.lan', '.internal', '.home.arpa', '.example', '.invalid'] as $tld) {
            if (str_ends_with($host, $tld)) return true;
        }
        return false;
    }

    /** The result of the last verification (CanonicalHost::verify()). */
    public static function check(): array
    {
        try {
            $v = self::settings()->get('permalinks', 'canonical_check', null);
            if (is_string($v)) $v = json_decode($v, true);
            return is_array($v) ? $v : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /** This request's own origin (scheme + Host), the pre-1.3.2 rule. */
    public static function requestOrigin(): string
    {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if ($host === '' || !preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$/', $host)) {
            $app = '';
            try { $app = (string) (Env::get('APP_URL', '') ?? ''); } catch (\Throwable) {}
            $origin = rtrim((string) preg_replace('#^(https?://[^/]+).*$#i', '$1', $app), '/');
            return $origin !== '' ? $origin : 'http://localhost';
        }
        return (Request::serverIsSecure() ? 'https' : 'http') . '://' . $host;
    }

    private static function base(): string
    {
        return defined('BASEHIM_BASE') ? rtrim((string) BASEHIM_BASE, '/') : '';
    }

    private static function settings(): SettingService
    {
        return \App\Core\Application::getInstance()->make(SettingService::class);
    }
}
