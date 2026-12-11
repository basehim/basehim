<?php

declare(strict_types=1);

/*
 * 1.3.1 — the checks that need no database. The behaviour is covered end to
 * end in tests/Integration/Release131Test.php.
 */

use App\Services\MigrationService;

function r131u_root(): string
{
    return dirname(__DIR__, 2);
}

test('1.3.1: the installer seeds the SEO keys that are read', function () {
    $sql = (string) file_get_contents(r131u_root() . '/database/migrations/001_initial_schema.sql');
    assert_contains("('seo', 'title_separator',", $sql);
    assert_contains("('seo', 'generate_sitemap',", $sql);
    assert_not_contains("'meta_title_separator'", $sql);
    assert_not_contains("'enable_sitemap'", $sql);
    // Nothing in core reads the old separator key.
    $seo = (string) file_get_contents(r131u_root() . '/app/Services/SeoHeadService.php');
    assert_not_contains('meta_title_separator', $seo);
});

test('1.3.1: migration 024 is three statements that never overwrite a saved value', function () {
    $sql = (string) file_get_contents(r131u_root() . '/database/migrations/024_seo_setting_keys.sql');
    $st = MigrationService::statements($sql);
    assert_same(3, count($st));
    assert_true(str_starts_with(trim($st[0]), 'INSERT IGNORE'), 'separator: INSERT IGNORE');
    assert_true(str_starts_with(trim($st[1]), 'INSERT IGNORE'), 'sitemap: INSERT IGNORE');
    assert_contains("NOT IN ('', '|')", $st[0], 'the untouched seed is not carried over');
    assert_true(str_starts_with(trim($st[2]), 'DELETE'), 'the dead keys go last');
});

test('1.3.1: the posts list builds every link from the controller\'s area, never /admin/{type}s', function () {
    $view = (string) file_get_contents(r131u_root() . '/admin/views/posts/index.php');
    assert_not_contains('/admin/<?= $type ?>s', $view);
    assert_not_contains("\$base . '/admin/' . \$type . 's", $view);
    assert_contains("'/admin/content/' . rawurlencode((string) \$type)", $view, 'the fallback matches ContentController');
    $ctl = (string) file_get_contents(r131u_root() . '/app/Http/Controllers/Admin/PostController.php');
    assert_contains("'area' => \$this->basePath(),", $ctl);

    $c = (new ReflectionClass(\App\Http\Controllers\Admin\ContentController::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty($c, 'type'))->setValue($c, 'project');
    $m = new ReflectionMethod($c, 'basePath');
    assert_same('/admin/content/project', $m->invoke($c));
});

test('1.3.1: the terms sitemap reads taxonomies from the registry, not a fixed list', function () {
    $src = (string) file_get_contents(r131u_root() . '/app/Http/Controllers/Web/SitemapController.php');
    assert_not_contains("tax.slug IN ('category', 'tag')", $src);
    assert_not_contains('WHERE t.count > 0', $src, 'terms.count includes drafts');
    assert_contains('->termUrl($slug, \'x\')', $src);
    assert_contains("p.status = 'published' AND p.deleted_at IS NULL", $src);
});

test('1.3.1: the version, its changelog and notes', function () {
    $root = r131u_root();
    // Later releases move the version on (1.4.0): this one or newer.
    assert_true((static function (string $root, string $min): bool { return (bool) preg_match("/define\\('BASEHIM_VERSION', '([^']+)'\\);/", (string) file_get_contents($root . '/index.php'), $m) && version_compare($m[1], $min, '>='); })($root, '1.3.1'), 'version 1.3.1 or later');
    assert_true(is_file($root . '/docs/changelog/CHANGELOG-1.3.1.md'), 'changelog');
    assert_true(is_file($root . '/docs/changelog/RELEASE-NOTES-1.3.1.md'), 'release notes');
    assert_contains('| 1.3.1 |', (string) file_get_contents($root . '/CHANGELOG.md'));
});
