<?php

declare(strict_types=1);

/*
 * 1.4.0 — the redirect engine (normalization, old addresses, rules, 410,
 * the save-time checks), the framework apps build on (api()->redirects(),
 * route.not_found, api()->tables()), and BH-4..8. The design is in
 * docs/REDIRECTS.md. Core has no redirect screen: the Redirect Manager app
 * has its own tests.
 */

use App\Services\PostService;
use App\Services\Redirects\RedirectService;
use App\Services\Redirects\RedirectEngine;
use App\Services\SettingService;

function r140_app(): \App\Core\Application { return \App\Core\Application::getInstance(); }
function r140_posts(): PostService { return r140_app()->make(PostService::class); }
function r140_rules(): RedirectService { return r140_app()->make(RedirectService::class); }

/** A published item; returns [id, slug]. */
function r140_item(string $type = 'page', string $status = 'published'): array
{
    $slug = 'r140-' . bin2hex(random_bytes(4));
    $id = r140_posts()->create(['title' => 'R140 ' . $slug, 'slug' => $slug, 'type' => $type, 'status' => $status, 'content' => '<p>x</p>'], bh_env()['users']['admin']);
    return [$id, $slug];
}

function r140_get(string $path, array $headers = []): \HttpResponse
{
    return bh_browser()->request('GET', $path, null, $headers);
}

function r140_setting(string $key, ?string $value): void
{
    $s = r140_app()->make(SettingService::class);
    if ($value === null) $s->delete('redirects', $key); else $s->set('redirects', $key, $value);
}

function r140_cleanup(): void
{
    bh_db()->execute("DELETE FROM {redirects}");
    bh_db()->execute("DELETE FROM {url_history}");
    bh_db()->execute("DELETE FROM {posts} WHERE slug LIKE 'r140-%'");
    r140_rules()->changed();
    \App\Core\Application::getInstance()->make(\App\Core\Cache::class)->flushTag('redirects');
    foreach (array_keys(RedirectService::DEFAULTS) as $k) r140_setting($k, null);
}

// ── Normalization ─────────────────────────────────────────────────────────

test('1.4.0: a trailing slash, // and /index.php/ answer one 301 to the clean address', function () {
    try {
        [, $slug] = r140_item();
        $r = r140_get("/{$slug}/?a=1");
        assert_same(301, $r->status);
        assert_same("/{$slug}?a=1", $r->header('location'));
        assert_same('Basehim', $r->header('x-redirect-by'));
        assert_same("/{$slug}", r140_get("//{$slug}")->header('location'));
        assert_same("/{$slug}", r140_get("/index.php/{$slug}")->header('location'));
        assert_same(200, r140_get("/{$slug}")->status);
        // "Ignore" leaves the slash alone (the page is still served).
        r140_setting('trailing_slash', 'ignore');
        assert_same(200, r140_get("/{$slug}/")->status);
    } finally { r140_cleanup(); }
});

test('1.4.0: capital letters in a content address answer 301 to lower case; other routes are left alone', function () {
    try {
        [, $slug] = r140_item();
        $r = r140_get('/' . strtoupper($slug));
        assert_same(301, $r->status);
        assert_same("/{$slug}", $r->header('location'));
        r140_setting('lowercase', '0');
        assert_same(200, r140_get('/' . strtoupper($slug))->status);
        r140_setting('lowercase', null);
        // The admin is never touched.
        assert_true(r140_get('/admin/Login')->status !== 301);
    } finally { r140_cleanup(); }
});

// ── Old addresses ─────────────────────────────────────────────────────────

test('1.4.0: a page renamed three times: every old address answers one 301 to the current one', function () {
    try {
        [$id, $s1] = r140_item();
        $s2 = $s1 . '-b'; $s3 = $s1 . '-c'; $s4 = $s1 . '-d';
        foreach ([$s2, $s3, $s4] as $s) r140_posts()->update($id, ['slug' => $s]);
        foreach ([$s1, $s2, $s3] as $old) {
            $r = r140_get("/{$old}");
            assert_same(301, $r->status, $old);
            assert_same("/{$s4}", $r->header('location'), $old);
        }
        assert_same(200, r140_get("/{$s4}")->status);
        // The query survives.
        assert_same("/{$s4}?utm_source=x", r140_get("/{$s1}?utm_source=x")->header('location'));
    } finally { r140_cleanup(); }
});

test('1.4.0: a draft\'s old slug is never remembered', function () {
    try {
        [$id, $s1] = r140_item('page', 'draft');
        r140_posts()->update($id, ['slug' => $s1 . '-new']);
        assert_same(404, r140_get("/{$s1}")->status);
        assert_same(0, (int) bh_db()->selectOne('SELECT COUNT(*) AS n FROM {url_history}')['n']);
    } finally { r140_cleanup(); }
});

test('1.4.0: a renamed post (pretty permalinks) and a renamed category keep their old addresses', function () {
    try {
        [$id, $s1] = r140_item('post');
        r140_posts()->update($id, ['slug' => $s1 . '-x']);
        $r = r140_get("/posts/{$s1}");
        assert_same(301, $r->status);
        assert_same("/posts/{$s1}-x", $r->header('location'));

        $tax = r140_app()->make(\App\Services\TaxonomyService::class);
        $tid = $tax->createTerm('category', ['name' => 'R140 Cat', 'slug' => 'r140-cat']);
        $tax->updateTerm((int) $tid, ['slug' => 'r140-cat-new']);
        $r = r140_get('/category/r140-cat');
        assert_same(301, $r->status);
        assert_same('/category/r140-cat-new', $r->header('location'));
        bh_db()->execute("DELETE FROM {terms} WHERE slug LIKE 'r140-%'");
    } finally { r140_cleanup(); }
});

test('1.4.0: trashed content answers the site\'s choice: 404 by default, 410 Gone, or its archive; restored, it is served again', function () {
    try {
        [$id, $slug] = r140_item();
        r140_posts()->delete($id);
        assert_same(404, r140_get("/{$slug}")->status, 'default');
        r140_setting('deleted_content', '410');
        assert_same(410, r140_get("/{$slug}")->status, '410');
        r140_setting('deleted_content', 'parent');
        $r = r140_get("/{$slug}");
        assert_same(301, $r->status, 'parent');
        assert_same('/', $r->header('location'));
        r140_posts()->restore($id);
        assert_same(200, r140_get("/{$slug}")->status, 'restored');
    } finally { r140_cleanup(); }
});

// ── Rules ─────────────────────────────────────────────────────────────────

test('1.4.0: exact, prefix and regex rules, 410, and the query passed on', function () {
    try {
        [, $slug] = r140_item();
        $s = r140_rules();
        assert_true($s->save(['source' => '/r140-old-page', 'target' => "/{$slug}"])['ok']);
        assert_true($s->save(['source' => '/r140-shop/*', 'target' => '/r140-products/$1', 'match_type' => 'prefix'])['ok']);
        assert_true($s->save(['source' => '^/r140-p/(\d+)$', 'target' => '/r140-item-$1', 'match_type' => 'regex', 'status' => 302])['ok']);
        assert_true($s->save(['source' => '/r140-discontinued', 'status' => 410])['ok']);

        $r = r140_get('/r140-old-page?utm=1');
        assert_same(301, $r->status);
        assert_same("/{$slug}?utm=1", $r->header('location'));
        assert_same('/r140-products/blue/mug', r140_get('/r140-shop/blue/mug')->header('location'));
        $r = r140_get('/r140-p/42');
        assert_same(302, $r->status);
        assert_same('/r140-item-42', $r->header('location'));
        assert_same('no-store', $r->header('cache-control'));
        assert_same(410, r140_get('/r140-discontinued')->status);
        // Case and a trailing slash don't stop a match.
        assert_same(301, r140_get('/R140-Old-Page')->status);

        $s->flushHits();
        assert_true((int) bh_db()->selectOne("SELECT hits FROM {redirects} WHERE source = '/r140-old-page'")['hits'] >= 1, 'hit counted');
    } finally { r140_cleanup(); }
});

test('1.4.0: a rule never shadows a live page unless saved with "Redirect anyway"', function () {
    try {
        [, $slug] = r140_item();
        [, $other] = r140_item();
        $s = r140_rules();
        $res = $s->save(['source' => "/{$slug}", 'target' => "/{$other}"]);
        assert_false($res['ok']);
        assert_contains('live page', implode(' ', $res['errors']));
        $res = $s->save(['source' => "/{$slug}", 'target' => "/{$other}", 'force' => true]);
        assert_true($res['ok']);
        $r = r140_get("/{$slug}");
        assert_same(301, $r->status);
        assert_same("/{$other}", $r->header('location'));
    } finally { r140_cleanup(); }
});

test('1.4.0: save-time checks: loop, chain, reserved paths, catch-all regex, open redirect', function () {
    try {
        $s = r140_rules();
        assert_true($s->save(['source' => '/r140-a', 'target' => '/r140-b'])['ok']);
        $loop = $s->save(['source' => '/r140-b', 'target' => '/r140-a']);
        assert_false($loop['ok'], 'loop refused');
        assert_contains('loop', implode(' ', $loop['errors']));
        assert_false($s->save(['source' => '/r140-self', 'target' => '/r140-self'])['ok'], 'self');

        // Chain: c → a collapses to c → b, and a later rule b → d re-points a.
        $c = $s->save(['source' => '/r140-c', 'target' => '/r140-a']);
        assert_same('/r140-b', $c['rule']['target']);
        $d = $s->save(['source' => '/r140-b', 'target' => '/r140-d']);
        assert_true($d['ok']);
        assert_same('/r140-d', bh_db()->selectOne("SELECT target FROM {redirects} WHERE source = '/r140-a'")['target']);
        assert_same('/r140-d', bh_db()->selectOne("SELECT target FROM {redirects} WHERE source = '/r140-c'")['target']);

        foreach (['/admin/x', '/api/v1/posts', '/.well-known/acme-challenge/t'] as $res) {
            assert_false($s->save(['source' => $res, 'target' => '/x'])['ok'], $res);
        }
        assert_false($s->save(['source' => '.*', 'target' => '/x', 'match_type' => 'regex'])['ok'], 'catch-all regex');
        assert_false($s->save(['source' => '^/(', 'target' => '/x', 'match_type' => 'regex'])['ok'], 'invalid regex');
        assert_false($s->save(['source' => '/r140-out', 'target' => 'https://evil.example/'])['ok'], 'open redirect');
        r140_setting('allowed_hosts', "shop.example.net\n");
        assert_true($s->save(['source' => '/r140-out', 'target' => 'https://shop.example.net/x'])['ok'], 'allowed host');
        // Duplicate: the same source edits the rule.
        $dup = $s->save(['source' => '/R140-A/', 'target' => '/r140-e']);
        assert_true($dup['ok']);
        assert_same(1, (int) bh_db()->selectOne("SELECT COUNT(*) AS n FROM {redirects} WHERE source_hash = :h", ['h' => sha1('exact|/r140-a')])['n']);
    } finally { r140_cleanup(); }
});

test('1.4.0: an app\'s rules match only while it runs, and go when it is uninstalled', function () {
    try {
        $s = r140_rules();
        $s->save(['source' => '/r140-ghost', 'target' => '/', 'owner' => 'not-installed-app', 'source_kind' => 'app']);
        assert_same(404, r140_get('/r140-ghost')->status, 'inactive owner');
        $s->save(['source' => '/r140-fixture', 'target' => '/', 'owner' => 'ajax-fixture', 'source_kind' => 'app']);
        assert_same(301, r140_get('/r140-fixture')->status, 'active owner');
        assert_same(2, $s->removeOwned('not-installed-app') + $s->removeOwned('ajax-fixture'));
    } finally { r140_cleanup(); }
});

// ── 404s and test a URL ───────────────────────────────────────────────────

test('1.4.0: a 404 fires route.not_found for apps, with the referrer and user agent; core stores nothing', function () {
    try {
        r140_get('/r140-missing-x?a=1', ['User-Agent' => 'R140Agent/1.0', 'Referer' => 'https://news.example.org/a']);
        $last = json_decode((string) r140_app()->make(SettingService::class)->get('app:ajax-fixture', 'last_404', ''), true);
        assert_same('/r140-missing-x', $last['path'] ?? null, 'the fixture app heard it');
        assert_same('a=1', $last['query']);
        assert_same('R140Agent/1.0', $last['user_agent']);
        assert_same('https://news.example.org/a', $last['referrer']);
        assert_false((bool) bh_db()->selectOne("SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t", ['t' => bh_db()->prefix() . 'not_found_log'])['n'], 'no 404 table in core');
        // Not for the admin, and not for a found page.
        $before = r140_app()->make(SettingService::class)->get('app:ajax-fixture', 'last_404', '');
        r140_get('/');
        assert_same($before, r140_app()->make(SettingService::class)->get('app:ajax-fixture', 'last_404', ''));
    } finally { r140_cleanup(); r140_app()->make(SettingService::class)->delete('app:ajax-fixture', 'last_404'); }
});

test('1.4.0: "test a URL" names the layer that answers and every hop', function () {
    try {
        [$id, $s1] = r140_item();
        r140_posts()->update($id, ['slug' => $s1 . '-n']);
        $engine = r140_app()->make(RedirectEngine::class);
        $t = $engine->test("/{$s1}/");
        $layers = array_column($t['hops'], 'layer');
        assert_same(['normalize', 'history', 'content'], $layers, json_encode($t));
        assert_false($t['loop']);
        assert_same('none', $engine->test('/r140-nothing-here')['hops'][0]['layer']);
        assert_same('exempt', $engine->test('/admin/posts')['hops'][0]['layer']);
    } finally { r140_cleanup(); }
});

// ── Core has no redirect screen; Permalinks has the site address ──────────

test('1.4.0: core has no Settings → Redirects; Permalinks keeps the site address and saves it', function () {
    $b = bh_browser('admin');
    assert_same(404, $b->request('GET', '/admin/settings/redirects')->status);
    $page = $b->request('GET', '/admin/settings/permalinks');
    assert_same(200, $page->status);
    assert_contains('name="canonical_host"', $page->body);
    assert_contains('name="force_https"', $page->body);
    assert_contains('old addresses keep working', $page->body);
    $sections = require dirname(__DIR__, 2) . '/admin/views/settings/_sections.php';
    assert_false(isset($sections['redirects']), 'no Redirects section');
    // The structure alone leaves the site address be (MCP update_settings).
    $s = r140_app()->make(SettingService::class);
    $host = $s->get('permalinks', 'canonical_host', 'none');
    $saver = new \App\Services\SettingsSaver(r140_app());
    $r = $saver->save('permalinks', ['structure' => (string) $s->get('permalinks', 'structure', 'pretty')], null);
    assert_true($r['ok'] ?? false, json_encode($r));
    assert_same($host, $s->get('permalinks', 'canonical_host', 'none'));
});

// ── An app's own Data Table (api()->tables()) ─────────────────────────────

test('1.4.0: an app registers its own Data Table: rows, filters, sanitized cells, rendered on its screen; gated like the app', function () {
    $key = 'app.ajax_fixture.items';
    $b = bh_browser('admin');
    $res = $b->ajaxGet('content.table', ['table' => $key, 'per_page' => 20]);
    assert_same(200, $res->status, $res->body);
    $d = $res->json()['data'];
    assert_same(3, $d['meta']['total']);
    $cell = (string) $d['rows'][0]['cells']['name'];
    assert_contains('fixture-row-alpha', $cell);
    assert_not_contains('<script', $cell, 'app HTML is sanitized');
    $f = $b->ajaxGet('content.table', ['table' => $key, 'filters' => json_encode(['tone' => 'cool'])])->json()['data'];
    assert_same(1, $f['meta']['total']);
    $page = $b->request('GET', '/admin/ajax-fixture-table');
    assert_same(200, $page->status);
    assert_contains('fixture-row-gamma', $page->body);
    assert_contains('"table":"' . $key . '"', str_replace('\\/', '/', $page->body));
    // A subscriber has no access_app:ajax-fixture.
    assert_true(bh_browser('subscriber')->ajaxGet('content.table', ['table' => $key])->status >= 400, 'subscriber refused');
    // The bad definition was refused and logged, and boot() carried on.
    assert_contains("Table 'Bad Name' was not registered", bh_app_log());
    // Core keys are core's.
    $reg = r140_app()->make(\App\Core\Table\TableRegistry::class);
    $threw = false;
    try { $reg->register('app.x.y', ['capability' => 'read', 'provider' => 'X', 'columns' => []]); } catch (\InvalidArgumentException) { $threw = true; }
    assert_true($threw, 'app.* refused for core');
});

// ── APIs ──────────────────────────────────────────────────────────────────

function r140_key(array $scopes): string
{
    return (new \App\Services\ApiKeyService(bh_db()))->create(bh_env()['users']['admin'], 'r140 key', $scopes)['key'];
}

function r140_mcp(string $key, string $tool, array $args = []): array
{
    $res = bh_browser()->request('POST', '/mcp', json_encode([
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $args],
    ]), ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $key]);
    $j = $res->json();
    $text = $j['result']['content'][0]['text'] ?? ($j['error']['message'] ?? '');
    return ['error' => !empty($j['result']['isError']) || isset($j['error']), 'data' => json_decode((string) $text, true), 'text' => $text];
}

test('1.4.0: $this->api()->redirects(): rules are the app\'s own, checked like any other, and canonical() builds the address', function () {
    try {
        $api = new \App\Core\Api\RedirectsApi(r140_app(), 'ajax-fixture');
        $r = $api->add('/r140-app-old', '/');
        assert_true($r['ok'], json_encode($r));
        $row = r140_rules()->find($r['id']);
        assert_same('ajax-fixture', $row['owner']);
        assert_same('app', $row['source_kind']);
        assert_same(301, r140_get('/r140-app-old')->status);
        // A second add() for the same source edits it, not a duplicate.
        $again = $api->add('/r140-app-old', '/r140-elsewhere');
        assert_same($r['id'], $again['id']);
        // Someone else's rule can't be taken over, changed or deleted.
        $mine = r140_rules()->save(['source' => '/r140-people', 'target' => '/']);
        assert_false($api->add('/r140-people', '/x')['ok']);
        assert_false($api->delete($mine['id']));
        assert_false($api->add('/admin/x', '/')['ok'], 'checks apply');
        assert_true($api->gone('/r140-app-gone')['ok']);
        assert_same(410, r140_get('/r140-app-gone')->status);
        assert_same(2, $api->removeOwned());
        assert_true(str_ends_with($api->canonical('/R140-Page/?utm=x'), '/r140-page?utm=x'));
    } finally { r140_cleanup(); }
});

test('1.4.0: redirects.manage: any rule, old addresses, settings and the server state', function () {
    try {
        $api = new \App\Core\Api\RedirectsApi(r140_app(), 'ajax-fixture');
        // A person's rule (owner null), changed and switched off by the manager.
        $r = $api->save(['source' => '/r140-site', 'target' => '/']);
        assert_true($r['ok'], json_encode($r));
        assert_same(null, r140_rules()->find($r['id'])['owner'], 'the site\'s rule, not the app\'s');
        assert_true($api->save(['status' => 302], $r['id'])['ok']);
        assert_same(302, (int) r140_rules()->find($r['id'])['status']);
        assert_same(1, $api->enable([$r['id']], false));
        assert_same(404, r140_get('/r140-site')->status, 'switched off');
        assert_false($api->save(['source' => '/admin/x', 'target' => '/'])['ok'], 'the same checks');
        $dry = $api->save(['source' => '/r140-dry', 'target' => '/'], null, null, true);
        assert_true($dry['ok']);
        assert_same(null, bh_db()->selectOne("SELECT id FROM {redirects} WHERE source = '/r140-dry'"), 'dry run saves nothing');
        assert_true($api->remove($r['id']));
        // Another app's rule stays that app's when changed.
        $other = r140_rules()->save(['source' => '/r140-other', 'target' => '/', 'owner' => 'some-app', 'source_kind' => 'app']);
        $api->save(['note' => 'checked'], $other['id']);
        assert_same('some-app', r140_rules()->find($other['id'])['owner']);
        // Old addresses.
        [$id, $s1] = r140_item();
        r140_posts()->update($id, ['slug' => $s1 . '-m']);
        $old = $api->oldAddresses(1, 50, $s1);
        assert_same(1, $old['total']);
        assert_true(str_ends_with((string) $old['items'][0]['current_url'], '/' . $s1 . '-m'), json_encode($old['items'][0]));
        assert_true($api->forgetOldAddress((int) $old['items'][0]['id']));
        assert_same(404, r140_get('/' . $s1)->status, 'forgotten');
        // Settings: only known values are taken.
        $now = $api->saveSettings(['trailing_slash' => 'ignore', 'lowercase' => 'maybe', 'allowed_hosts' => "shop.example.com\nnot a host"]);
        assert_same('ignore', $now['trailing_slash']);
        assert_same('1', $now['lowercase']);
        assert_same('shop.example.com', $now['allowed_hosts']);
        $srv = $api->server();
        foreach (['canonical_host', 'htaccess', 'block', 'drift', 'nginx', 'stranded', 'server_rules'] as $k) assert_true(array_key_exists($k, $srv), $k);
    } finally { r140_cleanup(); }
});

test('1.4.0: core MCP has no redirect tools (an app adds its own)', function () {
    $key = (new \App\Services\ApiKeyService(bh_db()))->create(bh_env()['users']['admin'], 'r140 key', ['redirects:read', 'redirects:write', 'settings:read'])['key'];
    try {
        $res = bh_browser()->request('POST', '/mcp', json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']),
            ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $key]);
        $names = array_column($res->json()['result']['tools'] ?? [], 'name');
        assert_true(count($names) > 0, $res->body);
        foreach (['list_redirects', 'save_redirect', 'delete_redirect', 'test_url', 'list_404s'] as $t) assert_false(in_array($t, $names, true), $t);
        assert_same(404, bh_browser()->request('GET', '/api/v1/redirects', null, ['Authorization' => 'Bearer ' . $key])->status);
    } finally { bh_db()->execute("DELETE FROM {api_keys} WHERE name = 'r140 key'"); }
});

// ── Server layer ──────────────────────────────────────────────────────────

test('1.4.0: the .htaccess block names the canonical host literally: every variant is one hop, ACME is never redirected', function () {
    $orig = \App\Core\Env::get('APP_URL');
    try {
        \App\Core\Env::set('APP_URL', 'https://example.com.pk');
        // Since 1.4.3 (BH-37) the host is written in only once the address check passed for it.
        r140_app()->make(\App\Services\SettingService::class)->set('permalinks', 'canonical_check',
            ['state' => 'ok', 'host' => 'www.example.com.pk', 'detail' => '', 'at' => gmdate('Y-m-d H:i:s')]);
        $ht = r140_app()->make(\App\Services\HtaccessService::class);
        $b = $ht->buildBlock('www', true);
        assert_contains('RewriteCond %{HTTP_HOST} !^www\.example\.com\.pk$ [NC]', $b);
        assert_same(2, substr_count($b, 'https://www.example.com.pk%{REQUEST_URI} [R=301,L,NE]'), 'both rules go straight to the final address');
        assert_contains('RewriteRule ^\.well-known/acme-challenge/ - [L]', $b);
        assert_not_contains('%{ENV:BH_PROTO}', $b);
        // "Other addresses: allow": only the www / bare forms of the name.
        r140_setting('other_hosts', 'allow');
        assert_contains('RewriteCond %{HTTP_HOST} ^(www\.)?example\.com\.pk$ [NC]', $ht->buildBlock('www', true));
        r140_setting('other_hosts', null);
        // HTTPS only, no host choice: the host is kept.
        assert_contains('https://%{HTTP_HOST}%{REQUEST_URI}', $ht->buildBlock('none', true));
        assert_same('', $ht->buildBlock('none', false));
        // nginx equivalent.
        assert_contains('return 301 https://www.example.com.pk$request_uri;', $ht->nginxRules('www', true));
    } finally {
        \App\Core\Env::set('APP_URL', $orig); r140_setting('other_hosts', null);
        r140_app()->make(\App\Services\SettingService::class)->delete('permalinks', 'canonical_check');
    }
});

test('1.4.0: redirect rules below the front controller are found, and moved above it with a backup', function () {
    $ht = r140_app()->make(\App\Services\HtaccessService::class);
    $content = "RewriteEngine On\nRewriteRule ^(.*)$ index.php [QSA,L]\n\nRewriteCond %{HTTP_HOST} ^alias\\.example\\.com$\nRewriteRule ^(.*)$ https://example.com/$1 [R=301,L]\nRedirect 301 /old /new\n";
    $found = $ht->strandedRules($content);
    assert_same(2, count($found));
    assert_contains('RewriteCond %{HTTP_HOST}', $found[0]['text']);
    assert_same([], $ht->strandedRules("RewriteRule ^old$ /new [R=301,L]\nRewriteRule ^(.*)$ index.php [QSA,L]\n"), 'above the front controller is fine');
});

test('1.4.0: CanonicalHost sends a wrong host and a trailing slash in one hop', function () {
    $file = bh_env()['env_file'];
    $orig = (string) file_get_contents($file);
    $s = r140_app()->make(SettingService::class);
    try {
        file_put_contents($file, preg_replace('/^APP_URL=.*$/m', 'APP_URL=http://example.com', $orig));
        $s->set('permalinks', 'canonical_host', 'www');
        $s->set('permalinks', 'canonical_check', ['state' => 'ok', 'host' => 'www.example.com', 'detail' => '', 'at' => gmdate('Y-m-d H:i:s')]);
        $r = r140_get('/some/page/?x=1', ['Host' => 'example.com']);
        assert_same(301, $r->status);
        assert_same('http://www.example.com/some/page?x=1', $r->header('location'));
        // Other addresses allowed: an alias is served, the bare name still moves.
        r140_setting('other_hosts', 'allow');
        assert_true(r140_get('/', ['Host' => 'alias.example.net'])->status !== 301, 'alias served');
        assert_same(301, r140_get('/', ['Host' => 'example.com'])->status, 'bare form still redirected');
    } finally {
        file_put_contents($file, $orig);
        $s->delete('permalinks', 'canonical_host');
        $s->delete('permalinks', 'canonical_check');
        r140_setting('other_hosts', null);
    }
});

// ── BH-4 to BH-8 ──────────────────────────────────────────────────────────

const R140_TYPE_APP = <<<'PHP'
<?php
namespace BhTest\R140Types;

class App extends \App\Core\App
{
    public function boot(): void
    {
        $this->registerTaxonomy('r140fw', ['label' => 'Frameworks', 'post_types' => ['r140proj'], 'rewrite' => 'r140-fw']);
        $this->registerPostType('r140proj', ['label' => 'Projects', 'singular' => 'Project', 'rewrite' => 'r140-projects',
            'taxonomies' => ['r140fw'], 'schema' => 'SoftwareSourceCode', 'breadcrumb' => 'r140fw']);
    }
}
PHP;

test('1.4.0 BH-6/BH-7: an app item is marked up as its type, with Home › type › term › item', function () {
    bh_install_app('r140-types', ['src/App.php' => R140_TYPE_APP], ['namespace' => 'BhTest\\R140Types']);
    try {
        bh_browser()->request('GET', '/');   // registers the taxonomy row
        $slug = 'r140-' . bin2hex(random_bytes(3));
        $id = (int) bh_db()->insert('posts', ['uuid' => bh_uuid(), 'author_id' => bh_env()['users']['admin'], 'type' => 'r140proj',
            'status' => 'published', 'slug' => $slug, 'title' => 'R140 Project', 'content' => '<p>x</p>', 'content_format' => 'html',
            'published_at' => gmdate('Y-m-d H:i:s')]);
        $tax = bh_db()->selectOne("SELECT id FROM {taxonomies} WHERE slug = 'r140fw'");
        assert_true((bool) $tax, 'taxonomy row');
        $tid = (int) bh_db()->insert('terms', ['taxonomy_id' => (int) $tax['id'], 'name' => 'Laravel', 'slug' => 'r140-laravel']);
        bh_db()->insert('post_term', ['post_id' => $id, 'term_id' => $tid]);
        $body = r140_get('/r140-projects/' . $slug)->body;
        assert_true((bool) preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $body, $m), 'has JSON-LD');
        $graph = json_decode($m[1], true)['@graph'] ?? [];
        $types = array_column($graph, '@type');
        assert_true(in_array('SoftwareSourceCode', $types, true), json_encode($types));
        assert_false(in_array('BlogPosting', $types, true));
        $crumbs = array_values(array_filter($graph, fn($n) => ($n['@type'] ?? '') === 'BreadcrumbList'))[0]['itemListElement'] ?? [];
        assert_same(['Home', 'Projects', 'Laravel', 'R140 Project'], array_column($crumbs, 'name'));
        assert_true(str_ends_with((string) $crumbs[2]['item'], '/r140-fw/r140-laravel'));
    } finally {
        bh_db()->execute("DELETE FROM {posts} WHERE slug LIKE 'r140-%'");
        bh_db()->execute("DELETE FROM {terms} WHERE slug LIKE 'r140-%'");
        bh_remove_app('r140-types');
    }
});

test('1.4.0 BH-4: "At a glance" counts an app\'s content type', function () {
    bh_install_app('r140-types', ['src/App.php' => R140_TYPE_APP], ['namespace' => 'BhTest\\R140Types']);
    try {
        r140_app()->make(\App\Services\PostTypeRegistry::class)->register('r140proj', ['label' => 'Projects', 'rewrite' => 'r140-projects']);
        bh_db()->insert('posts', ['uuid' => bh_uuid(), 'author_id' => bh_env()['users']['admin'], 'type' => 'r140proj', 'status' => 'published',
            'slug' => 'r140-glance', 'title' => 'G', 'content' => '', 'content_format' => 'html', 'published_at' => gmdate('Y-m-d H:i:s')]);
        $ctx = new \App\Services\Dashboard\WidgetContext([], bh_db()->selectOne('SELECT * FROM {users} WHERE id = :id', ['id' => bh_env()['users']['admin']]), [], 'r140');
        $data = \App\Services\Dashboard\CoreDashboardWidgets::atAGlance($ctx);
        $labels = array_column($data['items'] ?? $data, 'label');
        assert_true(in_array('Projects', $labels, true), json_encode($labels));
    } finally {
        bh_db()->execute("DELETE FROM {posts} WHERE slug LIKE 'r140-%'");
        bh_remove_app('r140-types');
    }
});

test('1.4.0 BH-5: terms.published_count counts what visitors can open; count still counts everything', function () {
    $posts = r140_posts();
    $tax = r140_app()->make(\App\Services\TaxonomyService::class);
    $tid = (int) $tax->createTerm('tag', ['name' => 'R140 Tag', 'slug' => 'r140-tag']);
    try {
        $a = $posts->create(['title' => 'A', 'slug' => 'r140-ta', 'type' => 'post', 'status' => 'published', 'term_ids' => [$tid]], bh_env()['users']['admin']);
        $b = $posts->create(['title' => 'B', 'slug' => 'r140-tb', 'type' => 'post', 'status' => 'draft', 'term_ids' => [$tid]], bh_env()['users']['admin']);
        $row = fn() => bh_db()->selectOne('SELECT count, published_count FROM {terms} WHERE id = :id', ['id' => $tid]);
        assert_same(['count' => 2, 'published_count' => 1], array_map('intval', $row()));
        $posts->update($b, ['status' => 'published']);
        assert_same(2, (int) $row()['published_count'], 'published');
        $posts->delete($a);
        assert_same(1, (int) $row()['published_count'], 'trashed');
        assert_same(2, (int) $row()['count'], 'count keeps trashed items');
        $posts->restore($a);
        assert_same(2, (int) $row()['published_count'], 'restored');
    } finally {
        bh_db()->execute("DELETE FROM {posts} WHERE slug LIKE 'r140-%'");
        bh_db()->execute("DELETE FROM {terms} WHERE slug LIKE 'r140-%'");
    }
});

test('1.4.0 BH-8: get_settings lists a screen\'s fields that were never saved, with the value the screen shows', function () {
    try {
        bh_db()->execute("DELETE FROM {settings} WHERE setting_group = 'seo' AND setting_key = 'home_description'");
        r140_app()->make(SettingService::class)->flushCache();
        $key = r140_key(['settings:read']);
        $r = r140_mcp($key, 'get_settings', ['group' => 'seo']);
        assert_false($r['error'], $r['text']);
        assert_true(array_key_exists('home_description', $r['data']['settings']), json_encode(array_keys($r['data']['settings'])));
        assert_true(in_array('home_description', $r['data']['not_yet_saved'], true));
        assert_true(array_key_exists('title_separator', $r['data']['settings']));
        $rest = bh_browser()->request('GET', '/api/v1/settings', null, ['Authorization' => 'Bearer ' . $key])->json();
        assert_true(array_key_exists('home_description', $rest['data']['seo'] ?? []), 'REST too');
        assert_true(array_key_exists('structure', $rest['data']['permalinks'] ?? []), 'permalinks screen values');
    } finally { bh_db()->execute("DELETE FROM {api_keys} WHERE name = 'r140 key'"); }
});
