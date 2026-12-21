# Basehim 1.4.3

A patch on the 1.4 line: the December issues BH-DEC-04 to BH-DEC-13, found
while building the Commerce app and the DigiComponent site, and BH-37, a
stale site address written into `.htaccess`. No database changes.

## BH-DEC-04: the default theme showed Markdown posts as escaped tags

**Problem.** Core's `post.content` filter renders Markdown (and blocks) to
HTML before a template runs. The default theme's `single.php` and `page.php`
still had a Markdown branch from before that, `nl2br(htmlspecialchars(…))`,
so a Markdown post showed visitors `<p>`, `<li>` and `<strong>` as text.

**Fix.** Both templates print `$post['content']` as core rendered it, for
every format. THEME-DEVELOPMENT.md says so.

## BH-DEC-05: non-article JSON-LD types got Article properties

**Problem.** A content type with `'schema' => 'Product'` (or Event, Place…)
got the item node built for articles: `headline`, `author`,
`datePublished`, `publisher`, `articleSection`, and no `name`. Validators
flag those on a Product, and Product needs `name`.

**Fix.** `SeoHeadService::schemaKind($type)` sorts a type into `article`
(Article, BlogPosting, NewsArticle…), `creative` (other creative works:
HowTo, Recipe, SoftwareApplication…) or `thing` (Product, Event, Place,
LocalBusiness, Person, Organization, Service…). Every item node now has
`name`. A thing gets `name`, `description`, `image`, `url` and
`mainEntityOfPage` only; apps add `offers`, `startDate`, `address` through
the `seo.jsonld` filter. Creative works keep the article properties except
`articleSection`. The node's `@id` (`#article`) is unchanged.

## BH-DEC-06: an empty slug on update became `n-a`

**Problem.** `PostService::update()` slugified any `slug` it was given; an
empty string (a cleared field, an API client sending `""`) became `n-a`,
and the post's address changed.

**Fix.** A slug with no letter or digit keeps the current one.

## BH-DEC-07: an app could not sign anyone in

**Problem.** `AuthService::loginSession()` binds the session to a
fingerprint of the account's password hash. The only row an app can get,
from `users()`, has no hash, so the fingerprint was made from nothing and
the session ended on the next request, with no error.

**Fix.**

- `loginSession()` reads the account again when the row has no
  `password_hash` (and refuses an account that doesn't exist).
- New `users()->signIn(int $id, bool $remember = false)`: a new session
  and CSRF token, the remember-me cookie when asked and the activity log
  (`Signed in by app {slug}`), through `AuthFlowService::completeSignIn()`.
  It needs the new permission `users.sign_in` (high), which must be
  declared **and approved** even by an app with no other permissions, and
  it refuses inactive accounts and accounts that can manage the site
  (`manage_options`, `manage_users`, `manage_apps`).

## BH-DEC-08: the app report called group-authenticated routes "Public"

**Problem.** Routes an app registers inside
`routeGroup(['middleware' => ['…Authenticate:api']], …)` showed in Apps →
report as "Public (get/post helper)" with no checks, though every request
to them is authenticated.

**Fix.** `Router::middlewareChecks($middleware)` reads a route's middleware
into `auth` (`api` or `session`), `capabilities` and `other`. The report
labels such routes "API" or "Signed-in route" and lists "API
authentication", "sign-in", "capability …" and any other middleware.

## BH-DEC-09: no way to accept a map in an AJAX schema

**Problem.** An action taking keys that are data (a product's options
`{"colour": "Red"}`) could not declare them. `allow_unknown` on an object
accepts the request but drops the undeclared keys, and the docs read as if
it kept them.

**Fix.** New schema type `map`: `['type' => 'map', 'items' => 'string|max:100', 'max' => 30]`.
Keys are 1–64 characters of UTF-8 text without control characters; every
value is checked by `items`; `min`/`max` bound the number of entries; a
list is refused. `allow_unknown` keeps its behaviour (drop, don't refuse),
and APP-AJAX.md now says so and points to `map`.

## BH-DEC-10: single pages started a session for every visitor

**Problem.** The post, page and content-type controllers built a CSRF token
for the template, and `Controller::view()` and `bh_comment_form()` read the
flash message and the signed-in user, each of which starts a session.
Every anonymous view of a single item got `Set-Cookie` and
`Cache-Control: no-store`, so page caches skipped them and crawlers filled
the session folder.

**Fix.**

- New `App\Core\LazyCsrf`: the controllers pass it as `$csrf`; it becomes
  the token (and starts the session) only when a template prints it.
- New `Session::exists()` (a session is running or the visitor sent its
  cookie) and `Session::peekFlash($key)`, neither of which starts one.
  `Controller::view()` uses `peekFlash()`.
- `bh_comment_form()` looks up the member and the token only when there is a
  session. For a visitor without one, the form carries an empty token and
  `data-bh-csrf-url`; its script gets a token from `core.csrf` when the form
  is sent. A browser without script sends no token the first time; the
  comment handler then says "Your session started just now. Please send your
  comment again", and the page it returns to carries a token.

## BH-DEC-11: an app in a symlinked folder failed validation

**Problem.** `DeclarationCheck::inside()` compared PHP's resolved path of a
loaded class with the unresolved `content/apps/{slug}`. Through a symlink
every class of the app looked like another app's, validation failed, and
an active app was switched off.

**Fix.** `inside()` keeps the plain prefix test and falls back to
comparing `realpath()` of both.

## BH-DEC-12: sign-in rules lived in the admin controller

**Problem.** The honeypot, lockout, security question, unlock code, blocked
account messages, two-step hand-off, remember-me cookie, password reset and
registration were private methods of `Admin\AuthController`. An app with its
own sign-in page (`site.login_url`) had to copy about 150 lines and keep
them in step.

**Fix.** New `App\Services\AuthFlowService` with the same rules, messages
and session keys, returning outcomes (`status` + `message` + details):
`form()`, `signIn()`, `completeSignIn()`, `signOut()`, `pendingTwoFactor()`,
`verifyTwoFactor()`, `resendTwoFactor()`, `requestUnlock()`,
`unlockPending()`, `verifyUnlock()`, `requestReset()`, `resetTokenValid()`,
`resetPassword()`, `register()`, `registrationRole()`, `sendWelcomeEmail()`,
`loginUrl()`, `resetUrl()`, `intendedUrl()`, `config()`, `maskEmail()`,
`ip()`. `Admin\AuthController` only renders them (936 → ~400 lines; its
public static helpers stay as wrappers). `AuthService::setCookie()` and
`setRememberCookie()` are public.

## BH-DEC-13: welcome and reset emails linked to `/admin/login`

**Problem.** The welcome email's button, and the pages after a reset request,
a reset and a sign-up, always pointed at `/admin/login`, even on a site
whose members sign in on an app's page.

**Fix.** They follow `site.login_url` (called with an empty `$returnTo`),
through `AuthFlowService::loginUrl()`; emails get the full address from
the configured site address, never the request's Host. The reset email's
link has a new filter, `site.reset_url` (`$path`, `$token`): a path on this
site that still contains the token, else core's
`/admin/reset-password/{token}`.

## BH-37: a stale APP_URL could be written into `.htaccess`

**Problem.** Found on a site moved from a cPanel temporary address: `.env`
still named the old address, and 1.4.0's `HtaccessService::upgrade()`
wrote that host into the literal redirect block, so every visitor was sent
to the temporary domain.

**Fix.**

- `buildBlock()` names the host only when the address check (Settings →
  Permalinks, `CanonicalOrigin::check()`) passed for exactly that host;
  otherwise the generic rules, which keep the host asked for.
- `upgrade()` verifies through the address the administrator is using.
- New `repairUnverified()`: a Basehim block naming an unconfirmed host is
  replaced with the generic rules (with a backup), on administrators'
  admin views and daily (`RedirectMaintenance`). Skipped when the server
  rules are left to the operator.
- Saving the site address checks it before applying the rules.

## Files

- `app/Services/AuthFlowService.php` (new)
- `app/Core/LazyCsrf.php` (new)
- `app/Http/Controllers/Admin/AuthController.php`
- `app/Http/Controllers/Admin/AppController.php`, `admin/views/apps/health.php`
- `app/Http/Controllers/Controller.php`
- `app/Http/Controllers/Web/CommentController.php`, `ContentTypeController.php`, `PostController.php`, `ResolveController.php`
- `app/Core/Session.php`, `app/Core/Router.php`, `app/Core/Ajax/InputSchema.php`
- `app/Core/Api/UsersApi.php`, `app/Core/Api/Resource.php`
- `app/Services/AuthService.php`, `PermissionBroker.php`, `PostService.php`, `SeoHeadService.php`
- `app/Services/AppHealth/DeclarationCheck.php`
- `app/Services/HtaccessService.php`, `app/Services/Redirects/RedirectMaintenance.php`, `app/Services/SettingsSaver.php`
- `bootstrap.php` (`bh_comment_form()`)
- `content/themes/default/templates/single.php`, `page.php`
- `docs/APP-AJAX.md`, `APP-API.md`, `APP-PERMISSIONS.md`, `CONTENT-TYPES.md`, `PUBLIC-ROUTES.md`, `THEME-DEVELOPMENT.md`
- `index.php` (version)

## Tests

- `tests/Unit/Release143Test.php`: version; theme templates; schema kinds;
  `middlewareChecks()`; `map` fields and `allow_unknown`; the controllers'
  lazy token; symlinked app folders; `AuthFlowService` surface;
  `users.sign_in`.
- `tests/Integration/Release143Test.php`: a Markdown post renders as HTML;
  Product JSON-LD; empty slugs; no cookie on posts, pages and posts with
  comments open; commenting without a session; `$csrf` still works;
  `users()->signIn()` and its refusals; `loginSession()` with an API row;
  core sign-in, lockout, reset and the app flow through `AuthFlowService`;
  `site.login_url` / `site.reset_url` in emails and redirects; the app
  report for route groups; BH-37's build and repair.
- `tests/Unit/Release141Test.php`: the proxy check reads
  `AuthFlowService::ip()`.
