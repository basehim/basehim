# Basehim 1.3.1

A patch on the 1.3 line: three bugs found while building a site whose main
content is an app content type (W3Frontend, `project`). One small migration
(`024_seo_setting_keys`); no schema changes.

## SEO settings seeded under keys nothing reads (BH-1)

### Problem

`001_initial_schema.sql` seeded two SEO settings that nothing in core reads:

| Seeded | Read by the SEO screen, `SeoHeadService` and `/sitemap.xml` |
|---|---|
| `seo.meta_title_separator = '\|'` | `seo.title_separator` (default `–`) |
| `seo.enable_sitemap = '1'` | `seo.generate_sitemap` (default on) |

On every install the titles used `–`, but the REST settings API and MCP
`get_settings` reported `meta_title_separator: "|"` and no `title_separator`
at all. An integration or AI assistant read the wrong separator, and setting
the key it was shown through MCP `update_settings` was refused (it isn't on
the screen). Saving the SEO screen
always worked; only the seeded rows were wrong. (`AiAccessService` already
fell back from `generate_sitemap` to `enable_sitemap`; the sitemap did not.)

### Fix

- The installer seeds `title_separator = '–'` and `generate_sitemap = '1'`,
  the values sites have always actually had.
- Migration `024_seo_setting_keys.sql`, for existing sites:
  - copies `meta_title_separator` to `title_separator` **only** when it isn't
    the seeded `|` (someone changed it through the API) and the real key was
    never saved. The untouched `|` never showed in a title, so copying it
    would have changed every title on the site;
  - copies `enable_sitemap` to `generate_sitemap` unless that is already set;
  - deletes both dead keys.

  Three statements, `INSERT IGNORE` on the `(setting_group, setting_key)`
  unique key, so a value saved on the screen is never overwritten and the
  migration is safe to run again.

## The posts list's links 404 for app content types (BH-2)

### Problem

`admin/views/posts/index.php` built every address as `/admin/{type}s`. App
types are served at `/admin/content/{type}` (`ContentController::basePath()`,
`PostTypeRegistry::adminUrl()`) since 1.2.94, and the controller's redirects
used the right base, but the list view didn't. For a type such as `project`
these all answered 404:

- **New project** (header and empty state), **All / Trash**;
- **Empty trash**, the classic list's bulk form, each row's Edit, Restore,
  Delete permanently and Move to trash;
- the Data Table's `bulkEndpoint` and `editBase`.

### Fix

- `PostController::index()` passes `area` (its `basePath()`) to the view;
  `ContentController` inherits it, so app types get `/admin/content/{type}`.
- The view builds every link from it (`$__area`, escaped once as
  `$__areaAttr`), falling back to the same rule as `posts/edit.php` when a
  view is rendered without it.
- The empty list says "Add your first {singular} to get started." for app
  types (it said "Write your first post" for every type).

## Terms sitemap: app taxonomies missing, wrong addresses, draft-only terms (BH-3)

### Problem

`SitemapController::termsFile()`:

- queried `tax.slug IN ('category', 'tag')`, so the terms of app taxonomies
  (W3Frontend's project categories at `/categories/…` and frameworks at
  `/framework/…`) were never in `/sitemap.xml`;
- built `/{taxonomy}/{slug}`, which is wrong for a taxonomy with its own
  `rewrite` prefix;
- filtered on `terms.count > 0`. `count` includes drafts, scheduled, private
  and trashed items, so a term whose only items were drafts was listed and its
  page was empty (and a term whose count was stale was left out).

### Fix

- `termTaxonomies()`: core's category and tag plus every taxonomy from
  `TaxonomyRegistry::all()` with a term address (`termUrl()` non-empty:
  public, with a prefix), as `slug => prefix`.
- `termsFile()` counts from content: terms joined to `post_term` and to
  published, not-deleted items of the public types the content files list
  (`typeSql('p.type')`), most-used first, each with `<lastmod>` from its
  newest item.
- The file's cache key includes the taxonomy list, so switching an app on or
  off changes it at once, without waiting for a save or `CACHE_TTL`.
- `typeSql()` takes an optional column name (default `type`, so the content
  files and their cache keys are unchanged).
- `docs/CONTENT-TYPES.md` says which taxonomies are listed. An app that added
  its own sitemap of term pages through `sitemap.index` can drop it.

## Files

| File | Change |
|---|---|
| `index.php` | `BASEHIM_VERSION` 1.3.1 |
| `database/migrations/001_initial_schema.sql` | seeds `title_separator`, `generate_sitemap` |
| `database/migrations/024_seo_setting_keys.sql` | new |
| `app/Http/Controllers/Admin/PostController.php` | `area` passed to the list |
| `admin/views/posts/index.php` | links from `area`; empty-state text |
| `app/Http/Controllers/Web/SitemapController.php` | terms file from the registry and published content |
| `docs/CONTENT-TYPES.md` | taxonomies in the sitemap |
| `tests/Unit/Release131Test.php`, `tests/Integration/Release131Test.php` | new |
| `tests/Unit/CommentModerationTest.php` | knows the list's `$__area` bulk endpoint |
| `tests/Unit/Release130Test.php` | accepts any 1.3.x version |
| `CHANGELOG.md`, `docs/changelog/*-1.3.1.md` | this release |

## Tests

`php tests/run.php` on MariaDB 10.11: 812 passed, 0 failed (1.3.0: 801).
The six integration tests in `Release131Test.php` fail on 1.3.0 and pass
here:

- a fresh install stores the keys that are read;
- 024 carries a changed separator and the sitemap switch, keeps a screen
  value, ignores the untouched seed, and runs twice safely;
- an app type's list links to `/admin/content/gig/…` and New, Edit and
  Trash answer 200; posts keep `/admin/posts`;
- the empty list names the type;
- the terms sitemap lists `/genres/{term}` for an app taxonomy with a
  `rewrite`, with `<lastmod>`; leaves out a draft-only term, a trashed-only
  term and a non-public taxonomy; lists a term whose `count` says 0 but has
  a published item; and the listed address answers 200;
- switching the app off drops its terms at once.
