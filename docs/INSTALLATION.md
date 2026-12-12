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
permission *See admin information* (*Administration → Groups → Permissions*);
the settings and the rebuild of the history need *Manage modules* too.
The statistics of a space are in the menu of the space (gear icon →
Statistics), for its owner and administrators by default (permission *See
the statistics of the space* in the permissions of the space).

The tab *Interactions* reads the modules *Mail* and *Reported Content* and
the friendship system of HumHub when they are there; without them the rest
of the module works as usual.

The devices and browsers of the signed-in users are **not recorded** until
the recording is switched on in the Settings tab; they cannot be rebuilt, so
the figures start on that day. For the privacy notice of the platform, when
it is on: once a day per user the module keeps the kind of device, the
access (browser or HumHub app), the browser family and the system family
(for example "smartphone, browser, Chrome, Android"), never the user agent or the IP address; these rows are deleted
after 35 days, and only the daily counts are kept.

## Disabling

Disabling the module drops its tables, like every HumHub module (HumHub
asks for confirmation): the history recorded so far (users online, active
users, devices, totals by status) is lost. Export it first (*Export → All tabs,
Excel*, period *Since the start*). What can be rebuilt from HumHub is
rebuilt when the module is enabled again.
