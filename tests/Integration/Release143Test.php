<?php

declare(strict_types=1);

/*
 * 1.4.3 — the December issues BH-DEC-04 to BH-DEC-13 and BH-37, through the
 * real front controller where a visitor would see the difference. Pure logic
 * (schema kinds, route checks, map fields, symlinks) is in
 * tests/Unit/Release143Test.php.
 */

use App\Core\Application;
use App\Services\SettingService;

function r143_app(): Application { return Application::getInstance(); }

/** An app whose boot() body is $boot, with optional manifest additions. */
function r143_install(string $slug, string $boot, array $manifest = []): void
{
    $ns = 'BhTest\\' . str_replace(' ', '', ucwords(str_replace('-', ' ', $slug)));
    $php = "<?php\ndeclare(strict_types=1);\nnamespace {$ns};\nuse App\\Core\\Request;\nuse App\\Core\\Response;\n"
        . "class App extends \\App\\Core\\App\n{\n    public function boot(): void\n    {\n{$boot}\n    }\n}\n";
    bh_install_app($slug, ['src/App.php' => $php], ['namespace' => $ns] + $manifest);
}

/** Record the operator's approval of $granted for an app (as Admin > Apps does). */
function r143_consent(string $slug, array $declared, array $granted): void
{
    bh_db()->execute('UPDATE {apps} SET permissions = :p, granted_permissions = :g, consented_at = :t WHERE slug = :s', [
        'p' => json_encode($declared), 'g' => json_encode($granted), 't' => gmdate('Y-m-d H:i:s'), 's' => $slug,
    ]);
}

function r143_post(array $fields = []): array
{
    $slug = 'r143-' . bin2hex(random_bytes(4));
    $id = (int) bh_db()->insert('posts', $fields + [
        'uuid' => bh_uuid(), 'author_id' => bh_env()['users']['admin'], 'type' => 'post', 'status' => 'published',
        'slug' => $slug, 'title' => 'Post ' . $slug, 'content' => '<p>Hello</p>', 'content_format' => 'html',
        'published_at' => gmdate('Y-m-d H:i:s', time() - 60),
    ]);
    return [$id, $slug];
}

function r143_user(string $role = 'subscriber', string $status = 'active'): array
{
    $name = 'r143' . bin2hex(random_bytes(3));
    $id = (int) bh_db()->insert('users', [
        'uuid' => bh_uuid(), 'username' => $name, 'email' => $name . '@example.test',
        'password_hash' => password_hash(BH_TEST_PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
        'display_name' => ucfirst($name), 'role' => $role, 'status' => $status,
    ]);
    return ['id' => $id, 'username' => $name, 'email' => $name . '@example.test'];
}

/** POST a sign-in form on a fresh page; returns [browser, response]. */
function r143_login(string $login, string $password, ?Browser $b = null, array $extra = []): array
{
    $b ??= bh_browser();
    $page = $b->request('GET', '/admin/login');
    if (!preg_match('/name="_csrf"\s+value="([^"]+)"/', $page->body, $m)) fail('no CSRF field on the sign-in page');
    $res = $b->request('POST', '/admin/login', http_build_query([
        '_csrf' => html_entity_decode($m[1]), 'login' => $login, 'password' => $password,
    ] + $extra), ['Content-Type' => 'application/x-www-form-urlencoded']);
    return [$b, $res];
}

/** Catch the mail core sends in this process. Returns the list, filled as mail goes out. */
function r143_catch_mail(callable $fn): array
{
    $sent = [];
    $hooks = r143_app()->make(\App\Core\HookRegistry::class);
    $cb = function ($mail) use (&$sent) { $sent[] = $mail; return false; };   // false: don't really send
    $hooks->addFilter('mail.before_send', $cb);
    try { $fn(); } finally { $hooks->removeFilter('mail.before_send', $cb); }
    return $sent;
}

// ---------------------------------------------------------------------
// BH-DEC-04: the default theme shows Markdown as HTML
// ---------------------------------------------------------------------

test('1.4.3: the default theme shows a Markdown post as HTML, not escaped tags (BH-DEC-04)', function () {
    [, $slug] = r143_post(['content' => "**Parts**\n\n* Arduino Uno\n* LED\n", 'content_format' => 'markdown']);
    $page = bh_browser()->request('GET', '/posts/' . $slug);
    assert_same(200, $page->status);
    assert_contains('<li>Arduino Uno</li>', $page->body);
    assert_not_contains('&lt;li&gt;', $page->body, 'no escaped markup');
    assert_not_contains('&lt;strong&gt;', $page->body);
});

// ---------------------------------------------------------------------
// BH-DEC-05: JSON-LD for things that are not articles
// ---------------------------------------------------------------------

test('1.4.3: a Product item gets name and url but no headline, author or dates; a post keeps its article node (BH-DEC-05)', function () {
    $hooks = r143_app()->make(\App\Core\HookRegistry::class);
    $type = fn($t) => $GLOBALS['r143_schema'] ?? $t;
    $hooks->addFilter('seo.jsonld.type', $type);
    $_SERVER['HTTP_HOST'] = 'www.example.com';
    $_SERVER['REQUEST_URI'] = '/posts/widget';
    $post = ['id' => 1, 'type' => 'post', 'title' => 'Blue widget', 'slug' => 'widget', 'author_id' => bh_env()['users']['admin'],
             'published_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-02 10:00:00', 'excerpt' => 'A widget.'];
    $ctx = ['type' => 'post', 'template' => 'single', 'post' => $post, 'terms' => null, 'term' => null, 'author' => null,
            'query' => null, 'page' => 1, 'is_preview' => false, 'seo' => ['canonical' => 'https://www.example.com/posts/widget']];
    $node = function (array $head) {
        foreach ($head['jsonld'] as $n) if (str_ends_with((string) ($n['@id'] ?? ''), '#article')) return $n;
        return null;
    };
    try {
        $GLOBALS['r143_schema'] = 'Product';
        $p = $node(r143_app()->make(\App\Services\SeoHeadService::class)->build($ctx));
        assert_true($p !== null, 'the item node is there');
        assert_same('Product', $p['@type']);
        assert_same('Blue widget', $p['name']);
        assert_same('https://www.example.com/posts/widget', $p['url']);
        foreach (['headline', 'author', 'datePublished', 'dateModified', 'publisher', 'articleSection', 'inLanguage'] as $k) {
            assert_false(isset($p[$k]), "a Product has no {$k}");
        }
        unset($GLOBALS['r143_schema']);
        $a = $node(r143_app()->make(\App\Services\SeoHeadService::class)->build($ctx));
        assert_same('BlogPosting', $a['@type']);
        assert_same('Blue widget', $a['headline']);
        assert_true(isset($a['datePublished'], $a['name']), 'articles keep their dates and get a name');
    } finally {
        $hooks->removeFilter('seo.jsonld.type', $type);
        unset($GLOBALS['r143_schema'], $_SERVER['REQUEST_URI']);
    }
});

// ---------------------------------------------------------------------
// BH-DEC-06: an empty slug keeps the current one
// ---------------------------------------------------------------------

test('1.4.3: updating a post with an empty slug keeps its slug instead of making "n-a" (BH-DEC-06)', function () {
    [$id, $slug] = r143_post();
    $posts = r143_app()->make(\App\Services\PostService::class);
    foreach (['', '   ', '---', '!!!'] as $empty) {
        $posts->update($id, ['slug' => $empty, 'title' => 'Renamed']);
        $row = bh_db()->selectOne('SELECT slug FROM {posts} WHERE id = :i', ['i' => $id]);
        assert_same($slug, $row['slug'], 'slug ' . json_encode($empty));
    }
    $posts->update($id, ['slug' => $slug . '-new']);
    assert_same($slug . '-new', bh_db()->selectOne('SELECT slug FROM {posts} WHERE id = :i', ['i' => $id])['slug'], 'a real slug still changes');
});

// ---------------------------------------------------------------------
// BH-DEC-10: anonymous visitors get no session on single pages
// ---------------------------------------------------------------------

test('1.4.3: reading a post or page sends no session cookie to a visitor who has none (BH-DEC-10)', function () {
    [, $closed] = r143_post(['comment_status' => 'closed']);
    [, $open] = r143_post(['comment_status' => 'open']);
    [, $page] = r143_post(['type' => 'page']);
    foreach (['/posts/' . $closed, '/posts/' . $open, '/' . $page] as $path) {
        $b = bh_browser();
        $res = $b->request('GET', $path);
        assert_same(200, $res->status, $path);
        assert_same([], $b->cookies, $path . ' set ' . json_encode(array_keys($b->cookies)));
        assert_not_contains('no-store', strtolower((string) $res->header('cache-control')), $path . ' stays cacheable');
    }
});

test('1.4.3: a theme that prints $csrf still gets a working token (BH-DEC-10)', function () {
    $t = new \App\Core\LazyCsrf();
    $s = r143_app()->make(\App\Core\Session::class);
    assert_same($s->csrfToken(), (string) $t);
    assert_same($s->csrfToken(), htmlspecialchars((string) $t));
    assert_same(json_encode($s->csrfToken()), json_encode($t));
    assert_true($s->verifyCsrf((string) $t));
});

// ---------------------------------------------------------------------
// BH-DEC-07: an app can sign a member in
// ---------------------------------------------------------------------

const R143_SIGNIN_BOOT = <<<'PHP'
        $this->router()->site()->get('/r143-signin/{id}', function (Request $r, string $id) {
            $ok = $this->api()->users()->signIn((int) $id, $r->query('remember') !== null);
            return Response::json(['ok' => $ok]);
        }, ['where' => ['id' => '\d+']]);
        $this->router()->site()->get('/r143-whoami', function () {
            $u = $this->api()->users()->current();
            return Response::json(['id' => $u['id'] ?? null]);
        }, ['auth' => true]);
PHP;

test('1.4.3: users()->signIn() makes a session that lasts, for an app granted users.sign_in (BH-DEC-07)', function () {
    r143_install('r143-members', R143_SIGNIN_BOOT, ['permissions' => ['users.sign_in', 'users.read']]);
    r143_consent('r143-members', ['users.sign_in', 'users.read'], ['users.sign_in', 'users.read']);
    $member = r143_user();
    try {
        $b = bh_browser();
        $r = $b->request('GET', '/r143-signin/' . $member['id']);
        assert_same(['ok' => true], $r->json(), substr($r->body, 0, 300));
        // The next requests are signed in: 1.4.2 lost the session here,
        // because the row the API holds has no password hash.
        foreach ([1, 2] as $n) {
            $who = $b->request('GET', '/r143-whoami');
            assert_same(200, $who->status, "request {$n}");
            assert_same($member['id'], (int) $who->json()['id']);
        }
        assert_same(200, $b->request('GET', '/admin/profile')->status, 'the profile opens too');
        $log = bh_db()->selectOne("SELECT detail FROM {user_activity_log} WHERE user_id = :u AND event = 'auth.login_success' ORDER BY id DESC LIMIT 1", ['u' => $member['id']]);
        assert_contains('r143-members', (string) ($log['detail'] ?? ''), 'logged with the app');

        // "Remember me": the cookie comes too.
        $b2 = bh_browser();
        $b2->request('GET', '/r143-signin/' . $member['id'] . '?remember=1');
        assert_true(isset($b2->cookies[\App\Services\AuthSecurityService::REMEMBER_COOKIE]), 'remember-me cookie set');
    } finally { bh_remove_app('r143-members'); }
});

test('1.4.3: signIn() refuses administrators, inactive accounts, and apps not granted users.sign_in (BH-DEC-07)', function () {
    r143_install('r143-members', R143_SIGNIN_BOOT, ['permissions' => ['users.sign_in']]);
    r143_consent('r143-members', ['users.sign_in'], ['users.sign_in']);
    try {
        $admin = bh_env()['users']['admin'];
        $b = bh_browser();
        assert_same(['ok' => false], $b->request('GET', '/r143-signin/' . $admin)->json(), 'never an administrator');
        assert_same(302, $b->request('GET', '/admin/profile')->status, 'not signed in');
        $s = r143_user('subscriber', 'suspended');
        assert_same(['ok' => false], bh_browser()->request('GET', '/r143-signin/' . $s['id'])->json(), 'not a suspended account');
        assert_same(['ok' => false], bh_browser()->request('GET', '/r143-signin/999999')->json(), 'not a missing account');

        // Declared but withheld by the operator.
        r143_consent('r143-members', ['users.sign_in'], []);
        $m = r143_user();
        assert_same(['ok' => false], bh_browser()->request('GET', '/r143-signin/' . $m['id'])->json(), 'withheld');
        assert_contains("'users.sign_in' is required", bh_app_log('r143-members'));
    } finally { bh_remove_app('r143-members'); }

    // An app with no permission list is otherwise unrestricted, but not for this.
    r143_install('r143-open', R143_SIGNIN_BOOT);
    try {
        $m = r143_user();
        assert_same(['ok' => false], bh_browser()->request('GET', '/r143-signin/' . $m['id'])->json(), 'must be declared and approved');
    } finally { bh_remove_app('r143-open'); }
});

test('1.4.3: loginSession() with a row from the users() API (no password hash) still makes a lasting session (BH-DEC-07)', function () {
    $member = r143_user();
    $safe = r143_app()->make(\App\Services\UserService::class)->find($member['id']);
    unset($safe['password_hash'], $safe['remember_token']);
    $auth = r143_app()->make(\App\Services\AuthService::class);
    $auth->loginSession($safe);
    $user = $auth->sessionUser();
    assert_same($member['id'], (int) ($user['id'] ?? 0), 'the session is valid straight away');
    $auth->logoutSession();
});

// ---------------------------------------------------------------------
// BH-DEC-12: core's sign-in still works the same through AuthFlowService
// ---------------------------------------------------------------------

test('1.4.3: core sign-in: right and wrong passwords, blocked accounts, the lockout (BH-DEC-12)', function () {
    $u = r143_user();
    [$b, $ok] = r143_login($u['username'], BH_TEST_PASSWORD);
    assert_same(302, $ok->status);
    assert_not_contains('/admin/login', (string) $ok->header('location'), 'into the admin');
    assert_same(200, $b->request('GET', '/admin/profile')->status);

    [, $bad] = r143_login($u['username'], 'wrong password');
    assert_contains('/admin/login', (string) $bad->header('location'));

    $s = r143_user('subscriber', 'suspended');
    [$sb] = r143_login($s['username'], BH_TEST_PASSWORD);
    assert_contains('has been suspended', $sb->request('GET', '/admin/login')->body);

    // Repeated failures lock the account for this address, with the same message as before.
    $v = r143_user();
    $lb = bh_browser();
    for ($i = 0; $i < 12; $i++) r143_login($v['username'], 'nope ' . $i, $lb);
    [, $locked] = r143_login($v['username'], BH_TEST_PASSWORD, $lb);
    assert_contains('/admin/login', (string) $locked->header('location'), 'even the right password waits');
    $page = $lb->request('GET', '/admin/login')->body;
    assert_true(str_contains($page, 'paused for') || str_contains($page, 'security question') || str_contains($page, 'unlock code'), 'told why');
    r143_app()->make(\App\Services\AuthSecurityService::class)->clearIdentifier($v['username']);
});

test('1.4.3: AuthFlowService::signIn() runs core\'s rules for an app\'s own form (BH-DEC-12)', function () {
    $u = r143_user();
    $flow = r143_app()->make(\App\Services\AuthFlowService::class);
    $req = new \App\Core\Request('POST', '/members/login', [], [], [], [], ['REMOTE_ADDR' => '198.51.100.43'], []);
    assert_same('error', $flow->signIn($req, ['login' => $u['username'], 'password' => 'wrong'])['status']);
    assert_same('error', $flow->signIn($req, ['login' => $u['username'], 'password' => BH_TEST_PASSWORD, 'website' => 'bot'])['status'], 'honeypot');
    $r = $flow->signIn($req, ['login' => $u['email'], 'password' => BH_TEST_PASSWORD]);
    assert_same('ok', $r['status']);
    assert_same($u['id'], (int) $r['user']['id']);
    assert_same($u['id'], (int) (r143_app()->make(\App\Services\AuthService::class)->sessionUser()['id'] ?? 0));
    $flow->signOut();
    assert_same(null, r143_app()->make(\App\Services\AuthService::class)->sessionUser());
    $form = $flow->form($u['username'], $req);
    assert_same(null, $form['captcha'], 'no question after a success');
    assert_same(0, $form['locked']);
});

test('1.4.3: password reset and registration still work through the form (BH-DEC-12)', function () {
    $u = r143_user();
    $b = bh_browser();
    $page = $b->request('GET', '/admin/forgot-password');
    preg_match('/name="_csrf"\s+value="([^"]+)"/', $page->body, $m);
    $res = $b->request('POST', '/admin/forgot-password', http_build_query(['_csrf' => html_entity_decode($m[1]), 'email' => $u['email']]),
        ['Content-Type' => 'application/x-www-form-urlencoded']);
    assert_same(302, $res->status);
    assert_contains('/admin/login', (string) $res->header('location'));
    assert_contains('If an account with that email exists', $b->request('GET', '/admin/login')->body);

    // A token, then the new password.
    $token = r143_app()->make(\App\Services\PasswordResetService::class)->createToken($u['email']);
    $form = $b->request('GET', '/admin/reset-password/' . $token);
    assert_same(200, $form->status);
    preg_match('/name="_csrf"\s+value="([^"]+)"/', $form->body, $m);
    $short = $b->request('POST', '/admin/reset-password', http_build_query(['_csrf' => html_entity_decode($m[1]), 'token' => $token, 'password' => 'short', 'password_confirm' => 'short']),
        ['Content-Type' => 'application/x-www-form-urlencoded']);
    assert_contains('/admin/reset-password/' . $token, (string) $short->header('location'), 'back to the form');
    $form = $b->request('GET', '/admin/reset-password/' . $token);
    preg_match('/name="_csrf"\s+value="([^"]+)"/', $form->body, $m);
    $done = $b->request('POST', '/admin/reset-password', http_build_query(['_csrf' => html_entity_decode($m[1]), 'token' => $token, 'password' => 'a new long password', 'password_confirm' => 'a new long password']),
        ['Content-Type' => 'application/x-www-form-urlencoded']);
    assert_contains('/admin/login', (string) $done->header('location'));
    [, $in] = r143_login($u['username'], 'a new long password');
    assert_not_contains('/admin/login', (string) $in->header('location'), 'the new password works');
});

// ---------------------------------------------------------------------
// BH-DEC-13: emails and redirects follow the site's sign-in page
// ---------------------------------------------------------------------

test('1.4.3: welcome and reset emails link to the site\'s sign-in page when an app takes it (BH-DEC-13)', function () {
    $hooks = r143_app()->make(\App\Core\HookRegistry::class);
    $login = fn(string $url) => '/members/sign-in';
    $reset = fn(string $url, string $token) => '/members/new-password?token=' . $token;
    $u = r143_user();
    $req = new \App\Core\Request('POST', '/admin/forgot-password', [], [], [], [], ['REMOTE_ADDR' => '198.51.100.44'], []);
    $flow = r143_app()->make(\App\Services\AuthFlowService::class);

    // Without a filter: core's pages, on the configured site address.
    $mail = r143_catch_mail(function () use ($u) { \App\Services\AuthFlowService::sendWelcomeEmail($u['email'], 'Member'); });
    assert_same(1, count($mail));
    assert_contains(\App\Http\Controllers\Admin\AuthController::origin() . '/admin/login', json_encode($mail[0], JSON_UNESCAPED_SLASHES));
    assert_same(\App\Http\Controllers\Admin\AuthController::origin() . '/admin/login', \App\Services\AuthFlowService::loginUrl('', true));

    $hooks->addFilter('site.login_url', $login);
    $hooks->addFilter('site.reset_url', $reset, 10, 2);
    try {
        $mail = r143_catch_mail(function () use ($u) { \App\Services\AuthFlowService::sendWelcomeEmail($u['email'], 'Member'); });
        $body = json_encode($mail[0], JSON_UNESCAPED_SLASHES);
        assert_contains(\App\Http\Controllers\Admin\AuthController::origin() . '/members/sign-in', $body);
        assert_not_contains('/admin/login', $body);

        $mail = r143_catch_mail(function () use ($flow, $req, $u) { $flow->requestReset($req, $u['email']); });
        assert_same(1, count($mail), 'one reset email');
        $body = json_encode($mail[0], JSON_UNESCAPED_SLASHES);
        assert_true((bool) preg_match('#/members/new-password\?token=[a-f0-9]{16,}#', $body), 'the reset link goes to the app\'s page');
        assert_not_contains('/admin/reset-password/', $body);
        assert_contains(\App\Http\Controllers\Admin\AuthController::origin() . '/members/new-password', $body, 'on the configured address');
    } finally {
        $hooks->removeFilter('site.login_url', $login);
        $hooks->removeFilter('site.reset_url', $reset);
    }

    // A filter that tries to leave the site is ignored, and a reset URL must keep the token.
    $evil = fn() => 'https://evil.example/login';
    $noToken = fn() => '/members/new-password';
    $hooks->addFilter('site.login_url', $evil);
    $hooks->addFilter('site.reset_url', $noToken);
    try {
        assert_same(\App\Http\Controllers\Admin\AuthController::origin() . '/admin/login', \App\Services\AuthFlowService::loginUrl('', true));
        assert_contains('/admin/reset-password/abc123', \App\Services\AuthFlowService::resetUrl('abc123'));
    } finally {
        $hooks->removeFilter('site.login_url', $evil);
        $hooks->removeFilter('site.reset_url', $noToken);
    }
});

test('1.4.3: after a reset request, core sends people to the site\'s sign-in page (BH-DEC-13)', function () {
    r143_install('r143-login-page', <<<'PHP'
        $this->addFilter('site.login_url', fn(string $url) => '/r143-sign-in');
PHP);
    try {
        $b = bh_browser();
        $page = $b->request('GET', '/admin/forgot-password');
        preg_match('/name="_csrf"\s+value="([^"]+)"/', $page->body, $m);
        $res = $b->request('POST', '/admin/forgot-password', http_build_query(['_csrf' => html_entity_decode($m[1]), 'email' => 'nobody@example.test']),
            ['Content-Type' => 'application/x-www-form-urlencoded']);
        assert_same(302, $res->status);
        assert_contains('/r143-sign-in', (string) $res->header('location'));
    } finally { bh_remove_app('r143-login-page'); }
});

// ---------------------------------------------------------------------
// BH-37: a stale APP_URL is never written into .htaccess
// ---------------------------------------------------------------------

test('1.4.3: a stale APP_URL (a cPanel temporary address after a move) is never written into .htaccess (BH-37)', function () {
    $orig = \App\Core\Env::get('APP_URL');
    $s = r143_app()->make(SettingService::class);
    try {
        \App\Core\Env::set('APP_URL', 'https://flexible-orange-badger.209-42-21-22.cpanel.site');
        $ht = r143_app()->make(\App\Services\HtaccessService::class);
        foreach ([null, 'failed'] as $state) {
            if ($state === null) $s->delete('permalinks', 'canonical_check');
            else $s->set('permalinks', 'canonical_check', ['state' => 'failed', 'host' => 'flexible-orange-badger.209-42-21-22.cpanel.site', 'detail' => 'HTTP 404', 'at' => gmdate('Y-m-d H:i:s')]);
            $b = $ht->buildBlock('www', true);
            assert_not_contains('cpanel.site', $b, 'state ' . var_export($state, true));
            assert_contains('%{HTTP_HOST}', $b);
        }
        $s->set('permalinks', 'canonical_check', ['state' => 'ok', 'host' => 'www.example.com', 'detail' => '', 'at' => gmdate('Y-m-d H:i:s')]);
        assert_not_contains('cpanel.site', $ht->buildBlock('www', true), 'a check that passed for another host does not count');
    } finally { \App\Core\Env::set('APP_URL', $orig); $s->delete('permalinks', 'canonical_check'); }
});

test('1.4.3: a block written for an unconfirmed address is replaced with the generic rules, once (BH-37)', function () {
    $s = r143_app()->make(SettingService::class);
    $ht = r143_app()->make(\App\Services\HtaccessService::class);
    $path = $ht->path();
    $orig = (string) file_get_contents($path);
    $origEnv = \App\Core\Env::get('APP_URL');
    $before = glob($path . '.bak-*') ?: [];
    $host = $_SERVER['HTTP_HOST'] ?? null;
    unset($_SERVER['HTTP_HOST']);   // no request host: apply() skips its HTTP self-check
    try {
        \App\Core\Env::set('APP_URL', 'https://temp-staging.example-host.site');
        $s->set('permalinks', 'canonical_host', 'www');
        $s->set('permalinks', 'force_https', true);
        $s->delete('permalinks', 'canonical_check');
        $bad = "# BEGIN Basehim canonical URL\n<IfModule mod_rewrite.c>\n    RewriteEngine On\n    RewriteCond %{HTTP_HOST} !^temp-staging\\.example-host\\.site$ [NC]\n    RewriteRule ^ https://temp-staging.example-host.site%{REQUEST_URI} [R=301,L,NE]\n</IfModule>\n# END Basehim canonical URL\n";
        $rest = (string) preg_replace('/# BEGIN Basehim canonical URL.*?# END Basehim canonical URL\n?/s', '', $orig);
        file_put_contents($path, $bad . $rest);
        assert_same('repaired', $ht->repairUnverified());
        $now = (string) file_get_contents($path);
        assert_not_contains('temp-staging', $now);
        assert_contains('%{HTTP_HOST}', $now, 'generic rules');
        assert_same('ok', $ht->repairUnverified(), 'nothing more to do');

        \App\Core\Env::set('APP_URL', 'https://www.example.com');
        $s->set('permalinks', 'canonical_check', ['state' => 'ok', 'host' => 'www.example.com', 'detail' => '', 'at' => gmdate('Y-m-d H:i:s')]);
        file_put_contents($path, $ht->buildBlock('www', true) . "\n" . $rest);
        assert_contains('https://www.example.com%{REQUEST_URI}', (string) file_get_contents($path));
        assert_same('ok', $ht->repairUnverified(), 'a confirmed address is left alone');

        $s->set('redirects', 'server_rules', 'manual');
        file_put_contents($path, $bad . $rest);
        assert_same('skipped', $ht->repairUnverified(), 'rules left to the operator are never touched');
    } finally {
        file_put_contents($path, $orig);
        foreach (array_diff(glob($path . '.bak-*') ?: [], $before) as $f) @unlink($f);
        \App\Core\Env::set('APP_URL', $origEnv);
        foreach (['canonical_host', 'force_https', 'canonical_check'] as $k) $s->delete('permalinks', $k);
        $s->delete('redirects', 'server_rules');
        if ($host !== null) $_SERVER['HTTP_HOST'] = $host;
    }
});

test('1.4.3: a visitor without a session still comments: the form fetches its token when sent (BH-DEC-10)', function () {
    [$id, $slug] = r143_post(['comment_status' => 'open']);
    $b = bh_browser();
    $page = $b->request('GET', '/posts/' . $slug);
    assert_true((bool) preg_match('/name="_csrf" value=""/', $page->body), 'no token in the page');
    assert_true((bool) preg_match('/data-bh-csrf-url="([^"]+)"/', $page->body, $m), 'the form says where to get one');
    assert_same([], $b->cookies);

    // What the script does on submit.
    $tok = $b->request('GET', html_entity_decode($m[1]), null, ['Accept' => 'application/json']);
    $token = (string) ($tok->json()['data']['token'] ?? '');
    assert_true($token !== '', substr($tok->body, 0, 200));
    $res = $b->request('POST', '/comments', http_build_query([
        '_csrf' => $token, 'post_id' => $id, 'content' => 'Nice build, thanks for the parts list.',
        'author_name' => 'Visitor', 'author_email' => 'visitor@example.test',
    ]), ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']);
    // Accepted past the security check. (A 429 from the comment flood limit,
    // when other comment tests ran just before from this address, is fine.)
    assert_true($res->status < 300 || $res->status === 429, $res->status . ' ' . substr($res->body, 0, 300));
    assert_true($res->status !== 419, 'the token was accepted');

    // Signed in, the form carries the token as before.
    $admin = bh_browser('admin');
    assert_false((bool) preg_match('/name="_csrf" value=""/', $admin->request('GET', '/posts/' . $slug)->body), 'members get a token in the page');
});

test('1.4.3: the app report shows a route group\'s authentication instead of "Public" (BH-DEC-08)', function () {
    r143_install('r143-api', <<<'PHP'
        $this->routeGroup(['middleware' => ['App\Http\Middleware\Authenticate:api']], function ($r) {
            $r->get('/api/r143/v1/orders', fn() => Response::json(['orders' => []]));
        });
        $this->routeGroup(['middleware' => ['App\Http\Middleware\Authenticate', 'App\Http\Middleware\CheckCapability:edit_posts']], function ($r) {
            $r->get('/r143-desk', fn() => Response::json(['ok' => true]));
        });
        $this->get('/r143-open', fn() => Response::json(['ok' => true]));
PHP);
    try {
        assert_same(401, bh_browser()->request('GET', '/api/r143/v1/orders')->status, 'the API really is protected');
        $page = bh_browser('admin')->request('GET', '/admin/apps/r143-api/health');
        assert_same(200, $page->status);
        $row = function (string $pattern) use ($page): string {
            if (!preg_match('#<tr>(?:(?!</tr>).)*?' . preg_quote($pattern, '#') . '(?:(?!</tr>).)*</tr>#s', $page->body, $m)) fail("no row for {$pattern}");
            return strip_tags($m[0]);
        };
        $api = $row('/api/r143/v1/orders');
        assert_contains('API authentication', $api);
        assert_not_contains('Public', $api);
        $desk = $row('/r143-desk');
        assert_contains('Signed-in route', $desk);
        assert_contains('capability edit_posts', $desk);
        assert_contains('Public (get/post helper)', $row('/r143-open'), 'a really open route still says so');
    } finally { bh_remove_app('r143-api'); }
});
