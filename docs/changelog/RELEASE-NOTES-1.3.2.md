- **One address for your site:** if you chose "with www" or "without www"
  on Settings → Permalinks, Basehim now checks that address reaches your
  site, then sends every other address that reaches it there with a
  permanent redirect. That covers the extra addresses a hosting panel adds
  for an addon domain (like `example.com.yourhost.com`), the server's IP,
  and every host when something removed the rules from `.htaccess`. The
  admin is never redirected, so you can always sign in to change it.
- **Search engines see the right address:** canonical tags, the sitemap,
  feeds and `llms.txt` use your chosen address once it is checked, instead
  of whichever address a visitor or crawler used. A canonical no longer
  ends in a slash when the page was opened with one.
- **Old short links are permanent:** a `/{slug}` address that forwards to a
  post now says the move is permanent (301), so search engines keep the
  post's address instead of the short one. Previews still forward
  temporarily.
- **Warnings when rules go missing:** Settings → Permalinks and System →
  Health now say when the redirect rules in `.htaccess` are missing or no
  longer match your choice (hosting panels sometimes rewrite the file), and
  whether the address check passed.

After updating: open Settings → Permalinks and click **Save** once. That
writes the rules back into `.htaccess` if they were lost, and checks your
address so the new redirect switches on. If you chose "Leave it alone",
nothing changes.
