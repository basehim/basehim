<?php

declare(strict_types=1);

/*
 * 1.3.2 — the preferred address, computed without a database. The
 * behaviour is covered end to end in tests/Integration/Release132Test.php.
 */

use App\Services\CanonicalOrigin;
use App\Services\HtaccessService;

test('1.3.2: "with www" adds www to a registrable name only', function () {
    assert_same('https://www.example.com', CanonicalOrigin::compute('https://example.com', 'www', false)['origin']);
    assert_same('https://www.example.com', CanonicalOrigin::compute('https://www.example.com', 'www', false)['origin']);
    assert_same('https://www.example.com.pk', CanonicalOrigin::compute('https://example.com.pk', 'www', false)['origin'], 'two-part suffix');
    assert_same('https://www.shop.co.uk', CanonicalOrigin::compute('https://shop.co.uk/', 'www', false)['origin']);
    // A subdomain keeps the host typed in APP_URL.
    assert_same('https://blog.example.com', CanonicalOrigin::compute('https://blog.example.com', 'www', false)['origin']);
});

test('1.3.2: "without www" strips it; "leave it alone" keeps APP_URL\'s host', function () {
    assert_same('https://example.com', CanonicalOrigin::compute('https://www.example.com', 'root', false)['origin']);
    assert_same('https://example.com', CanonicalOrigin::compute('https://example.com', 'root', false)['origin']);
    assert_same('https://www.example.com', CanonicalOrigin::compute('https://www.example.com', 'none', false)['origin']);
});

test('1.3.2: the scheme is https when APP_URL says so or "Always use HTTPS" is on', function () {
    assert_same('http://www.example.com', CanonicalOrigin::compute('http://example.com', 'www', false)['origin']);
    assert_same('https://www.example.com', CanonicalOrigin::compute('http://example.com', 'www', true)['origin']);
    assert_same('https', CanonicalOrigin::compute('HTTPS://Example.COM', 'none', false)['scheme']);
    assert_same('example.com', CanonicalOrigin::compute('HTTPS://Example.COM.', 'none', false)['host'], 'lower case, no trailing dot');
});

test('1.3.2: no public origin for a port, a local name, an IP or nonsense', function () {
    foreach (['http://127.0.0.1:8099', 'http://localhost', 'http://example.com:8080', 'http://site.test',
              'http://192.168.1.5', 'ftp://example.com', '', 'example.com', 'http://exa_mple.com'] as $u) {
        assert_same(null, CanonicalOrigin::compute($u, 'www', true)['origin'], $u);
    }
});

test('1.3.2: isRegistrable and isLocal', function () {
    assert_true(CanonicalOrigin::isRegistrable('example.com'));
    assert_true(CanonicalOrigin::isRegistrable('example.com.pk'));
    assert_false(CanonicalOrigin::isRegistrable('w3frontend.com.cloudhim.com'));
    assert_false(CanonicalOrigin::isRegistrable('blog.example.com'));
    assert_true(CanonicalOrigin::isLocal('localhost'));
    assert_true(CanonicalOrigin::isLocal('site.test'));
    assert_true(CanonicalOrigin::isLocal('127.0.0.1'));
    assert_false(CanonicalOrigin::isLocal('example.com'));
});

test('1.3.2: the router hands GET requests to CanonicalHost before routing', function () {
    $src = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Core/Router.php');
    assert_contains('CanonicalHost::handle(', $src);
    assert_contains('CanonicalHost::verifyIfDue()', $src);
});

test('1.3.2: /{slug} redirects to a post are permanent, previews stay temporary', function () {
    $src = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Http/Controllers/Web/ResolveController.php');
    assert_same(0, substr_count($src, 'postUrl($row), 302)'), 'no fixed 302 to a post');
    assert_same(2, substr_count($src, 'postUrl($row), $isPreview ? 302 : 301)'));
});

test('1.3.2: the version, its changelog and notes', function () {
    $root = dirname(__DIR__, 2);
    // Later releases move the version on (1.4.0): this one or newer.
    assert_true((static function (string $root, string $min): bool { return (bool) preg_match("/define\\('BASEHIM_VERSION', '([^']+)'\\);/", (string) file_get_contents($root . '/index.php'), $m) && version_compare($m[1], $min, '>='); })($root, '1.3.2'), 'version 1.3.2 or later');
    assert_true(is_file($root . '/docs/changelog/CHANGELOG-1.3.2.md'), 'changelog');
    assert_true(is_file($root . '/docs/changelog/RELEASE-NOTES-1.3.2.md'), 'release notes');
    assert_contains('| 1.3.2 |', (string) file_get_contents($root . '/CHANGELOG.md'));
});
