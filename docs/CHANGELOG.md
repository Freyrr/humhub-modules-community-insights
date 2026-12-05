Changelog
=========

1.0.1 (December 5, 2026)
------------------------
- *Authors among the active* (Engagement tab) never shows more than 100%: authors who write without a web session (API, email, console) are not among the active users.
- Documentation: the table of the engagement metrics in METRICS.md was split by a paragraph.

1.0.0 (December 4, 2026)
------------------------
First version.

- **Users online** every 5 to 60 minutes from the sessions of HumHub: users with a valid session, users active in the last minutes, guests. Last 24 hours, daily peak and average, average by weekday and hour.
- **Active users** per day, week and month, counted without counting anybody twice, and their ratio (stickiness).
- **Daily figures** of users (by status, never signed in), spaces (by status and visibility), content of every type, comments, likes and files by type (number and storage), recorded by the daily cron job of HumHub.
- **History from the first day**: the days before the installation, and days without measured values, are rebuilt from the creation dates kept by HumHub and marked as rebuilt; measured values are never replaced. Rebuild from the settings or the console.
- **Engagement**: authors per day, week and month, concentration of the contributions in the top 10 authors, spaces alive, members back after an absence, cohorts by month of registration and a heatmap of when the community writes. Authors, concentration and spaces alive are rebuilt for the history too.
- **Signals** on the Overview: the figures of the last 90 days as traffic lights (red, yellow, green), each with what to look at.
- **Tabs** Overview, Engagement, Users, Online, Content, Files, Spaces with tiles, charts and tables; periods of 30 and 90 days, 12 months and since the start; each tile compares the change in the period with the period before.
- **Charts** drawn by the module in SVG, with tooltips, keyboard navigation, a data table under each chart, light and dark theme.
- **Export** of a tab to CSV or Excel, or of all tabs to one Excel workbook; CSV separator configurable.
- **Warnings** when sessions are not in the database, when the cron jobs or the queue do not run, and while the history is rebuilt.
- **Permissions**: figures with *See admin information*, settings with *Manage modules*.
- Console commands (`community-insights/status`, `sample`, `snapshot`, `backfill`, `export`).
- Tables created with the collation of HumHub; only aggregated figures are stored and shown.
- Translations: English, Italian, German, French, Spanish, Portuguese and Chinese (simplified).
