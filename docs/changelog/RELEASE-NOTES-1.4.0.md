- **Renamed pages keep their links:** when you change the address of a
  published page, post, app item or category, the old address sends visitors
  and search engines to the new one, even after several renames. There's
  nothing to set up.
- **One address for your site, one step:** with the with-or-without-`www`
  and HTTPS choice in Settings → Permalinks, every other address (the bare
  or `www` form, `http://`, a hosting alias, the server's IP, a `.com.pk` or
  `.co.uk` name) now goes straight to yours in one redirect.
- **Tidy addresses:** `/page/` and `/About` go to `/page` and `/about`, so
  search engines see one address per page.
- **Removed content stays tidy:** a trashed page's address answers "not
  found" as before, and restoring the page brings its address back.
- **Redirect Manager app (new, separate):** install it to manage redirects
  yourself: add and test rules, mark removed pages as gone, see the 404s
  visitors hit and fix them, import from the Redirection or Rank Math
  WordPress plugins or the WordPress Migrator app, export, and check the
  server rules. AI assistants can use it too. Core stays light: without
  the app, everything above still works.
- **Your apps' content on the dashboard:** At a glance now counts an app's
  content (projects, events…), not only posts and pages.
- **Better search results markup:** an app's items can describe what they
  are (a software project, an event, a recipe…) instead of always "blog
  post". Their breadcrumbs show the section and category (Home › Projects ›
  Laravel › item).
- **Honest category counts:** a category or tag now also has a count of only
  what visitors can open, leaving out drafts and the trash. Themes and the
  APIs can show it.
- **All settings visible to integrations:** the settings API and AI
  assistants now see every setting on a screen, including ones you've never
  changed (with their default value).
- **Updates from a zip made on a Mac:** the hidden `__MACOSX` folder no
  longer makes a release look invalid.
- **For app developers:** apps can show their own lists with Basehim's
  tables (search, filters, bulk actions, phone cards), manage the site's
  redirects through the API, hear about 404s, and check who is calling
  their AI tools.

After updating: open the admin once. Basehim then updates its redirect rules
in `.htaccess` to the new one-step form, keeping a backup. Three small
database updates run by themselves. Nothing else to do; install Redirect
Manager if you want the redirects screen.
