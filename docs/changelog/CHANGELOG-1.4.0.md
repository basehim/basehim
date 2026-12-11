# Basehim 1.4.0

A new minor line: **the redirect engine**. Any address that ever served
content answers either the page itself or exactly one redirect to it. Core
is the framework; the screens are an app's:

- **in core:** the engine that answers requests, a rules table with checks
  on every save, old addresses recorded by itself when content is renamed,
  moved or trashed, server rules that send every variant to the final
  address in one hop, and the API and hooks apps build on;
- **in the Redirect Manager app** (a separate download): the screen for
  rules, old addresses, a 404 list, import and export, the server rules
  and the options, plus the AI tools.

Core also gains two things any app can use: its own **Data Tables**
(`api()->tables()`), and the API key's owner in an app's MCP tool calls.

Also in this release: five smaller fixes (BH-4 to BH-8) and the updater's
zip-wrapper detection (BH-26).

This is a **full release** (a complete tree). It installs over any 1.3.x
site. Migrations 025, 026 and 028 run by themselves (there is no 027).

The design is in "Basehim Redirect System — Design"; the reference is
[docs/REDIRECTS.md](../REDIRECTS.md).

## The request pipeline

`Router::dispatch()` now runs, for public GET/HEAD requests:

1. `CanonicalHost::handle()` (from 1.3.2). Its 301 now carries the
   normalized path (`RedirectEngine::normalizeUri()`), so a wrong host plus
   a trailing slash is one hop. With `redirects.other_hosts = allow`, only
   the www/bare form of the site's own name is redirected.
2. `RedirectEngine::beforeRoute()`:
   - a 301 for a trailing slash (`trailing_slash = remove`), `//` and
     `/index.php/…`. The raw `REQUEST_URI` is read by hand, because
     `parse_url('//x')` takes `x` as a host and the request was served as
     the home page;
   - a rule saved over a live page (`forced`), found through a cached set
     of hashes that is normally empty.
3. In the route loop, for core content routes only
   (`Router::isContentRoute()`: content routes, and the Web Post, Page,
   Taxonomy, ContentType and Resolve controllers): `/About` → `/about`
   (`lowercase`). An app's routes and core's fixed routes keep their case.
4. Before a 404, both when nothing matched and when a matched route answered
   404 (core's `/{slug}` catch-all), `RedirectEngine::onMiss()` checks:
   - the rules: exact by `source_hash`, then the cached prefix/regex list;
   - old addresses;
   - then `route.miss` as before;
   - then the 404, and the action `route.not_found` (`$path, $request,
     $info`: query, user agent, referrer, host) for an app that keeps a
     list. Core stores nothing.

Exempt everywhere: `/admin`, the AJAX gateway, `/api`, `/mcp`, `/oauth`,
`/.well-known`, `/csp-report`, `/uploads`, `/content`, `/storage`,
`/install.php`.

410 and 451 answers use the theme's 404 template (`Web\GoneController`). 302
and 307 send `Cache-Control: no-store`. Every redirect Basehim sends carries
`X-Redirect-By: Basehim`.

New: `Router::routeFor($path)` and `Router::isContentRoute($route)`.

## Rules: `{redirects}` (migration 025)

`App\Services\Redirects\RedirectService` is the one service behind
`api()->redirects()`, whoever calls it (a manager app's screen, an import,
an app's own rules, an AI tool). `save()` runs these checks:

- **Loop:** the target is followed through the exact rules for up to 10
  hops.
- **Chain:** a target that redirects again is collapsed to its final
  address, and rules that pointed at the new source are re-pointed.
- **Live content:** an exact source that resolves to published content, the
  home page or a fixed route (via `routeFor()`) is refused without
  `force`.
- **Reserved sources:** `/admin`, `/ajax`, `/mcp`, `/api`, `/oauth`,
  `/install.php`, `/storage`, `/.well-known/acme-challenge`, `/csp-report`.
- **Regex:** must compile, start with `^`, and not match every probe path.
- **Open redirect:** an absolute target's host must be the canonical host
  (either form) or in `redirects.allowed_hosts`, checked again at request
  time. `$n` captures are URL-encoded per segment.
- **Duplicates:** one row per `sha1(match|normalized key)`. A second save
  edits it.

Matching ignores case and a trailing slash (`UrlNormalizer::key()`).
`query_mode` is `pass` (default: the request's query is appended), `ignore`
or `exact`. `post:ID` and `term:ID` targets follow the item.

An app's rules (`owner`) match only while the app runs, and are deleted by
`AppService::uninstall()`. Expired rules (`expires_at`) stop matching.

Hits go into a cache buffer, written at most every 60 s and by the new core
task `redirect-hits`.

`save()` takes `$dryRun`, so an import can show what would happen first.
The settings (`redirects` group: trailing slash, lowercase, other hosts,
removed content, server rules, allowed hosts) keep core's defaults until an
app changes them with `saveSettings()`.

## Old addresses: `{url_history}` (migration 026)

`UrlHistory::register()` is hooked in at boot, before apps:

- `post.before_update` remembers a published item's URL, and
  `post.updated` records it when the URL changed (reason `slug`, or `type`).
- `post.deleted` records a published item's URL (reason `trash`).
- `term.updated` now passes the term before the change as a second
  argument (`TaxonomyService::updateTerm()`), and its old URL is recorded.

Rows store the object, not the new path, so renames never chain.
`resolve()` gives:

- a 301 to the item's current URL;
- for a trashed or deleted item, the `deleted_content` choice: `404` (no
  answer), `410`, or `parent` (its primary category, or the type's
  archive);
- no answer for an unpublished item, or when the item is at that very
  address.

Drafts never create history.

`RedirectMaintenance::prefixes()` compares content type and taxonomy
prefixes with the last ones seen. A change adds one prefix rule (kind
`type`).

## Server rules

`HtaccessService::buildBlock()` writes the canonical host literally (from
`CanonicalOrigin::compute()`):

- one rule for "any other host";
- one for plain HTTP (proxy-aware);
- both to `scheme://host%{REQUEST_URI}` with `[R=301,L,NE]`;
- an ACME exception first.

`other_hosts = allow` limits the host rule to the www/bare forms. Without a
public APP_URL host, the generic rules are kept (now with the ACME
exception too).

New methods:

- `upgrade()`: rewrites the block once after the update (from
  `RedirectMaintenance::onAdminView()`, which runs on an administrator's
  admin page view), only in `auto` mode. It records
  `redirects.server_upgrade`.
- `strandedRules()`: redirect lines below the front controller.
- `moveToEarly()`: moves them into `# BEGIN Basehim early rules`, after
  the canonical block, with a backup, an atomic write and a probe.
- `nginxRules()`.

`probe()` treats a redirect loop (curl error 47) as a failure, so the backup
is restored.

`CanonicalUrlService` (unused, and writing the same block) is deleted. The
updater doesn't remove files, so on existing sites it stays as an unused
file.

The daily core task `redirect-check` records the drift state
(`redirects.last_drift`) and logs a warning when the block is missing,
different or left over.

## Settings

Core adds no Settings section. **Permalinks keeps the site address** (with
or without www, always HTTPS) as in 1.3.2, with the address check and the
drift notes; its warning about changing the structure now says the old
addresses keep working. Saving the structure alone (MCP `update_settings`)
leaves the address as it is. When a redirect app sets server rules to
"show" or "off", Permalinks says so and doesn't write `.htaccess`.

## APIs

- **App API:** `$this->api()->redirects()` (`Core\Api\RedirectsApi`):
  - an app's own rules (`redirects.write`, medium): `add`, `gone`,
    `update`, `delete`, `removeOwned`, `forObject` (history for an
    importer);
  - reading (`redirects.read`, low): `find`, `all`, `paginate`, `history`,
    `settings`; `canonical` and `test` need nothing;
  - managing the whole site (`redirects.manage`, high, new): `save` (any
    rule, `force`, `$dryRun`), `remove`, `enable`, `oldAddresses`,
    `oldAddress`, `forgetOldAddress`, `saveSettings`, `server`,
    `reapplyServerRules`, `moveStrandedRules`. Rules saved this way are the
    site's unless `owner` is the app's slug, so they outlive the app.
- **API key scopes** `redirects:read` / `redirects:write` (also offered to
  MCP OAuth), for a redirect app's MCP tools. Core has no REST endpoints or
  MCP tools for redirects.
- **Hooks:**
  - filter `redirect.resolve`;
  - actions `redirect.served`, `url.changed` and `route.not_found`;
  - `term.updated` gains `$existing`;
  - `seo.jsonld.type` (below).

## For apps: their own Data Tables, and MCP tools that know the caller

- `$this->api()->tables()` (`Core\Api\TablesApi`): `register($name, $def)`
  and `render($name, $vars)`. The key is `app.{slug}.{name}`; the
  capability defaults to `access_app:{slug}`; the provider may be an object
  (`TableDefinition::providerObject()`); column HTML is sanitized; no Quick
  Edit. `TableRegistry::registerForApp()` does the checks, and `register()`
  refuses `app.*` keys for core. See DATA-TABLE.md, *An app's own table*.
- `mcp.call.{tool}` filters get the API key's owner as a third argument,
  so an app's tool can check a capability. The `mcp.tools` / `mcp.call`
  pair is now documented (APP-DEVELOPMENT.md, *AI tools (MCP)*).

## BH-4: At a glance counts app content types

Each app type the user can edit gets a tile like Posts: published and
drafts, a 30-day trend, and a 12-week chart. `weeklyTrend()` takes
`type:{slug}`.

## BH-5: `terms.published_count` (migration 028)

`terms.count` still counts every attached item, which is what the admin's
In use / Not used filter means. The new `published_count` counts published
items that aren't in the trash, and the migration fills it.

`PostRepository::recountTerms()` keeps both counts up to date. It is now
also called when a post's status changes, and on trash, restore and
scheduled publish. `releaseTermCounts()` lowers both. MCP
`list_taxonomies` returns both counts.

## BH-6, BH-7: JSON-LD type and breadcrumbs for app items

`registerPostType()` takes:

- `schema`: one of `PostTypeRegistry::SCHEMA_TYPES` (default `Article`), or
  `none`;
- `breadcrumb`: a taxonomy key, `false`, or `['archive' => bool,
  'taxonomy' => key]`.

An app item's article node uses that type, with filter `seo.jsonld.type`
(`$type, $post, $ctx`). `articleSection` is the item's term in the
breadcrumb taxonomy. Breadcrumbs are Home › the type's archive › that term ›
the item. Posts keep `BlogPosting` and Home › category › post.

## BH-8: settings APIs list every field

`SettingsSaver::screenValues($tab)` reads a Settings screen's form as it
renders: inputs, checked boxes and radios, selected options, textareas, but
no passwords or list fields.

- MCP `get_settings` adds the screen's never-saved fields with the value
  the screen shows, and lists them in `not_yet_saved`.
- REST `GET /api/v1/settings` fills each group the same way.

## BH-26: updater zip wrapper

`UpdateService::releaseRoot()` finds `index.php` at the root or in exactly
one wrapper folder, looking at every entry. `isJunkEntry()` skips
`__MACOSX/`, `.DS_Store`, `Thumbs.db` and `desktop.ini`. Extraction and
backup skip junk, and with a wrapper only take entries inside it. Until now,
`getNameIndex(0)` refused a zip whose first entry was `__MACOSX/`.

## Files

New:

- `app/Services/Redirects/` (UrlNormalizer, RedirectService, UrlHistory,
  RedirectEngine, RedirectMaintenance)
- `app/Core/Api/RedirectsApi.php`, `app/Core/Api/TablesApi.php`
- `app/Http/Controllers/Web/GoneController.php`
- migrations 025, 026, 028
- `docs/REDIRECTS.md`

Changed:

- `Router`, `Application` (hooks, core tasks), `CanonicalHost`
- `TableRegistry`, `TableDefinition`, `TableService`,
  `admin/views/partials/datatable.php` (app tables)
- `HtaccessService`, `SettingsSaver`, `SettingController`, `PostService`,
  `PostRepository`, `TaxonomyService`, `AppService`, `PostTypeRegistry`,
  `SeoHeadService`
- `CoreDashboardWidgets`, `UpdateService`, `McpController`, Api
  `SettingController`
- `PermissionBroker`, `ApiKeyService`, `McpOAuthService`, `Resource`,
  `AppApi`
- `admin/views/settings/permalinks.php`
- `admin/assets/css/tailwind.min.css` (rebuilt; a superset of 1.3.2's)
- `install.php` (table list)
- `docs/{APP-API,APP-PERMISSIONS,APP-DEVELOPMENT,CONTENT-TYPES,DATA-TABLE}.md`
- the test fixture app (an app table, a `route.not_found` listener)

Deleted: `app/Services/CanonicalUrlService.php`.

## Tests

`tests/Unit/Release140Test.php` covers:

- the normalizer;
- the updater's release root;
- type `schema` and `breadcrumb`;
- the version and files.

`tests/Integration/Release140Test.php` covers:

- slash, `//` and `/index.php` normalization, and lowercase;
- a page renamed three times (one hop each, query kept);
- a draft's slug never remembered;
- a renamed post and category;
- the trash answering 404, 410 or parent, then restore;
- exact, prefix, regex and 410 rules with hits;
- live-page refusal and force;
- loop, chain, reserved, catch-all regex, open redirect and duplicates;
- app-owned rules;
- `route.not_found` reaching an app, and no 404 table in core;
- test-a-URL layers;
- no Settings → Redirects; Permalinks keeps and saves the site address;
- an app's own Data Table (rows, filter, sanitized cells, rendered, gated);
- `api()->redirects()`: own rules, and `redirects.manage`;
- no redirect REST or MCP in core;
- the literal `.htaccess` block (`.com.pk`, allow, https-only, nginx);
- stranded rules;
- the one-hop host and slash redirect;
- BH-4 to BH-8.

The 1.3.0–1.3.2 version tests accept later versions.

## Upgrade notes

- **What runs by itself:** migrations 025, 026 and 028 run on update. On
  the first admin page view after updating, Basehim rewrites the
  `.htaccess` block (when it is writable, with a backup and a check) and
  records the type prefixes.
- **No behaviour changes until something is renamed, except two
  redirects:** `/page/` and capital letters in a content address now
  redirect. The Redirect Manager app's Options switch either off.
- **Redirect Manager:** install it for the screen (rules, old addresses,
  404s, import from Redirection, Rank Math and WordPress Migrator, export,
  server rules, options) and the AI tools. Without it everything above
  still works; rules made in it keep working if it is removed.
- **Themes** that show term counts to visitors should read
  `published_count`.
