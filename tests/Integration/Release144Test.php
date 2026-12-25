<?php

declare(strict_types=1);

/*
 * 1.4.4 — content an app keeps in its own tables, and types registered with
 * registerPostType(), counted by the dashboard cards next to posts
 * (BH-DEC-15). Through the real front controller: an installed app registers
 * a source in boot(), and its admin route runs core's card providers for the
 * signed-in user against real posts.
 */

function r144_post(string $type, string $status = 'published', ?string $at = null): int
{
    $slug = 'r144-' . bin2hex(random_bytes(4));
    return (int) bh_db()->insert('posts', [
        'uuid' => bh_uuid(), 'author_id' => bh_env()['users']['admin'], 'type' => $type, 'status' => $status,
        'slug' => $slug, 'title' => 'R144 ' . $type . ' ' . $slug, 'content' => '<p>x</p>', 'content_format' => 'html',
        'published_at' => $status === 'published' ? ($at ?? gmdate('Y-m-d H:i:s', time() - 120)) : null,
    ]);
}

/** Runs a card provider for the signed-in user, with settings, and prints JSON. */
const R144_PROBE = <<<'PHP'
        $this->adminGet('/r144-probe', function () {
            $auth = $this->make(\App\Services\AuthService::class);
            $user = $auth->currentUser() ?? [];
            $card = (string) ($_GET['card'] ?? '');
            $settings = json_decode((string) ($_GET['s'] ?? '{}'), true) ?: [];
            $ctx = new \App\Services\Dashboard\WidgetContext(['key' => 'x'], $user, $settings, 'i1');
            $out = match ($card) {
                'activity' => \App\Services\Dashboard\CoreDashboardWidgets::publishingActivity($ctx),
                'recent'   => \App\Services\Dashboard\CoreDashboardWidgets::recentPosts($ctx),
                'glance'   => \App\Services\Dashboard\CoreDashboardWidgets::atAGlance($ctx),
                'kinds'    => $this->api()->contentSources()->kinds(),
                'resolve'  => $this->api()->contentSources()->resolve('/r144-things/second/'),
                default    => [],
            };
            return new \App\Core\Response(json_encode($out), 200, ['Content-Type' => 'application/json']);
        });
PHP;

function r144_app(string $slug, string $boot): void
{
    $ns = 'BhTest\\R144' . bin2hex(random_bytes(3));
    $php = "<?php\ndeclare(strict_types=1);\nnamespace {$ns};\nclass App extends \\App\\Core\\App\n{\n    public function boot(): void\n    {\n{$boot}\n" . R144_PROBE . "\n    }\n}\n";
    bh_install_app($slug, ['src/App.php' => $php], ['namespace' => $ns]);
}

function r144_get(Browser $b, string $card, array $settings = []): mixed
{
    $r = $b->request('GET', '/admin/r144-probe?card=' . $card . '&s=' . rawurlencode(json_encode($settings ?: new stdClass())));
    assert_same(200, $r->status, substr($r->body, 0, 300));
    return json_decode($r->body, true);
}

const R144_SOURCE = <<<'PHP'
        $this->api()->contentSources()->register('things', [
            'label' => 'Things', 'singular' => 'Thing', 'icon' => 'cube', 'admin_url' => '/admin/r144-probe', 'prefix' => '/r144-things/',
            'counts' => fn(?string $since) => ['published' => 2, 'draft' => 1, 'recent' => 2],
            'published' => fn(string $from, string $to) => [gmdate('Y-m-d H:i:s', time() - 3600), gmdate('Y-m-d H:i:s', time() - 7200)],
            'recent' => fn(int $limit, string $status) => [
                ['id' => 2, 'title' => 'Second thing', 'status' => 'published', 'time' => gmdate('Y-m-d H:i:s', time() + 5), 'edit_url' => '/admin/r144-probe'],
                ['id' => 1, 'title' => 'First thing', 'status' => 'draft', 'time' => gmdate('Y-m-d H:i:s', time() - 7200)],
            ],
            'resolve' => fn(string $path) => $path === '/r144-things/second/' ? ['id' => 2, 'title' => 'Second thing'] : null,
        ]);
PHP;

test('1.4.4: a site with posts only gets the same cards as before (BH-DEC-15)', function () {
    $slug = 'r144-plain';
    r144_app($slug, '');
    try {
        r144_post('post');
        $b = bh_browser('admin');
        // Other tests leave apps with their own types installed; with posts as
        // the only kind, or with "Posts only", the cards are exactly the old ones.
        $only = array_column(r144_get($b, 'kinds'), 'key') === ['post'];
        $settings = $only ? [] : ['months' => '6', 'content' => 'post', 'count' => 5, 'status' => 'any'];
        $act = r144_get($b, 'activity', $settings);
        assert_same(['Posts published'], array_column($act['series'], 'name'));
        assert_true((bool) preg_match('/^(1 post|[\d,]+ posts) published since /', $act['summary']), $act['summary']);
        $recent = r144_get($b, 'recent', $settings);
        assert_true(str_starts_with($recent['items'][0]['meta'], 'by '), 'no kind label');
        assert_contains('/admin/posts/', $recent['items'][0]['href']);
    } finally {
        bh_remove_app($slug);
    }
});

test('1.4.4: an app\'s own content shows on At a glance, Recent posts and Publishing activity (BH-DEC-15)', function () {
    $slug = 'r144-hub';
    r144_app($slug, R144_SOURCE);
    try {
        r144_post('post');
        $b = bh_browser('admin');

        $kinds = array_column(r144_get($b, 'kinds'), 'key');
        assert_true(in_array('post', $kinds, true), 'posts');
        assert_true(in_array('source:' . $slug . '.things', $kinds, true), implode(', ', $kinds));

        $glance = r144_get($b, 'glance');
        $tile = array_values(array_filter($glance['items'], fn($i) => $i['label'] === 'Things'))[0] ?? null;
        assert_true($tile !== null, 'a Things tile');
        assert_same(3, $tile['value']);
        assert_same('2 published · 1 draft', $tile['hint']);
        assert_same(2, array_sum(array_column($tile['chart']['points'], 'value')));

        $act = r144_get($b, 'activity');
        $names = array_column($act['series'], 'name');
        assert_same('Posts published', $names[0]);
        assert_true(in_array('Things published', $names, true), implode(', ', $names));
        assert_contains('items published since', $act['summary']);
        $only = r144_get($b, 'activity', ['months' => '6', 'content' => 'post']);
        assert_same(['Posts published'], array_column($only['series'], 'name'), 'Posts only still works');

        $recent = r144_get($b, 'recent');
        $titles = array_column($recent['items'], 'title');
        $second = array_search('Second thing', $titles, true);
        assert_true($second !== false, implode(' | ', $titles));
        assert_same('Thing', $recent['items'][$second]['meta']);
        $first = array_search('First thing', $titles, true);
        assert_true($first === false || $first > $second, 'newest first across kinds');
        assert_true((bool) array_filter($recent['items'], fn($i) => str_starts_with($i['meta'], 'Post · by ')), 'posts labelled with their kind');

        $hit = r144_get($b, 'resolve');
        assert_same([2, 'Second thing', $slug . '.things'], [$hit['id'], $hit['title'], $hit['source']]);
    } finally {
        bh_remove_app($slug);
    }
});

test('1.4.4: types registered with registerPostType() are on Recent posts and Publishing activity too (BH-DEC-15)', function () {
    $slug = 'r144-types';
    r144_app($slug, "        \$this->registerPostType('r144proj', ['label' => 'Projects', 'singular' => 'Project', 'rewrite' => false]);");
    try {
        r144_post('r144proj');
        $b = bh_browser('admin');
        $act = r144_get($b, 'activity');
        assert_true(in_array('Projects published', array_column($act['series'], 'name'), true), json_encode($act['series']));
        $recent = r144_get($b, 'recent');
        $proj = array_values(array_filter($recent['items'], fn($i) => str_starts_with($i['meta'], 'Project')));
        assert_true($proj !== [], 'a project in Recent posts');
        assert_contains('/admin/content/r144proj/', $proj[0]['href']);
    } finally {
        bh_remove_app($slug);
        bh_db()->execute("DELETE FROM {posts} WHERE type = 'r144proj'");
    }
});

test('1.4.4: someone without access to the app does not see its content counted (BH-DEC-15)', function () {
    $app = \App\Core\Application::getInstance();
    $sources = $app->make(\App\Services\Content\ContentSources::class);
    $sources->register('r144-private', 'things', ['label' => 'Things', 'counts' => fn() => ['published' => 1]]);
    try {
        $stats = $app->make(\App\Services\Content\ContentStats::class);
        $editor = bh_db()->selectOne('SELECT * FROM {users} WHERE id = :id', ['id' => bh_env()['users']['editor']]);
        $admin = bh_db()->selectOne('SELECT * FROM {users} WHERE id = :id', ['id' => bh_env()['users']['admin']]);
        $keys = fn(array $u) => array_column($stats->kinds(fn(string $c) => \App\Http\Middleware\CheckCapability::userCan($u, $c)), 'key');
        assert_false(in_array('source:r144-private.things', $keys($editor), true), 'an editor without app access');
        assert_true(in_array('post', $keys($editor), true), 'an editor still sees posts');
        assert_true(in_array('source:r144-private.things', $keys($admin), true), 'an administrator');
    } finally {
        $sources->forgetOwner('r144-private');
    }
});
