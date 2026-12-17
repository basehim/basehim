<?php

declare(strict_types=1);

/*
 * 1.4.1 — the checks that need no database. The behaviour is covered end to
 * end in tests/Integration/Release141Test.php.
 */

use App\Core\Request;
use App\Http\Middleware\SiteRouteGuard;

function r141_with_proxies(string $trusted, callable $fn): void
{
    $old = \App\Core\Env::get('TRUSTED_PROXIES', null);
    \App\Core\Env::set('TRUSTED_PROXIES', $trusted);
    try { $fn(); } finally { \App\Core\Env::set('TRUSTED_PROXIES', $old ?? ''); }
}

test('1.4.1: the version (1.4.1 or later), its changelog and notes', function () {
    $src = (string) file_get_contents(BASEHIM_ROOT . '/index.php');
    assert_true((bool) preg_match("/define\('BASEHIM_VERSION',\s*'([^']+)'\)/", $src, $m) && version_compare($m[1], '1.4.1', '>='), 'version 1.4.1 or later');
    assert_true(is_file(BASEHIM_ROOT . '/docs/changelog/CHANGELOG-1.4.1.md'), 'changelog');
    assert_true(is_file(BASEHIM_ROOT . '/docs/changelog/RELEASE-NOTES-1.4.1.md'), 'release notes');
    assert_contains('| 1.4.1 |', (string) file_get_contents(BASEHIM_ROOT . '/CHANGELOG.md'));
});

test('1.4.1: the asset registry is defined before apps boot (BH-DEC-01)', function () {
    $src = (string) file_get_contents(BASEHIM_ROOT . '/bootstrap.php');
    $boot = strpos($src, '\\App\\Core\\Application::boot();');
    assert_true($boot !== false, 'bootstrap.php boots the application');
    foreach (['bh_assets', 'bh_enqueue_style', 'bh_enqueue_script'] as $fn) {
        $def = strpos($src, "if (!function_exists('{$fn}'))");
        assert_true($def !== false, "{$fn} is defined in bootstrap.php");
        assert_true($def < $boot, "{$fn} is defined before Application::boot()");
    }
});

test('1.4.1: visitorIpOf() gives each visitor behind a trusted proxy their own address (BH-DEC-03)', function () {
    r141_with_proxies('127.0.0.1', function () {
        $a = Request::visitorIpOf(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.1']);
        $b = Request::visitorIpOf(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.2']);
        assert_same('203.0.113.1', $a);
        assert_same('203.0.113.2', $b);
        // From an address that is not trusted, the header is not believed.
        assert_same('198.51.100.9', Request::visitorIpOf(['REMOTE_ADDR' => '198.51.100.9', 'HTTP_X_FORWARDED_FOR' => '203.0.113.1']));
        // The instance method and the static one agree.
        $server = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 203.0.113.7'];
        $req = new Request('GET', '/', [], [], [], [], $server, []);
        assert_same(Request::visitorIpOf($server), $req->visitorIp());
        assert_same('203.0.113.7', $req->visitorIp(), 'the right-most untrusted hop, not the one the client wrote');
    });
});

test('1.4.1: the admin sign-in limits key on the visitor, not the proxy (BH-DEC-03)', function () {
    r141_with_proxies('127.0.0.1', function () {
        $ref = new \ReflectionMethod(\App\Http\Controllers\Admin\AuthController::class, 'clientIp');
        $ref->setAccessible(true);
        $ctrl = (new \ReflectionClass(\App\Http\Controllers\Admin\AuthController::class))->newInstanceWithoutConstructor();
        $one = new Request('POST', '/admin/forgot-password', [], [], [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.1'], []);
        $two = new Request('POST', '/admin/forgot-password', [], [], [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.2'], []);
        assert_same('203.0.113.1', $ref->invoke($ctrl, $one));
        assert_same('203.0.113.2', $ref->invoke($ctrl, $two));
    });
});

test('1.4.1: no limit in the sign-in controllers or comment checks reads REMOTE_ADDR directly (BH-DEC-03)', function () {
    foreach (['app/Http/Controllers/Admin/AuthController.php', 'app/Http/Controllers/Api/AuthController.php', 'app/Services/CommentService.php'] as $f) {
        assert_not_contains("\$_SERVER['REMOTE_ADDR']", (string) file_get_contents(BASEHIM_ROOT . '/' . $f), $f . ' uses Request::visitorIp()');
    }
});

test('1.4.1: isSitePath() accepts paths on this site only (BH-DEC-02)', function () {
    foreach (['/', '/members', '/community/login?redirect_to=%2Fx', '/a/b/c'] as $ok) {
        assert_true(SiteRouteGuard::isSitePath($ok), $ok);
    }
    foreach (['', 'members', '//evil.example/x', 'https://evil.example', '/a\\b', "/a\nb", "/a\0b", 'javascript:alert(1)'] as $bad) {
        assert_false(SiteRouteGuard::isSitePath($bad), json_encode($bad));
    }
});

test('1.4.1: AuthService has the shared remember-me restore, and both guards use it (BH-DEC-02)', function () {
    assert_true(method_exists(\App\Services\AuthService::class, 'userFromRememberCookie'));
    foreach (['app/Http/Middleware/Authenticate.php', 'app/Http/Middleware/SiteRouteGuard.php'] as $f) {
        assert_contains('userFromRememberCookie', (string) file_get_contents(BASEHIM_ROOT . '/' . $f), $f);
    }
});
