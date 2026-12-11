# Manual

## How it works

The module records three kinds of figures:

- **Users online**, counted every few minutes from the sessions of HumHub
  while the cron job of HumHub runs (`php yii cron/run`, every minute).
- **Devices and browsers** of the signed-in users, noted at their first
  request of the day (see [Devices and browsers](#devices-and-browsers)).
- **Daily figures** (totals and what was created), recorded once a day by
  the daily cron job of HumHub through its queue.

On installation it also rebuilds the history from the creation dates kept
by HumHub, so the charts go back to the start of the platform from the
first day (see [Rebuilt values](METRICS.md#rebuilt-values)).

The figures are in **Administration → Community Insights**. The page needs
the permission *See admin information*; the Settings tab and the rebuild of
the history need *Manage modules*. The figures of each space are also in
the space itself (see [Statistics of a space](#statistics-of-a-space)).

## Tabs

| Tab | What it shows |
|---|---|
| Overview | Users, active users, new content, users online: the main figures at a glance, and the signals (below). |
| Engagement | Who writes, not only who reads: authors per day/week/month, how concentrated the contributions are, spaces alive, members back after an absence, the cohorts by month of registration, and when the community writes. |
| Users | Total and new users, status, accounts that never signed in, daily/weekly/monthly active users and their ratio, users by language and by time zone. |
| Online | Last 24 hours (users online, active, guests), daily peak and average, average by weekday and hour, devices, browsers and systems (below). |
| Content | Content by type, new content by type, comments and likes. |
| Interactions | Private messages, reported content and friendships, when their modules are there (below). |
| Files | Number of files and storage used by type, uploads. |
| Spaces | Total and new spaces, status and visibility, and the activity of each space in the period (members, new members, content, comments, likes, authors); the name of a space opens its statistics. |
| Settings | The settings and the status of the module. |

Each tab starts with tiles of the current figures; the change shown under
a tile is the change in the selected period, against the change of the
period of the same length just before ("+12 in the period (+9 in the
previous one)").

### Signals

The Overview opens with the signals: a reading of the figures of the last
90 days as traffic lights. **Red**: something is wrong now (a week without
anything published, monthly active users at half of their best, the
community depending on a handful of authors, once it has at least 30). **Yellow**: a trend is
getting worse (declining active users, authors or registrations). **Green**:
something is going well (growth, members coming back, contributions
spreading over more authors). Every signal suggests what to look at or do;
a figure the module cannot read produces no signal instead of a guess.

The thresholds are calibrated on communities of a medium size. In a small
community — a few dozens of active users — normal oscillations can light a
red or a yellow (half of a small number is a small number): read the signals
there as hints to verify, not as verdicts.

### Engagement

The Engagement tab is about who writes, because a community lives of its
authors more than of its readers:

- **Authors** counts the users who created content, a comment or a like,
  per day, week and month — the same three measures as the active users,
  for the ones who contribute. The tile *Authors among the active* is
  their share of the monthly active users: how many of the people present
  take part instead of only reading. It never shows more than 100%: the
  authors are counted from what they created, the actives from the
  sessions, and content created without a web session (API, email,
  console) makes an author who never appears among the active, so the
  share could pass 100% and is capped.
- **Concentration** is the share of the content and comments of the last
  30 days written by the 10 most active authors. Above 70% the community
  depends on a few people, and the signals say so in red. The chart shows
  also the share on the content alone, without the comments: comparing the
  two tells whether the few are the ones who write or the ones who discuss.
- **Spaces alive** are the spaces with content in the last 30 days:
  many spaces and few alive ones mean dispersion, not size.
- **Users back after a month** counts the members active again after a
  silence of at least 30 days. The active days are kept for 62 days: a
  return after a longer absence looks like a first activity, so only
  absences between 30 and about 60 days are counted.
- The **cohorts** group the users by month of registration and show how
  many of each are still active in the last 30 days: whether who arrives
  stays, or the community fills a leaking bucket. Cohorts and reactivations
  are measured from the active days and build up from the installation;
  authors, concentration and spaces alive are rebuilt for the whole history.
- The **retention of the cohorts** is the classic triangle: a row per
  cohort, a column per month since the registration (+0 is the registration
  month itself), the share still active in the 30 days up to the end of
  that month. Read down a column, the rows tell whether the recent cohorts
  keep their members better than the old ones did at the same age. The
  empty cells are the months before the start of the recording or not ended
  yet: the activity of a day cannot be rebuilt.
- **When the community writes** is the heatmap of the content created per
  weekday and hour of the last 90 days: against the heatmap of the users
  online (when they read), it tells when to publish and animate.

### Interactions

Figures of other modules, each shown only when its module is there:

- **Private messages** (module *Mail* / Messenger): messages sent, new
  conversations, users who sent messages per day.
- **Reported content** (module *Reported Content*): new reports by reason
  and the reports still open. A report is deleted when an administrator
  handles it: before the recording only the reports still open can be
  counted.
- **Friendships** (friendship system of HumHub, *Administration → Settings
  → Users → Friendship*): friendships accepted per day.

A module not installed, not enabled, or enabled with data that cannot be
read never breaks the page, the daily run or the rebuild: the tab says
which figures are not recorded and why, nothing is recorded for them (not
even zeros), and the other figures go on as usual. A module enabled later
gets its history rebuilt by the next rebuild of the history.

### Devices and browsers

Two separate questions, two separate figures:

- **Device**: on what the platform is used — *computer*, *smartphone*,
  *tablet*.
- **Access**: how it is reached — with a *browser* or with the *HumHub
  app*. The app on a phone is a smartphone reached by the app; the app on a
  tablet is a tablet reached by the app. HumHub itself recognises the
  requests of its app, and the device is read from the built-in browser of
  the app as from any other browser.

The Online tab shows the signed-in users per day by device and by access,
and five tables of the last 30 days: users by device, by access, by device
and access together (how many reach each device with a browser and with
the app, and the share of the users of that device who used the app), by browser (Chrome, Edge, Firefox, Safari, Samsung Internet,
Opera; the built-in browser of the app is *HumHub app*) and by system
(Windows, macOS, iOS / iPadOS, Android, Linux, ChromeOS).

A user who used a phone and a computer counts in both, so the shares of
one table can add up to more than 100%: the question they answer is "how
many use a smartphone", not "which share of the visits". The tables stay
consistent with each other: a device has at least the users of its
busiest access and at most the sum of its two accesses (exactly the sum
when nobody used both on it), and the users of the browser *HumHub app*
are the users of the access *HumHub app*. What the module cannot recognise
(a rare browser, a script, no user agent) is shown as *Other or unknown*,
or *Unknown* for the device.

They are recorded from the installation on, they cannot be rebuilt: the
module notes them at the first request of each signed-in user on each day
(and again only if the browser changes), as the four categories above;
the user agent and the IP address are never stored. Guests are not counted
(they are mostly search engines and bots). The rows per user are deleted
after 35 days; the daily counts are kept. The recording can be switched
off in the settings: from then on nothing is noted, and the tab says so.

### Languages and time zones

The Users tab shows the enabled users by the language and the time zone
of their profile, read when the page opens. *Language of the platform* and
*Time zone of the platform* are the users who never chose one (they get the
defaults of *Administration → Settings*). A language HumHub no longer
offers is shown with its code and *(not available)*, a time zone PHP does
not know with *(unknown)*. The daily run also records both, for the export.

### Periods

| Period | One point per |
|---|---|
| Last 30 days | day |
| Last 90 days | day |
| Last 12 months | week (from Monday) |
| Since the start | month |

Totals use the last value of each week or month; flows (new users, new
content, uploads) the sum; peaks the highest value; averages the average.
Today is not shown in the charts of flows, as the day is not complete.
With weeks and months, the last one has not ended yet: in the charts of
flows, peaks and averages it is lighter (columns) or dotted (lines) and
marked *in progress*, as its values still grow.

Days and hours are those of the platform (*Administration → Settings →
General*), for every viewer: an administrator in another time zone sees
the peak "at 14:00" of the platform, not of their own clock.

### Charts

- Move the pointer over a chart, or focus it and use the arrow keys, to
  see the values of a day, week or month.
- **Show the data** under each chart opens the same figures as a table.
- Rebuilt values are drawn dashed (lines) or lighter (columns), and marked
  with `*` in the tables: the days before the module was installed and the
  days its daily run missed (see [Rebuilt values](METRICS.md#rebuilt-values)).
  Under the charts a small print always tells on which day the recording
  started: everything before that day is either rebuilt (marked) or absent —
  active and online users, returns after an absence and the cohorts cannot
  be rebuilt and exist only from that day on.
- **Active users** shows three different measures. *Daily*: users with a
  request on the day; per week or month, the average per day. *Weekly* and
  *monthly*: users with a request in the 7 and 30 days up to the last day
  of the point. A user is counted once per line, so the weekly line is
  always above the daily one; the closer they are, the more the same
  people come back every day. *Stickiness* (Users tab) is daily / monthly
  on the last day: how many of the monthly active users come back every
  day.
- **Guests** are sessions without a signed-in user: visitors, but also
  search engines and other bots, which can be most of them on a platform
  with public content.
- Charts with many types show the largest ones and group the rest in
  *Other*.

## Statistics of a space

Each space has its own statistics: **menu of the space (gear icon) →
Statistics**. They show the members now, the new members, the content,
comments and likes and the authors of the period, with the same periods
and charts as the module page. They are read at the moment from the
tables of HumHub: deleted content and the members who left are not
counted. The line of the members is therefore called *Current members, by
the day they joined*: it is not the history of the members, it counts the
members of today from the day each one joined, so it never goes down,
even for a space that lost members; HumHub does not keep who left and
when.

By default the owner and the administrators of the space see them; the
other roles can be allowed in *Space settings → Security → Permissions*
(*See the statistics of the space*). Users with the permission *See admin
information* see them for every space. Only aggregated figures are shown.

## Export

**Export** at the top right of every tab:

- *This tab, CSV*: one file with a column per series, separator set in
  the settings (comma, or semicolon for Excel in Italian, German, French,
  Spanish and Portuguese). UTF-8 with BOM, so Excel shows accents. The
  headers are in the language of the user; the ones that contain the
  separator or quotes are enclosed in double quotes, as CSV files do.
- *This tab, Excel*: one workbook with the series, the tables, the last
  24 hours and the weekly pattern (Online tab) as separate sheets.
- *All tabs, Excel*: one workbook with a *Guide* sheet first (what every
  tab contains, how the figures are recorded and how to read the columns),
  then every tab and a *Notes* sheet that explains the figures.

Each row is a day, week or month of the selected period. The last two
columns explain the row also in a CSV file, which has no notes: *Rebuilt*
is 1 when the row contains rebuilt values, *In progress* is 1 for a week or
month that has not ended. Sizes are in bytes (the header says so), dates
and times are those of the platform. Nobody is listed by name.

## Settings

| Setting | Default | Notes |
|---|---|---|
| Count the users online every | 10 minutes | 5, 10, 15, 30 or 60 minutes. The cron job must run every minute. |
| A user is active with a request in the last | 5 minutes | Users online have a session that has not expired; active users made a request in the last minutes. |
| Keep the samples of the users online for | 90 days | 7 to 730 days. Used for the last 24 hours and the weekly pattern; daily peak and average are kept for good. |
| Separator of the CSV export | Comma | Comma or semicolon. |
| Record the devices and browsers of the signed-in users | On | Off: nothing more is noted; what was recorded stays until its cleanup. |

The **Status** table shows since when the module records, the last sample
of the users online, the last daily run, when the history was rebuilt and
the session timeout of HumHub.

**Rebuild the history** deletes the rebuilt values and rebuilds them with
the queue of HumHub, in the next minutes. Use it after importing users or
content. The values measured by the module are never replaced, and a
rebuild repeated on the same data gives the same values. While a rebuild
waits in the queue or runs, the button is disabled and the Status table
says so; a request that comes anyway (another administrator, the console)
is not queued twice: one waiting will read the data as they are when it
starts, one running starts over once at its end, so that data imported in
the meantime is included. A rebuild that fails is shown as a warning, with
the error in the log of HumHub.

## Data kept and cleanup

The daily run deletes what is no longer needed; nothing has to be done by
hand.

| Table | What | Kept | Size |
|---|---|---|---|
| `community_insights_sample` | One row per sample of the users online | *Keep the samples* setting (90 days, 7 to 730) | 144 rows a day every 10 minutes: under 1 MB at 90 days |
| `community_insights_active_day` | Who was active on each day (user and day only) | 62 days | Active users per day × 62: about 3 million rows (some hundred MB) with 50,000 users a day |
| `community_insights_device_day` | Device, access, browser and system of each user on each day (categories only) | 35 days | About one row per active user a day, a few more for those with two devices: about 2 million rows (some hundred MB) with 50,000 users a day |
| `community_insights_daily` | The figures of every day | For good | Some dozens of rows a day, plus two per month of registrations for the cohorts: some hundred MB in ten years at most |

A shorter retention of the samples applies at the next daily run. The
daily figures are never deleted: they are the history the module exists
for, and the measured ones (users online, active users, statuses) cannot
be rebuilt.

## Advanced options

Set in the configuration of HumHub (`protected/config/common.php`):

```php
'modules' => [
    'community-insights' => [
        'activeDayRetentionDays' => 62,
        'deviceDayRetentionDays' => 35,
        'spaceRankingCacheSeconds' => 300,
        'catchUpDays' => 31,
        'maxChartSeries' => 6,
    ],
],
```

- `activeDayRetentionDays`: days who was active is kept. The monthly active
  users need 30 days; days filled late by the daily run need up to
  `catchUpDays` more (weekly and monthly active users are left out of a day
  whose days are no longer kept). A shorter value keeps less personal data
  (31 at least for the monthly active users of yesterday).
- `deviceDayRetentionDays`: days the devices of each user are kept. The
  tables of the last 30 days need 30; the daily counts are kept anyway.
- `spaceRankingCacheSeconds`: seconds the activity by space of the
  Spaces tab is kept in the cache of HumHub (it reads comments and likes,
  whose dates have no index in HumHub: on large platforms it takes time).
  0 reads it at every page.
- `catchUpDays`: days the daily run goes back to fill days it missed.
- `maxChartSeries`: content types shown one by one in the charts; the
  others are grouped in *Other*.

## Warnings

The page shows a warning when:

- HumHub keeps its sessions outside the database (e.g. Redis): users
  online and active users cannot be counted; the other figures are fine.
- No sample of the users online was taken in the last intervals: the cron
  job of HumHub does not run every minute.
- The daily figures were not recorded for more than 48 hours: the cron
  jobs or the queue worker of HumHub do not run.
- The history is waiting to be rebuilt or is being rebuilt (information),
  or its last rebuild failed.

The tabs also show notes, never errors, when a part of them cannot be
shown: a module of the Interactions tab missing or disabled, the devices
switched off or not readable. The rest of the page works as usual.

## Console

```
php yii community-insights/status
php yii community-insights/sample
php yii community-insights/snapshot
php yii community-insights/backfill [--replace=1]
php yii community-insights/export --tab=all --range=1y --format=xlsx --output=/path/file.xlsx
```

- `status`: since when the module records, interval, last sample, last
  daily run, rebuild of the history, and the users online now.
- `sample`: takes a sample of the users online now.
- `snapshot`: runs what the daily cron job runs.
- `backfill`: rebuilds the history; `--replace=1` deletes the rebuilt
  values first.
- `export`: `--tab` is a tab or `all`; `--range` is `30d`, `90d`, `1y` or
  `all`; `--format` is `csv` or `xlsx`. Useful for scheduled reports.

## Limits

- Users online are counted from the sessions of HumHub: a user stays
  online until the session expires (the session timeout of HumHub, shown
  in the Status table), even after closing the page. *Active users* is
  the closer figure to "using the platform now".
- Rebuilt values miss what was deleted in the meantime and cannot include
  status, visibility, active users, users online and devices.
- Devices are recognised from the user agent sent by the browser: a
  browser can pretend to be another one, and a computer in "desktop mode"
  on a tablet counts as a computer.
- Days the daily run missed (cron jobs or queue stopped) are filled at
  the next run, up to 31 days back: what was created is counted from what
  still exists and marked as rebuilt; active users and users online are
  filled only if the cron job ran for at least a quarter of each day.
- Files are counted from the table of HumHub (`file`), including files of
  content in the trash; the storage is the size
  recorded by HumHub, not the space on disk (variants and thumbnails are
  not included).
