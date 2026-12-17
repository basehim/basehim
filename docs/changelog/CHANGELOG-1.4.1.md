# Basehim 1.4.1

A patch on the 1.4 line with three fixes found while building the Community
app (a member area with registration, sign-in and front-end publishing), and
the email-verification API that app needed. Each fix has a regression test
that fails on 1.4.0 and passes here. No database changes.

## Assets enqueued in an app's `boot()` were dropped (BH-DEC-01)

### Problem

`App::enqueueStyle()` and `App::enqueueScript()` hand off to
`bh_enqueue_style()` / `bh_enqueue_script()` behind a `function_exists()`
check. `bootstrap.php` booted every active app (`Application::boot()`) about
240 lines before it defined those helpers, so a call from `boot()`, which is
the usage the comment above the helpers shows, found no function and did
nothing. No tag reached `bh_head()` / `bh_footer()`, and nothing was logged.
Apps that worked did so because they happened to enqueue from a route
handler or a render hook, after `bootstrap.php` had finished.

### Fix

`bh_assets()`, `bh_enqueue_style()` and `bh_enqueue_script()` are defined in
`bootstrap.php` before `Application::boot()`. Their bodies are unchanged; the
rest of the front-end helpers stay where they were. A note marks the old place.

### Files

- `bootstrap.php`

### Tests

- Unit: the three helpers are defined before `Application::boot()`.
- Integration: an app that calls `enqueueStyle()` and `enqueueScript()` in
  `boot()` has its `<link>` and `<script>` on the home page.

## Site routes with `auth` ignored "Remember me" and always sent visitors to the admin (BH-DEC-02)

### Problem

`SiteRouteGuard` (the guard for `$this->router()->site()` routes) checked
only `AuthService::sessionUser()`. The admin's `Authenticate` middleware also
restores a session from the `basehim_remember` cookie; the site guard did
not. So a member who chose "keep me signed in" was treated as signed out on
every app page with `'auth' => true` once their browser session ended, until
they opened an admin page.

A signed-out visitor was redirected to a hard-coded `/admin/login`, nothing
saved where they had been, and `AuthController::intendedUrl()` honoured only
`/admin…` paths anyway, so after signing in they landed on the dashboard. An
app with its own sign-in page had no way to receive them.

### Fix

- **One remember-me restore.** New `AuthService::userFromRememberCookie()`:
  resolves the cookie, starts a full session for an active account and
  revokes a cookie whose account is no longer active. `Authenticate` uses it
  in place of its own copy; `SiteRouteGuard` calls it when there is no
  session.
- **Where signed-out visitors go.** The guard saves the requested path and
  query (relative to the install) as the session's `intended_url` and
  redirects to `/admin/login`, unless the new **`site.login_url`** filter
  returns another path on this site: `($url, $returnTo, $request)`. A value
  that is not a site path (a scheme, `//host`, a backslash, control
  characters) is ignored. JSON and non-GET requests still get a 401.
- **Back to the page.** `intendedUrl()` honours any safe same-site path (new
  `SiteRouteGuard::isSitePath()`), still never the sign-in, sign-out,
  register, forgot-password and reset-password pages.

### Files

- `app/Services/AuthService.php`
- `app/Http/Middleware/Authenticate.php`
- `app/Http/Middleware/SiteRouteGuard.php`
- `app/Http/Controllers/Admin/AuthController.php`
- `docs/PUBLIC-ROUTES.md`

### Tests

- Unit: `isSitePath()` cases; both guards use the shared restore.
- Integration: with only the remember-me cookie, an `auth` site route answers
  200 and starts a session (302 on 1.4.0), and a tampered cookie signs nobody
  in; a signed-out visitor to `/page?tab=2` signs in at `/admin/login` and is
  sent back to `/page?tab=2`; `site.login_url` sends visitors to an app's
  page with the return path, and a filtered `//evil.example/login` is
  ignored; JSON callers get 401; the admin still signs in from the cookie.

## Sign-in, sign-up, password-reset and comment limits ignored `TRUSTED_PROXIES` (BH-DEC-03)

### Problem

`Admin\AuthController::clientIp()` returned `$_SERVER['REMOTE_ADDR']`, and
`Api\AuthController` (sign-in and register) and `CommentService` (flood
control, duplicate check, stored `author_ip`) read it directly. Every other
limit in core uses `Request::visitorIp()`, which honours `TRUSTED_PROXIES`
and Cloudflare. Behind a proxy, all visitors had the proxy's address, so the
"per address" limits were site-wide: 10 password resets an hour for the
whole site (the 11th request sent no email, silently), 5 admin sign-ups, one
shared sign-in failure counter, and one commenter starting the flood timer
for everyone.

### Fix

- `Request::visitorIpOf(?array $server = null)` and
  `Request::clientIpOf(array $server, …)`: the same logic as `visitorIp()` /
  `clientIp()` for code without a `Request` (defaults to `$_SERVER`). The
  instance methods now call them, so there is one implementation.
- `Admin\AuthController::clientIp()` and `Api\AuthController` use
  `$request->visitorIp()`; `CommentService` uses `Request::visitorIpOf()`.

Addresses that are only recorded or shown (activity log, API key last use,
session rows, the address in a security-code email) are unchanged.

### Files

- `app/Core/Request.php`
- `app/Http/Controllers/Admin/AuthController.php`
- `app/Http/Controllers/Api/AuthController.php`
- `app/Services/CommentService.php`
- `docs/APP-AJAX.md`

### Tests

- Unit: with `TRUSTED_PROXIES=127.0.0.1`, two visitors forwarded through it
  get their own addresses from `visitorIpOf()` and from the admin sign-in
  controller's `clientIp()`; an untrusted sender's header is not believed;
  the instance and static methods agree; none of the three files reads
  `REMOTE_ADDR`.

## Email verification for apps

`users.email_verified_at` existed but nothing could set it. New
`UserService::markEmailVerified($id, bool $verified = true)` and
`isEmailVerified()`, `UsersApi::markEmailVerified()`, and
`users()->update($id, ['email_verified_at' => true|false])`. The first
verification fires `user.email_verified`; changing an account's email clears
it. Core still sends no verification email: a sign-up flow (an app) does,
then records the result.

### Files

- `app/Services/UserService.php`
- `app/Core/Api/UsersApi.php`
- `docs/APP-API.md`, `docs/APP-DEVELOPMENT.md`

### Tests

- Integration: `tests/Integration/EmailVerifiedTest.php`.

## Upgrading

A patch: install it on 1.4.0. No migrations, no settings, nothing to do
after updating. Apps that worked around these bugs keep working: an app that
enqueues from a render hook still does, and one that resolves members itself
instead of using `auth` is unaffected.
