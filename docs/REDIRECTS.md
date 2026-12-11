# Redirects

Basehim 1.4.0 has one redirect engine in core. Its single rule: **any
address that ever served content on the site answers either the page
itself (200, naming itself canonical) or exactly one redirect to it.**

Core is the framework, with no redirect screen of its own:

- it answers requests (the layers below), with sensible fixed defaults;
- it remembers the old addresses of renamed, moved and trashed content by
  itself, so a rename never breaks a link, with nothing to set up;
- it stores rules, checks every save, and writes the `.htaccess` rules
  for the site address chosen in **Settings → Permalinks**;
- it exposes all of that to apps through `$this->api()->redirects()` and
  hooks.

Managing rules by hand, a 404 list, import and export, the server-rules
screen and AI tools are an app's job: the **Redirect Manager** app does
them, and any app can do the same through the API. Every caller goes
through one service (`App\Services\Redirects\RedirectService`), so the
same checks apply everywhere.

## How a request is answered

A public GET or HEAD passes these layers in order. The first one that has an
answer gives it.

| # | Layer | Answers | Where |
|---|---|---|---|
| 1 | Server rules | wrong host, plain HTTP: one 301 | `.htaccess` block (or nginx), written by `HtaccessService` |
| 2 | Canonical host | wrong host (when the server rules are missing or ignored): one 301, path normalized in the same hop | `CanonicalHost` (1.3.2) |
| 3 | Normalizer | trailing slash, `//`, `/index.php/…`: one 301 | `RedirectEngine::beforeRoute()`, `UrlNormalizer` |
| — | Forced rules | a rule saved over a live page on purpose | `RedirectService::matchForced()` (a cached set; usually empty) |
| 4 | Router | the page, or capital letters in a content address (`/About` → `/about`) | `Router`, `RedirectEngine::lowercase()` |
| 5 | Rules | a `{redirects}` row: exact, prefix or regex | `RedirectService::match()` |
| 6 | Old addresses | a `{url_history}` row: one 301 to where the item lives now, or 410 | `UrlHistory::resolve()` |
| 7 | `route.miss` | an app's own handling of a missing URL (unchanged) | `Router::offerMiss()` |
| — | 404 | the theme's 404; then the `route.not_found` action, for an app that keeps a list | `RedirectEngine::notFound()` |

Layers 5 to 7 run only when the request would otherwise be a 404. A page
view that finds its page costs nothing extra. A rule can never hide a live
page unless someone saved it with **Redirect anyway** (`force`).

None of these layers ever touches `/admin`, the AJAX gateway, `/api`, `/mcp`,
`/oauth`, `/.well-known`, `/uploads`, `/content` or `/storage`.

## Settings (group `redirects`)

Core has no screen for these; it uses the defaults until an app changes
them (`api()->redirects()->saveSettings()`, permission `redirects.manage`).

| Key | Default | |
|---|---|---|
| `trailing_slash` | `remove` | `remove`: `/page/` → `/page`. `ignore`: both are served |
| `lowercase` | `1` | `/About` → `/about` on core content routes only (posts, pages, terms, app items). An app's own routes keep their case |
| `other_hosts` | `redirect` | `allow`: serve other domains as they are, and redirect only the www/bare form of the site's own name |
| `deleted_content` | `404` | What a trashed or deleted item's address answers: `404`, `410`, or `parent` (a 301 to its category or archive) |
| `server_rules` | `auto` | `auto`: write `.htaccess`. `manual`: show the rules to paste. `off`: PHP only |
| `allowed_hosts` | `''` | Other sites an absolute target may name, one per line |

The site address (with or without `www`, and always HTTPS) is stored as
`permalinks.canonical_host` and `permalinks.force_https` and chosen on
**Settings → Permalinks**, as before.

## Rules (`{redirects}`)

| Field | |
|---|---|
| `source` | A path (`/old-page`, optionally with `?query`), `/old/*` for a prefix, or `^/p/(\d+)$` for a regex |
| `match_type` | `exact`, `prefix` or `regex` |
| `target` | A path, an absolute URL (this site, or an allowed host), `post:ID` or `term:ID` (follows the item through renames). Empty for 410 and 451 |
| `status` | 301, 302, 307, 308, 410, 451 |
| `query_mode` | `pass` (append the request's query to the target), `ignore`, `exact` (the query is part of the source) |
| `source_kind` | `manual`, `slug`, `structure`, `term`, `type`, `import`, `app` |
| `owner` | The app slug for an app's rules. They match only while the app runs, and are deleted when it is uninstalled. Rules a person makes in a manager app are the site's (no owner) and stay when the app is removed |
| `forced` | Saved over a live page on purpose |
| `expires_at` | Optional end date (UTC) |
| `hits`, `last_hit_at` | Counted in a cache buffer and written every minute or so (scheduled task `core:redirect-hits`) |

Matching ignores letter case and a trailing slash. An exact match is one
indexed lookup on `source_hash`. Prefix and regex rules are read from one
cached list, longest prefix first, then regexes.

With a prefix rule, the rest of the path is appended to the target:
`/old/*` → `/new` sends `/old/a/b` to `/new/a/b`. Use `$1` to place it
somewhere else. In a regex target, `$1` and so on are the regex's captures.
Each captured path segment is URL-encoded, so a capture can't change the
target's host.

### Checked when saved

These checks apply to every caller (an app's screen, an import, an app's
own rules, an AI tool):

- **Loop:** following the target through the rules must not come back to
  the source.
- **Chain:** a target that redirects again is replaced by its final
  address, and rules that pointed at the new source are re-pointed. A
  visitor always gets one hop.
- **Live page:** an exact source that serves published content (or a fixed
  route, such as `/search` or an app's page) is refused unless `force` is
  set.
- **Reserved:** `/admin`, `/ajax`, `/api`, `/mcp`, `/oauth`, `/install.php`,
  `/storage`, `/.well-known/acme-challenge` and `/csp-report` can't be
  sources.
- **Regex:** it must compile, start with `^`, and not match every address.
- **Open redirect:** an absolute target must be this site, or a host in
  `allowed_hosts`.
- **Duplicates:** one row per normalized source. Saving it again edits that
  row.

## Old addresses (`{url_history}`)

Core fills this table itself; nobody has to add a rule. A row is added when:

| Event | The old address recorded |
|---|---|
| A published item's slug changes (post, page, app item) | its URL before the save |
| A published item moves to another type | its URL under the old type |
| A published item goes to the trash | its URL, so `deleted_content` can answer it |
| A term's slug changes | `/{prefix}/{old-slug}` |
| An importer calls `api()->redirects()->forObject()` | the old site's address |

Drafts never create history, so an unpublished slug is never revealed. A row
stores the object, not the new path. The current address is worked out when
the old one is requested, so an item renamed three times still reaches its
latest address in one hop.

When an app changes a content type's or taxonomy's URL prefix, Basehim adds
**one** prefix rule from the old prefix to the new one. The change is noticed
the first time an administrator opens the admin after it.

A permalink structure change needs nothing here: core already resolves the
old shapes (`/posts/x`, `/{cat}/x`, `/x`) and sends one 301 to the current
one.

## 404s

Core keeps no list of 404s. After a public GET answers 404, it fires the
action `route.not_found` (`$path, $request, $info`, with `$info` =
`query`, `user_agent`, `referrer`, `host`), only when something listens.
The Redirect Manager app keeps its own list from it; an analytics app could
do the same.

## Server rules

`HtaccessService` writes one marked block at the top of `.htaccess`:

```apache
# BEGIN Basehim canonical URL
<IfModule mod_rewrite.c>
    RewriteEngine On
    RewriteRule ^\.well-known/acme-challenge/ - [L]
    RewriteCond %{HTTP_HOST} !^www\.example\.com$ [NC]
    RewriteRule ^ https://www.example.com%{REQUEST_URI} [R=301,L,NE]
    RewriteCond %{HTTPS} !=on
    RewriteCond %{HTTP:X-Forwarded-Proto} !=https
    RewriteCond %{HTTP:X-Forwarded-SSL} !=on
    RewriteRule ^ https://www.example.com%{REQUEST_URI} [R=301,L,NE]
</IfModule>
# END Basehim canonical URL
```

The canonical host is written in literally, from APP_URL and the www
choice. That way cPanel aliases, the server's IP and two-part names
(`example.com.pk`) are all covered, and every variant is one hop. A site
without a public APP_URL (a local copy) gets the older rules, which read
the host instead.

Every write is atomic (a temporary file, then a rename) and keeps a backup.
Afterwards the site is fetched; if it answers 5xx, loops or doesn't answer,
the backup is restored.

- **After updating to 1.4.0:** the first time an administrator opens the
  admin, the block is rewritten once in the new form (only in `auto` mode,
  and only if the file is writable). Lines outside the markers are never
  touched.
- **Drift:** Settings → Permalinks, System → Health and the daily task
  `core:redirect-check` report a block that is missing, different or left
  over. Basehim never rewrites the file by itself: saving Permalinks (or an
  app's **Re-apply**) does. Meanwhile, layer 2 gives the same redirect in
  PHP.
- **Rules that never run:** `HtaccessService::strandedRules()` finds
  redirect lines below the front controller (`RewriteRule … index.php
  [L]`), such as those cPanel's Domains → Redirects appends;
  `moveToEarly()` puts them in a `# BEGIN Basehim early rules` block above
  it, with the same backup and check. Apps reach both through
  `api()->redirects()->server()` and `moveStrandedRules()`.
- **nginx:** `HtaccessService::nginxRules()` gives the equivalent rules for
  a `server { }` block.

## For apps

### An app's own rules

Declare `redirects.write` (and `redirects.read` to list).

```php
$r = $this->api()->redirects();
$r->add('/old-shop/*', '/products', ['match' => 'prefix', 'note' => 'Shop moved']);
$r->add('/promo', '/sale', ['status' => 302, 'expires_at' => '2027-01-31 23:59:59']);
$r->gone('/discontinued-item');                // 410
$r->forObject('post', 123, '/legacy/123');     // remembered like a rename
$r->delete($id);                               // this app's rules only
$r->removeOwned();                             // every rule this app added
$url = $r->canonical('/Projects/?utm=x');      // "https://www.example.com/projects?utm=x"
$r->test('/old-shop/mug');                     // hops and layers, nothing fetched
$r->settings();                                // the settings above
```

`add()` returns `['ok', 'id', 'errors', 'warnings']`. A second `add()` for
the same source edits the app's rule. A source that belongs to someone else
(another app, or a person's rule) is refused.

### Managing the whole site (`redirects.manage`)

A redirect manager app declares `redirects.manage` (high: the operator sees
it when approving the app) and looks after every rule:

```php
$r->save(['source' => '/old', 'target' => '/new', 'status' => 301], $id = null, $userId);
$r->save(['source' => '/live-page', 'target' => '/other', 'force' => true]);   // over a live page
$r->remove($id);
$r->enable([$id1, $id2], false);               // switch off
$r->paginate(['search' => 'shop', 'status' => 301], $page, 50);
$r->oldAddresses($page, 50, $search);          // what core recorded, with current_url
$r->oldAddress($id);  $r->forgetOldAddress($id);
$r->saveSettings(['trailing_slash' => 'ignore', 'deleted_content' => '410']);
$r->server();                                  // .htaccess state, block, drift, nginx, stranded lines
$r->reapplyServerRules();  $r->moveStrandedRules();
```

`save()` runs every check above and returns them with the saved `rule`; with
`$dryRun = true` it saves nothing (an import's preview). Rules it saves
belong to the site unless `owner` is the app's own slug, so they keep
working after the app is removed.

### Hooks

- filter `redirect.resolve` (`$answer, $path, $request`): change a match, or
  return null to veto it.
- action `redirect.served` (`$answer, $path`): runs after a redirect is sent.
- action `url.changed` (`$oldPath, $objectType, $objectId, $reason`): runs
  when core records an old address.
- action `route.not_found` (`$path, $request, $info`): after a public GET
  answered 404 (see *404s*).
- filter `route.miss`: works as before; it runs after rules and old
  addresses.

### A screen of your own

`$this->api()->tables()` (1.4.0) gives an app core's Data Tables for its own
rows, so a redirect screen looks and works like Posts or Comments. See
docs/DATA-TABLE.md, *An app's own table*. AI tools come from the
`mcp.tools` filter (APP-DEVELOPMENT.md); use the API key scopes
`redirects:read` and `redirects:write` as their `_scope`.
