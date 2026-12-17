<?php

declare(strict_types=1);

/*
 * 1.4.0 — the checks that need no database. The behaviour is covered end to
 * end in tests/Integration/Release140Test.php.
 */

use App\Services\Redirects\UrlNormalizer;

test('1.4.0: UrlNormalizer: slashes, /index.php, case, and the matching key', function () {
    assert_same('/a/b', UrlNormalizer::path('//a//b/'));
    assert_same('/', UrlNormalizer::path('/index.php'));
    assert_same('/x', UrlNormalizer::path('/index.php/x'));
    assert_same('/a/', UrlNormalizer::path('/a/', UrlNormalizer::SLASH_IGNORE));
    assert_same('/about', UrlNormalizer::path('/About/', UrlNormalizer::SLASH_REMOVE, true));
    // A Unicode slug's %XX escapes are left as they are.
    assert_same('/%D8%A7-news', UrlNormalizer::path('/%D8%A7-News', UrlNormalizer::SLASH_REMOVE, true));
    assert_true(UrlNormalizer::hasUpper('/About'));
    assert_false(UrlNormalizer::hasUpper('/%D8%A7'));
    // key(): host, query and fragment dropped; unreserved escapes decoded.
    assert_same('/old-page', UrlNormalizer::key('https://Example.com/Old-Page/?utm=1#x'));
    assert_same('/abc', UrlNormalizer::key('/%61bc'));
    assert_same(UrlNormalizer::key('/A/b/'), UrlNormalizer::key('/a/B'));
});

test('1.4.0: the updater finds index.php in a wrapper folder whatever comes first in the zip (BH-26)', function () {
    if (!class_exists(\ZipArchive::class)) skip('zip extension missing');
    $f = tempnam(sys_get_temp_dir(), 'bhz');
    $z = new \ZipArchive();
    $z->open($f, \ZipArchive::OVERWRITE);
    $z->addFromString('__MACOSX/basehim/._index.php', 'junk');
    $z->addFromString('basehim/.DS_Store', 'junk');
    $z->addFromString('basehim/index.php', "<?php define('BASEHIM_VERSION', '9.9.9');");
    $z->close();
    $z->open($f);
    assert_same('basehim/', \App\Services\UpdateService::releaseRoot($z));
    $z->close();
    $z->open($f, \ZipArchive::OVERWRITE);
    $z->addFromString('index.php', '<?php');
    $z->close();
    $z->open($f);
    assert_same('', \App\Services\UpdateService::releaseRoot($z));
    $z->close();
    $z->open($f, \ZipArchive::OVERWRITE);
    $z->addFromString('a/index.php', '<?php');
    $z->addFromString('b/index.php', '<?php');
    $z->close();
    $z->open($f);
    assert_same(null, \App\Services\UpdateService::releaseRoot($z), 'two candidates: refused');
    $z->close();
    @unlink($f);
    assert_true(\App\Services\UpdateService::isJunkEntry('__MACOSX/x'));
    assert_true(\App\Services\UpdateService::isJunkEntry('a/Thumbs.db'));
    assert_false(\App\Services\UpdateService::isJunkEntry('app/Core/Router.php'));
});

test('1.4.0: content types carry a schema.org type and a breadcrumb step (BH-6, BH-7)', function () {
    $ref = new \ReflectionClass(\App\Services\PostTypeRegistry::class);
    assert_contains('SoftwareSourceCode', implode(',', \App\Services\PostTypeRegistry::SCHEMA_TYPES));
    $m = $ref->getMethod('schemaType');
    $m->setAccessible(true);
    assert_same('SoftwareSourceCode', $m->invoke(null, 'softwaresourcecode'));
    assert_same('Article', $m->invoke(null, 'Nonsense'));
    assert_same('Article', $m->invoke(null, null));
    $b = $ref->getMethod('breadcrumbSpec');
    $b->setAccessible(true);
    assert_same(['archive' => true, 'taxonomy' => 'framework'], $b->invoke(null, 'framework'));
    assert_same(['archive' => false, 'taxonomy' => ''], $b->invoke(null, false));
});

test('1.4.0: the version, its changelog and notes; CanonicalUrlService is gone', function () {
    $root = dirname(__DIR__, 2);
    // 1.4.0 or later: later patches on the line bump the version (1.4.1).
    assert_true((bool) preg_match("/define\\('BASEHIM_VERSION', '([^']+)'\\);/", (string) file_get_contents($root . '/index.php'), $m)
        && version_compare($m[1], '1.4.0', '>='), 'version 1.4.0 or later');
    assert_true(is_file($root . '/docs/changelog/CHANGELOG-1.4.0.md'), 'changelog');
    assert_true(is_file($root . '/docs/changelog/RELEASE-NOTES-1.4.0.md'), 'release notes');
    assert_true(is_file($root . '/docs/REDIRECTS.md'), 'docs');
    assert_contains('| 1.4.0 |', (string) file_get_contents($root . '/CHANGELOG.md'));
    // Deleted from the release; the updater leaves the old file on updated
    // sites (it never removes files), so what matters is that nothing uses it.
    $uses = [];
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/app', \FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->getExtension() === 'php' && $f->getFilename() !== 'CanonicalUrlService.php'
            && str_contains((string) file_get_contents($f->getPathname()), 'CanonicalUrlService')) $uses[] = $f->getFilename();
    }
    assert_same([], $uses, 'nothing refers to CanonicalUrlService');
    foreach (['025_redirects.sql', '026_url_history.sql', '028_term_published_count.sql'] as $m) {
        assert_true(is_file($root . '/database/migrations/' . $m), $m);
    }
    // Lite core (1.4.0): the 404 list, the redirect screen, its REST API
    // and its tables are the Redirect Manager app's, not core's.
    foreach (['database/migrations/027_not_found_log.sql', 'app/Services/Redirects/NotFoundMonitor.php',
              'admin/views/settings/redirects.php', 'app/Http/Controllers/Admin/RedirectController.php',
              'app/Http/Controllers/Api/RedirectController.php'] as $gone) {
        assert_false(is_file($root . '/' . $gone), $gone . ' is not in core');
    }
});
