<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Request;
use App\Core\Response;

/**
 * The site's preferred host, enforced in PHP (1.3.2).
 *
 * The .htaccess rules from Settings → Permalinks only cover the www and bare
 * forms of a name with one dot, only when the file is honoured, and only
 * while the block is still in the file. Any other host that reaches PHP — a
 * cPanel alias (example.com.cpanel-user.com), the server's IP, a two-part
 * domain (example.com.pk), or every host on a site whose .htaccess lost its
 * block — was served as a full copy of the site. Now one 301 sends it to the
 * same path on the canonical origin.
 *
 * It acts only when all of these hold, so it can never lock anyone out:
 *
 *  - the site chose "with www" or "without www" on Settings → Permalinks;
 *  - the canonical origin has been VERIFIED: the site fetched it with a
 *    one-time token and the request reached this same install under that
 *    host (verify()). A wrong APP_URL, a proxy that rewrites Host, or a
 *    certificate that doesn't cover the name fails the check, and nothing
 *    is redirected;
 *  - the request is a GET or HEAD for a public page: never the admin, the
 *    AJAX gateway, the REST API, MCP, OAuth, /.well-known or CSP reports,
 *    so an administrator can always reach the admin from any host to fix a
 *    setting.
 *
 * Plain HTTP on the canonical host stays with the server rule:
 * Request::serverIsSecure() trusts an https APP_URL for that host (to never
 * loop behind a CDN that hides the scheme), so PHP cannot tell it apart.
 */
final class CanonicalHost
{
    /** Query parameter the verification probe carries. */
    public const PROBE_PARAM = '__bh_host_check';

    /** Paths that are never redirected by host. */
    private const EXEMPT = ['/admin', Request::AJAX_PATH, '/api', '/mcp', '/oauth', '/.well-known', '/csp-report'];

    /**
     * The answer for this request, if any: the probe's reply, or a 301 to
     * the canonical host. Null = carry on.
     */
    public static function handle(Request $request, string $path): ?Response
    {
        $method = strtoupper($request->method);
        if ($method !== 'GET' && $method !== 'HEAD') return null;

        $probe = $request->query[self::PROBE_PARAM] ?? null;
        if (is_string($probe) && $probe !== '') {
            return self::answerProbe($probe);
        }

        foreach (self::EXEMPT as $p) {
            if ($path === $p || str_starts_with($path, rtrim($p, '/') . '/')) return null;
        }

        $c = CanonicalOrigin::configured();
        if ($c['host'] === null) return null;
        $pref = self::pref();
        if ($pref !== 'www' && $pref !== 'root') return null;
        if (!CanonicalOrigin::verified()) return null;

        $reqHost = self::requestHost();
        if ($reqHost === '' || $reqHost === $c['host']) return null;
        // "Other addresses: allow" (1.4.0, set by a redirect app): a site
        // served on several domains on purpose; only the www / bare form
        // of its own name is redirected.
        $bare = (string) preg_replace('/^www\./', '', (string) $c['host']);
        if ($reqHost !== $bare && $reqHost !== 'www.' . $bare && self::otherHostsAllowed()) return null;
        // A developer reaching a copy at localhost or a .test name is not a
        // visitor on the wrong host.
        if (CanonicalOrigin::isLocal($reqHost) && !filter_var(trim($reqHost, '[]'), FILTER_VALIDATE_IP)) return null;

        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        if ($uri === '' || $uri[0] !== '/' || str_starts_with($uri, '//') || preg_match('/[\x00-\x1f\x7f]/', $uri)) {
            $uri = '/';
        }
        // The path is normalized in the same hop (1.4.0): a wrong host and
        // a trailing slash are one redirect, not two.
        try {
            $uri = \App\Core\Application::getInstance()->make(\App\Services\Redirects\RedirectEngine::class)->normalizeUri($uri);
        } catch (\Throwable) {}
        $r = new Response('', 301, ['Location' => $c['origin'] . $uri]);
        $r->header('X-Redirect-By', 'Basehim');
        return $r;
    }

    /**
     * Fetch the canonical origin and confirm it is served by this install.
     * Stores the result in permalinks.canonical_check:
     *   state  ok | failed | off
     *   host   the canonical host checked
     *   detail what went wrong, in words
     *   at     when (UTC)
     *
     * @return array{state:string, host:?string, detail:string, at:string}
     */
    public static function verify(): array
    {
        CanonicalOrigin::reset();
        $c = CanonicalOrigin::configured();
        $out = ['state' => 'off', 'host' => $c['host'], 'detail' => '', 'at' => gmdate('Y-m-d H:i:s')];
        $s = self::settings();

        if ($c['origin'] === null) {
            $out['detail'] = 'APP_URL is missing, has a port, or names a local address, so there is no public address to check.';
            return self::store($s, $out);
        }
        if (!function_exists('curl_init')) {
            $out['detail'] = 'The PHP curl extension is missing, so the address could not be checked.';
            return self::store($s, $out);
        }

        $base = defined('BASEHIM_BASE') ? rtrim((string) BASEHIM_BASE, '/') : '';
        $out = array_merge($out, self::probe($c['origin'] . $base, (string) $c['host']));
        return self::store($s, $out);
    }

    /**
     * Ask $origin for a one-time token and confirm the reply comes from this
     * install, seeing the request under $host. $resolve pins a name to an
     * address (curl's "host:port:address"), for tests.
     *
     * @param string[] $resolve
     * @return array{state:string, detail:string}
     */
    public static function probe(string $origin, string $host, array $resolve = []): array
    {
        $s = self::settings();
        $token = bin2hex(random_bytes(16));
        $s->set('permalinks', 'host_probe', ['hash' => hash('sha256', $token), 'until' => time() + 120], false);

        $ch = curl_init($origin . '/?' . self::PROBE_PARAM . '=' . $token);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_USERAGENT      => 'Basehim/canonical-host-check',
        ];
        if ($resolve !== []) {
            $opts[CURLOPT_RESOLVE] = $resolve;
            $opts[CURLOPT_PROXY] = '';
            $opts[CURLOPT_NOPROXY] = '*';
        }
        curl_setopt_array($ch, $opts);
        $body = trim((string) curl_exec($ch));
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        unset($ch);
        $s->set('permalinks', 'host_probe', ['hash' => '', 'until' => 0], false);

        if ($err !== '') {
            return ['state' => 'failed', 'detail' => $origin . ' could not be reached: ' . $err];
        }
        if ($code === 200 && $body === 'basehim-host-check:' . $host) {
            return ['state' => 'ok', 'detail' => $origin . ' answers as this site.'];
        }
        if ($code >= 300 && $code < 400) {
            return ['state' => 'failed', 'detail' => $origin . ' redirects elsewhere (HTTP ' . $code . '). Check that APP_URL and the Permalinks choice agree.'];
        }
        if ($code === 200 && str_starts_with($body, 'basehim-host-check:')) {
            return ['state' => 'failed', 'detail' => 'The request reached this site under a different host ('
                . substr($body, 19, 120) . '), so a proxy may be rewriting it. Nothing is redirected.'];
        }
        return ['state' => 'failed', 'detail' => $origin . ' did not answer as this site (HTTP ' . $code . ').'];
    }

    /**
     * Verify once, when nothing has been checked yet, or again a day after a
     * failure. Called on an administrator's admin page view, never on a
     * visitor's, so the one outbound request never slows a public page.
     */
    public static function verifyIfDue(): void
    {
        $chk = CanonicalOrigin::check();
        $state = (string) ($chk['state'] ?? '');
        $at = strtotime((string) ($chk['at'] ?? '') . ' UTC') ?: 0;
        $host = CanonicalOrigin::configured()['host'];
        $due = $state === ''
            || ($chk['host'] ?? null) !== $host                    // APP_URL or the choice changed
            || ($state !== 'ok' && $at < time() - 86400);
        if ($due) {
            try { self::verify(); } catch (\Throwable) {}
        }
    }

    private static function answerProbe(string $token): Response
    {
        $stored = self::settings()->get('permalinks', 'host_probe', null);
        if (is_string($stored)) $stored = json_decode($stored, true);
        $ok = is_array($stored) && ($stored['hash'] ?? '') !== '' && (int) ($stored['until'] ?? 0) >= time()
            && hash_equals((string) $stored['hash'], hash('sha256', $token));
        $r = $ok
            ? new Response('basehim-host-check:' . self::requestHost(), 200, ['Content-Type' => 'text/plain; charset=utf-8'])
            : new Response('', 404, ['Content-Type' => 'text/plain; charset=utf-8']);
        $r->header('Cache-Control', 'no-store');
        $r->header('X-Robots-Tag', 'noindex');
        return $r;
    }

    private static function requestHost(): string
    {
        $h = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
        if (!preg_match('/^(\[[0-9a-f:.]+\]|[a-z0-9.\-]+)(:\d+)?$/', $h)) return '';
        return rtrim((string) preg_replace('/:\d+$/', '', $h), '.');
    }

    private static function otherHostsAllowed(): bool
    {
        try {
            return (string) self::settings()->get('redirects', 'other_hosts', 'redirect') === 'allow';
        } catch (\Throwable) {
            return false;
        }
    }

    private static function pref(): string
    {
        try {
            return (string) self::settings()->get('permalinks', 'canonical_host', 'none');
        } catch (\Throwable) {
            return 'none';
        }
    }

    private static function store(SettingService $s, array $out): array
    {
        $s->set('permalinks', 'canonical_check', $out);
        CanonicalOrigin::reset();
        return $out;
    }

    private static function settings(): SettingService
    {
        return \App\Core\Application::getInstance()->make(SettingService::class);
    }
}
