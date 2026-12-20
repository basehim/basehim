- **Faster pages on sites with a cron job:** when your host runs Basehim's
  scheduled tasks from a cron job, visitors' page requests no longer run
  them too. A slow task now never ties up a web worker or a database
  connection. If the cron job stops, the site goes back to running tasks
  after page views by itself within three minutes, so nothing is missed.
- **Tasks on time:** a cron run now gets through all the tasks that are due,
  not only the first five, so tasks set to run every minute really do.
- **New option:** Admin → System → "Run tasks only from cron", for sites that
  never want tasks run during page requests. The screen also shows whether
  the cron or page views are running your tasks.

After updating: nothing to do.
