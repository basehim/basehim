<?php

declare(strict_types=1);

/*
 * 1.3.2 — the preferred address is enforced in PHP once it is verified
 * (BH-20/21/26), and public URLs are built from it rather than from Host.
 *
 * The test server listens on 127.0.0.1 under its own APP_URL. These tests
 * point the server's APP_URL at http://example.com for a moment, choose
 * "with www", and send requests with other Host headers.
 */

use App\Services\CanonicalHost;
use App\Services\SettingService;

function r132_settings(): SettingService
{
    return \App\Core\Application::getInstance()->make(SettingService::class);
}

/**
 * Run $fn with the server's APP_URL set to $appUrl and the given Permalinks
 * state, then put everything back.
 */
function r132_with(string $appUrl, array $permalinks, callable $fn): void
{
    $file = bh_env()['env_file'];
    $orig = (string) file_get_contents($file);
    $s = r132_settings();
    $keys = ['canonical_host', 'force_https', 'canonical_check'];
    $before = [];
    foreach ($keys as $k) $before[$k] = $s->get('permalinks', $k, null);
    try {
        file_put_contents($file, preg_replace('/^APP_URL=.*$/m', 'APP_URL=' . $appUrl, $orig));
        foreach ($permalinks as $k => $v) $s->set('permalinks', $k, $v);
        $fn();
    } finally {
        file_put_contents($file, $orig);
        foreach ($keys as $k) {
            if ($before[$k] === null) $s->delete('permalinks', $k);
            else $s->set('permalinks', $k, $before[$k]);
        }
    }
}

function r132_verified(string $host): array
{
    return ['state' => 'ok', 'host' => $host, 'detail' => '', 'at' => gmdate('Y-m-d H:i:s')];
}

test('1.3.2 BH-21: once verified, any other host gets one 301 to the same path on the preferred host', function () {
    r132_with('http://example.com', ['canonical_host' => 'www', 'force_https' => false, 'canonical_check' => r132_verified('www.example.com')], function () {
        $b = bh_browser();
        foreach (['example.com', 'example.com.cpanel-user.com', 'alias.example.net', '203.0.113.9'] as $h) {
            $r = $b->request('GET', '/some/page?x=1', null, ['Host' => $h]);
            assert_same(301, $r->status, $h);
            assert_same('http://www.example.com/some/page?x=1', $r->header('location'), $h);
            assert_same('Basehim', $r->header('x-redirect-by'), $h);
        }
        // The preferred host itself is served.
        $home = $b->request('GET', '/', null, ['Host' => 'www.example.com']);
        assert_same(200, $home->status);
    });
});

test('1.3.2 BH-21: the admin, the API, POSTs and localhost are never redirected by host', function () {
    r132_with('http://example.com', ['canonical_host' => 'www', 'force_https' => false, 'canonical_check' => r132_verified('www.example.com')], function () {
        $b = bh_browser();
        $alias = ['Host' => 'alias.example.net'];
        assert_same(200, $b->request('GET', '/admin/login', null, $alias)->status, 'admin login');
        assert_true($b->request('GET', '/api/v1/posts', null, $alias)->status !== 301, 'api');
        assert_true($b->request('POST', '/', '', $alias)->status !== 301, 'POST');
        assert_true($b->request('GET', '/', null, ['Host' => 'localhost'])->status !== 301, 'localhost');
    });
});

test('1.3.2 BH-21: nothing is redirected until the address is verified, or with "leave it alone"', function () {
    $alias = ['Host' => 'alias.example.net'];
    r132_with('http://example.com', ['canonical_host' => 'www', 'canonical_check' => ['state' => 'failed', 'host' => 'www.example.com']], function () use ($alias) {
        assert_same(200, bh_browser()->request('GET', '/', null, $alias)->status, 'failed check');
    });
    r132_with('http://example.com', ['canonical_host' => 'www', 'canonical_check' => r132_verified('www.other.com')], function () use ($alias) {
        assert_same(200, bh_browser()->request('GET', '/', null, $alias)->status, 'verified a different host');
    });
    r132_with('http://example.com', ['canonical_host' => 'none', 'canonical_check' => r132_verified('example.com')], function () use ($alias) {
        assert_same(200, bh_browser()->request('GET', '/', null, $alias)->status, 'none');
    });
});

test('1.3.2 BH-20: canonical tags use the preferred origin, whichever host served the page', function () {
    r132_with('http://example.com', ['canonical_host' => 'www', 'force_https' => true, 'canonical_check' => r132_verified('www.example.com')], function () {
        // Plain HTTP on the preferred host is left to .htaccess, so this is served.
        $body = bh_browser()->request('GET', '/', null, ['Host' => 'www.example.com'])->body;
        assert_true((bool) preg_match('/<link rel="canonical" href="([^"]+)"/', $body, $m), 'has a canonical');
        assert_true(str_starts_with($m[1], 'https://www.example.com'), 'canonical: ' . $m[1]);
        assert_not_contains('127.0.0.1', $body, 'no test-server origin leaks into the head');
    });
    // Unverified: the old rule, the request's own origin.
    $body = bh_browser()->request('GET', '/')->body;
    assert_true((bool) preg_match('/<link rel="canonical" href="([^"]+)"/', $body, $m));
    assert_true(str_starts_with($m[1], bh_env()['base_url']), 'unverified canonical: ' . $m[1]);
});

test('1.3.2 BH-20: the sitemap and robots.txt use the preferred origin once verified', function () {
    r132_with('http://example.com', ['canonical_host' => 'www', 'force_https' => true, 'canonical_check' => r132_verified('www.example.com')], function () {
        $b = bh_browser();
        $robots = $b->request('GET', '/robots.txt', null, ['Host' => 'www.example.com']);
        if ($robots->status === 200) {
            assert_not_contains('127.0.0.1', $robots->body, 'robots.txt');
        }
        $map = $b->request('GET', '/sitemap.xml', null, ['Host' => 'www.example.com']);
        if ($map->status === 200) {
            assert_contains('https://www.example.com/', $map->body, 'sitemap index');
            assert_not_contains('127.0.0.1', $map->body, 'sitemap index');
        }
    });
});

test('1.3.2: the probe answers only a current token, with the host it saw, and is never cached or indexed', function () {
    $b = bh_browser();
    $r = $b->request('GET', '/?' . CanonicalHost::PROBE_PARAM . '=nope');
    assert_same(404, $r->status);
    assert_same('no-store', $r->header('cache-control'));

    $port = (int) parse_url(bh_env()['base_url'], PHP_URL_PORT);
    $ok = CanonicalHost::probe("http://www.example.com:{$port}", 'www.example.com', ["www.example.com:{$port}:127.0.0.1"]);
    assert_same('ok', $ok['state'], $ok['detail']);

    // The same install reached under another name: a proxy rewriting Host.
    $bad = CanonicalHost::probe("http://www.example.com:{$port}", 'shop.example.com', ["www.example.com:{$port}:127.0.0.1"]);
    assert_same('failed', $bad['state']);
    assert_contains('different host', $bad['detail']);

    // Spent: the token is cleared after each probe.
    $stored = r132_settings()->get('permalinks', 'host_probe', null);
    if (is_string($stored)) $stored = json_decode($stored, true);
    assert_same('', $stored['hash'] ?? null);
});

test('1.3.2: verify() on a local APP_URL stores "off" and enforces nothing', function () {
    $before = r132_settings()->get('permalinks', 'canonical_check', null);
    try {
        $out = CanonicalHost::verify();
        assert_same('off', $out['state']);
        assert_false(\App\Services\CanonicalOrigin::verified());
    } finally {
        if ($before === null) r132_settings()->delete('permalinks', 'canonical_check');
        else r132_settings()->set('permalinks', 'canonical_check', $before);
        \App\Services\CanonicalOrigin::reset();
    }
});

test('1.3.2: Permalinks shows the check result and .htaccess drift; Health lists the preferred address', function () {
    r132_with((string) bh_env()['base_url'], ['canonical_host' => 'www', 'canonical_check' => ['state' => 'failed', 'host' => 'www.example.com', 'detail' => 'timed out']], function () {
        $b = bh_browser('admin');
        $page = $b->request('GET', '/admin/settings/permalinks');
        assert_same(200, $page->status);
        // Opening the page re-checks (the stored result was for another
        // host); a local APP_URL has nothing public to check.
        assert_contains('Only the <code>.htaccess</code> rules apply', $page->body);
        assert_contains('no public address to check', $page->body);
        assert_same('off', \App\Services\CanonicalOrigin::check()['state'] ?? null);
        assert_contains('Show the rules for this choice', $page->body);
    });
    $sys = \App\Core\Application::getInstance()->make(\App\Services\SystemInfoService::class);
    $labels = array_column($sys->healthChecks(), 'label');
    assert_true(in_array('Preferred address', $labels, true), 'health check present');
});
