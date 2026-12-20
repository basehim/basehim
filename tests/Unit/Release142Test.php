<?php

declare(strict_types=1);

/* 1.4.2 — the version and its notes. The behaviour is in tests/Integration/Release142Test.php. */

test('1.4.2: the version, its changelog and notes', function () {
    $root = dirname(__DIR__, 2);
    $src = (string) file_get_contents($root . '/index.php');
    assert_true((bool) preg_match("/define\\('BASEHIM_VERSION',\\s*'([^']+)'\\)/", $src, $m) && version_compare($m[1], '1.4.2', '>='), 'version 1.4.2 or later');
    assert_true(is_file($root . '/docs/changelog/CHANGELOG-1.4.2.md'), 'changelog');
    assert_true(is_file($root . '/docs/changelog/RELEASE-NOTES-1.4.2.md'), 'release notes');
    assert_contains('| 1.4.2 |', (string) file_get_contents($root . '/CHANGELOG.md'));
});
