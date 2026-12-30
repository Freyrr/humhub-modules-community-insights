# Community Insights for HumHub

A module for [HumHub](https://www.humhub.com) (1.19 or later) that gives the
administrators of a community its statistics, now and over time: users
online, active users, engagement, users, spaces (also space by space),
content, interactions, files, devices and browsers, with charts and
CSV/Excel export.

HumHub shows the platform as it is now and keeps no history. This module
records the figures every day, and on installation rebuilds the past from
the creation dates already in HumHub, so the charts start from the first
day of the platform.

![Overview](resources/screenshots/overview.png)

## Main features

- **Users online** every 5 to 60 minutes: signed-in users, users active in
  the last minutes and guests; last 24 hours, daily peak and average, and
  the average by weekday and hour.
- **Devices and browsers** of the signed-in users (computer, smartphone or
  tablet; browser or HumHub app; browser family; system), recorded once a day as categories
  only, without user agent or IP address; off until it is switched on in the
  settings.
- **Daily, weekly and monthly active users** and the *stickiness*, without
  counting anybody twice.
- **Engagement**: who writes, who only likes and who only reads. Concentration of
  the contributions, spaces alive, members back after an absence, cohorts
  by month of registration and their retention, when the community writes.
- **Signals** on the Overview: red, yellow and green readings of the last
  90 days, each with what to look at.
- **Statistics of each space**: activity of every space in the admin page,
  and a page in each space for its administrators (members, content,
  comments, likes, participants over time).
- **Spaces to follow**: silent, never used or losing activity, so that
  somebody can take care of them in time.
- **Interactions**: private messages, reported content and friendships,
  when their modules are installed; a module missing is explained, never
  an error.
- **Users, spaces, content and files** over time: totals and new ones, users
  by status, language and time zone, spaces by status and visibility, content of every type (also
  of modules installed later), comments and likes, files and storage by
  type.
- **History from the first day**, rebuilt on installation; rebuilt values
  are marked as such.
- **Answers to the content**: how much of it gets a comment or a like of
  another user, how fast, and which content is still without one.
- **New users**: how many write in their first 7 days.
- **Groups**: the groups of HumHub compared, and the figures of one of them.
- **Periods** of 30 and 90 days, 12 months, since the start, or the dates
  you choose.
- **Export** of a tab or of the statistics of a space to CSV or Excel, or of every
  tab to one Excel workbook with a guide; console commands for scheduled reports.
- **Privacy**: the figures are aggregated and nobody is listed by name; single
  posts are listed only to who can open them, and never exported; the few data per user the counts need (active days,
  devices) are deleted after some weeks.
- **Nothing to install** beyond the module: it uses the cron jobs, the queue
  and the database of HumHub, and draws its own accessible charts (keyboard,
  data tables, light and dark theme).
- English, Italian, German, French, Spanish, Portuguese and Chinese
  (simplified).

## Installation

Copy the module to `protected/modules/community-insights`, enable it in
*Administration → Modules* and make sure the cron job of HumHub runs every
minute. The figures are in *Administration → Community Insights*. Details
in [docs/INSTALLATION.md](docs/INSTALLATION.md).

## Documentation

- [docs/README.md](docs/README.md): why the module and its features
- [docs/INSTALLATION.md](docs/INSTALLATION.md): requirements, installing, disabling
- [docs/MANUAL.md](docs/MANUAL.md): tabs, charts, export, settings, console, the definition of every figure
- [docs/DEVELOPER.md](docs/DEVELOPER.md): how the figures are recorded and why, tests, development environment
- [docs/CHANGELOG.md](docs/CHANGELOG.md)

## Licence

AGPL-3.0-or-later, see [LICENSE](LICENSE).
