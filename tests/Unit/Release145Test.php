<?php

declare(strict_types=1);

/*
 * 1.4.5 — an app's "not found" page is a 404 to search engines (BH-DEC-16),
 * and uploads from the post editor are filed under their post (BH-DEC-17).
 * The behaviour through real requests is in tests/Integration/Release145Test.php.
 */

test('1.4.5: the version, its changelog and notes', function () {
    $root = dirname(__DIR__, 2);
    $src = (string) file_get_contents($root . '/index.php');
    assert_true((bool) preg_match("/define\\('BASEHIM_VERSION',\\s*'([^']+)'\\)/", $src, $m) && version_compare($m[1], '1.4.5', '>='), 'version 1.4.5 or later');
    assert_true(is_file($root . '/docs/changelog/CHANGELOG-1.4.5.md'), 'changelog');
    assert_true(is_file($root . '/docs/changelog/RELEASE-NOTES-1.4.5.md'), 'release notes');
    assert_contains('| 1.4.5 |', (string) file_get_contents($root . '/CHANGELOG.md'));
});

test('1.4.5: an app page rendered with the 404 template is typed 404 for the SEO head (BH-DEC-16)', function () {
    $c = (new ReflectionClass(\App\Http\Controllers\Web\SitePageController::class))->newInstanceWithoutConstructor();
    $m = new ReflectionMethod($c, 'seoContext');
    $m->setAccessible(true);
    assert_same('404', $m->invoke($c, '404', [])['type']);
    assert_same('other', $m->invoke($c, 'page', [])['type'], 'an ordinary app page is still "other"');
});

test('1.4.5: the media list filters by post and by ids, and an empty id list matches nothing (BH-DEC-17)', function () {
    $f = \App\Http\Controllers\Ajax\MediaActions::filtersFrom(['post_id' => 12, 'ids' => '3,5,x,5']);
    assert_same(12, $f['post_id']);
    assert_same([3, 5], $f['ids']);
    assert_same([0], \App\Http\Controllers\Ajax\MediaActions::filtersFrom(['ids' => ','])['ids']);
    $repo = (new ReflectionClass(\App\Repositories\MediaRepository::class))->newInstanceWithoutConstructor();
    $w = new ReflectionMethod($repo, 'where');
    $w->setAccessible(true);
    [$sql, $params] = $w->invoke($repo, ['post_id' => 12, 'ids' => [3, 5]]);
    assert_contains('(post_id = :post_id OR id IN (:mid0,:mid1))', $sql);
    assert_same(12, $params['post_id']);
});

test('1.4.5: the editor files uploads under the post; the draft save leaves the field to media.js (BH-DEC-17)', function () {
    $root = dirname(__DIR__, 2);
    $media = (string) file_get_contents($root . '/admin/assets/js/media.js');
    // 1.4.6 (BH-DEC-18): sent as a number; the string form was refused by media.upload's int rule.
    assert_contains('if (pid > 0) d.post_id = pid;', $media);
    assert_contains("'media.attach'", $media);
    assert_contains('nm-scope', $media);
    assert_contains("if (k === 'media_attach') return;", (string) file_get_contents($root . '/admin/assets/js/block-editor.js'));
    $view = (string) file_get_contents($root . '/admin/views/posts/edit.php');
    assert_contains('BasehimMedia.post = {', $view);
    assert_contains('name="media_attach"', $view);
    assert_true(is_file($root . '/database/migrations/029_media_post_index.sql'));
});
