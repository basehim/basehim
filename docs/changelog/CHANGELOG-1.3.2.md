# Basehim 1.3.2

A patch on the 1.3 line: the preferred address (Settings → Permalinks,
"with www" / "without www") is enforced in PHP as well as in `.htaccess`,
and public URLs are built from it rather than from the request's `Host`.
Found on two production sites where Google indexed both `example.com` and
`www.example.com`, and a cPanel addon-domain alias
(`example.com.account.com`) served a full copy of the site. No database
changes; no `.htaccess` changes (the updater never writes `.htaccess`).

The full design, of which this is the first step, is in "Redirect
management for Basehim" (1.4.0 adds the redirects table, the admin screen
and the server-rule writer).

## Why the `.htaccess` rules were not enough (BH-20, BH-21, BH-24)

### Problem

The block written by `HtaccessService` covers the `www` and bare forms of
a one-dot name, only while it is in the file, and only where Apache or
LiteSpeed reads it. On real sites:

- **Canonical tags followed `Host`.** `SeoHeadService::origin()`,
  `FeedBuilder`, `AiAccessService` (llms.txt, robots.txt) and the sitemap
  all built absolute URLs from `HTTP_HOST`. Any host that reached PHP was
  told it was canonical, so a page served on the wrong host declared the
  wrong host canonical. On a site launched before its redirect was set,
  Google indexed both forms and kept them.
- **Alias hosts were never redirected.** A cPanel addon domain is also
  reachable as `example.com.account.com`. The block's condition only
  matches the bare or `www` form of APP_URL's name, and a two-part suffix
  (`example.com.pk`) wasn't recognised at all.
- **The block could vanish.** cPanel's "Redirects" and "Force HTTPS"
  screens rewrite `.htaccess`; on one site the Basehim block was gone and
  the screen still said "with www". Rules a panel appends after Basehim's
  front-controller rule (`[L]`) never run.

### Fix

- **`App\Services\CanonicalOrigin`** (new): the site's canonical origin
  from APP_URL and the two Permalinks settings (`compute()`, pure and
  unit-tested). "With www" adds `www.` only to a registrable name (two
  labels, or three under a known two-part suffix such as `com.pk`,
  `co.uk`); a subdomain keeps its host. No origin for a port, an IP, a
  local name (`localhost`, `.test`, `.local`…) or nonsense.
  `forPublicUrls()` returns it once verified, otherwise the request's
  origin as before.
- **`App\Services\CanonicalHost`** (new), called from `Router::dispatch()`
  before routing. A GET or HEAD whose host isn't the canonical host gets
  one 301 to the same path and query on the canonical origin
  (`X-Redirect-By: Basehim`), only when **all** hold:
  - "with www" or "without www" is chosen;
  - the canonical origin was **verified**: `verify()` fetched
    `{origin}/?__bh_host_check={token}` with no redirects followed, and
    this install answered with the token's hash stored and the host it saw.
    A wrong APP_URL, a proxy rewriting `Host`, a certificate that doesn't
    cover the name, or a redirect elsewhere fails the check, and nothing is
    enforced. The result is stored in `permalinks.canonical_check` and
    counts only for the host it checked;
  - the path is not `/admin`, the AJAX gateway, `/api`, `/mcp`, `/oauth`,
    `/.well-known` or `/csp-report` (an administrator can always reach the
    admin from any host);
  - the request host isn't a local development name.
- Verification runs when Permalinks is saved (`SettingsSaver`), and on an
  administrator's admin page view when nothing was checked yet, the host
  changed, or a failure is a day old (`verifyIfDue()`). Never on a
  visitor's request.
- **Plain HTTP on the canonical host stays with `.htaccess`.**
  `Request::serverIsSecure()` trusts an https APP_URL for that host so it
  can never loop behind a CDN that hides the scheme, so PHP cannot tell
  the two apart.
- `SeoHeadService::origin()`, `FeedBuilder`, `AiAccessService::origin()`
  and `SitemapController::origin()` use `CanonicalOrigin::forPublicUrls()`.

## Canonical of a URL opened with a trailing slash (BH-27)

`/projects/` declared `https://…/projects/` canonical while the page's
address is `/projects`. `SeoHeadService::currentUrl()` drops the slash.

## `/{slug}` forwarded to posts with a 302 (BH-28)

`ResolveController` sent a page-style address that matched a post to the
post with a temporary redirect, so search engines kept the short address.
Both forwards are 301 now; previews stay 302.

## `.htaccess` drift is visible (BH-24)

- `HtaccessService::drift($pref, $https)`: `in_sync`, `missing` (rules
  wanted, no block), `different`, `stale` (a block but none wanted),
  `none`, `no_file`.
- Settings → Permalinks shows the address check (passed, failed with the
  reason, or "only the `.htaccess` rules apply" with why) and a warning
  when the block is missing, different or stale. "Show the rules currently
  in use" was the block the choice *would* write, so it is now "Show the
  rules for this choice". The choices are described against APP_URL's
  host, not whichever alias the admin was opened on.
- Saving Permalinks with a failed check says so (warning notice).
- System → Health has a **Preferred address** check: pass when verified
  and in sync; warning when none is chosen, the check failed, the rules
  are missing or out of date, or it hasn't been checked yet.

## Files

- New: `app/Services/CanonicalOrigin.php`, `app/Services/CanonicalHost.php`
- `app/Core/Router.php`
- `app/Services/SeoHeadService.php`, `FeedBuilder.php`,
  `AiAccessService.php`, `HtaccessService.php`, `SettingsSaver.php`,
  `SystemInfoService.php`
- `app/Http/Controllers/Web/SitemapController.php`,
  `Web/ResolveController.php`, `Admin/SettingController.php`
- `admin/views/settings/permalinks.php`
- `index.php`, `CHANGELOG.md`, this file and the release notes

## Tests

- `tests/Unit/Release132Test.php`: `compute()` for www/root/none, two-part
  suffixes, subdomains, scheme, and no origin for ports, IPs and local
  names; `isRegistrable()`, `isLocal()`; the router hook; 301 forwards.
- `tests/Integration/Release132Test.php` (APP_URL pointed at
  `http://example.com` for the test): any other host, an alias, the bare
  name and an IP get one 301 to the same path; the admin, the API, POSTs
  and localhost are not redirected; nothing is redirected before
  verification, with a check for another host, or with "leave it alone";
  canonical tags, the sitemap and robots.txt use the preferred origin;
  the probe answers only a current token, reports the host it saw, and is
  `no-store`; `verify()` on a local APP_URL stores `off`; Permalinks and
  Health show the state.
- `tests/Unit/Release131Test.php` accepts any 1.3.x patch version.

## Upgrade notes

No migration. Nothing is enforced until the address is checked, which
happens the first time an administrator opens the admin after updating,
or when Permalinks is saved. Saving Permalinks also rewrites a lost
`.htaccess` block.
