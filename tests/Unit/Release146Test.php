<?php

declare(strict_types=1);

/*
 * 1.4.6 — uploads from a saved post failed with "Some fields are not valid."
 * (BH-DEC-18). The uploader is tested in Node (tests/Unit/MediaUploadDataJsTest.php)
 * and through real requests in tests/Integration/Release146Test.php.
 */

test('1.4.6: the version, its changelog and notes', function () {
    $root = dirname(__DIR__, 2);
    $src = (string) file_get_contents($root . '/index.php');
    assert_true((bool) preg_match("/define\\('BASEHIM_VERSION',\\s*'([^']+)'\\)/", $src, $m) && version_compare($m[1], '1.4.6', '>='), 'version 1.4.6 or later');
    assert_true(is_file($root . '/docs/changelog/CHANGELOG-1.4.6.md'), 'changelog');
    assert_true(is_file($root . '/docs/changelog/RELEASE-NOTES-1.4.6.md'), 'release notes');
    assert_contains('| 1.4.6 |', (string) file_get_contents($root . '/CHANGELOG.md'));
});

test('1.4.6: media.upload still declares post_id an int, which the uploader must match (BH-DEC-18)', function () {
    $src = (string) file_get_contents(dirname(__DIR__, 2) . '/routes/ajax.php');
    $at = strpos($src, "register('media.upload'");
    assert_true($at !== false, 'media.upload is registered');
    $block = substr($src, $at, 1500);
    assert_contains("'post_id'   => 'int|min:1'", $block);
    $js = (string) file_get_contents(dirname(__DIR__, 2) . '/admin/assets/js/media.js');
    assert_false(str_contains($js, 'd.post_id = String('), 'the uploader no longer sends post_id as a string');
});
