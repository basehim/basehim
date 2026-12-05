- **Apps' content types work from their list:** for content an app adds
  (like Projects or Events), the **New**, **Edit**, **Trash**, **Empty
  trash** and bulk actions on its list now open the right screens. They
  went to a "page not found" before.
- **Sitemap includes apps' categories:** term pages of every public
  taxonomy, including those apps add (project categories, frameworks…),
  are now in `/sitemap.xml` at their real addresses. A category or tag
  holding only drafts or trashed items is no longer listed, and each term
  shows when its newest item changed.
- **SEO settings match what's used:** the title separator and the sitemap
  switch are stored under the names the SEO screen and your pages use, so
  the settings API and AI assistants (MCP) see the real values. Titles
  don't change: if you changed the separator through the API, that choice
  is kept.

After updating: nothing to do. One small database update runs by itself.
If an app added its own sitemap of category pages, it can drop it.
