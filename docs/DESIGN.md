# Design

How the module records its figures, and why.

## Goals

- History from the first day, without slowing down HumHub.
- Only aggregated figures: nobody is listed by name, nothing personal is
  exported.
- No changes to HumHub, no third-party libraries, no service to install:
  the module uses the cron jobs, the queue and the database of HumHub.
- Works with every content type, also of modules installed later.

## Sources in HumHub (1.19)

| Figure | Source |
|---|---|
| Users online | `user_http_session`: HumHub writes `expire = now + session timeout` at every request of a signed-in user or guest (database session handler, the default). |
| Users, status, never signed in | `user` (`status`, `created_at`, `last_login`) |
| Spaces | `space` (`status`, `visibility`, `created_at`) |
| Content | `content` (`object_model`, `state`, `created_at`); the name of the type from the model (`getContentName()`) |
| Comments, likes | `comment`, `like` (`created_at`; in 1.19 both are linked to `content_id`) |
| Files | `file` (`mime_type`, `file_name`, `size`, `created_at`) |

A session with `expire > now` is **online**. Since `expire` moves forward at
every request, a session is **active** in the last *N* minutes when
`expire >= now - N minutes + session timeout`. The console does not know
the session timeout of the web application, so the module stores it while
an administrator opens its pages (setting `sessionTimeout`, default 1400 s,
the PHP default).

## Recording

### Users online

The cron job of HumHub (`php yii cron/run`, every minute) only offers
hourly and daily events. The module listens to the end of the action
`cron/run` (`Controller::EVENT_AFTER_ACTION` of `CronController`) and takes a
sample when the interval has passed (setting `lastSampleAt`, 30 seconds of
tolerance, mutex against parallel runs). A sample is one aggregate query
on `user_http_session`.

At every run, sample or not, it also records the users with a request
since the previous run (`community_insights_active_day`, one row per user
and day, setting `lastActiveDaysAt`) to count daily, weekly and monthly
active users without counting anybody twice. Recording every minute sees
each user while the session is still valid, so the result does not depend
on when the session garbage collector deletes expired sessions, and a
request just before midnight is stored for its own day even if the same
session makes another one right after (only the last request of a session
is kept by HumHub: two requests of one session on both sides of midnight
between two runs, a minute apart, count for the second day only). Every
session counts, so a user with two devices can be active on two days in
the same run.

After a pause of the cron jobs the first run looks back one day, but it
can only see the sessions the garbage collector has not deleted yet, and
only the last request of each: the users active during a pause are
partly lost. Days the cron jobs ran for less than a quarter of the day
have no active users and no users online (see below).

A sample also checks the session timeout: a session that expires later
than now + the stored timeout proves a longer one, which is taken at once
(a shorter one is read when an administrator opens the module page).

### Daily run

`CronController::EVENT_ON_DAILY_RUN` pushes a `SnapshotJob` to the queue. The
job:

1. writes the totals of today (overwritten at every run of the same day).
   A content type with a value before and none now gets an explicit 0:
   without a row the charts would carry its old value forward, and a day
   with no content at all would leave no trace of being measured;
2. completes the ended days since the last run (at most 31 days back):
   what was created, active users from the active days, peak and average
   of the users online from the samples. What was created is counted from
   what still exists: for yesterday it is a measure, for older days the
   run missed it misses what was deleted since, so it is stored as
   rebuilt. Active users and users online are stored only for days with at
   least a quarter of the samples expected at the current interval (a peak
   or an average of a few samples would look measured), and weekly and
   monthly active users only while all their days are still kept;
3. deletes the samples and active days older than their retention;
4. stores `lastCompletedDay` and `lastSnapshotAt`.

The jobs catch every error and only log it, so the queue never retries
them: that is on purpose, because the retry is already built into what
they do. A daily run that fails is repeated by the next daily cron job,
which completes the days missed; a rebuild that fails leaves `backfillAt`
unset, and the next daily run rebuilds the history before the figures.
Retrying the job at once, minutes after a failure that is very likely
still there (the database down, the disk full), would only repeat it.

### Rebuild of the history

On enable (and from the Settings tab or the console) a `BackfillJob`
rebuilds what was created on each day from the creation dates, and the
totals as the running sum, from the first day with data to yesterday.
Totals are written only on the days they change; the charts carry a total
forward to the next day with a value. The rows are inserted with
`INSERT IGNORE`, and a rebuilt value never replaces a measured one in
any write (also when a day is completed again after its state was lost), so
values measured by the module always win; a rebuild
with *replace* first deletes the rebuilt rows only. The rebuild reads
one year at a time, and writes each year in its own transaction (with
*replace*, the deletion of the old rebuilt values of that year too): the
memory used and the size of a transaction do not grow with the age of the
platform, and the charts never show a year emptied. The first day is read
from the first row of each table by primary key, since `created_at` is
not indexed everywhere; the first year is read without a lower bound, for
imported rows older than that.

## Engagement and signals

The engagement figures (who writes: authors per day, week and month, the
concentration of the contributions, the spaces alive) are read from the
same permanent tables as the flows — content, comments and likes — so they
share their semantics: measured for yesterday, rebuilt for the days the
run missed and for the history before the installation. One pass computes
them all: the pairs (day, author) and (day, space) grouped in SQL, the
windows of 7 and 30 days in PHP (`Engagement::compute()`). Reactivations
and the cohorts read the active days instead, which are kept for a few
weeks only: they are measured at the daily run and cannot be rebuilt.

The signals of the Overview are a reading of the figures of the last 90
days as traffic lights (red: wrong now; yellow: getting worse; green:
going well). Every rule is a simple comparison of figures the module
already has; a rule that cannot read its figures says nothing instead of
guessing. The concentration rules need at least 30 authors in the last 30
days: with 10 authors or fewer the top 10 write everything by definition.

## Tables

All tables are created by the migration with `Migration::safeCreateTable()`
without table options: HumHub 1.19 then creates them with the charset and
**collation of its `user` table** (`Migration::createTable()`), as for its
own tables. A test checks that the three tables have the collation of
`user`. `migrations/uninstall.php` drops them.

| Table | Content | Size |
|---|---|---|
| `community_insights_sample` | `sampled_at`, `sessions`, `users`, `active_users`, `guests` | one row per interval, kept 90 days by default (about 13,000 rows at 10 minutes) |
| `community_insights_daily` | `day`, `metric`, `dimension`, `value`, `source` (1 measured, 2 rebuilt), `updated_at`; primary key (`day`, `metric`, `dimension`) | some dozens of rows per day, plus two per month of registrations for the cohorts (about 250 a day on a platform ten years old) |
| `community_insights_active_day` | `day`, `user_id`; foreign key to `user` with `ON DELETE CASCADE` | one row per active user and day, kept 62 days (30 for the monthly active users of the days filled up to 31 days late) |

The daily table is in long format (one row per figure) so that new content
types, file categories or figures need no migration. The active days are
the only rows linked to users: they are needed to count distinct users over
7 and 30 days, are never shown or exported, are deleted with the user and
after 62 days.

## Reading

`Series` reads the daily table for a period and aggregates it per day,
week or month according to the kind of figure (totals: last value; flows:
sum; peaks: maximum; averages: average). `Report` builds the tiles, charts
and tables of each tab; `Exporter` writes the same data with PhpSpreadsheet
(shipped with HumHub).

The charts are drawn in SVG by the module's own script
(`resources/js/humhub.communityInsights.charts.js`): one axis per chart,
thin lines and columns, a legend for two series or more, a crosshair with
tooltip, keyboard navigation and a data table under each chart. The
categorical palette was checked for color vision deficiencies in light and
dark theme.

## Time zone

HumHub stores its dates (`created_at`) in the time zone of the platform
and sets the same time zone for PHP and for the database connection
(`SET time_zone` at start-up). The module writes its own dates
(`sampled_at`, `day`) with PHP in that time zone and groups by
`DATE(created_at)`, `WEEKDAY()` and `HOUR()` on these columns, which MySQL
does not convert: days and hours are those of the platform (*Administration
→ Settings → General*), for every viewer, as in the other statistics of
HumHub. An administrator in another time zone sees the days of the
platform, not their own.

## Alternatives considered

- **Counting users online from `user.last_login` or from the activity
  stream**: `last_login` changes only at sign-in, the stream misses who
  only reads. The sessions are the only source of "online now".
- **A JavaScript heartbeat from the browser**: more precise, but a request
  every minute from every open page, and it would miss users with old tabs.
- **One wide table with a column per figure**: simpler queries, but a
  migration for every new content type or figure.
- **Computing everything on the fly from the tables of HumHub**: no
  history of what was deleted, of statuses and of users online, and slow on
  large platforms.
- **Chart libraries (Chart.js, ECharts)**: a dependency to ship and keep up
  to date for a few chart types; the module draws its own.

## Disabling

HumHub runs `migrations/uninstall.php` when a module is disabled, not only
when it is removed, and asks for confirmation. The module follows the
convention and drops its tables: keeping them would leave data of a
disabled module in the database with no way to remove it from the user
interface. Most of the history can be rebuilt on enabling; the rest
(users online, active users, statuses) can be exported first.

## Privacy

Only counts are stored, except the active days (user and day, see above).
Session IDs, IP addresses and user agents are never read. Exports contain
only aggregated figures.
