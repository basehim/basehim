# Basehim 1.4.4

A patch on the 1.4 line: BH-DEC-15. Content an app keeps in its own tables,
and content types registered with `registerPostType()`, are counted by the
dashboard next to posts, and apps can read every kind of content one way.
No database changes.

## BH-DEC-15: app content was invisible to the dashboard

**Problem.** The dashboard read `{posts}` for `type = 'post'` and nothing
else, with one exception:

- **At a glance** had counted registered types since 1.4.0 (BH-4).
- **Recent posts** and **Publishing activity** queried `type = 'post'` only, so
  a site whose main content is an app's type (projects, events) showed none
  of it there.
- Apps that keep their content in their **own tables** (UbuntuHub's app
  listings and Codehimblog's software carry releases, files and compatibility
  a post row can't hold) had no way at all to report it to core. A site that
  publishes 150 listings looked empty: no tile, no recent items, an empty
  publishing chart.

Apps that report on the site's content, such as an analytics app, had the
same gap: they could only query `{posts}`.

**Fix.**

- **Content sources.** New `App\Services\Content\ContentSources` registry, used
  by apps as `$this->api()->contentSources()->register($name, $def)` from
  `boot()`.
  - The definition: `label`, `singular`, `icon`, `admin_url`, `prefix` (the
    public path the content lives under), and `capability` (default
    `access_app:{slug}`).
  - Callables: `counts(?string $since)` is required; `published($from, $to)`,
    `recent($limit, $status)` and `resolve($path)` are optional.
  - Registration is per request, like post types. It is taken back when an
    app's `boot()` fails (`AppService::rollback()`).
  - A callable that throws counts as no data, and the error goes to the
    owning app's log.
- **One reader.** New `App\Services\Content\ContentStats`, with keys `post`,
  `type:{slug}` and `source:{id}`, and the methods `kinds()`, `counts()`,
  `published()`, `recent()` and `resolve()`.
  - Whatever shape a source answers in, its answer is cleaned up: numeric
    counts, valid UTC times, titles without markup, and only admin or site
    paths as links.
  - `kinds()` takes a capability check, so the dashboard honours per-user
    grants and denies (`WidgetContext::user()` drops them).
- **For apps.** `api()->contentSources()` also reads all kinds:
  `kinds()`, `counts()`, `published()`, `recent()`, `resolve()`. Reading
  needs `posts.read`; registering needs nothing. No method was added to the
  `App` base class.
- **At a glance:** a tile per app source the user may see: total, "N
  published · N drafts", the 30-day trend pill and the 12-week line.
- **Recent posts:** new setting **Include** (*Posts and other content*, the
  default, or *Posts only*).
  - Lists posts, registered types and app sources together, newest first.
  - Each item is labelled with its kind ("Project · by Ann", "Linux app").
- **Publishing activity:** the same setting.
  - One series per kind, posts first.
  - Kinds with nothing in the period are left out.
  - Past three series (the chart's limit), the rest are summed as "Other
    content".
- **Posts-only sites are unchanged.** Both cards take the old query, with the
  same output, when posts are the only kind the user can see.

**Files**

- `app/Services/Content/ContentSources.php`, `ContentStats.php` (new)
- `app/Core/Api/ContentSourcesApi.php` (new), `AppApi.php`, `Resource.php`
- `app/Services/Dashboard/CoreDashboardWidgets.php`
- `app/Services/AppService.php`
- `docs/CONTENT-TYPES.md`, `APP-API.md`, `DASHBOARD-WIDGETS.md`
- `index.php` (version)

## Tests

- `tests/Unit/Release144Test.php`: version; registration defaults and
  refusals; a throwing source; counts, publish times, recent items and
  resolve in every accepted shape; kinds by capability; Publishing activity's
  series and "Other content"; the source tile's weekly line; the API and its
  permissions; the posts-only path.
- `tests/Integration/Release144Test.php`: through a real request and an
  installed app:
  - a posts-only site gets the same cards as before;
  - an app source on At a glance, Recent posts and Publishing activity, plus
    *Posts only* and `resolve()`;
  - a registered type on Recent posts and Publishing activity;
  - an editor without app access doesn't see the app's content.
