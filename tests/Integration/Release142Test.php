<?php

declare(strict_types=1);

/*
 * 1.4.2 — scheduled tasks leave web requests alone while a real cron runs.
 *
 * Reported on a busy site with a cPanel cron every minute: page requests
 * still won the race at the minute boundary (the 60-second sweep gap opens
 * about when the cron's own run starts), so slow tasks ran inside PHP-FPM
 * workers and held database connections. A cron run now stamps
 * storage/locks/scheduler-last-cron; while it is fresh, pages don't sweep.
 */

function r142_scheduler(?\App\Services\SettingService $settings = null): \App\Services\SchedulerService
{
    $db = bh_db();
    $settings ??= new \App\Services\SettingService($db, new \App\Core\Cache(bh_env()['tmp'] . '/r142-cache-' . bin2hex(random_bytes(3))));
    return new \App\Services\SchedulerService($db, $settings, new \App\Core\Logger(bh_env()['tmp'] . '/r142-logs'));
}

function r142_cron_file(): string { return BASEHIM_ROOT . '/storage/locks/scheduler-last-cron'; }

/** Run $fn with no cron stamp, putting back whatever was there. */
function r142_isolated(callable $fn): void
{
    $file = r142_cron_file();
    $saved = is_file($file) ? [(string) file_get_contents($file), (int) filemtime($file)] : null;
    @unlink($file);
    clearstatcache();
    try {
        $fn();
    } finally {
        @unlink($file);
        if ($saved !== null) { file_put_contents($file, $saved[0]); touch($file, $saved[1]); }
        clearstatcache();
        bh_db()->execute("DELETE FROM {scheduled_tasks} WHERE app_slug LIKE 'r142-%'");
    }
}

function r142_registered(\App\Services\SchedulerService $s): bool
{
    $p = new \ReflectionProperty($s, 'sweepRegistered');
    return (bool) $p->getValue($s);
}

test('1.4.2: before any cron, a page arms the after-response sweep, as before', function () {
    r142_isolated(function () {
        $s = r142_scheduler();
        assert_false($s->cronActive());
        assert_same('', $s->lastCron());
        assert_true($s->pageSweepsAllowed());
        $s->register('r142-app', 'probe', 60, fn() => null);
        assert_true(r142_registered($s), 'page sweep armed');
    });
});

test('1.4.2: after a cron run, pages run no tasks; the cron run is stamped even when a page holds the lock', function () {
    r142_isolated(function () {
        $ran = 0;
        $s = r142_scheduler();
        $s->register('r142-app', 'probe', 60, function () use (&$ran) { $ran++; });
        bh_db()->execute("UPDATE {scheduled_tasks} SET next_run_at = :d WHERE app_slug = 'r142-app'", ['d' => date('Y-m-d H:i:s', time() - 5)]);
        $s->runDue(true);                                  // the cron
        assert_same(1, $ran);
        assert_true($s->cronActive());
        assert_true($s->lastCron() !== '');
        assert_false($s->pageSweepsAllowed());

        // The next request: its scheduler doesn't arm a sweep at all.
        $page = r142_scheduler();
        $page->register('r142-app', 'probe', 60, function () use (&$ran) { $ran++; });
        assert_false(r142_registered($page), 'no after-page sweep while the cron runs');

        // A cron that finds the lock taken is still recorded.
        @unlink(r142_cron_file()); clearstatcache();
        $lock = fopen(BASEHIM_ROOT . '/storage/locks/scheduler.lock', 'c');
        flock($lock, LOCK_EX);
        try {
            $r = r142_scheduler()->runDue(true);
            assert_same(0, $r['ran'], 'locked out');
        } finally { flock($lock, LOCK_UN); fclose($lock); }
        clearstatcache();
        assert_true(r142_scheduler()->cronActive(), 'stamped before the lock');
    });
});

test('1.4.2: if the cron stops for three minutes, pages run tasks again by themselves', function () {
    r142_isolated(function () {
        $s = r142_scheduler();
        $s->runDue(true);
        touch(r142_cron_file(), time() - \App\Services\SchedulerService::CRON_FRESH_SECONDS - 5);
        clearstatcache();
        $page = r142_scheduler();
        assert_false($page->cronActive());
        assert_true($page->pageSweepsAllowed());
        $page->register('r142-app', 'probe', 60, fn() => null);
        assert_true(r142_registered($page), 'armed again');
    });
});

test('1.4.2: "Run tasks only from cron" stops page sweeps even with no cron, and Admin → System saves it', function () {
    r142_isolated(function () {
        $settings = new \App\Services\SettingService(bh_db(), new \App\Core\Cache(bh_env()['tmp'] . '/r142-only-' . bin2hex(random_bytes(3))));
        $s = r142_scheduler($settings);
        $s->setCronOnly(true);
        try {
            assert_true($s->cronOnly());
            assert_false($s->pageSweepsAllowed());
            $s->register('r142-app', 'probe', 60, fn() => null);
            assert_false(r142_registered($s));
        } finally { $s->setCronOnly(false); }

        $b = bh_browser('admin');
        $page = $b->request('GET', '/admin/system');
        assert_same(200, $page->status);
        assert_contains('Run tasks only from cron', $page->body);
        preg_match('/name="_csrf" value="([^"]+)"/', $page->body, $m);
        $r = $b->request('POST', '/admin/system/scheduler', http_build_query(['_csrf' => $m[1] ?? '', 'cron_only' => '1']), ['Content-Type' => 'application/x-www-form-urlencoded']);
        assert_true(in_array($r->status, [302, 303], true), (string) $r->status);
        $app = \App\Core\Application::getInstance();
        $fresh = new \App\Services\SettingService(bh_db(), new \App\Core\Cache(bh_env()['tmp'] . '/r142-check-' . bin2hex(random_bytes(3))));
        assert_same('1', (string) $fresh->get('scheduler', 'cron_only', '0'));
        assert_contains('scheduled tasks are not running', $b->request('GET', '/admin/system')->body, 'warned: only cron, and none ran');
        $b->request('POST', '/admin/system/scheduler', http_build_query(['_csrf' => $m[1] ?? '', 'cron_only' => '0']), ['Content-Type' => 'application/x-www-form-urlencoded']);
        assert_same('0', (string) (new \App\Services\SettingService(bh_db(), new \App\Core\Cache(bh_env()['tmp'] . '/r142-check2-' . bin2hex(random_bytes(3)))))->get('scheduler', 'cron_only', '0'));
        assert_false(bh_browser('editor')->request('POST', '/admin/system/scheduler', 'cron_only=1', ['Content-Type' => 'application/x-www-form-urlencoded'])->status === 302
            && (string) $fresh->get('scheduler', 'cron_only', '0') === '1', 'an editor cannot change it');
    });
});

test('1.4.2: a cron run does more than five tasks, and takes tasks due in the next few seconds', function () {
    r142_isolated(function () {
        $ran = [];
        $s = r142_scheduler();
        for ($i = 1; $i <= 9; $i++) $s->register('r142-app', 'm' . $i, 60, function () use (&$ran, $i) { $ran[] = $i; });
        bh_db()->execute("UPDATE {scheduled_tasks} SET next_run_at = :d WHERE app_slug = 'r142-app'", ['d' => date('Y-m-d H:i:s', time() - 5)]);
        // One more due in 8 s: a cron starting a moment early still runs it.
        $s->register('r142-app', 'soon', 60, function () use (&$ran) { $ran[] = 'soon'; });
        bh_db()->execute("UPDATE {scheduled_tasks} SET next_run_at = :d WHERE app_slug = 'r142-app' AND task_key = 'soon'", ['d' => date('Y-m-d H:i:s', time() + 8)]);
        $r = $s->runDue(true);
        assert_same(10, $r['ran'], json_encode($ran));
        assert_same(10, count(array_unique($ran)), 'each once');

        // A page sweep still stops at five, and never takes a task early.
        $ran = [];
        bh_db()->execute("UPDATE {scheduled_tasks} SET next_run_at = :d WHERE app_slug = 'r142-app'", ['d' => date('Y-m-d H:i:s', time() - 5)]);
        bh_db()->execute("UPDATE {scheduled_tasks} SET next_run_at = :d WHERE app_slug = 'r142-app' AND task_key = 'soon'", ['d' => date('Y-m-d H:i:s', time() + 8)]);
        @unlink(BASEHIM_ROOT . '/storage/locks/scheduler-last-sweep');
        $page = r142_scheduler();
        foreach (range(1, 9) as $i) $page->register('r142-app', 'm' . $i, 60, function () use (&$ran, $i) { $ran[] = $i; });
        $page->register('r142-app', 'soon', 60, function () use (&$ran) { $ran[] = 'soon'; });
        $res = $page->runDue(false);
        assert_same(5, $res['ran']);
        assert_false(in_array('soon', $ran, true));
    });
});
