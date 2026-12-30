# Manual

## How it works

The module records three kinds of figures:

- **Users online**, counted every few minutes from the sessions of HumHub
  while the cron job of HumHub runs (`php yii cron/run`, every minute).
- **Devices and browsers** of the signed-in users, only when switched on in
  the settings: noted at their first request of the day (see *Devices and browsers*).
- **Daily figures** (totals and what was created), recorded once a day by
  the daily cron job of HumHub through its queue.

On installation it also rebuilds the history from the creation dates kept
by HumHub, so the charts go back to the start of the platform from the
first day (see *Rebuilt values*).

The figures are in **Administration → Community Insights**. The page needs
the permission *See admin information*; the Settings tab and the rebuild of
the history need *Manage modules* too. The figures of each space are also in
the space itself (see *Statistics of a space*).

## Tabs

| Tab | What it shows |
|---|---|
| Overview | Users, active users, new content, users online: the main figures at a glance, and the signals (below). |
| Engagement | Who writes, who only likes and who only reads: participants per day/week/month, how concentrated the contributions are, spaces alive, members back after an absence, the cohorts by month of registration, and when the community writes. |
| Users | Total and new users, status, accounts that never signed in, daily/weekly/monthly active users and their ratio, what the new users do in their first days, users by language and by time zone, now and over time. |
| Groups | The groups of HumHub compared, and the figures of the members of one of them (see *Groups*). |
| Online | Last 24 hours (users online, active, guests), daily peak and average, peak of the guests, average by weekday and hour, devices, browsers and systems (below). |
| Content | Content by type, new content by type, comments and likes (new and in total), how much content gets an answer and how fast (below), the content without answers and the one with most answers. |
| Interactions | Private messages, reported content and friendships, when their modules are there (below). |
| Files | Number of files and storage used by type, uploads. |
| Spaces | Total and new spaces, status and visibility, and the activity of each space in the period (members, new members, content, comments, likes, participants), for the spaces the viewer can see; the spaces to follow (see *Spaces to follow*); the name of a space opens its statistics. |
| Settings | The settings and the status of the module. |

Each tab starts with tiles of the current figures; the change shown under
a tile is the change in the selected period, from the end of the day before
it to yesterday (today is not complete, and the *new* figures leave it out
too), against the change of the period of the same length just before
("+12 in the period (+9 in the previous one)"). The *new* figures have the
same comparison: "Last 30 days (9 in the previous one)". A total recorded for the
first time within the period changes from that first value: what was there
before is unknown. The change can still differ a little from the *new*
figures: it is what remains after the deletions, and the days recorded by
versions before 1.0.4 have the total at the hour of the daily cron job of
HumHub (18:00 by default) instead of the end of the day.

A day is counted shortly after midnight, by the first run of the cron jobs
from 00:05, through the queue of HumHub. If that run fails, the daily cron job
of HumHub (18:00 by default) counts it. Until then yesterday is a gap in the charts and is left out of the tiles,
and a note at the top says up to which day the figures are counted. What is
read from the tables of HumHub when the page opens (*who writes and who only
likes*, *new users who write*, the Groups tab, the statistics of a space)
goes up to yesterday at once, so it can be a day ahead of the other figures.

When the cron jobs did not run for most of a day, its active users are
unknown. *Monthly active users* is then the last value known, with its day
under it; *Writers among the active* does the same for at most 7 days.

*Enabled users* are the accounts that can sign in; the total under it counts
also the disabled ones and the ones waiting for approval. *Active now* are
the users with a request in the last minutes, *online now* the ones whose
session has not ended, who may have left hours ago. A percentage of fewer
than 5 users or content items is not shown: the counts are.

### Signals

The Overview opens with the signals: a reading of the figures of the last
90 days as traffic lights. **Red**: something is wrong now (a week without
anything published, monthly active users at half of their best, the
community depending on a handful of authors, once it has at least 30). **Yellow**: a trend is
getting worse (declining active users, participants or registrations). **Green**:
something is going well (growth, members coming back, contributions
spreading over more authors; one or two users are not enough). Every signal suggests what to look at or do;
a figure the module cannot read produces no signal instead of a guess.

The thresholds are calibrated on communities of a medium size. In a small
community — a few dozens of active users — normal oscillations can light a
red or a yellow (half of a small number is a small number): read the signals
there as hints to verify, not as verdicts.

### Engagement

The Engagement tab is about who writes, because a community lives of its
authors more than of its readers:

- **Users who write** are the ones who created content or a comment in the
  last 30 days; under the tile, how many more only gave likes. The chart
  *Who writes and who only likes* shows both over time, each user once per
  day, week or month. The tile *Writers among the active* is the share of
  the monthly active users who write. It never shows more than 100%: the
  writers are counted from what they created, the actives from the
  sessions, and content created without a web session (API, email,
  console) makes a writer who never appears among the active, so the
  share could pass 100% and is capped.
- **Participants** counts the users who created content, a comment or a
  like, per day, week and month — the same three measures as the active
  users, for the ones who take part (*Authors* until version 1.0.4).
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
  participants, concentration and spaces alive are rebuilt for the whole
  history. A month with fewer than 5 registrations has no percentage.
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

### New users

The tile *New users who write* (Users tab) is the share of the users
registered in the period who wrote content or a comment within 7 days. The
chart shows also who only gave likes and who did nothing. Only enabled
accounts count, and each one after its 7 days have passed.

### Groups

The Groups tab reads the groups of HumHub (*Administration → Users →
Groups*). The table compares them: enabled members, active users, users who
write, content, comments and likes of the period. The button *Group* shows
the tiles and the charts of the members of one group; the periods and the
export keep it.

- The members are the ones of now, also for the past: HumHub does not keep
  who was in a group before. A user of two groups counts in both.
- Everything is read when the tab opens, since the figures recorded every
  day do not know the groups. The active users are there for the days kept
  (62 by default).
- A group with fewer than 5 enabled members is not shown: its figures would
  tell what single persons do.

### Content without answers, content with most answers

Two lists at the end of the Content tab, at most 10 rows each, for the
content published in the period: the one nobody but its author commented or
liked yet, the most recent first, and the one with most comments and likes
of other users until now. The title opens the content. Each viewer gets only
the content they can open in HumHub (nothing of the private spaces they are
not a member of), the author is not shown, and the lists
are not in the exports.

### Interactions

Figures of other modules, each shown only when its module is there:

- **Private messages** (module *Mail* / Messenger): messages sent, new
  conversations, users who sent messages per day. Who joins or leaves a
  conversation is not counted as a message.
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

**The recording is off until it is switched on** in the Settings tab; until
then nothing is noted, and the tab says so. The figures start on the day it
is switched on, they cannot be rebuilt: the module notes them at the first request of each signed-in user on each day
(and again only if the browser changes), as the four categories above;
the user agent and the IP address are never stored. Guests are not counted
(they are mostly search engines and bots). The rows per user are deleted
after 35 days; the daily counts are kept. The recording can be switched
off again at any time.

### Languages and time zones

The Users tab shows the enabled users by the language and the time zone
of their profile, read when the page opens. *Language of the platform* and
*Time zone of the platform* are the users who never chose one (they get the
defaults of *Administration → Settings*). A language HumHub no longer
offers is shown with its code and *(not available)*, a time zone PHP does
not know with *(unknown)*. The export has the same tables, as of the
moment of the export. The daily run also records both every day: the two
charts show them over time, from the first day recorded (they cannot be
rebuilt).

### Answers to the content

Who writes and gets no answer tends to stop. The Content tab shows:

- **Content with an answer**: the share of the content published in the
  period that got a comment, or a like, of a user who is not its author
  within 7 days.
- **Time to the first answer**: the median, so half of the answers came
  earlier. An average would be moved by a few late ones.
- **Answers to the content**: the content of each day, week or month with
  comments, with likes only, and without any answer.

Content is counted once its 7 days have passed, otherwise the most recent
would always look ignored: the last 8 days are empty. A week or a
month appears when all its content can be counted, so with those periods
the columns can add up to less than the content behind the share. A like
on a comment is not an answer to the content. The figures are read when the
tab opens from what exists then: deleted content, comments and likes are not
counted. They exist also for the days before the module was installed.

### Periods

| Period | One point per |
|---|---|
| Last 30 days | day |
| Last 90 days | day |
| Last 12 months | week (from Monday, whole weeks: it starts on the Monday of the week 364 days ago) |
| Since the start | month |
| Custom period | day up to 92 days, week up to two years, month beyond |

**Custom period** takes the first and the last day, both included: an
event, a campaign, a quarter. The other tabs and the export keep it. Dates
the other way round are put in order, an end after today becomes today,
dates that do not exist show the last 30 days with a note. With weeks and
months the first and the last point can be shorter, because the period
starts and ends on the days chosen. With today only, the *new* figures are
empty: a day is counted when it has ended.

In a period of the past the totals are the ones of its last day, and the
change under them compares it with as many days before. What is read now
does not depend on the period: users online, last 24 hours, weekly pattern,
devices, browsers and systems of the last 30 days, languages and time zones
of the tables, retention of the cohorts, members of the spaces, spaces to
follow.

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
  days its daily run missed (see *Rebuilt values*).
  Under the charts a small print always tells on which day the recording
  started: everything before that day is either rebuilt (marked) or absent —
  active and online users, returns after an absence and the cohorts cannot
  be rebuilt and exist only from that day on.
- **Active users** shows three different measures. *Daily*: users with a
  request on the day; per week or month, the average per day. *Weekly* and
  *monthly*: users with a request in the 7 and 30 days up to the last day
  of the point. A user is counted once per line, so the weekly line is
  always above the daily one; the closer they are, the more the same
  people come back every day. *Stickiness* (Users tab) is daily / monthly,
  as the average of the last 30 days of the period: how many of the
  monthly active users come on an average day. A single day would say more
  of its weekday than of the community.
- **Guests** are sessions without a signed-in user: visitors, but also
  search engines and other bots, which can be most of them on a platform
  with public content.
- The charts can be read with a screen reader: the arrow keys read the
  values of each period aloud, and the same values are in the table.
- Charts with many types show the largest ones and group the rest in
  *Other*.

## Statistics of a space

Each space has its own statistics. Users with the permission *See admin
information* find **Statistics** in the menu of the space, under *Stream*;
the owner and the administrators of the space find it under the **gear
icon**. They are a page of their own, never shown in the stream. They show
the members now, the new members, the content, comments and likes and the
participants (who wrote, commented or liked) of the period, with the same periods
and charts as the module page, and next to each figure of the period the one
of as many days just before it. There is no comparison since the start, or
when the space did not exist yet for all of those days. They are read from the
tables of HumHub, what was written at most every 5 minutes: deleted content and the members who left are not
counted. The line of the members is therefore called *Current members, by
the day they joined*: it is not the history of the members, it counts the
members of today from the day each one joined, so it never goes down,
even for a space that lost members; HumHub does not keep who left and
when.

By default the owner and the administrators of the space see them; the
other roles can be allowed in *Space settings → Security → Permissions*
(*See the statistics of the space*). Users with the permission *See admin
information* see them for every space. Only aggregated figures are shown.

**Export** at the top right gives the same figures to who can see the page:
*CSV* has the data of the charts, one row per period; *Excel* has also a
*Summary* with the figures and the ones of the previous period, and the
*Notes*. The file is named after the space
(`community-insights-space-photo-club-90d-2026-12-26_09-15-07.xlsx`).

### Activity by space

The table of the Spaces tab, and its sheet in the Excel exports, list only
the spaces the viewer can see in HumHub: a private (invisible) space
appears only for its members and for the users with the permission *Manage
spaces*. Who has that permission without being a member of the space (and is
not a system administrator) sees its name without a link, since HumHub does
not open the space to them. The totals of the tab count every space, without names. The
export of the console lists every space.

### Spaces to follow

The second table of the Spaces tab, with its own sheet in the Excel
exports, lists the spaces that may need somebody's attention, with the
reason, the day of the last content, the members and the activity
(content, comments and likes) of the last 30 days and of the 30 before:

- *Never any content*, or *No content for 30 days*: nothing published in the
  last 30 days, today included. Comments and likes on old content do not
  count as content, but are shown in the activity.
- *Activity at half or less*: the activity of the last 30 days is half of the
  30 days before, or less. Only when there were at least 10 before: a drop
  from 3 to 1 is chance.

The two windows are always these, whatever the period selected, and end
yesterday. Archived and disabled spaces and the ones created in the last 30
days are left out. The spaces that lost most come first, then the ones with
more members; at most 100 are listed. A space that is quiet on purpose
(an archive, a yearly event) can be archived in HumHub to leave the list.
Private spaces follow the same rule as in the activity by space. With
nothing to report the table says so.

## Export

**Export** at the top right of every tab:

- *This tab, CSV*: one file with a column per series, separator set in
  the settings (comma, or semicolon for Excel in Italian, German, French,
  Spanish and Portuguese). UTF-8 with BOM, so Excel shows accents. The
  headers are in the language of the user; the ones that contain the
  separator or quotes are enclosed in double quotes, as CSV files do.
- *This tab, Excel*: one workbook with the series, the tables, the last
  24 hours and the weekly pattern (Online tab) as separate sheets.
- *All tabs, Excel*: one workbook with a *Guide* sheet first, then every
  tab and a *Notes* sheet. The guide is for who receives the file without
  knowing the module: the list of the sheets, each with a link, what it
  contains and which days it refers to (the period, its last day, now, the
  last 30 or 90 days); what the figures mean, with an example of how to
  read each; the columns and how the figures are recorded. The notes have
  the details of the export: the period, the first day recorded, the file
  types.

Each row is a day, week or month of the selected period. The last two
columns explain the row also in a CSV file, which has no notes: *Rebuilt*
is 1 when the row contains rebuilt values, *In progress* is 1 for a week or
month that has not ended.

In Excel the single **rebuilt values have an orange background**, in the data
of the charts and in the tables of content and files (a sum of the period is
orange when a part of it is rebuilt). The other values were recorded by the
module, or are read from HumHub at the moment of the export. The legend is in
the *Notes* of every export, which also say when the history was rebuilt
last, and in the *Guide* of the export of all the tabs. **Rebuild the history** changes the orange
values of the next exports, of one tab and of all of them alike, and never the
other recorded ones; a file already downloaded does not change.

The name of the file says the tab (or *all*), the period and the time of the
export to the second, in the time zone of the platform:
`community-insights-users-30d-2026-12-24_15-19-07.xlsx`. Sizes are in bytes (the header says so), dates
and times are those of the platform. Nobody is listed by name.

## Settings

![Settings](https://raw.githubusercontent.com/Freyrr/humhub-modules-community-insights/main/resources/screenshots/settings.png)

| Setting | Default | Notes |
|---|---|---|
| Count the users online every | 10 minutes | 5, 10, 15, 30 or 60 minutes. The cron job must run every minute. |
| A user is active with a request in the last | 5 minutes | Users online have a session that has not expired (with the defaults of HumHub, up to 4 hours after the last request); active users made a request in the last minutes. |
| Keep the samples of the users online for | 90 days | 7 to 730 days. Used for the last 24 hours and the weekly pattern; daily peak and average are kept for good. |
| Separator of the CSV export | Comma | Comma or semicolon. |
| Record the devices and browsers of the signed-in users | Off | On: categories only, no user agent and no IP address. Switched off again, nothing more is noted; what was recorded stays until its cleanup. |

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
the meantime is included (the values of the first pass are replaced). A rebuild that fails is shown as a warning, with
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
- `spaceRankingCacheSeconds`: seconds the activity by space, the spaces
  to follow (Spaces tab), the answers to the content (Content tab) and what was
  written in a space (its statistics) are kept in the cache of HumHub (they read
  comments and likes, whose dates have no index in HumHub: on large
  platforms it takes time).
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
- `snapshot`: runs what the module runs after midnight and at the daily cron
  job.
- `backfill`: rebuilds the history; `--replace=1` deletes the rebuilt
  values first.
- `export`: `--tab` is a tab or `all`; `--range` is `30d`, `90d`, `1y`,
  `all` or two dates (`2026-01-01_2026-03-31`), anything else is an error;
  `--format` is `csv` or `xlsx`. Useful for scheduled reports. Every space is listed,
  the private ones too: mind who receives the file.

## Definition of the figures

Every figure of the module, how it is measured and how it is summed up over
a week or a month. The daily values are stored in the table
`community_insights_daily` (one row per day, metric and dimension).

### Kinds of figures

| Kind | Measured | Over a week or a month |
|---|---|---|
| **Total** | At the daily run, the state at that moment; when the day has ended, the next run sets users, spaces, content, comments, likes and files to the end of the day | The value of the last day of the period |
| **New** | For each day that ended, what was created on it | The sum of the days |
| **Peak** | For each day that ended, from the samples | The highest day |
| **Average** | For each day that ended | The average of the days recorded, the ones with 0 included |

A total is carried forward: a day without a value (cron jobs not running)
takes the last value before it. Not so the figures that describe the days
before them (active users per week and month, cohorts, concentration): after
two days without a value there is a gap. The active users per week and
month, the cohorts and the users back after a month also need all their
days recorded: they start on the 7th, 30th, 30th and 31st day of the
recording. Until then a note in place of the value says after how many days
of monitoring, and from which date, the data will be available. A *new* figure is 0 on the days without any, from the first day
it was ever recorded. The value of the current day of a *new*
figure is recorded by the next daily run, so the current day has no value
yet.

### Users

| Metric | Kind | Definition |
|---|---|---|
| `users.total` | Total | Accounts, except deleted users whose profile is kept (status 3). |
| `users.status` | Total | Accounts per status: `enabled`, `disabled`, `need_approval`, `soft_deleted`. |
| `users.never_logged_in` | Total | Enabled accounts without a sign-in (`last_login` empty). |
| `users.new` | New | Accounts created on the day (except deleted users). |
| `users.language` | Total | Enabled accounts per language of the profile; `default` for the ones without a language (they get the default of the platform). The tab reads it live from the profiles. Measured only. |
| `users.timezone` | Total | Enabled accounts per time zone of the profile; `default` for the ones without one. The tab reads it live. Measured only. |

### Activity

The module reads the sessions of HumHub (`user_http_session`). At every
request HumHub sets the end of a session to the time of the request plus
the session timeout: **4 hours by default** (*Default user idle timeout* in
*Administration → Users → Settings*). So with the defaults of HumHub a user
is still *online* up to 4 hours after the last request; *active* is the
figure of who is using the platform now.

| Metric | Kind | Definition |
|---|---|---|
| Online (sample) | — | Users with a session that has not ended. They may have closed the page up to the session timeout ago. |
| Active (sample) | — | Users with a request in the last minutes (5 by default, configurable). |
| Guests (sample) | — | Sessions without a signed-in user: visitors, search engines and other bots. |
| `online.max` | Peak | Highest number of users online among the samples of the day. |
| `online.avg` | Average | Average number of users online over the samples of the day. |
| `online.active_max` | Peak | Highest number of active users. |
| `online.guests_max` | Peak | Highest number of guests, bots included. |
| `active.day` | Average | Users with at least one request on the day (DAU). Over a week or a month: the average per day. |
| `active.week` | Total | Users with a request in the 7 days ending on the day (WAU). |
| `active.month` | Total | Users with a request in the 30 days ending on the day (MAU). |
| Stickiness | — | Average DAU / average MAU of the last 30 days of the period, over the days with both, in percent: how many of the monthly users come on an average day. |

Online and active (sample) are counts at the moment of the sample, like a
photo every few minutes: the peaks are the highest counts among the
photos, not the number of different users of the day. Different users are
counted by `active.*`: at every cron run (every minute) the module records
the users with a request since the previous run, so a user who made
requests only between two samples is still counted.

Days the cron jobs ran for less than a quarter of the day (fewer than a
quarter of the samples expected) have no online figures and no active
users (not 0), like the day of the installation when it starts late. Weekly and monthly active users are also left out for
days filled more than a few weeks late, when part of their days is no
longer kept.

### Spaces

| Metric | Kind | Definition |
|---|---|---|
| `spaces.total` | Total | All spaces, any status. |
| `spaces.status` | Total | Spaces per status: `enabled`, `archived`, `disabled`. |
| `spaces.visibility` | Total | Spaces per visibility: `private`, `registered`, `public`. |
| `spaces.new` | New | Spaces created on the day. |

### Content

The dimension is the class of the content (for example
`humhub\modules\post\models\Post`), shown with the name HumHub gives it. The
charts show the most frequent types and sum the others as *Other*.

| Metric | Kind | Definition |
|---|---|---|
| `content.total` | Total | Published content (drafts, scheduled, deleted and hidden content are left out), user profiles included. |
| `content.new` | New | Published content created on the day. |
| `comments.total`, `comments.new` | Total, New | Comments. |
| `likes.total`, `likes.new` | Total, New | Likes. |
| Answers (read when the tab opens) | — | Published content by its first answer within 7 days: a comment, or a like on the content, of a user who is not the author. Counted from the 8th day after its creation. |

### Engagement

Who writes, not only who reads. Participants (`authors.*`), concentration
and spaces alive are read from what was created (published content — drafts, scheduled and
deleted content are left out, like in the flows — comments and likes, which
HumHub keeps): they are exact like the flows, and like the flows they are rebuilt
for the history and miss what was deleted in the meantime. Reactivations
and the cohorts read the active days instead: they are measured at the
daily run and cannot be rebuilt, because the active days are kept for a
few weeks only.

| Metric | Kind | Definition |
|---|---|---|
| `authors.day` | Average | Users who created content, a comment or a like on the day. Over a week or a month: the average per day. |
| `authors.week` | Total | Users who wrote or reacted in the 7 days ending on the day. |
| `authors.month` | Total | The same over 30 days. |
| `authors.concentration` | Total | Share of the content and comments of the 30 days up to the day written by the 10 authors who wrote most, in percent. High: the community depends on a few. |
| `authors.concentration_content` | Total | The same share on the published content alone, without the comments: the concentration of who writes, against who discusses. |
| Users who write, who only like (read when the tab opens) | — | Different users with published content or a comment, and the other ones with a like, per period and in the last 30 days. |
| New users who write (read when the tab opens) | — | Enabled users registered in the period with published content or a comment within 7 days, counted from the 8th day after the registration. |
| `spaces.active` | Total | Spaces with published content in the 30 days up to the day. |
| `users.reactivated` | New | Users active on the day after a silence of at least 30 days. A user never seen before is not a reactivation; a return after a silence longer than the retention of the active days cannot be told from a first activity and is missed. The active days are kept for 62 days, so only returns after an absence of 30 to about 60 days are seen. |
| `cohort.size` | Total | Users registered in the month given by the dimension (`YYYY-MM`), deleted users left out. |
| `cohort.active` | Total | Share of the cohort active in the 30 days up to the day, in percent. |

The retention triangle of the Engagement tab reads `cohort.active` at the end
of each month after the registration: row per cohort, column per month since
the registration (+0 is the registration month itself), the share still
active in the 30 days up to the end of that month. It is the classic cohort
retention, with one honest limit: the cells of the months before the start of
the recording are empty, because the activity of a day cannot be rebuilt.

The writers and the active users are counted in different ways: writers
from what they created, actives from the sessions. Content created
without a web session (through the API, by email, by the console) makes
a writer who is not an active user, so the raw share of writers among
the active could pass 100%; the tile caps it at 100%.

### Devices

Recorded at the first request of the day of each signed-in user, and again
only if the browser changes, as categories of the user agent: the user
agent and the IP address are not stored. Guests are not counted. A user
with two devices on the same day counts in both, so the dimensions can add
up to more than the users of the day. Not rebuilt: they exist from the
day the recording was switched on in the settings (off by default).

| Metric | Kind | Definition |
|---|---|---|
| `devices.type` | Average | Users per day by device: `desktop` (computer), `mobile` (smartphone), `tablet`, `other` (no user agent or not a browser). Over a week or a month: the average per day. |
| `devices.access` | Average | Users per day by access: `browser`, `app` (the HumHub app, recognised by HumHub). Independent of the device: the app on a phone counts as `mobile` and `app`. |
| `devices.browser` | Average | Users per day by browser: `chrome`, `edge`, `firefox`, `safari`, `samsung`, `opera`, `app` (the built-in browser of the HumHub app: always the users of `devices.access` `app`), `other`. |
| `devices.os` | Average | Users per day by system: `windows`, `macos`, `ios` (iOS and iPadOS), `android`, `linux`, `chromeos`, `other`. |

The charts of the browsers and of the systems show the most used and sum the
others, with the unknown ones, as *Other*. The tables of the Online tab count the users of the last 30 days once per
category, from the rows per user kept for 35 days; the table *Device and
access* counts them once per device and access. Between the figures: a
device has at least the users of its busiest access and at most the sum of
its accesses (the sum exactly when nobody used both on it), the same for an
access over the devices, and every split covers all the users at least
once. A value this version does not know is shown as `other` (as `browser`
for the access).

### Interactions

From other modules, only while they are installed and enabled (see
above); a source that is missing has no values, not zeros.

| Metric | Kind | Definition |
|---|---|---|
| `messages.new` | New | Private messages sent on the day (module Mail), without the entries of who joined or left a conversation. |
| `messages.conversations` | New | Conversations started on the day. |
| `messages.senders` | Average | Users who sent at least one message on the day; per week or month, the average per day. |
| `reports.new` | New | Reports of content made on the day, by reason: `wrong_space`, `offensive`, `spam`, `misleading`, `filter` (profanity filter), `other` (module Reported Content). Reports already handled are deleted by the module: rebuilt days count only the reports still open. |
| `reports.open` | Total | Reports not handled yet at the daily run. Measured only. |
| `friendships.new` | New | Friendships accepted on the day (the second of the two rows HumHub writes for a friendship); requests not accepted are left out. |

### Statistics of a space

Not recorded every day: read at the moment from the tables of HumHub for
the period shown, so the table of the module does not grow with the
number of spaces. Members are the memberships with status *member* of enabled users;
content is the published content of the space; comments and likes are the
ones on that content; participants are the users who created content, comments
or likes in the space in the period, each counted once. Deleted content
and the members who left are not counted. The members over time are the
current members counted from the day each one joined (*Current members, by
the day they joined*): a line that never goes down, not the history of the
membership. The activity by space and the spaces to follow of the Spaces tab,
the answers of the Content tab, who writes, the new users and the groups are
kept in the cache for 5 minutes
(`spaceRankingCacheSeconds`).

### Files

![Files tab](https://raw.githubusercontent.com/Freyrr/humhub-modules-community-insights/main/resources/screenshots/files.png)

The dimension is the type of the file: `image`, `video`, `audio`, `pdf`,
`document` (Office and OpenDocument files, CSV), `archive`, `text`, `other`.
It comes from the MIME type stored by HumHub, and from the extension when the
MIME type is generic.

| Metric | Kind | Definition |
|---|---|---|
| `files.count` | Total | Files in the table `file` of HumHub. |
| `files.size` | Total | Their size in bytes, as stored by HumHub (the original file, without the previews HumHub makes from images). |
| `files.new` | New | Files uploaded on the day. |
| `files.new_size` | New | Their size in bytes. |

### Rebuilt values

On installation the module rebuilds the history from the creation dates
kept by HumHub: what was created on each day and the totals of users,
spaces, content, comments, likes and files as the running sum. Days with
measured values keep them; the rebuilt values fill the days before the
installation and the days without measured values (for example when the
cron job did not run). What was deleted in the meantime is missing, so
these values can be lower than they were. They are marked as rebuilt (`source = 2`): dashed lines in
the charts, `*` in the tables, column *Rebuilt* in the exports. Status,
visibility, active users, users online, reactivations and cohorts cannot
be rebuilt.

## Limits

- Users online are counted from the sessions of HumHub: a user stays
  online until the session expires (the session timeout of HumHub, 4 hours
  by default, shown in the Status table), even after closing the page. *Active users* is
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
