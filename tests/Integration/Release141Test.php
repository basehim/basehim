<?php

declare(strict_types=1);

/*
 * 1.4.1, through the real front controller: assets an app enqueues in boot()
 * reach the page (BH-DEC-01), and site routes with 'auth' sign members in from
 * the remember-me cookie and send signed-out visitors to the right sign-in
 * page and back (BH-DEC-02). BH-DEC-03 is covered in tests/Unit/Release141Test.php,
 * since it needs TRUSTED_PROXIES set for the server process.
 */

/** An app whose boot() body is $boot. */
function r141_app(string $slug, string $boot): void
{
    $ns = 'BhTest\\' . str_replace(' ', '', ucwords(str_replace('-', ' ', $slug)));
    $php = "<?php\ndeclare(strict_types=1);\nnamespace {$ns};\nuse App\\Core\\Request;\nuse App\\Core\\Response;\n"
        . "class App extends \\App\\Core\\App\n{\n    public function boot(): void\n    {\n{$boot}\n    }\n}\n";
    bh_install_app($slug, ['src/App.php' => $php], ['namespace' => $ns]);
}

/** Sign in at /admin/login with "Remember me" ticked; returns the browser. */
function r141_login_remember(string $user): Browser
{
    $b = bh_browser();
    $page = $b->request('GET', '/admin/login');
    if (!preg_match('/name="_csrf"\s+value="([^"]+)"/', $page->body, $m)) fail('no CSRF field on the sign-in page');
    $res = $b->request('POST', '/admin/login', http_build_query([
        '_csrf' => html_entity_decode($m[1]), 'login' => $user, 'password' => BH_TEST_PASSWORD, 'remember' => '1',
    ]), ['Content-Type' => 'application/x-www-form-urlencoded']);
    assert_same(302, $res->status, 'signed in');
    return $b;
}

test('1.4.1: a stylesheet and a script an app enqueues in boot() are on the page (BH-DEC-01)', function () {
    r141_app('r141-assets', <<<'PHP'
        $this->enqueueStyle('front', '/r141-probe-style.css');
        $this->enqueueScript('front', '/r141-probe-script.js');
PHP);
    try {
        $html = bh_browser()->request('GET', '/')->body;
        assert_contains('r141-probe-style.css', $html, 'the stylesheet link is in the page');
        assert_contains('r141-probe-script.js', $html, 'the script tag is in the page');
        assert_true((bool) preg_match('#<link[^>]+r141-probe-style\.css#', $html), 'as a <link>');
        assert_true((bool) preg_match('#<script[^>]+r141-probe-script\.js#', $html), 'as a <script>');
    } finally { bh_remove_app('r141-assets'); }
});

test('1.4.1: a site route with auth signs a member in from the remember-me cookie (BH-DEC-02)', function () {
    r141_app('r141-private', <<<'PHP'
        $this->router()->site()->get('/r141-private', fn() => Response::json(['ok' => true]), ['auth' => true]);
PHP);
    try {
        $b = r141_login_remember('subscriber');
        $remember = $b->cookies[\App\Services\AuthSecurityService::REMEMBER_COOKIE] ?? '';
        assert_true($remember !== '', 'the sign-in set the remember-me cookie');

        // The browser session ends: only the remember-me cookie is left.
        $fresh = bh_browser();
        $fresh->cookies = [\App\Services\AuthSecurityService::REMEMBER_COOKIE => $remember];
        $res = $fresh->request('GET', '/r141-private');
        assert_same(200, $res->status, 'signed in from the cookie (up to 1.4.0: 302 to /admin/login)');
        assert_same(['ok' => true], $res->json());
        assert_true(($fresh->cookies[session_name() ?: 'BASEHIMSESS'] ?? $fresh->cookies['BASEHIMSESS'] ?? '') !== '', 'a session was started');

        // A cookie that is not valid signs nobody in.
        $bad = bh_browser();
        $bad->cookies = [\App\Services\AuthSecurityService::REMEMBER_COOKIE => 'x' . $remember];
        assert_same(302, $bad->request('GET', '/r141-private')->status);
    } finally { bh_remove_app('r141-private'); }
});

test('1.4.1: a signed-out visitor is sent to sign in and comes back to the page they asked for (BH-DEC-02)', function () {
    r141_app('r141-back', <<<'PHP'
        $this->router()->site()->get('/r141-back', fn() => Response::json(['ok' => true]), ['auth' => true]);
PHP);
    try {
        $b = bh_browser();
        $res = $b->request('GET', '/r141-back?tab=2');
        assert_same(302, $res->status);
        assert_contains('/admin/login', (string) $res->header('location'));

        $page = $b->request('GET', '/admin/login');
        preg_match('/name="_csrf"\s+value="([^"]+)"/', $page->body, $m);
        $in = $b->request('POST', '/admin/login', http_build_query([
            '_csrf' => html_entity_decode($m[1] ?? ''), 'login' => 'subscriber', 'password' => BH_TEST_PASSWORD,
        ]), ['Content-Type' => 'application/x-www-form-urlencoded']);
        assert_same(302, $in->status);
        assert_true(str_ends_with((string) $in->header('location'), '/r141-back?tab=2'), 'back to the page, not the dashboard: ' . $in->header('location'));
        assert_same(200, $b->request('GET', '/r141-back')->status);
    } finally { bh_remove_app('r141-back'); }
});

test('1.4.1: site.login_url sends visitors to an app\'s sign-in page; anything off the site is ignored (BH-DEC-02)', function () {
    r141_app('r141-login', <<<'PHP'
        $this->router()->site()->get('/r141-members-only', fn() => Response::json(['ok' => true]), ['auth' => true]);
        $this->router()->site()->get('/r141-evil-only', fn() => Response::json(['ok' => true]), ['auth' => true]);
        $this->addFilter('site.login_url', function (string $url, string $returnTo) {
            if (str_starts_with($returnTo, '/r141-evil-only')) return '//evil.example/login';
            return '/r141-sign-in?redirect_to=' . rawurlencode($returnTo);
        }, 10, 2);
PHP);
    try {
        $res = bh_browser()->request('GET', '/r141-members-only?x=1');
        assert_same(302, $res->status);
        assert_contains('/r141-sign-in?redirect_to=' . rawurlencode('/r141-members-only?x=1'), (string) $res->header('location'));

        $evil = bh_browser()->request('GET', '/r141-evil-only');
        assert_same(302, $evil->status);
        assert_not_contains('evil.example', (string) $evil->header('location'));
        assert_contains('/admin/login', (string) $evil->header('location'));

        // JSON callers still get a 401, not a redirect.
        assert_same(401, bh_browser()->request('GET', '/r141-members-only', null, ['Accept' => 'application/json'])->status);
    } finally { bh_remove_app('r141-login'); }
});

test('1.4.1: the admin still signs in from the remember-me cookie (shared restore, BH-DEC-02)', function () {
    $b = r141_login_remember('editor');
    $fresh = bh_browser();
    $fresh->cookies = [\App\Services\AuthSecurityService::REMEMBER_COOKIE => $b->cookies[\App\Services\AuthSecurityService::REMEMBER_COOKIE] ?? ''];
    assert_same(200, $fresh->request('GET', '/admin/profile')->status);
});
