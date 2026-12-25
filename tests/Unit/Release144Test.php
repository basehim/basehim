<?php

declare(strict_types=1);

/*
 * 1.4.4 — content an app keeps in its own tables is counted with posts
 * (BH-DEC-15). Pure logic here, without a database; the real dashboard cards
 * against real posts are in tests/Integration/Release144Test.php.
 */

use App\Services\Content\ContentSources;
use App\Services\Content\ContentStats;
use App\Services\Dashboard\CoreDashboardWidgets;

function r144_stats(ContentSources $src): ContentStats
{
    $db = (new ReflectionClass(\App\Core\Database::class))->newInstanceWithoutConstructor();
    $types = new \App\Services\PostTypeRegistry(new \App\Core\Config(BASEHIM_ROOT . '/config'), new \App\Core\HookRegistry());
    return new ContentStats($db, $types, $src);
}

function r144_private(string $method, ...$args): mixed
{
    $m = new ReflectionMethod(CoreDashboardWidgets::class, $method);
    $m->setAccessible(true);
    return $m->invoke(null, ...$args);
}

test('1.4.4: the version, its changelog and notes', function () {
    $root = dirname(__DIR__, 2);
    $src = (string) file_get_contents($root . '/index.php');
    assert_true((bool) preg_match("/define\\('BASEHIM_VERSION',\\s*'([^']+)'\\)/", $src, $m) && version_compare($m[1], '1.4.4', '>='), 'version 1.4.4 or later');
    assert_true(is_file($root . '/docs/changelog/CHANGELOG-1.4.4.md'), 'changelog');
    assert_true(is_file($root . '/docs/changelog/RELEASE-NOTES-1.4.4.md'), 'release notes');
    assert_contains('| 1.4.4 |', (string) file_get_contents($root . '/CHANGELOG.md'));
});

test('1.4.4: a content source is registered with safe defaults, and bad ones are refused (BH-DEC-15)', function () {
    $r = new ContentSources();
    assert_false($r->register('shop', 'Bad Name!', ['counts' => fn() => []]), 'name');
    assert_false($r->register('shop', 'products', []), 'counts is required');
    assert_false($r->register('shop', 'products', ['counts' => 'not a function']), 'counts must be callable');
    assert_true($r->register('shop', 'products', ['counts' => fn() => [], 'icon' => '<svg>', 'admin_url' => 'https://evil.test/', 'prefix' => 'shop/']));
    $s = $r->get('shop.products');
    assert_same('Products', $s['label']);
    assert_same('Product', $s['singular']);
    assert_same('document-text', $s['icon'], 'an unsafe icon name falls back');
    assert_same('', $s['admin_url'], 'only admin paths');
    assert_same('', $s['prefix'], 'only site paths');
    assert_same('access_app:shop', $s['capability'], 'seen by those who can open the app');
    assert_same(['counts'], $s['has']);
    assert_false(array_key_exists('counts', $s), 'callables are not handed out');
    $r->register('other', 'things', ['counts' => fn() => []]);
    assert_same(1, $r->forgetOwner('shop'));
    assert_same(['other.things'], array_keys($r->all()));
});

test('1.4.4: a source that throws counts as no data and does not stop the others (BH-DEC-15)', function () {
    $r = new ContentSources();
    $r->register('broken', 'items', ['counts' => function () { throw new RuntimeException('database gone'); }]);
    $r->register('fine', 'items', ['counts' => fn() => ['published' => 2]]);
    $st = r144_stats($r);
    assert_same(['total' => 0, 'recent' => 0], $st->counts('source:broken.items'));
    assert_same(2, $st->counts('source:fine.items')['total']);
    assert_same(null, $r->call('fine.items', 'resolve', ['/x']), 'a callable it does not have');
});

test('1.4.4: counts, publish times and recent items are read in one shape from any source (BH-DEC-15)', function () {
    $r = new ContentSources();
    $r->register('hub', 'apps', [
        'label' => 'Linux apps', 'singular' => 'Linux app', 'admin_url' => '/admin/hub', 'prefix' => '/apps/',
        'counts' => fn(?string $since) => ['published' => 148, 'draft' => '12', 'recent' => 9, 'BAD KEY' => 5, 'pending' => 'x'],
        'published' => fn(string $from, string $to) => [
            '2026-12-01 10:00:00', ['at' => '2026-12-02T08:00:00Z', 'n' => 3], '2026-12-03' => 2,
            '1999-01-01 00:00:00', 'not a date', ['at' => '2026-12-04 00:00:00', 'n' => 0],
        ],
        'recent' => fn(int $limit, string $status) => [
            ['id' => 7, 'title' => '<b>Old</b>', 'status' => 'published', 'time' => '2026-12-01 00:00:00', 'edit_url' => '/admin/hub/7', 'url' => 'javascript:alert(1)'],
            ['id' => 'n-1', 'title' => 'New', 'status' => 'draft', 'time' => '2026-12-20 00:00:00', 'url' => '/apps/new/'],
            ['title' => 'No time'],
        ],
        'resolve' => fn(string $path) => $path === '/apps/obslite/' ? ['id' => 158, 'title' => 'Obs Lite', 'published_at' => '2026-12-24 04:54:44'] : null,
    ]);
    $st = r144_stats($r);
    $c = $st->counts('source:hub.apps');
    assert_same(160, $c['total']);
    assert_same(9, $c['recent']);
    assert_same(12, $c['draft']);
    assert_false(isset($c['BAD KEY']));

    $p = $st->published('source:hub.apps', '2026-12-01 00:00:00', '2027-01-01 00:00:00');
    assert_same([['2026-12-01 10:00:00', 1], ['2026-12-02 08:00:00', 3], ['2026-12-03 00:00:00', 2]], $p, 'times, rows and a day map; out of range and junk dropped');

    $items = $st->recent('source:hub.apps', 10);
    assert_same(['New', 'Old'], array_column($items, 'title'), 'newest first, markup stripped, no-time rows dropped');
    assert_same('', $items[1]['url'], 'only site paths or http(s) links');
    assert_same('/admin/hub/7', $items[1]['edit_url']);
    assert_same(['New'], array_column($st->recent('source:hub.apps', 10, 'draft'), 'title'), 'status filter');

    $hit = $st->resolve('/apps/obslite/?utm=x');
    assert_same(['hub.apps', 158, 'Obs Lite', 'Linux app'], [$hit['source'], $hit['id'], $hit['title'], $hit['singular']]);
    assert_same(null, $st->resolve('/blog/obslite/'), 'outside the prefix the source is not asked');
});

test('1.4.4: which kinds a user sees follows their capabilities (BH-DEC-15)', function () {
    $r = new ContentSources();
    $r->register('hub', 'apps', ['label' => 'Linux apps', 'counts' => fn() => []]);
    $st = r144_stats($r);
    $keys = fn($can) => array_column($st->kinds($can), 'key');
    assert_same(['post', 'source:hub.apps'], $keys(null));
    assert_same(['source:hub.apps'], $keys(fn($c) => $c === 'access_app:hub'));
    assert_same(['post'], $keys(fn($c) => $c === 'edit_posts'));
    assert_false($st->kinds(fn($c) => $c === 'edit_posts')[0]['all'], 'own posts only without edit_others_posts');
});

test('1.4.4: Publishing activity draws a series per kind, three at most (BH-DEC-15)', function () {
    $r = new ContentSources();
    foreach (['a' => 5, 'b' => 3, 'c' => 1, 'd' => 0] as $name => $n) {
        $r->register('app' . $name, 'items', ['label' => strtoupper($name), 'singular' => strtoupper($name),
            'counts' => fn() => [], 'published' => fn() => array_fill(0, $n, gmdate('Y-m-d H:i:s', time() - 3600))]);
    }
    $st = r144_stats($r);
    $start = new DateTimeImmutable('first day of this month 00:00', new DateTimeZone('UTC'));
    $start = $start->modify('-5 months');
    $out = r144_private('activityByKind', $st, $st->kinds(fn($c) => $c !== 'edit_posts'), $start, 6, 1);
    assert_same(['A published', 'B published', 'C published'], array_column($out['series'], 'name'), 'empty kinds left out, busiest first');
    assert_same(5, array_sum($out['series'][0]['values']));
    assert_contains('9 items published since', $out['summary']);

    $r->register('appe', 'items', ['label' => 'E', 'counts' => fn() => [], 'published' => fn() => [gmdate('Y-m-d H:i:s', time() - 60)]]);
    $out = r144_private('activityByKind', $st, $st->kinds(fn($c) => $c !== 'edit_posts'), $start, 6, 1);
    assert_same(['A published', 'B published', 'Other content published'], array_column($out['series'], 'name'));
    assert_same(2, array_sum($out['series'][2]['values']), 'C and E together');

    $one = new ContentSources();
    $one->register('hub', 'apps', ['label' => 'Linux apps', 'singular' => 'Linux app', 'counts' => fn() => [], 'published' => fn() => [gmdate('Y-m-d H:i:s', time() - 60)]]);
    $st1 = r144_stats($one);
    $out = r144_private('activityByKind', $st1, $st1->kinds(fn($c) => $c !== 'edit_posts'), $start, 6, 1);
    assert_contains('1 linux app published since', $out['summary']);
});

test('1.4.4: the weekly line of an app source tile counts each pair (BH-DEC-15)', function () {
    $c = r144_private('trendFromTimes', [[gmdate('Y-m-d H:i:s', time() - 3600), 4], [gmdate('Y-m-d H:i:s', time() - 8 * 86400), 1]], 'linux app');
    assert_same(12, count($c['points']));
    assert_same(4, $c['points'][11]['value']);
    assert_same(1, $c['points'][10]['value']);
    assert_contains('Linux apps published per week', $c['label']);
    assert_same('', $c['empty']);
});

test('1.4.4: apps reach it through api()->contentSources(); reading needs posts.read, describing needs nothing (BH-DEC-15)', function () {
    assert_true(method_exists(\App\Core\Api\AppApi::class, 'contentSources'));
    $map = (new ReflectionClassConstant(\App\Core\Api\Resource::class, 'PERMISSION_MAP'))->getValue();
    assert_same(null, $map['ContentSourcesApi']['register']);
    foreach (['kinds', 'counts', 'published', 'recent', 'resolve'] as $op) assert_same('posts.read', $map['ContentSourcesApi'][$op], $op);
    $svc = (string) file_get_contents(BASEHIM_ROOT . '/app/Services/AppService.php');
    assert_contains('Content\\ContentSources::class)->forgetOwner($slug)', $svc, 'taken back when an app fails');
});

test('1.4.4: Recent posts and Publishing activity can still show posts only (BH-DEC-15)', function () {
    $src = (string) file_get_contents(BASEHIM_ROOT . '/app/Services/Dashboard/CoreDashboardWidgets.php');
    assert_same(2, substr_count($src, "'all' => 'Posts and other content', 'post' => 'Posts only'"));
    assert_same(2, substr_count($src, "count(\$kinds) > 1 || (\$kinds && \$kinds[0]['key'] !== 'post')"), 'posts-only sites keep the old query');
});
