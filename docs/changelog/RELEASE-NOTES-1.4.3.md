- **Faster, cacheable pages:** reading a post, page or shop item no longer
  starts a session for visitors who aren't signed in, so page caches can
  serve them. Comments still work: the form gets its security token when
  it's sent.
- **Markdown posts:** the default theme now shows Markdown posts formatted,
  not as raw tags.
- **Safer site moves:** if your site's address setting still names an old
  or temporary address, Basehim no longer writes it into `.htaccess`, and
  repairs rules that already send visitors there.
- **Post addresses:** saving a post with an empty address field keeps its
  address instead of changing it to `/n-a`.
- **Search results for products and events:** their structured data now
  has a name and leaves out article-only details.
- **For apps with their own sign-in page:** sign-in rules are now a shared
  service, apps can sign members in (new "Sign people in" permission, never
  for administrators), and welcome and password-reset emails link to the
  site's own sign-in page.
- **Apps report:** routes protected by API keys or sign-in are no longer
  shown as "Public". Apps in symlinked folders pass validation.

After updating: nothing to do.
