# Basehim 1.4.2

A patch on the 1.4 line: scheduled tasks no longer run inside visitors' page
requests while a real cron is running. Reported on a busy site with a cPanel
cron every minute. No database changes.

## Scheduled tasks still ran after page requests with a cron in place

### Problem

`SchedulerService::armSweep()` installs an after-response sweep on every web
request (from `register()` and `core()`). That sweep ran `runDue()` limited
only by the 60-second gap since the last sweep and the scheduler's file lock.
Nothing told it a real cron was already doing the work.

The gap is measured from the end of the previous sweep. On a site with many
apps, the cron's own PHP process takes a few seconds to start, so the gap
opened at about the moment the next cron run was due, and on a busy site a
page request often got there first. The cron then found the lock taken and
did nothing, and the slow task ran inside a PHP-FPM worker, holding a
database connection for its whole run (15–40 s for some app tasks). On a
host with a 15-connection MySQL limit that caused outages.

A second limit made it worse: a sweep runs at most 5 tasks. A cron run with
more than five due (nine one-minute tasks on that site) left the rest due,
so a page sweep always had work to pick up, and those tasks ran every two
minutes instead of every minute.

### Fix

- Every real cron run (`runDue(true)`: the cron URL, or a CLI script calling
  it) stamps `storage/locks/scheduler-last-cron`, before taking the lock, so
  a cron that finds a page sweep running still counts.
- `armSweep()` installs no after-response sweep while that stamp is under
  `CRON_FRESH_SECONDS` (180) old, and the sweep checks again just before it
  runs. The check is one `filemtime()`.
- If the cron stops, page requests run due tasks again once the stamp is
  three minutes old, so nothing is missed.
- New setting `scheduler.cron_only`, "Run tasks only from cron" on Admin →
  System (`POST /admin/system/scheduler`, `manage_settings`): page requests
  never sweep. The screen warns when it is on and no cron has run.
- A cron run is no longer limited to five tasks: it runs up to
  `MAX_PER_CRON_SWEEP` (50) within `CRON_BUDGET_SECONDS` (45, under the
  one-minute cron period), each task at most once, and counts tasks due in
  the next `CRON_GRACE_SECONDS` (15) as due, so a cron that starts a moment
  before a task's time doesn't push it back a minute. Leases are still
  checked against the real clock. Page sweeps keep the old limits.
- Admin → System shows who runs the tasks (the cron, with its last run, or
  page views). `GET /api/v1/schedule` adds `last_cron` and
  `runs_after_pages` to its `meta`.

New public methods: `lastCron()`, `cronActive()`, `cronOnly()`,
`setCronOnly()`, `pageSweepsAllowed()`.

### Files

- `app/Services/SchedulerService.php`
- `app/Http/Controllers/Admin/SystemController.php`
- `app/Http/Controllers/Api/ScheduleController.php`
- `admin/views/system/index.php`
- `routes/admin.php`
- `docs/APP-API.md`
- `index.php`, `CHANGELOG.md`, `docs/changelog/*-1.4.2.md`

### Tests

`tests/Integration/Release142Test.php`:

- before any cron, a page arms the sweep as before;
- after a cron run, a new request arms none, and a cron locked out by a
  page sweep is still recorded;
- a cron stamp older than three minutes lets pages sweep again;
- "Run tasks only from cron" stops page sweeps, is saved from Admin → System
  and warns when no cron runs;
- a cron run does ten due tasks (more than five), each once, including one
  due in eight seconds; a page sweep still stops at five and takes none
  early.

`tests/Unit/Release142Test.php`: the version and its notes.

## Upgrade notes

A patch: install over 1.4.1. Nothing to do. Sites without a cron work as
before. Sites with a cron stop running tasks after page views within a minute
of the first cron run on 1.4.2.
