Changelog
=========

1.0.4 (December 22, 2026)
-------------------------
- **Spaces to follow** (Spaces tab and Excel export): the active spaces where nothing was published for 30 days or ever, or whose activity is half of the 30 days before or less, the ones that lost most first. Only the spaces the viewer can see.
- **Custom period**: any two dates, in every tab, in the statistics of a space, in the exports and in the console (`--range=2026-01-01_2026-03-31`). One point per day, week or month according to its length.
- **Answers to the content** (Content tab and export): the share of the content that gets a comment or a like of another user within 7 days, the median time to the first answer, and the content with comments, with likes only and without answer over time, also for the past.
- **New charts of figures already recorded**: comments and likes in total (Content), peak of the guests, browsers and systems per day (Online), users by language and by time zone (Users).
- Console: `export` with an unknown `--range` is an error, instead of the last 30 days without a word.
- Fixed: *Stickiness* (Users tab) was always empty with the periods of 30 and 90 days, and at the start of a week or a month with the others. It is now the one of the last complete day, the same in every period.
- Fixed: the weekly and monthly active users, the cohorts and the users back after a month grew by themselves in the first days of the recording, since they had fewer days to count, and could be told as a growth by the signals. They now start when all their days are recorded (7, 30 and 31). Until then the tiles, charts and tables without a value say it: *Data available after 30 days of monitoring (from ...)*; the note disappears with the first value.
- Fixed: a period without new users, spaces, comments and the like showed a gap before the first of them, or no value at all, instead of 0.
- Fixed: the active users per week and month, the cohorts and the concentration kept their last value over days not recorded, or without content. There is now a gap.
- Fixed: per week and month, the averages per day of the devices, browsers and systems and of the users who sent messages left out the days with none, and were too high.
- Fixed: the axis of the charts could show 2.5 and 7.5 for figures that are counts.
- Fixed: in the charts of the files, a type without uploads in the period changed the colors of the others.
- Fixed: *Language of the platform* was shown as not available when no default language was ever chosen in HumHub.
- Fixed: the change under the totals ("+12 in the period") left out the first day of the period, or its first week or month with the longer periods. It now starts from the end of the day before, and stops at yesterday like the new users, content and files next to it.
- Fixed: with the last 12 months the first week could be cut short and look like a drop. The period now starts on a Monday.
- Fixed: a rebuild of the history requested while the one of the installation was running did not include the data imported in the meantime on the days already rebuilt.
- Fixed: who joins or leaves a conversation of the module Mail was counted as a private message and as a sender. The days already recorded are corrected by the update.
- Fixed: the activity by space did not list the private spaces to the users with *Manage spaces* who are not members of them, unlike the manual says.
- Excel export: the *Guide* sheet lists every sheet of the file with a link, what it contains and which days it refers to, and explains what the figures mean, with an example of how to read each. The *Notes* sheet no longer repeats it.
- Fixed: the total of a day was the one at the hour of the daily cron job (18:00 by default), without what was created in the evening. The next daily run now sets it to the end of the day. The days recorded before the update keep the hour of their run.
- Fixed: the guide of the Excel export and the page without data said that the figures are recorded in the night. It is once a day, at the hour of the daily cron job.
- Fixed: the signal on the 10 most active authors named the content only. Its share counts the comments too.
- Update from an earlier version: nothing to do. The history is kept, the corrected charts apply to it too, and no rebuild is needed.
- Tested with HumHub 1.19.6.
- Development: tests of what the module relies on in HumHub, of its figures on data created by HumHub, and of the update from every published version, on several versions of HumHub (also the ones not released yet).
- Documentation: the session timeout of HumHub is 4 hours by default, so *online* can mean seen up to 4 hours ago.

1.0.3 (December 12, 2026)
-------------------------
- **Security**: the settings and the rebuild of the history need the permission *Manage modules*. In 1.0.0 to 1.0.2 a user with only *See admin information* could open and use them, although the tab was hidden.
- **Security**: the activity by space (Spaces tab and Excel export), new in 1.0.2, lists only the spaces the viewer can see; private spaces appear only for their members and for *Manage spaces*. The export of the console lists every space.
- **Privacy**: the recording of devices and browsers is off until it is switched on in the settings. After an update from 1.0.2 it stays on only if the settings were saved with it on.
- Accessibility: tabs and periods are plain links with `aria-current`, the charts show the keyboard focus, and the values reached with the arrow keys are read by screen readers.
- Small screens: the buttons of the periods go on more lines instead of making the page scroll sideways.
- The heading of the module page can be translated; the empty English translation file is gone (English is the source language).
- Documentation: the definitions of the figures are in MANUAL.md; design, tests and development environment in DEVELOPER.md (METRICS.md and DESIGN.md are gone).
- Marketplace: shorter description, 8 screenshots, unused files removed from the package.

1.0.2 (December 11, 2026)
-------------------------
The tags v1.1.0 and v1.1.2 on GitHub were published by mistake and withdrawn: this version contains all of them.

- **Statistics of each space**: the Spaces tab lists the activity of every space in the period (members, new members, content, comments, likes, authors); each space has its own statistics page (menu of the space → Statistics) for its owner and administrators, with the new permission *See the statistics of the space*. The members over time are shown as *Current members, by the day they joined* (who left is not kept by HumHub, so the line never goes down); the activity by space is kept in the cache for 5 minutes on large platforms (`spaceRankingCacheSeconds`).
- **Interactions** tab: private messages (module Mail), reported content by reason and reports open (module Reported Content), friendships. A module not installed, disabled or unreadable is explained on the tab and in the export notes, never an error and never a zero; the other figures go on.
- **Devices and browsers** (Online tab): signed-in users per day by device (computer, smartphone, tablet) and by access (browser or HumHub app, independent of the device), and users by device, access, device and access together, browser and system in the last 30 days. Noted once a day per user as categories only (no user agent, no IP address), kept per user for 35 days, never rebuilt; unknown values are shown as *Other or unknown*; a setting switches the recording off. New table `community_insights_device_day`.
- **Languages and time zones** of the users (Users tab and export), with the defaults of the platform and unknown values marked as such.
- Every new part degrades to a note on its tab when its data cannot be read, and never stops a request, the daily run or the page.
- **Rebuild of the history** safe against repeated requests: never queued twice, a request during a rebuild makes it start over once at its end (data imported in the meantime is included), the button is disabled while it waits or runs, the state is in the Status table, a failure is shown as a warning.
- **Retention of the cohorts** (Engagement tab and export): for each of the 12 most recent cohorts, the share active in the 30 days up to the end of each month after the registration (+0 to +12).
- **Concentration, content only**: the concentration chart shows a second line, the share of the top 10 authors counting only content (posts, wiki pages...), without comments.
- Authors are counted only from published content: drafts, scheduled and deleted content do not make an author.
- The note under the charts says the day the recording started, and the export notes have a *Recording since* row; a module enabled before this version takes it from its oldest measured day.
- Excel export: text cells are written as text, so labels like `+0` are not read as numbers.
- Documentation: the small-community caveat of the concentration, the two concentration lines, the retention table.

1.0.1 (December 5, 2026)
------------------------
- *Authors among the active* (Engagement tab) never shows more than 100%: authors who write without a web session (API, email, console) are not among the active users.
- Documentation: the table of the engagement metrics was split by a paragraph.

1.0.0 (December 4, 2026)
------------------------
First version.

- **Users online** every 5 to 60 minutes from the sessions of HumHub: users with a valid session, users active in the last minutes, guests. Last 24 hours, daily peak and average, average by weekday and hour.
- **Active users** per day, week and month, counted without counting anybody twice, and their ratio (stickiness).
- **Daily figures** of users (by status, never signed in), spaces (by status and visibility), content of every type, comments, likes and files by type (number and storage), recorded by the daily cron job of HumHub.
- **History from the first day**: the days before the installation, and days without measured values, are rebuilt from the creation dates kept by HumHub and marked as rebuilt; measured values are never replaced. Rebuild from the settings or the console.
- **Engagement**: authors per day, week and month, concentration of the contributions in the top 10 authors, spaces alive, members back after an absence, cohorts by month of registration and a heatmap of when the community writes. Authors, concentration and spaces alive are rebuilt for the history too.
- **Signals** on the Overview: the figures of the last 90 days as traffic lights (red, yellow, green), each with what to look at.
- **Tabs** Overview, Engagement, Users, Online, Content, Files, Spaces with tiles, charts and tables; periods of 30 and 90 days, 12 months and since the start; each tile compares the change in the period with the period before.
- **Charts** drawn by the module in SVG, with tooltips, keyboard navigation, a data table under each chart, light and dark theme.
- **Export** of a tab to CSV or Excel, or of all tabs to one Excel workbook; CSV separator configurable.
- **Warnings** when sessions are not in the database, when the cron jobs or the queue do not run, and while the history is rebuilt.
- **Permissions**: figures with *See admin information*, settings with *Manage modules*.
- Console commands (`community-insights/status`, `sample`, `snapshot`, `backfill`, `export`).
- Tables created with the collation of HumHub; only aggregated figures are shown and exported. Besides the aggregated figures, the active days of each user (user and day only) are stored for 62 days, to count nobody twice.
- Translations: English, Italian, German, French, Spanish, Portuguese and Chinese (simplified).
