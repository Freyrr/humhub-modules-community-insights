# Metrics

Every figure of the module, how it is measured and how it is summed up over
a week or a month. The daily values are stored in the table
`community_insights_daily` (one row per day, metric and dimension).

## Kinds of figures

| Kind | Measured | Over a week or a month |
|---|---|---|
| **Total** | At the daily run, the state at that moment | The value of the last day of the period |
| **New** | For each day that ended, what was created on it | The sum of the days |
| **Peak** | For each day that ended, from the samples | The highest day |
| **Average** | For each day that ended | The average of the days that have a value |

A total is carried forward: a day without a value (cron jobs not running)
takes the last value before it. The value of the current day of a *new*
figure is recorded by the next daily run, so the current day has no value
yet.

## Users

| Metric | Kind | Definition |
|---|---|---|
| `users.total` | Total | Accounts, except deleted users whose profile is kept (status 3). |
| `users.status` | Total | Accounts per status: `enabled`, `disabled`, `need_approval`, `soft_deleted`. |
| `users.never_logged_in` | Total | Enabled accounts without a sign-in (`last_login` empty). |
| `users.new` | New | Accounts created on the day (except deleted users). |
| `users.language` | Total | Enabled accounts per language of the profile; `default` for the ones without a language (they get the default of the platform). The tab reads it live from the profiles. Measured only. |
| `users.timezone` | Total | Enabled accounts per time zone of the profile; `default` for the ones without one. The tab reads it live. Measured only. |

## Activity

The module reads the sessions of HumHub (`user_http_session`). At every
request HumHub sets the end of a session to the time of the request plus
the session timeout (24 minutes by default).

| Metric | Kind | Definition |
|---|---|---|
| Online (sample) | — | Users with a session that has not ended. They may have closed the page up to the session timeout ago. |
| Active (sample) | — | Users with a request in the last minutes (5 by default, configurable). |
| Guests (sample) | — | Sessions without a signed-in user: visitors, search engines and other bots. |
| `online.max` | Peak | Highest number of users online among the samples of the day. |
| `online.avg` | Average | Average number of users online over the samples of the day. |
| `online.active_max` | Peak | Highest number of active users. |
| `online.guests_max` | Peak | Highest number of guests. |
| `active.day` | Average | Users with at least one request on the day (DAU). Over a week or a month: the average per day. |
| `active.week` | Total | Users with a request in the 7 days ending on the day (WAU). |
| `active.month` | Total | Users with a request in the 30 days ending on the day (MAU). |
| Stickiness | — | DAU / MAU of the last day, in percent: how many of the monthly users come back every day. |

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

## Spaces

| Metric | Kind | Definition |
|---|---|---|
| `spaces.total` | Total | All spaces, any status. |
| `spaces.status` | Total | Spaces per status: `enabled`, `archived`, `disabled`. |
| `spaces.visibility` | Total | Spaces per visibility: `private`, `registered`, `public`. |
| `spaces.new` | New | Spaces created on the day. |

## Content

The dimension is the class of the content (for example
`humhub\modules\post\models\Post`), shown with the name HumHub gives it. The
charts show the most frequent types and sum the others as *Other*.

| Metric | Kind | Definition |
|---|---|---|
| `content.total` | Total | Published content (drafts, scheduled, deleted and hidden content are left out), user profiles included. |
| `content.new` | New | Published content created on the day. |
| `comments.total`, `comments.new` | Total, New | Comments. |
| `likes.total`, `likes.new` | Total, New | Likes. |

## Engagement

Who writes, not only who reads. Authors, concentration and spaces alive
are read from what was created (published content — drafts, scheduled and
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

The authors and the active users are counted in different ways: authors
from what they created, actives from the sessions. Content created
without a web session (through the API, by email, by the console) makes
an author who is not an active user, so the raw share of authors among
the active could pass 100%; the tile caps it at 100%.

## Devices

Recorded at the first request of the day of each signed-in user, and again
only if the browser changes, as categories of the user agent: the user
agent and the IP address are not stored. Guests are not counted. A user
with two devices on the same day counts in both, so the dimensions can add
up to more than the users of the day. Not rebuilt: they exist from the
installation (or from the day the recording was switched on).

| Metric | Kind | Definition |
|---|---|---|
| `devices.type` | Average | Users per day by device: `desktop` (computer), `mobile` (smartphone), `tablet`, `other` (no user agent or not a browser). Over a week or a month: the average per day. |
| `devices.access` | Average | Users per day by access: `browser`, `app` (the HumHub app, recognised by HumHub). Independent of the device: the app on a phone counts as `mobile` and `app`. |
| `devices.browser` | Average | Users per day by browser: `chrome`, `edge`, `firefox`, `safari`, `samsung`, `opera`, `app` (the built-in browser of the HumHub app: always the users of `devices.access` `app`), `other`. |
| `devices.os` | Average | Users per day by system: `windows`, `macos`, `ios` (iOS and iPadOS), `android`, `linux`, `chromeos`, `other`. |

The tables of the Online tab count the users of the last 30 days once per
category, from the rows per user kept for 35 days; the table *Device and
access* counts them once per device and access. Between the figures: a
device has at least the users of its busiest access and at most the sum of
its accesses (the sum exactly when nobody used both on it), the same for an
access over the devices, and every split covers all the users at least
once. A value this version does not know is shown as `other` (as `browser`
for the access).

## Interactions

From other modules, only while they are installed and enabled (see the
manual); a source that is missing has no values, not zeros.

| Metric | Kind | Definition |
|---|---|---|
| `messages.new` | New | Private messages sent on the day (module Mail). |
| `messages.conversations` | New | Conversations started on the day. |
| `messages.senders` | Average | Users who sent at least one message on the day; per week or month, the average per day. |
| `reports.new` | New | Reports of content made on the day, by reason: `wrong_space`, `offensive`, `spam`, `misleading`, `filter` (profanity filter), `other` (module Reported Content). Reports already handled are deleted by the module: rebuilt days count only the reports still open. |
| `reports.open` | Total | Reports not handled yet at the daily run. Measured only. |
| `friendships.new` | New | Friendships accepted on the day (the second of the two rows HumHub writes for a friendship); requests not accepted are left out. |

## Statistics of a space

Not recorded every day: read at the moment from the tables of HumHub for
the period shown, so the table of the module does not grow with the
number of spaces. Members are the memberships with status *member*;
content is the published content of the space; comments and likes are the
ones on that content; authors are the users who created content, comments
or likes in the space in the period, each counted once. Deleted content
and the members who left are not counted. The members over time are the
current members counted from the day each one joined (*Current members, by
the day they joined*): a line that never goes down, not the history of the
membership. The activity by space of the Spaces tab is kept in the cache
for 5 minutes (`spaceRankingCacheSeconds`).

## Files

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

## Rebuilt values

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
