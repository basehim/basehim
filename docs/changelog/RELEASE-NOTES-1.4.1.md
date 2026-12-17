- **"Remember me" works on members' pages:** people who ticked "keep me
  signed in" now stay signed in on app pages that need an account (a
  member dashboard, say), not only in the admin. Before, they looked signed
  out on those pages until they opened the admin.
- **Back to the page after signing in:** someone sent to sign in from a
  members-only page comes back to that page afterwards, instead of landing
  on the admin dashboard. Apps with their own sign-in page can now receive
  these visitors.
- **Apps' styles and scripts load:** a stylesheet or script an app adds the
  usual way now reaches your pages. Before, some apps looked unstyled or
  had buttons that did nothing on the site.
- **Limits work behind a proxy:** if your site is behind a load balancer,
  reverse proxy or Cloudflare (with `TRUSTED_PROXIES` set), the limits on
  sign-in attempts, sign-ups, password resets and comment flooding now
  count each visitor separately. Before, all visitors shared one limit, so
  after a few password resets nobody else got their reset email for an hour.
- **For apps:** the user API can mark an email address as verified.

After updating: nothing to do.
