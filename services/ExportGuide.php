<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\services;

use Yii;

/**
 * The words of the sheet "Guide" of the export of all the tabs: what each
 * sheet contains and which days it refers to, and what the figures mean, for
 * who receives the file and never saw the module. Exporter writes them, for
 * the sheets that are in the file.
 */
class ExportGuide
{
    /** Ids of the sheets that are not tables of a tab (see Report). */
    public const DATA = 'data';
    public const LAST_DAY = 'online-24h';
    public const WEEK = 'heatmap-online';
    public const PUBLISHING = 'heatmap-engagement';
    public const NOTES = 'notes';

    /**
     * What each tab is about.
     */
    public static function tab(string $tab): string
    {
        return match ($tab) {
            Report::TAB_OVERVIEW => Yii::t('CommunityInsightsModule.base', 'How the community grows and how it is used, all together: users, active users, users online, content, files and spaces.'),
            Report::TAB_ENGAGEMENT => Yii::t('CommunityInsightsModule.base', 'Who writes, who only likes and who only reads: the participants per day, week and month, the concentration of the contributions in the top 10 authors, the spaces alive, the members back after an absence, the cohorts by month of registration and when the community writes.'),
            Report::TAB_USERS => Yii::t('CommunityInsightsModule.base', 'Registered users and new users, the active users per day, week and month, the users by status, by language and by time zone.'),
            Report::TAB_GROUPS => Yii::t('CommunityInsightsModule.base', 'The members of the groups of HumHub: how many are active, how many write, what they publish, and the groups compared.'),
            Report::TAB_ONLINE => Yii::t('CommunityInsightsModule.base', 'The users online and active now and per day, the devices, browsers and systems when they are recorded, the sheet of the last 24 hours and the sheet of the weekly pattern (the average users online by weekday and hour).'),
            Report::TAB_CONTENT => Yii::t('CommunityInsightsModule.base', 'The content and the new content by type, the comments and the likes, how much content gets an answer from other users.'),
            Report::TAB_INTERACTIONS => Yii::t('CommunityInsightsModule.base', 'The private messages, the reported content and the friendships, when their modules are enabled.'),
            Report::TAB_FILES => Yii::t('CommunityInsightsModule.base', 'The files by type, their number and their sizes, the storage used.'),
            Report::TAB_SPACES => Yii::t('CommunityInsightsModule.base', 'The spaces by status and by visibility, the new spaces, the activity of each space and the spaces to follow.'),
            default => '',
        };
    }

    /**
     * What a sheet contains and which days it refers to. A table without a
     * text here is a mistake: ExporterTest looks for them.
     *
     * @param int $sampleDays days the samples of the users online are kept
     * @return array{0: string, 1: string}|null
     */
    public static function sheet(string $id, int $sampleDays): ?array
    {
        $period = Yii::t('CommunityInsightsModule.base', 'The period of the export');
        $lastDay = Yii::t('CommunityInsightsModule.base', 'The last day of the period');
        $now = Yii::t('CommunityInsightsModule.base', 'Now, whatever the period');
        $month = Yii::t('CommunityInsightsModule.base', 'The last {days} days, whatever the period', ['days' => 30]);

        return match ($id) {
            self::DATA => [Yii::t('CommunityInsightsModule.base', 'The figures of the charts of this tab, one column each. One row per day, week or month.'), $period],
            'cohorts' => [Yii::t('CommunityInsightsModule.base', 'One row per month of registration: how many users registered, and the percentage of them active in the last 30 days.'), $lastDay],
            'cohorts-triangle' => [Yii::t('CommunityInsightsModule.base', 'One row per month of registration, one column per month after it (+0, +1...): the percentage still active at the end of that month.'),
                Yii::t('CommunityInsightsModule.base', 'Up to yesterday, whatever the period')],
            'users-status' => [Yii::t('CommunityInsightsModule.base', 'How many accounts are enabled, disabled, waiting for approval or deleted.'), $lastDay],
            'users-language', 'users-timezone' => [Yii::t('CommunityInsightsModule.base', 'Enabled users by what they chose in their profile, with the share of the total.'), $now],
            'devices-device', 'devices-access', 'devices-browser', 'devices-os' => [Yii::t('CommunityInsightsModule.base', 'Signed-in users by category, each counted once per row: the shares can add up to more than 100%.'), $month],
            'devices-cross' => [Yii::t('CommunityInsightsModule.base', 'How the users of each kind of device come: with a browser or with the HumHub app. Who used both counts in both.'), $month],
            'groups' => [Yii::t('CommunityInsightsModule.base', 'One row per group of users: its enabled members, how many of them are active or write, and what they published in the period.'), $period],
            'content-types' => [Yii::t('CommunityInsightsModule.base', 'How much content of each type exists, and how much was created in the period.'), $period],
            'files-types' => [Yii::t('CommunityInsightsModule.base', 'Number, size and average size of the files of each type.'), $lastDay],
            'spaces-activity' => [Yii::t('CommunityInsightsModule.base', 'One row per space: its members now, and what was written in it in the period.'), $period],
            'spaces-follow' => [Yii::t('CommunityInsightsModule.base', 'The spaces that went silent or are losing activity, with the reason.'), $month],
            'spaces-status', 'spaces-visibility' => [Yii::t('CommunityInsightsModule.base', 'How many spaces there are of each kind.'), $lastDay],
            self::LAST_DAY => [Yii::t('CommunityInsightsModule.base', 'Users online, active users and guests, one row per sample.'), Yii::t('CommunityInsightsModule.base', 'Last 24 hours')],
            self::WEEK => [Yii::t('CommunityInsightsModule.base', 'Average users online, one row per weekday and one column per hour.'),
                Yii::t('CommunityInsightsModule.base', 'The last {days} days, whatever the period', ['days' => $sampleDays])],
            self::PUBLISHING => [Yii::t('CommunityInsightsModule.base', 'Content created, one row per weekday and one column per hour.'),
                Yii::t('CommunityInsightsModule.base', 'The last {days} days, whatever the period', ['days' => 90])],
            self::NOTES => [Yii::t('CommunityInsightsModule.base', 'The details of this export, and which file extensions belong to each type.'), $period],
            default => null,
        };
    }

    /**
     * The figures whose name is not enough: what they are, and an example of
     * how to read one.
     *
     * @return array<int, array{0: string, 1: string, 2: string}> name, meaning, example
     */
    public static function figures(int $activeMinutes): array
    {
        return [
            [Yii::t('CommunityInsightsModule.base', 'Totals and new figures'),
                Yii::t('CommunityInsightsModule.base', 'The total is what exists, the new figures are what was created. What is deleted leaves the total, so the two do not always match.'),
                Yii::t('CommunityInsightsModule.base', '10 new and 8 more in the total: two were deleted.')],
            [Yii::t('CommunityInsightsModule.base', 'Users online (peak) and (average)'),
                Yii::t('CommunityInsightsModule.base', 'Signed-in users whose session has not ended. HumHub keeps a session open for hours after the last request: online does not mean in front of the screen. The peak is the highest sample of the period, the average is the mean of its samples.'),
                Yii::t('CommunityInsightsModule.base', 'Peak 25: at the busiest moment, 25 users had an open session.')],
            [Yii::t('CommunityInsightsModule.base', 'Active users (peak)'),
                Yii::t('CommunityInsightsModule.base', 'Users with a request in the {minutes} minutes before a sample: who was really using the platform.', ['minutes' => $activeMinutes]),
                Yii::t('CommunityInsightsModule.base', 'Peak 12: at most 12 users were using the platform in the same minutes.')],
            [Yii::t('CommunityInsightsModule.base', 'Daily, weekly and monthly active users'),
                Yii::t('CommunityInsightsModule.base', 'Different users with a request on the day, in the 7 days and in the 30 days up to it. Each user counts once, however often they come. Per week or month, the daily ones are the average per day.'),
                Yii::t('CommunityInsightsModule.base', 'Monthly 69: 69 different people came in the last 30 days.')],
            [Yii::t('CommunityInsightsModule.base', 'Stickiness'),
                Yii::t('CommunityInsightsModule.base', 'Daily active users divided by monthly active users, in percent. On the page of the module it is the average of the last 30 days of the period; here it can be computed from the two columns.'),
                Yii::t('CommunityInsightsModule.base', '34%: on an average day, one in three of the users of the month comes.')],
            [Yii::t('CommunityInsightsModule.base', 'Participants'),
                Yii::t('CommunityInsightsModule.base', 'Users who wrote content or a comment, or gave a like. Who only reads is not counted.'),
                Yii::t('CommunityInsightsModule.base', '45 per month: 45 different people took part in the last 30 days.')],
            [Yii::t('CommunityInsightsModule.base', 'Who writes and who only likes'),
                Yii::t('CommunityInsightsModule.base', 'The participants in two parts: who wrote content or comments, and who gave likes without writing. Each user once per period.'),
                Yii::t('CommunityInsightsModule.base', '34 and 11: of 45 people who took part, 11 only gave likes.')],
            [Yii::t('CommunityInsightsModule.base', 'New users in their first {days} days', ['days' => People::DAYS]),
                Yii::t('CommunityInsightsModule.base', 'What the new users did in the {days} days after the registration: wrote, only liked, or nothing.', ['days' => People::DAYS]),
                Yii::t('CommunityInsightsModule.base', 'Nothing 20 out of 39: half of the new users did not start.')],
            [Metrics::label(Metrics::AUTHORS_CONCENTRATION),
                Yii::t('CommunityInsightsModule.base', 'How much of the content and comments of the last 30 days comes from the 10 users who wrote most. The other column counts the content only.'),
                Yii::t('CommunityInsightsModule.base', '61%: ten people write more than half of it. From 70% on, the community depends on a few.')],
            [Metrics::label(Metrics::SPACES_ACTIVE),
                Yii::t('CommunityInsightsModule.base', 'Spaces with something published in the last 30 days.'),
                Yii::t('CommunityInsightsModule.base', '4 out of 7 spaces: in three of them nothing was published for a month.')],
            [Metrics::label(Metrics::USERS_REACTIVATED),
                Yii::t('CommunityInsightsModule.base', 'Users who came back after at least 30 days without a request.'),
                Yii::t('CommunityInsightsModule.base', '3 in a week: three users who seemed lost are back.')],
            [Yii::t('CommunityInsightsModule.base', 'Cohorts by month of registration'),
                Yii::t('CommunityInsightsModule.base', 'A cohort is the group of the users who registered in the same month. The percentage says how many of them are still active.'),
                Yii::t('CommunityInsightsModule.base', '40% under +3: three months after the registration, 40 users out of 100 were still active.')],
            [Yii::t('CommunityInsightsModule.base', 'Answers to the content'),
                Yii::t('CommunityInsightsModule.base', 'Published content by what other users did in the {days} days after it: commented, only liked, or nothing.', ['days' => Answers::DAYS]),
                Yii::t('CommunityInsightsModule.base', 'No answer 10 out of 50: one content in five got no reaction.')],
            [Metrics::label(Metrics::REPORTS_OPEN),
                Yii::t('CommunityInsightsModule.base', 'Reports that no administrator has handled yet. The new reports are the ones made in the period.'),
                Yii::t('CommunityInsightsModule.base', '5 new and 0 open: all of them were handled.')],
        ];
    }
}
