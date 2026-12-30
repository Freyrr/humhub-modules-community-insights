# Developer documentation

How the module records its figures and why, how to run its tests and the
development environment.

## Goals

- History from the first day, without slowing down HumHub.
- Aggregated figures: nobody is listed by name, nothing personal is
  exported. The Content tab also lists single posts, only the ones the viewer
  can open.
- No changes to HumHub, no third-party libraries, no service to install:
  the module uses the cron jobs, the queue and the database of HumHub.
- Works with every content type, also of modules installed later.

## Sources in HumHub (1.19)

| Figure | Source |
|---|---|
| Users online | `user_http_session`: HumHub writes `expire = now + session timeout` at every request of a signed-in user or guest (database session handler, the default). |
| Users, status, never signed in, language, time zone | `user` (`status`, `created_at`, `last_login`, `language`, `time_zone`) |
| Devices | the user agent of the requests of signed-in users (reduced to categories, never stored) and `DeviceDetectorHelper::isAppRequest()` of HumHub for the app |
| Spaces | `space` (`status`, `visibility`, `created_at`) |
| Content | `content` (`object_model`, `state`, `created_at`); the name of the type from the model (`getContentName()`) |
| Comments, likes | `comment`, `like` (`created_at`; in 1.19 both are linked to `content_id`) |
| Files | `file` (`mime_type`, `file_name`, `size`, `created_at`) |
| Space members | `space_membership` (`status`, `created_at`) |
| Private messages | `message`, `message_entry` (`created_at`, `user_id`; only `type` 0, the messages: 1 and 2 are who joined or left) of the module *mail* |
| Reported content | `report_content` (`reason`, `created_at`) of the module *reportcontent* |
| Friendships | `user_friendship` (`created_at`; two rows per friendship) |

A session with `expire > now` is **online**. Since `expire` moves forward at
every request, a session is **active** in the last *N* minutes when
`expire >= now - N minutes + session timeout`. The console does not know
the session timeout of the web application, so the module stores it while
an administrator opens its pages (setting `sessionTimeout`). HumHub uses 4
hours unless the administrator sets another *Default user idle timeout*;
until the module knows the value it assumes 1400 s, the lowest default in
the configuration of HumHub, because a longer one is found from the sessions
at the first sample (see below) and a shorter one would not be.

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

### Devices

`Controller::EVENT_BEFORE_ACTION` of the web application (class-level, so
every controller of HumHub and of its modules) calls `Devices::recordRequest()`.
For a guest, or unless the recording is switched on (setting
`recordDevices`, off by default), it returns at once. For a signed-in user it compares the day and an MD5 of
the user agent with a note in the session: the same day and browser cost no
query. A request without a session (a REST token) keeps the same note in
the cache of HumHub until midnight instead, so an API client does not try
the insert at every call. Otherwise it reduces the request to four categories: the device
(computer, smartphone, tablet) and the system with a few string checks on
the user agent, the browser family with ordered checks (Edge, Opera and
Samsung Internet before Chrome, Chrome before Safari), and the access
(browser or app) from `DeviceDetectorHelper::isAppRequest()` of HumHub.
Device and access are independent: the app runs in a built-in browser
whose user agent still tells a phone from a tablet, and its browser family
is recorded as `app`. It adds a row to `community_insights_device_day` with
`INSERT IGNORE`: one row per day, user, device, access, browser and system,
whatever the number of requests or servers. Anything not recognised becomes `other`; the user
agent and the IP address are never stored. Any error is logged and the
request goes on.

The daily run counts the distinct users per category of each completed day
into the daily table (nothing for a day without rows, so a switched-off
period is a gap, not zeros), keeps the first recorded day in the setting
`devicesSince` and deletes the rows older than 35 days
(`deviceDayRetentionDays`). The tables of the last 30 days on the Online
tab read the rows directly, to count each user once over the 30 days. A
category written by another version is read as `other`. Reading, counting
and deleting each run in their own `try`: an error leaves a warning on the
tab and the other figures untouched.

### Daily run

A `SnapshotJob` is pushed to the queue twice a day: by the first `cron/run`
from 00:05 (`Snapshot::queueIfDue()`, called on the event of every minute), so
that yesterday is there in the morning, and by
`CronController::EVENT_ON_DAILY_RUN` (18:00 by default), which updates the
totals of the day and makes up for a night run that failed. The night run is
queued once per day (setting `dayQueued`), also when it fails or nobody empties
the queue. The job:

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
3. counts the devices of each completed day, and deletes the samples,
   active days and devices older than their retention;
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

A rebuild can be requested any number of times. Only one runs at a time,
under a lock in the database (`MysqlMutex` of HumHub, valid across servers
and queue workers). The state is kept in settings (`backfillQueuedAt`,
`backfillStartedAt`, `backfillFailedAt`, `backfillAgain`): a request while
one waits in the queue adds nothing; a request while one runs sets
`backfillAgain`, and the running one starts over at its end, always
replacing what it rebuilt before (with `INSERT IGNORE` alone the days of the
first pass would keep their old values; at most three times, and checked again after the lock is released, so no request is
lost between the last check and the release). A worker that died releases
the lock with its connection, and the page no longer shows the rebuild as
running. An error is logged and shown as a warning until the next rebuild.

### Other modules

Messages, reports and friendships come from tables of other modules. Each
source is read only when its module is enabled and its tables exist, in
its own `try`: an error is logged, the source is shown as broken for two
days, what was read of it before the error is dropped, and the other
figures are recorded as usual. Nothing is written for a missing source,
so the charts show a gap, not a zero. The *Reactions* module is not read:
its tables are not public.

### Statistics of a space

The figures of each space are read at the moment from `content`,
`comment`, `like` and `space_membership` for the period shown, one grouped
query per figure: they are not stored per day, so the table of the module
does not grow with the number of spaces. `comment.created_at` and
`like.created_at` have no index in HumHub, so on large platforms the
activity by space is kept in the cache for a few minutes
(`spaceRankingCacheSeconds`, per period and day). The spaces to follow
(`SpaceStats::toFollow()`) are read the same way, with one query per table
over 60 days for both windows and one for the last content of each space;
they do not depend on the period, and are kept in the cache per day. An
error there leaves a note in their table and the rest of the tab as it is.
The members over time
are a running sum of the current members by join day, computed in one
pass over days and periods; the chart is named for what it is (current
members by join day), since who left is not kept by HumHub. The page in the space is a
`ContentContainerController` guarded by the permission
`ViewSpaceInsights` (owner and administrators by default) or *See admin
information*.

### Answers to the content

`Answers` reads them live too, for the period: an answer comes days after
the content, so a daily value would have to be corrected later, and all the
dates needed are in HumHub also for the past. For each content of
the period a subquery finds its first comment and its first like of another
user within 7 days (correlated on `content_id`, indexed in both tables).
The database groups them twice: per period of the chart and kind, and per
minutes to the first answer for the median, at most 10,081 rows. What PHP
reads does not grow with the content. `ReadCache` keeps the result, as for the lists of spaces. An error
leaves a warning in the tab and the other figures as they are.

### People, groups and lists of content

`People` reads live, for all the users or for the members of one group
(`$group`): who writes and who only likes, what the new users do in their
first 7 days, the active users from the active days, content, comments and
likes. The daily table has no figure per group: the members of a group change
and HumHub keeps no history of them, so a stored value could not be
explained later. `People::groups()` lists only the groups with at least
`MIN_GROUP` enabled members, and the controller accepts no other id.

`ContentLists` finds the content with most answers and without answers with
one query of 100 candidates, and asks `Content::canView()` for each until it
has 10. The private spaces closed to the viewer (`SpaceStats::closed()`) are
left out before that: `canView()` lets everybody see their public content,
but the page of the space answers 404. The list depends on who asks, so it is neither cached nor part of
`Report::tab()`: the controller adds it to the page, and the exports never
have it.

## Access

The module page needs *See admin information* (access rule of
`AdminController`). The actions `settings` and `rebuild` need *Manage
modules* too, checked in `beforeAction()`: HumHub accepts a request when
any of the permission rules matches, so a second rule would not restrict
anything.

The activity by space and the spaces to follow name the spaces, so they are
filtered with `Space::find()->visible()`, the rule HumHub uses for its own
lists: private spaces only for their members. Who has *Manage spaces* sees
every space: the module checks it itself, since `visible()` asks that
permission of the profile of the user and not of the groups (HumHub 1.19.5 and 1.19.6)
and hides the private spaces from administrators who are not members. The cache holds the
figures of every space and is shared by all the users; the filter runs
after it and before the limit of 100 spaces. A private space that HumHub does
not open to the viewer (`SpaceStats::closed()`: not a member and not a system
administrator) is listed without a link. Only the console export,
which has no user, asks for every space (`$allSpaces`).

The entry *Statistics* of a space is in two menus: under the gear icon
(`HeaderControlsMenu`) for who can open the page, and under the stream
(`space\widgets\Menu`) only for *See admin information*. It is left out of a
private space the user is not a member of, where HumHub shows no menu.

## Engagement and signals

The engagement figures (participants per day, week and month, `authors.*`, the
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
own tables. A test checks that the four tables have the collation of
`user`. `migrations/uninstall.php` drops them.

| Table | Content | Size |
|---|---|---|
| `community_insights_sample` | `sampled_at`, `sessions`, `users`, `active_users`, `guests` | one row per interval, kept 90 days by default (about 13,000 rows at 10 minutes) |
| `community_insights_daily` | `day`, `metric`, `dimension`, `value`, `source` (1 measured, 2 rebuilt), `updated_at`; primary key (`day`, `metric`, `dimension`) | some dozens of rows per day, plus two per month of registrations for the cohorts (about 250 a day on a platform ten years old) |
| `community_insights_active_day` | `day`, `user_id`; foreign key to `user` with `ON DELETE CASCADE` | one row per active user and day, kept 62 days (30 for the monthly active users of the days filled up to 31 days late) |
| `community_insights_device_day` | `day`, `user_id`, `device`, `access`, `browser`, `os` (categories, 16 characters at most); primary key on all six; foreign key to `user` with `ON DELETE CASCADE` | about one row per active user and day, kept 35 days |

The daily table is in long format (one row per figure) so that new content
types, file categories or figures need no migration. The active days and
the devices are the only rows linked to users: they are needed to count
distinct users over 7 and 30 days, are never shown or exported, are deleted
with the user and after 62 and 35 days.

## Reading

`Series` reads the daily table for a period and aggregates it per day,
week or month according to the kind of figure (totals: last value; flows:
sum; peaks: maximum; averages: average). The last 12 months start on a
Monday, so that the first week is whole. The change of a total starts from
its value at the end of the day before the period (`Series::totalAt()`): 0
before the first day of a rebuilt history, unknown before a first measure.
It ends at `$lastComplete`, like the flows shown next to it: the last day
the daily run has completed (`lastCompletedDay`), so that yesterday is a gap
and not 0 until the run. What is read live from the tables of HumHub ends at
`$lastEnded` instead, which is yesterday. The daily run
stores the totals of today at its hour, and those of yesterday again at
midnight (`Snapshot::before()`: the totals now without what was created
today). `m261222_000000_messages` corrects, at the update, the messages
recorded by 1.0.2 and 1.0.3.
A custom period is a range too, written `2026-01-01_2026-03-31`
(`Series::dates()` checks it), so that addresses, cache keys, file names
and the console carry one value. `Series::$to` is then the last day
chosen: what must refer to the current day uses `$today` and `$yesterday`.
The figures that look back on recorded days (`Series::WINDOWS`) are read
only from `Series::availableFrom()`, when their window is full; the ones
in `Series::NOT_CARRIED` are not carried over days without a value. A flow
is 0 from the first day of the metric, whatever the period.
`Report` builds the tiles, charts
and tables of each tab; `Exporter` writes the same data, with the rebuilt values in orange (`rebuilt` of a
series, and of a table by row and column), with PhpSpreadsheet
(shipped with HumHub).

The charts are drawn in SVG by the module's own script
(`resources/js/humhub.communityInsights.charts.js`): one axis per chart,
thin lines and columns, a legend for two series or more, a crosshair with
tooltip, keyboard navigation and a data table under each chart. The drawing
is an image for screen readers (`role="img"`); the values reached with the
arrow keys are written in a status region next to it. The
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

Only counts are stored, except the active days (user and day) and the
devices (user, day and four categories), see above, both deleted after a
few weeks and with the user. Session IDs and IP addresses are never read;
the user agent is read at the first request of the day only to reduce it to
categories, and is never stored. The recording of the devices is opt-in:
off until an administrator switches it on. Languages and time zones are read from the profiles and
stored only as counts. Exports contain only aggregated figures.

## Running the tests

The tests need Docker. From the module root:

```
bash tests/bin/run-humhub-tests.sh            # unit and functional
bash tests/bin/run-humhub-tests.sh unit --keep  # keep the containers for faster reruns
DB_ENGINE=mysql bash tests/bin/run-humhub-tests.sh unit   # on MySQL 8.4
HUMHUB_IMAGE=humhub/humhub:1.19.0 bash tests/bin/run-humhub-tests.sh   # another version
```

The script starts MariaDB 11 (MySQL 8.4 with `DB_ENGINE=mysql`) and the
official `humhub/humhub:1.19.6` image (which ships Codeception and the HumHub
test suite), installs the test database, gives the database another default
collation, enables the module and runs the suites. The containers are
`community-insights-test-*-ENGINE`; containers left by an earlier run are
reused only when they run the HumHub asked for, mount this folder and have a
complete install, and are recreated otherwise.

| Test class | What it covers |
|---|---|
| `unit/HumHubContractTest` | Tables, columns, stored values and classes of HumHub the module relies on |
| `unit/HumHubRegressionTest` | The figures on data created by HumHub itself; every query, page and export without an error, logged ones included |
| `unit/MigrationTest` | Collation of the "user" table (not the database default), engine, keys |
| `unit/SamplerTest` | Users online, active users, guests, users active per day, interval |
| `unit/SnapshotTest` | Totals, what was created per day, active users, users online per day, cleanup, the run after midnight |
| `unit/DailyStoreTest` | Writing the daily values: measured values win over rebuilt ones |
| `unit/BackfillTest` | Rebuild of the history, measured values kept, rebuild again, repeated requests, failures |
| `unit/SeriesTest` | Days, weeks and months, custom periods, totals carried forward, flows, peaks and averages |
| `unit/AnswersTest` | Content with an answer, time to the first one, days needed, same sums per day, week and month |
| `unit/EngagementTest` | Authors, concentration, spaces alive, returns, cohorts |
| `unit/SignalsTest` | The traffic lights of the Overview |
| `unit/ReportTest` | The figures of the tabs |
| `unit/InteractionsTest` | Messages, reports, friendships; modules missing, disabled or broken |
| `unit/SpaceStatsTest` | Activity by space, spaces to follow, private spaces listed only for who can see them (page, cache and export), statistics of a space with the period before and its export, permission defaults |
| `unit/DevicesTest` | Device, access, browser and system; consistency of the sums between device, access and their cross table; unknown values, opt-in, cleanup, languages and time zones, errors |
| `unit/ExporterTest` | Data of every tab, CSV and Excel export, rebuilt values in orange, names of the files |
| `unit/FileCategoryTest` | Types of files |
| `unit/ConsoleCommandsTest` | The console commands |
| `unit/PeopleTest` | Who writes and who only likes, the new users, the groups, the lists of content and who sees them |
| `unit/QueriesTest` | Every grouped query without a warning of the database; the figures of users, groups, spaces and answers against a count made row by row |
| `unit/ConfigureFormTest` | Defaults, validation and saving of the settings |
| `functional/AdminAccessCest` | Menu, tabs, settings, export and access rights, also of a user with only *See admin information* |
| `functional/SpaceAccessCest` | The statistics page of a space and its export, and who can open them |
| `functional/CoreEventsCest` | The three web events of `config.php` through real requests: the entry of the admin menu, the entry of the menu of a space, the device recorded before an action. The two events of the cron are in `HumHubContractTest` |

### Before a release: the matrix

```
bash tests/bin/run-humhub-matrix.sh
HUMHUB_VERSIONS="1.19.6 1.20.0" bash tests/bin/run-humhub-matrix.sh
DB_ENGINES=mariadb SKIP_UPGRADE=1 bash tests/bin/run-humhub-matrix.sh
FROM_MODULE="v1.0.3" bash tests/bin/run-humhub-matrix.sh
```

The unit and functional suites on every version of HumHub in
`HUMHUB_VERSIONS` (default 1.19.0, the oldest `module.json` accepts; 1.19.5;
1.19.6, the latest) on MariaDB 11 and MySQL 8.4, then the update tests on
the latest version and both engines: the module from the version published
on the Marketplace (asked to it at the start) and from the latest tag, and
the module together with HumHub updated from the oldest version of the
list. A summary at the end, the logs in `tests/docker/matrix/`. When a new
HumHub comes out, add it to `HUMHUB_VERSIONS`.

### A new version of HumHub

```
bash tests/bin/run-compatibility-tests.sh                # 1.19.0, stable and stable-nightly
bash tests/bin/run-compatibility-tests.sh 1.19.7         # any tag of humhub/humhub
```

It runs the whole suite and the update from the last published version on
each of them. Start from `HumHubContractTest` when something fails: it names
the table, the column, the value or the class that changed. The module
catches its own errors so as not to break a page of HumHub, so a broken
query would only leave a figure empty: `HumHubRegressionTest` fails on what
is logged too (`LogRecorder`), and compares the figures with data written by
the models of HumHub, so that something stored in another way is noticed.

A query that reads another table or column has to be added to
`HumHubContractTest`; it fails for a table that is not listed.

### An update of the module

```
bash tests/bin/run-upgrade-tests.sh          # from every tag vX.Y.Z
bash tests/bin/run-upgrade-tests.sh v1.0.3   # from one
HUMHUB_FROM=humhub/humhub:1.19.0 bash tests/bin/run-upgrade-tests.sh v1.0.3  # HumHub is updated too
DB_ENGINE=mysql bash tests/bin/run-upgrade-tests.sh v1.0.3                     # on MySQL 8.4
```

The old version, from its tag, records 45 days by itself; then its files are
replaced and the migrations run. `tests/bin/upgrade.php` checks that the
tables are the ones of a new installation, that every value, sample and
setting is still there, that the figures shown are the ones stored by the
old version, that every tab, period and export works, and that
the daily run and the rebuild go on from there. The script then checks that
the update wrote no error and no warning in the log of HumHub (the table
`log`; the start and the end of a rebuild of the search index, which the
core writes as warnings, are left out), that no migration is left, and runs
the unit and functional suites of the current code on the database updated
from the last version of the list (`SUITES=0` leaves them out). The
containers are `community-insights-upgrade-ENGINE-*`. With `MODULES_DIR` (a folder
with the modules `mail` and `reportcontent`) it checks the interactions too,
also that the messages counted wrong by 1.0.2 and 1.0.3 are corrected. A
new tag is tested without changing anything.

A migration that changes stored values on purpose has to be told to
`upgrade.php`, which otherwise reports them as lost.

### On GitHub

`.github/workflows/compatibility.yml` runs all this on every push, on 1.19.0
and on the current version; every Monday also on the nightly build of the next one
(`stable-nightly`). It can be started by hand from the Actions tab for any
tag. HumHub 1.20, in development, is not tested yet: its image has HumHub in
`/app` instead of `/opt/humhub`, which the scripts do not handle.

## Development environment

`tests/docker-compose.yml` runs a HumHub at http://localhost:8082 with the
module mounted read-only. From the module root:

```
bash tests/bin/dev-setup.sh           # install HumHub and enable the module
bash tests/bin/dev-setup.sh --reset   # start over from empty volumes
python tests/bin/take-screenshots.py  # Marketplace screenshots; needs Chrome and selenium
python tests/bin/make-module-image.py # resources/module_image.png; needs Pillow
```

The script also adds demo data (`tests/bin/DemoDataController.php`, never
shipped): 90 users, 7 spaces, 700 posts with comments and likes and 300
files spread over two years, four months of recording (users online, active
users, devices, languages and time zones), then rebuilds the history. The
data holds together: who writes was a member of the space and active on
that day, answers come after the content, nobody is online who is not
active on the day. Private messages, reports and friendships are added too:
the first two need the modules Mail and Reported Content in `/data/modules`,
enabled by the script when they are there. The admin account is in the
script (local development data only).

`python tests/bin/build-marketplace-zip.py` builds `community-insights.zip`
for the HumHub Marketplace, without the development tools of `tests/bin` and
the Italian screenshots (`resources/screenshots/it`).
