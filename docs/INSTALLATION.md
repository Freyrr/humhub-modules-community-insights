# Installation

## Requirements

- HumHub 1.19 or later.
- PHP 8.2 or later (the minimum of HumHub 1.19).
- MySQL or MariaDB, as HumHub.
- The HumHub cron job must run **every minute** (`php yii cron/run`) and the
  queue worker must run: the users online are counted after a cron run, the
  daily figures are recorded by a queued job.
- The sessions of HumHub in the database (the default). With sessions in
  Redis or files, the users online and the active users cannot be counted;
  the other figures are not affected and the module page says so.

## Installing

Copy the module to `protected/modules/community-insights` (or install it from
the Marketplace), then enable it in *Administration → Modules*.

Enabling the module creates its four tables and queues the rebuild of the
history: after the next run of the queue the charts go back to the first
user of the platform. The users online are counted from the next cron run.

The page is in *Administration → Community Insights*. To give it to
community managers who are not system administrators, give their group the
permission *See admin information* (*Administration → Groups → Permissions*).
The statistics of a space are in the menu of the space (gear icon →
Statistics), for its owner and administrators by default (permission *See
the statistics of the space* in the permissions of the space).

The tab *Interactions* reads the modules *Mail* and *Reported Content* and
the friendship system of HumHub when they are there; without them the rest
of the module works as usual.

The devices and browsers of the signed-in users are recorded from the first
request of each user after the installation (they cannot be rebuilt). They
can be switched off in the Settings tab. For the privacy notice of the
platform: once a day per user the module keeps the kind of device, the
access (browser or HumHub app), the browser family and the system family
(for example "smartphone, browser, Chrome, Android"), never the user agent or the IP address; these rows are deleted
after 35 days, and only the daily counts are kept.

## Disabling

Disabling the module drops its tables, like every HumHub module (HumHub
asks for confirmation): the history recorded so far (users online, active
users, devices, totals by status) is lost. Export it first (*Export → All tabs,
Excel*, period *Since the start*). What can be rebuilt from HumHub is
rebuilt when the module is enabled again.

## Running the tests

The tests need Docker. From the module root:

```
bash tests/bin/run-humhub-tests.sh            # unit and functional
bash tests/bin/run-humhub-tests.sh unit --keep  # keep the containers for faster reruns
```

The script starts MariaDB and the official `humhub/humhub:1.19.5` image (which
ships Codeception and the HumHub test suite), installs the test database,
gives the database another default collation, enables the module and runs
the suites.

| Test class | What it covers |
|---|---|
| `unit/MigrationTest` | Collation of the "user" table (not the database default), engine, keys |
| `unit/SamplerTest` | Users online, active users, guests, users active per day, interval |
| `unit/SnapshotTest` | Totals, what was created per day, active users, users online per day, cleanup |
| `unit/DailyStoreTest` | Writing the daily values: measured values win over rebuilt ones |
| `unit/BackfillTest` | Rebuild of the history, measured values kept, rebuild again, repeated requests, failures |
| `unit/SeriesTest` | Days, weeks and months, totals carried forward, flows, peaks and averages |
| `unit/EngagementTest` | Authors, concentration, spaces alive, returns, cohorts |
| `unit/SignalsTest` | The traffic lights of the Overview |
| `unit/ReportTest` | The figures of the tabs |
| `unit/InteractionsTest` | Messages, reports, friendships; modules missing, disabled or broken |
| `unit/SpaceStatsTest` | Activity by space, statistics of a space, permission defaults |
| `unit/DevicesTest` | Device, access, browser and system; consistency of the sums between device, access and their cross table; unknown values, switch, cleanup, languages and time zones, errors |
| `unit/ExporterTest` | Data of every tab, CSV and Excel export |
| `unit/FileCategoryTest` | Types of files |
| `unit/ConsoleCommandsTest` | The console commands |
| `unit/ConfigureFormTest` | Defaults, validation and saving of the settings |
| `functional/AdminAccessCest` | Menu, tabs, settings, export and access rights |
| `functional/SpaceAccessCest` | The statistics page of a space and who can open it |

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
shipped): 60 users, 5 spaces, 400 posts with comments and likes and 300
files spread over two years, a month of users online and of devices,
languages and time zones, then rebuilds the history. On an environment
filled by an older version, `php yii community-insights-demo/devices` adds
only the devices, languages and time zones. Private messages, reports and
friendships need the modules Mail and Reported Content in `/data/modules`. The admin account is in the script (local development data only).

`python tests/bin/build-marketplace-zip.py` builds `community-insights.zip`
for the HumHub Marketplace, without the development tools of `tests/bin`.
