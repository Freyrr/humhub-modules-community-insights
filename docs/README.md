# Community Insights

How a HumHub community grows and how it is used, for the people who run
it.

## Why this module

HumHub shows the state of the platform as it is now: the list of the users,
of the spaces, the queue, the logs. It keeps no history, and the users
online exist only as sessions that are overwritten at every request. An
administrator cannot answer simple questions: is the community growing?
How many people really use it every day? When are they online? Which
content and which files take the space? Which spaces are alive? Do the
members use a phone or a computer?

## Features

- **Users online every few minutes** (5 to 60, configurable): users with a
  valid session, users active in the last minutes, guests. Last 24 hours,
  daily peak and average, and the average by weekday and hour.
- **Devices and browsers**: the signed-in users per day by device
  (computer, smartphone, tablet) and by access (browser or HumHub app),
  the two together, and the browsers and systems, over time and in the last
  30 days.
  Off until it is switched on in the settings; recorded once a day per user
  as categories only (no user agent, no IP address), kept per user for 35
  days.
- **Daily, weekly and monthly active users** and their ratio
  (*stickiness*), counted without counting anybody twice.
- **Engagement**: who writes, who only likes and who only reads. Participants
  per day, week and month, how concentrated the contributions are, spaces alive, members
  back after an absence, cohorts by month of registration and their
  retention, and when the
  community writes.
- **Signals** on the Overview: the figures of the last 90 days read as
  traffic lights (red, yellow, green), each with what to look at.
- **Statistics of each space**: the activity of every space on the
  Spaces tab, and in each space a page for its administrators (members,
  new members, content, comments, likes and participants over time), with its
  own permission.
- **Spaces to follow**: the spaces silent for 30 days, never used, or with
  half of the activity of the month before, the ones that lost most first.
- **Interactions**: private messages (module Mail), reported content
  (module Reported Content) and friendships, when they are there; a module
  missing or disabled is explained on the tab and never breaks anything.
- **Users**: total, new users, by status (enabled, disabled, waiting for
  approval, deleted), accounts that never signed in, by language and by
  time zone.
- **Spaces**: total, new spaces, by status and visibility.
- **Content of every type** (posts, wiki pages, events, polls... also of
  modules installed later), new content, comments and likes.
- **Files by type** (images, videos, audio, PDF, Office documents, archives,
  text, other): number, storage used, uploads.
- **History from the first day**: on installation the days before are
  rebuilt from the creation dates kept by HumHub; rebuilt values are shown
  as such.
- **Answers to the content**: how much content gets a comment or a like of
  another user within 7 days, how long the first one takes, and the lists of
  the content without answers and with most answers, to act on.
- **New users**: how many write within 7 days of the registration.
- **Groups**: the groups of HumHub compared, and the figures of one of them.
- **Periods**: last 30 and 90 days per day, last 12 months per week, since
  the start per month, or the dates you choose.
- **Export** of every tab to CSV or Excel, or of all tabs to one Excel
  workbook, and of the statistics of a space; console command for scheduled exports.
- **Charts without third-party libraries**, with tooltips, keyboard
  navigation, a data table next to each chart, colors checked for color
  vision deficiencies, light and dark theme.
- **Privacy by design**: the figures are aggregated and nobody is listed by
  name; single posts are listed only to who can open them, and never exported. The per-user rows needed to count without
  counting anybody twice (active days, devices) are deleted after some
  weeks; no IP address and no user agent is stored.
- **Access for community managers**: the figures need the permission
  *See admin information*, the settings the permission *Manage modules* too.
- Console commands for status, sample, daily run, rebuild and export.
- English, Italian, German, French, Spanish, Portuguese and Chinese (simplified).

See `INSTALLATION.md`, `MANUAL.md` (also for
the definition of every figure) and `DEVELOPER.md` for how
the module works.
