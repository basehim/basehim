<?php

declare(strict_types=1);

/*
 * 1.3.1 — three fixes found while building a site on an app content type:
 *
 *   BH-1  SEO settings seeded under keys nothing reads (meta_title_separator,
 *         enable_sitemap); migration 024 moves them to the keys that are.
 *   BH-2  the posts list built every link as /admin/{type}s, so for an app
 *         type (served at /admin/content/{type}) New, Edit, Trash and the
 *         bulk actions were all 404s.
 *   BH-3  the terms sitemap listed only categories and tags, at
 *         /{taxonomy}/{slug}, and trusted terms.count (drafts included).
 */

use App\Services\MigrationService;

const R131_APP = <<<'PHP'
<?php
namespace BhTest\R131Fixture;

class App extends \App\Core\App
{
    public function boot(): void
    {
        $this->registerPostType('gig', ['label' => 'Gigs', 'singular' => 'Gig', 'taxonomies' => ['category']]);
        $this->registerTaxonomy('genre', ['label' => 'Genres', 'singular' => 'Genre', 'post_types' => ['gig'], 'rewrite' => 'genres']);
        $this->registerTaxonomy('backstage', ['label' => 'Backstage', 'post_types' => ['gig'], 'public' => false]);
    }
}
PHP;

function r131_setup(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    bh_install_app('r131-fixture', ['src/App.php' => R131_APP], ['namespace' => 'BhTest\\R131Fixture']);
    // The first request registers the taxonomies, which stores their rows.
    bh_browser()->request('GET', '/');
}

function r131_item(string $type, string $title, string $status = 'published'): array
{
    $slug = 'r131-' . bin2hex(random_bytes(4));
    $id = (int) bh_db()->insert('posts', [
        'uuid' => bh_uuid(), 'author_id' => bh_env()['users']['admin'], 'type' => $type, 'status' => $status,
        'slug' => $slug, 'title' => $title, 'content' => '<p>' . $title . '</p>', 'content_format' => 'html',
        'published_at' => '2026-01-01 00:00:00', 'created_at' => '2026-01-01 00:00:00',
    ]);
    return ['id' => $id, 'slug' => $slug];
}

function r131_term(string $taxonomy, string $name, array $postIds, int $count = 0): string
{
    $tax = bh_db()->selectOne('SELECT id FROM {taxonomies} WHERE slug = :s', ['s' => $taxonomy]);
    assert_true((bool) $tax, "the {$taxonomy} taxonomy has its row");
    $slug = 'r131-' . bin2hex(random_bytes(4));
    // `count` is set by hand to show the sitemap no longer trusts it.
    $id = (int) bh_db()->insert('terms', ['taxonomy_id' => (int) $tax['id'], 'name' => $name, 'slug' => $slug, 'count' => $count]);
    foreach ($postIds as $p) bh_db()->insert('post_term', ['post_id' => $p, 'term_id' => $id]);
    return $slug;
}

/** Remove what these tests created, so other tests' counts are unaffected. */
function r131_cleanup(): void
{
    bh_db()->execute("DELETE FROM {terms} WHERE slug LIKE 'r131-%'");
    bh_db()->execute("DELETE FROM {posts} WHERE slug LIKE 'r131-%'");
    \App\Core\Application::getInstance()->make(\App\Repositories\PostRepository::class)->listsChanged();
}

function r131_setting(string $key): ?string
{
    $row = bh_db()->selectOne("SELECT setting_value FROM {settings} WHERE setting_group = 'seo' AND setting_key = :k", ['k' => $key]);
    return $row ? (string) $row['setting_value'] : null;
}

/** Run migration 024's statements, as MigrationService does. */
function r131_migrate(): void
{
    $sql = (string) file_get_contents(BASEHIM_ROOT . '/database/migrations/024_seo_setting_keys.sql');
    $db = bh_db();
    foreach (MigrationService::statements($sql) as $st) $db->connection()->exec($db->expand($st));
}

function r131_seo(array $rows): void
{
    bh_db()->execute("DELETE FROM {settings} WHERE setting_group = 'seo' AND setting_key IN ('meta_title_separator', 'enable_sitemap', 'title_separator', 'generate_sitemap')");
    foreach ($rows as $k => $v) bh_db()->insert('settings', ['setting_group' => 'seo', 'setting_key' => $k, 'setting_value' => $v]);
}

// ── BH-1 ───────────────────────────────────────────────────────────────────

test('1.3.1 BH-1: a fresh install stores the SEO keys that are read, not the dead ones', function () {
    // The test database is built by running every migration, as the installer does.
    assert_same(null, r131_setting('meta_title_separator'));
    assert_same(null, r131_setting('enable_sitemap'));
    assert_same('1', r131_setting('generate_sitemap'));
    assert_same('–', r131_setting('title_separator'), 'the separator titles have always used');
});

test('1.3.1 BH-1: migration 024 carries a changed separator and the sitemap switch, then drops the dead keys', function () {
    $before = ['title_separator' => r131_setting('title_separator'), 'generate_sitemap' => r131_setting('generate_sitemap')];
    try {
        // An existing site: only the seeded keys, the separator changed through the API.
        r131_seo(['meta_title_separator' => '»', 'enable_sitemap' => '0']);
        r131_migrate();
        assert_same('»', r131_setting('title_separator'));
        assert_same('0', r131_setting('generate_sitemap'));
        assert_same(null, r131_setting('meta_title_separator'));
        assert_same(null, r131_setting('enable_sitemap'));

        // Idempotent.
        r131_migrate();
        assert_same('»', r131_setting('title_separator'));

        // The untouched seed ('|') never showed in titles, so it is not carried over.
        r131_seo(['meta_title_separator' => '|', 'enable_sitemap' => '1']);
        r131_migrate();
        assert_same(null, r131_setting('title_separator'), 'titles keep the default –');
        assert_same('1', r131_setting('generate_sitemap'));

        // A value saved on the SEO screen always wins.
        r131_seo(['meta_title_separator' => '»', 'title_separator' => '·', 'enable_sitemap' => '0', 'generate_sitemap' => '1']);
        r131_migrate();
        assert_same('·', r131_setting('title_separator'));
        assert_same('1', r131_setting('generate_sitemap'));
        assert_same(null, r131_setting('meta_title_separator'));
    } finally {
        r131_seo(array_filter($before, fn($v) => $v !== null));
        \App\Core\Application::getInstance()->make(\App\Services\SettingService::class)->flushCache();
    }
});

// ── BH-2 ───────────────────────────────────────────────────────────────────

test('1.3.1 BH-2: an app type\'s list links to /admin/content/{type}, and every link answers', function () {
    try {
        r131_setup();
        $gig = r131_item('gig', 'Harbour gig');
        $b = bh_browser('admin');

        $list = $b->request('GET', '/admin/content/gig');
        assert_same(200, $list->status);
        assert_contains('/admin/content/gig/create', $list->body);
        assert_contains('/admin/content/gig?view=trash', $list->body);
        assert_contains('/admin/content/gig/bulk', str_replace('\\/', '/', $list->body), 'the table\'s bulk endpoint');
        assert_not_contains('/admin/gigs', $list->body);

        $classic = $b->request('GET', '/admin/content/gig?view=classic');
        assert_contains('/admin/content/gig/' . $gig['id'] . '/edit', $classic->body);
        assert_contains('action="/admin/content/gig/bulk"', $classic->body);
        assert_contains('action="/admin/content/gig/' . $gig['id'] . '/delete"', $classic->body);
        assert_not_contains('/admin/gigs', $classic->body);

        assert_same(200, $b->request('GET', '/admin/content/gig/create')->status, 'New');
        assert_same(200, $b->request('GET', '/admin/content/gig/' . $gig['id'] . '/edit')->status, 'Edit');
        assert_same(200, $b->request('GET', '/admin/content/gig?view=trash')->status, 'Trash');
    } finally {
        r131_cleanup();
    }
});

test('1.3.1 BH-2: an app type\'s empty list invites its own kind of item, and posts keep /admin/posts', function () {
    try {
        r131_setup();
        bh_db()->execute("UPDATE {posts} SET deleted_at = NOW() WHERE type = 'gig'");
        try {
            $empty = bh_browser('admin')->request('GET', '/admin/content/gig?view=classic')->body;
            assert_contains('Add your first gig', $empty);
            assert_not_contains('Write your first post', $empty);
        } finally {
            bh_db()->execute("UPDATE {posts} SET deleted_at = NULL WHERE type = 'gig'");
        }
        $posts = bh_browser('admin')->request('GET', '/admin/posts')->body;
        assert_contains('/admin/posts/create', $posts);
        assert_contains('/admin/posts/bulk', str_replace('\\/', '/', $posts));
        assert_not_contains('/admin/content/post', $posts);
    } finally {
        r131_cleanup();
    }
});

// ── BH-3 ───────────────────────────────────────────────────────────────────

test('1.3.1 BH-3: the terms sitemap lists app taxonomies at their own prefix, and only terms with published content', function () {
    try {
        r131_setup();
        $live = r131_item('gig', 'Live gig');
        $draft = r131_item('gig', 'Draft gig', 'draft');
        $memo = r131_item('post', 'Trashed post');
        bh_db()->execute('UPDATE {posts} SET deleted_at = NOW() WHERE id = :id', ['id' => $memo['id']]);

        $genreLive = r131_term('genre', 'Jazz', [$live['id']], 1);
        $genreDraft = r131_term('genre', 'Polka', [$draft['id']], 1);         // count says 1: a draft
        $catTrashed = r131_term('category', 'Gone', [$memo['id']], 1);       // only a trashed post
        $catLive = r131_term('category', 'Shows', [$live['id']], 0);         // count says 0: wrong, it has a gig
        $hidden = r131_term('backstage', 'Crew', [$live['id']], 1);           // not public: no page
        \App\Core\Application::getInstance()->make(\App\Repositories\PostRepository::class)->listsChanged();

        $idx = bh_browser()->request('GET', '/sitemap.xml')->body;
        assert_contains('/sitemap-terms.xml</loc>', $idx);
        $r = bh_browser()->request('GET', '/sitemap-terms.xml');
        assert_same(200, $r->status);
        $xml = $r->body;

        assert_contains('/genres/' . $genreLive . '</loc>', $xml, 'an app taxonomy, at its rewrite prefix');
        assert_not_contains('/genre/' . $genreLive, $xml, 'not at /{taxonomy}/');
        assert_contains('/category/' . $catLive . '</loc>', $xml, 'counted from published content, not terms.count');
        assert_not_contains($genreDraft, $xml, 'a term with only drafts');
        assert_not_contains($catTrashed, $xml, 'a term with only trashed items');
        assert_not_contains($hidden, $xml, 'a non-public taxonomy');
        assert_true((bool) preg_match('#/genres/' . preg_quote($genreLive, '#') . '</loc>\s*<lastmod>\d{4}-\d\d-\d\dT#', $xml), 'each term carries its latest item\'s date');

        // The address listed is the one that answers.
        assert_same(200, bh_browser()->request('GET', '/genres/' . $genreLive)->status);
    } finally {
        r131_cleanup();
    }
});

test('1.3.1 BH-3: switching an app off takes its taxonomies out of the terms sitemap at once', function () {
    try {
        r131_setup();
        $live = r131_item('gig', 'Switch gig');
        $slug = r131_term('genre', 'Funk', [$live['id']], 1);
        \App\Core\Application::getInstance()->make(\App\Repositories\PostRepository::class)->listsChanged();
        assert_contains('/genres/' . $slug, bh_browser()->request('GET', '/sitemap-terms.xml')->body);
        bh_db()->execute("UPDATE {apps} SET status = 'inactive' WHERE slug = 'r131-fixture'");
        try {
            // No save happened, so only the taxonomy-keyed cache can notice.
            assert_not_contains('/genres/' . $slug, bh_browser()->request('GET', '/sitemap-terms.xml')->body);
        } finally {
            bh_db()->execute("UPDATE {apps} SET status = 'active' WHERE slug = 'r131-fixture'");
        }
    } finally {
        r131_cleanup();
    }
});

test('1.3.1: clean up the fixture app', function () {
    r131_cleanup();
    bh_remove_app('r131-fixture');
    assert_same(0, (int) (bh_db()->selectOne("SELECT COUNT(*) AS n FROM {posts} WHERE slug LIKE 'r131-%'")['n'] ?? -1));
});
