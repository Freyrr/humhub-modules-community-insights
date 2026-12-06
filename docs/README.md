# Community Insights

How a HumHub community grows and how it is used, for the people who run
it.

## Why this module

HumHub shows the state of the platform as it is now: the list of the users,
of the spaces, the queue, the logs. It keeps no history, and the users
online exist only as sessions that are overwritten at every request. An
administrator cannot answer simple questions: is the community growing?
How many people really use it every day? When are they online? Which
content and which files take the space?

## Features

- **Users online every few minutes** (5 to 60, configurable): users with a
  valid session, users active in the last minutes, guests. Last 24 hours,
  daily peak and average, and the average by weekday and hour.
- **Daily, weekly and monthly active users** and their ratio
  (*stickiness*), counted without counting anybody twice.
- **Engagement**: who writes, not only who reads. Authors per day, week
  and month, how concentrated the contributions are, spaces alive, members
  back after an absence, cohorts by month of registration and their
  retention, and when the
  community writes.
- **Signals** on the Overview: the figures of the last 90 days read as
  traffic lights (red, yellow, green), each with what to look at.
- **Users**: total, new users, by status (enabled, disabled, waiting for
  approval, deleted), accounts that never signed in.
- **Spaces**: total, new spaces, by status and visibility.
- **Content of every type** (posts, wiki pages, events, polls... also of
  modules installed later), new content, comments and likes.
- **Files by type** (images, videos, audio, PDF, Office documents, archives,
  text, other): number, storage used, uploads.
- **History from the first day**: on installation the days before are
  rebuilt from the creation dates kept by HumHub; rebuilt values are shown
  as such.
- **Periods**: last 30 and 90 days per day, last 12 months per week, since
  the start per month.
- **Export** of every tab to CSV or Excel, or of all tabs to one Excel
  workbook; console command for scheduled exports.
- **Charts without third-party libraries**, with tooltips, keyboard
  navigation, a data table next to each chart, colors checked for color
  vision deficiencies, light and dark theme.
- **Privacy by design**: only aggregated figures are stored and shown;
  nobody is listed by name.
- **Access for community managers**: the figures need the permission
  *See admin information*, the settings the permission *Manage modules*.
- Console commands for status, sample, daily run, rebuild and export.
- English, Italian, German, French, Spanish, Portuguese and Chinese (simplified).

See [INSTALLATION.md](INSTALLATION.md), [MANUAL.md](MANUAL.md),
[METRICS.md](METRICS.md) for the definition of every figure, and
[DESIGN.md](DESIGN.md) for how the module works.
