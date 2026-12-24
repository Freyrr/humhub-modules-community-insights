<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\services;

use humhub\modules\content\components\ContentActiveRecord;
use humhub\modules\space\models\Space;
use humhub\modules\user\models\User;
use Throwable;
use Yii;

/**
 * The metrics recorded in the daily table, with how they are summed up over
 * a week or a month and their labels. The definitions are documented in
 * docs/MANUAL.md (Definition of the figures).
 */
class Metrics
{
    // Totals: the state at the daily run.
    public const USERS_TOTAL = 'users.total';
    public const USERS_STATUS = 'users.status';
    public const USERS_NEVER_LOGGED_IN = 'users.never_logged_in';
    public const SPACES_TOTAL = 'spaces.total';
    public const SPACES_STATUS = 'spaces.status';
    public const SPACES_VISIBILITY = 'spaces.visibility';
    public const CONTENT_TOTAL = 'content.total';
    public const COMMENTS_TOTAL = 'comments.total';
    public const LIKES_TOTAL = 'likes.total';
    public const FILES_COUNT = 'files.count';
    public const FILES_SIZE = 'files.size';

    // Flows: what was created on the day.
    public const USERS_NEW = 'users.new';
    public const SPACES_NEW = 'spaces.new';
    public const CONTENT_NEW = 'content.new';
    public const COMMENTS_NEW = 'comments.new';
    public const LIKES_NEW = 'likes.new';
    public const FILES_NEW = 'files.new';
    public const FILES_NEW_SIZE = 'files.new_size';

    // Engagement: who writes, computed from what was created.
    public const AUTHORS_DAY = 'authors.day';
    public const AUTHORS_WEEK = 'authors.week';
    public const AUTHORS_MONTH = 'authors.month';
    public const AUTHORS_CONCENTRATION = 'authors.concentration';
    public const AUTHORS_CONCENTRATION_CONTENT = 'authors.concentration_content';
    public const SPACES_ACTIVE = 'spaces.active';
    public const USERS_REACTIVATED = 'users.reactivated';
    public const COHORT_SIZE = 'cohort.size';
    public const COHORT_ACTIVE = 'cohort.active';

    // Interactions: from other modules, when they are installed (see Interactions).
    public const MESSAGES_NEW = 'messages.new';
    public const MESSAGES_SENDERS = 'messages.senders';
    public const MESSAGES_CONVERSATIONS = 'messages.conversations';
    public const REPORTS_NEW = 'reports.new';
    public const REPORTS_OPEN = 'reports.open';
    public const FRIENDSHIPS_NEW = 'friendships.new';

    // Devices: from the requests of the signed-in users (see Devices).
    public const DEVICES_TYPE = 'devices.type';
    public const DEVICES_ACCESS = 'devices.access';
    public const DEVICES_BROWSER = 'devices.browser';
    public const DEVICES_OS = 'devices.os';

    // Profiles: the state at the daily run.
    public const USERS_LANGUAGE = 'users.language';
    public const USERS_TIMEZONE = 'users.timezone';

    // Activity: from the samples of the sessions.
    public const ACTIVE_DAY = 'active.day';
    public const ACTIVE_WEEK = 'active.week';
    public const ACTIVE_MONTH = 'active.month';
    public const ONLINE_MAX = 'online.max';
    public const ONLINE_AVG = 'online.avg';
    public const ONLINE_ACTIVE_MAX = 'online.active_max';
    public const ONLINE_GUESTS_MAX = 'online.guests_max';

    /** Value of the last day of the period (a total). */
    public const AGG_LAST = 'last';
    /** Sum of the days of the period (a flow). */
    public const AGG_SUM = 'sum';
    /** Highest value of the days of the period. */
    public const AGG_MAX = 'max';
    /** Average of the days of the period that have a value. */
    public const AGG_AVG = 'avg';

    public const UNIT_COUNT = 'count';
    public const UNIT_BYTES = 'bytes';

    /** Dimension values of users.status. */
    public const USER_STATUSES = [
        User::STATUS_ENABLED => 'enabled',
        User::STATUS_DISABLED => 'disabled',
        User::STATUS_NEED_APPROVAL => 'need_approval',
        User::STATUS_SOFT_DELETED => 'soft_deleted',
    ];

    /** Dimension values of spaces.status. */
    public const SPACE_STATUSES = [
        Space::STATUS_ENABLED => 'enabled',
        Space::STATUS_ARCHIVED => 'archived',
        Space::STATUS_DISABLED => 'disabled',
    ];

    /** Dimension values of spaces.visibility. */
    public const SPACE_VISIBILITIES = [
        Space::VISIBILITY_NONE => 'private',
        Space::VISIBILITY_REGISTERED_ONLY => 'registered',
        Space::VISIBILITY_ALL => 'public',
    ];

    /**
     * How each metric is summed up over a period of several days.
     */
    public static function aggregation(string $metric): string
    {
        return match ($metric) {
            self::USERS_NEW, self::SPACES_NEW, self::CONTENT_NEW, self::COMMENTS_NEW,
            self::LIKES_NEW, self::FILES_NEW, self::FILES_NEW_SIZE => self::AGG_SUM,
            self::ONLINE_MAX, self::ONLINE_ACTIVE_MAX, self::ONLINE_GUESTS_MAX => self::AGG_MAX,
            self::ONLINE_AVG, self::ACTIVE_DAY, self::AUTHORS_DAY => self::AGG_AVG,
            self::USERS_REACTIVATED => self::AGG_SUM,
            self::MESSAGES_NEW, self::MESSAGES_CONVERSATIONS, self::REPORTS_NEW, self::FRIENDSHIPS_NEW => self::AGG_SUM,
            self::MESSAGES_SENDERS => self::AGG_AVG,
            self::DEVICES_TYPE, self::DEVICES_ACCESS, self::DEVICES_BROWSER, self::DEVICES_OS => self::AGG_AVG,
            default => self::AGG_LAST,
        };
    }

    public static function unit(string $metric): string
    {
        return in_array($metric, [self::FILES_SIZE, self::FILES_NEW_SIZE], true) ? self::UNIT_BYTES : self::UNIT_COUNT;
    }

    /**
     * Totals rebuilt for the days before the module was installed.
     *
     * @return array<string, string> total => flow it is the running sum of
     */
    public static function rebuiltTotals(): array
    {
        return [
            self::USERS_TOTAL => self::USERS_NEW,
            self::SPACES_TOTAL => self::SPACES_NEW,
            self::CONTENT_TOTAL => self::CONTENT_NEW,
            self::COMMENTS_TOTAL => self::COMMENTS_NEW,
            self::LIKES_TOTAL => self::LIKES_NEW,
            self::FILES_COUNT => self::FILES_NEW,
            self::FILES_SIZE => self::FILES_NEW_SIZE,
        ];
    }

    public static function label(string $metric): string
    {
        return match ($metric) {
            self::USERS_TOTAL => Yii::t('CommunityInsightsModule.base', 'Users'),
            self::USERS_STATUS => Yii::t('CommunityInsightsModule.base', 'Users by status'),
            self::USERS_NEVER_LOGGED_IN => Yii::t('CommunityInsightsModule.base', 'Never signed in'),
            self::USERS_NEW => Yii::t('CommunityInsightsModule.base', 'New users'),
            self::SPACES_TOTAL => Yii::t('CommunityInsightsModule.base', 'Spaces'),
            self::SPACES_STATUS => Yii::t('CommunityInsightsModule.base', 'Spaces by status'),
            self::SPACES_VISIBILITY => Yii::t('CommunityInsightsModule.base', 'Spaces by visibility'),
            self::SPACES_NEW => Yii::t('CommunityInsightsModule.base', 'New spaces'),
            self::CONTENT_TOTAL => Yii::t('CommunityInsightsModule.base', 'Content'),
            self::CONTENT_NEW => Yii::t('CommunityInsightsModule.base', 'New content'),
            self::COMMENTS_TOTAL => Yii::t('CommunityInsightsModule.base', 'Comments'),
            self::COMMENTS_NEW => Yii::t('CommunityInsightsModule.base', 'New comments'),
            self::LIKES_TOTAL => Yii::t('CommunityInsightsModule.base', 'Likes'),
            self::LIKES_NEW => Yii::t('CommunityInsightsModule.base', 'New likes'),
            self::FILES_COUNT => Yii::t('CommunityInsightsModule.base', 'Files'),
            self::FILES_SIZE => Yii::t('CommunityInsightsModule.base', 'Storage used by files'),
            self::FILES_NEW => Yii::t('CommunityInsightsModule.base', 'Files uploaded'),
            self::FILES_NEW_SIZE => Yii::t('CommunityInsightsModule.base', 'Size of the files uploaded'),
            self::ACTIVE_DAY => Yii::t('CommunityInsightsModule.base', 'Daily active users'),
            self::ACTIVE_WEEK => Yii::t('CommunityInsightsModule.base', 'Weekly active users'),
            self::ACTIVE_MONTH => Yii::t('CommunityInsightsModule.base', 'Monthly active users'),
            self::ONLINE_MAX => Yii::t('CommunityInsightsModule.base', 'Users online (peak)'),
            self::ONLINE_AVG => Yii::t('CommunityInsightsModule.base', 'Users online (average)'),
            self::ONLINE_ACTIVE_MAX => Yii::t('CommunityInsightsModule.base', 'Active users (peak)'),
            self::ONLINE_GUESTS_MAX => Yii::t('CommunityInsightsModule.base', 'Guests (peak)'),
            self::AUTHORS_DAY => Yii::t('CommunityInsightsModule.base', 'Participants per day'),
            self::AUTHORS_WEEK => Yii::t('CommunityInsightsModule.base', 'Participants per week'),
            self::AUTHORS_MONTH => Yii::t('CommunityInsightsModule.base', 'Participants per month'),
            self::AUTHORS_CONCENTRATION => Yii::t('CommunityInsightsModule.base', 'Share of the top 10 authors (%)'),
            self::AUTHORS_CONCENTRATION_CONTENT => Yii::t('CommunityInsightsModule.base', 'Top 10 share, content only (%)'),
            self::SPACES_ACTIVE => Yii::t('CommunityInsightsModule.base', 'Spaces alive'),
            self::USERS_REACTIVATED => Yii::t('CommunityInsightsModule.base', 'Users back after a month'),
            self::COHORT_SIZE => Yii::t('CommunityInsightsModule.base', 'Users of the cohort'),
            self::COHORT_ACTIVE => Yii::t('CommunityInsightsModule.base', 'Cohort active in the last 30 days (%)'),
            self::MESSAGES_NEW => Yii::t('CommunityInsightsModule.base', 'Private messages sent'),
            self::MESSAGES_SENDERS => Yii::t('CommunityInsightsModule.base', 'Users who sent messages per day'),
            self::MESSAGES_CONVERSATIONS => Yii::t('CommunityInsightsModule.base', 'New conversations'),
            self::REPORTS_NEW => Yii::t('CommunityInsightsModule.base', 'New reports'),
            self::REPORTS_OPEN => Yii::t('CommunityInsightsModule.base', 'Reports open'),
            self::FRIENDSHIPS_NEW => Yii::t('CommunityInsightsModule.base', 'New friendships'),
            self::DEVICES_TYPE => Yii::t('CommunityInsightsModule.base', 'Users per day by device'),
            self::DEVICES_ACCESS => Yii::t('CommunityInsightsModule.base', 'Users per day by access'),
            self::DEVICES_BROWSER => Yii::t('CommunityInsightsModule.base', 'Users per day by browser'),
            self::DEVICES_OS => Yii::t('CommunityInsightsModule.base', 'Users per day by system'),
            self::USERS_LANGUAGE => Yii::t('CommunityInsightsModule.base', 'Users by language'),
            self::USERS_TIMEZONE => Yii::t('CommunityInsightsModule.base', 'Users by time zone'),
            default => $metric,
        };
    }

    /**
     * Label of a dimension value of a metric.
     */
    public static function dimensionLabel(string $metric, string $dimension): string
    {
        return match ($metric) {
            self::USERS_STATUS => match ($dimension) {
                'enabled' => Yii::t('CommunityInsightsModule.base', 'Enabled'),
                'disabled' => Yii::t('CommunityInsightsModule.base', 'Disabled'),
                'need_approval' => Yii::t('CommunityInsightsModule.base', 'Waiting for approval'),
                'soft_deleted' => Yii::t('CommunityInsightsModule.base', 'Deleted (profile kept)'),
                default => $dimension,
            },
            self::SPACES_STATUS => match ($dimension) {
                'enabled' => Yii::t('CommunityInsightsModule.base', 'Active'),
                'archived' => Yii::t('CommunityInsightsModule.base', 'Archived'),
                'disabled' => Yii::t('CommunityInsightsModule.base', 'Disabled'),
                default => $dimension,
            },
            self::SPACES_VISIBILITY => match ($dimension) {
                'private' => Yii::t('CommunityInsightsModule.base', 'Private'),
                'registered' => Yii::t('CommunityInsightsModule.base', 'Registered users only'),
                'public' => Yii::t('CommunityInsightsModule.base', 'Public'),
                default => $dimension,
            },
            self::REPORTS_NEW => match ($dimension) {
                'wrong_space' => Yii::t('CommunityInsightsModule.base', 'Wrong space'),
                'offensive' => Yii::t('CommunityInsightsModule.base', 'Offensive'),
                'spam' => Yii::t('CommunityInsightsModule.base', 'Spam'),
                'misleading' => Yii::t('CommunityInsightsModule.base', 'Misleading'),
                'filter' => Yii::t('CommunityInsightsModule.base', 'Profanity filter'),
                default => Yii::t('CommunityInsightsModule.base', 'Other'),
            },
            self::DEVICES_TYPE => Devices::label('device', $dimension),
            self::DEVICES_ACCESS => Devices::label('access', $dimension),
            self::DEVICES_BROWSER => Devices::label('browser', $dimension),
            self::DEVICES_OS => Devices::label('os', $dimension),
            self::USERS_LANGUAGE => self::languageLabel($dimension),
            self::USERS_TIMEZONE => match (true) {
                $dimension === 'default' => Yii::t('CommunityInsightsModule.base', 'Time zone of the platform ({timeZone})', ['timeZone' => (string)(Yii::$app->settings->get('defaultTimeZone') ?: Yii::$app->timeZone)]),
                in_array($dimension, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true) => $dimension,
                default => Yii::t('CommunityInsightsModule.base', '{code} (unknown)', ['code' => $dimension]),
            },
            self::CONTENT_TOTAL, self::CONTENT_NEW => self::contentTypeLabel($dimension),
            self::FILES_COUNT, self::FILES_SIZE, self::FILES_NEW, self::FILES_NEW_SIZE => FileCategory::label($dimension),
            default => $dimension,
        };
    }

    /**
     * Name of a language of HumHub ("Italiano"); "default" is the language
     * of the platform, for users who never chose one.
     */
    public static function languageLabel(string $code, bool $allowDefault = true): string
    {
        if ($code === 'default' && $allowDefault) {
            return Yii::t('CommunityInsightsModule.base', 'Language of the platform ({language})', ['language' => self::languageLabel(
                // Never chosen (e.g. installed from the console): HumHub speaks English (US).
                (string)(Yii::$app->settings->get('defaultLanguage') ?: 'en-US'), false)]);
        }
        $languages = Yii::$app->params['availableLanguages'] ?? [];
        if (is_array($languages) && isset($languages[$code])) {
            return (string)$languages[$code];
        }

        // A language HumHub no longer offers: its code, marked as such.
        return Yii::t('CommunityInsightsModule.base', '{code} (not available)', ['code' => $code]);
    }

    /**
     * Name of a content type, as HumHub shows it ("Post", "Wiki page"...).
     * A class of a module that is no longer installed keeps its short name.
     */
    public static function contentTypeLabel(string $class): string
    {
        static $labels = [];
        if (!isset($labels[$class])) {
            $label = null;
            try {
                if (class_exists($class) && is_subclass_of($class, ContentActiveRecord::class)) {
                    $label = (new $class())->getContentName();
                }
            } catch (Throwable) {
            }
            $short = strrchr($class, '\\');
            $labels[$class] = is_string($label) && $label !== '' ? $label : ($short === false ? $class : substr($short, 1));
        }

        return $labels[$class];
    }
}
