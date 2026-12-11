<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\services;

use humhub\helpers\DeviceDetectorHelper;
use humhub\modules\communityInsights\models\DeviceDay;
use humhub\modules\communityInsights\Module;
use Throwable;
use Yii;
use yii\db\Query;

/**
 * Kinds of device, browser and system of the signed-in users.
 *
 * At the first request of the day of a signed-in user (and again only if
 * the browser changes), the request is reduced to four categories: the
 * device (computer, smartphone, tablet), the access (a browser or the
 * HumHub app, which HumHub recognises), the browser family and the system
 * family; one row is added to the device table. The device and the access
 * are independent: the app on a phone is a smartphone reached by the app. The user agent and the IP are
 * never stored. A note in the session avoids any query on the other
 * requests. The daily run turns the rows of the day into counts; the rows
 * are deleted after Module::$deviceDayRetentionDays days. Guests are not
 * counted (mostly bots and search engines).
 */
class Devices
{
    public const DEVICES = ['desktop', 'mobile', 'tablet', 'other'];
    public const ACCESSES = ['browser', 'app'];
    /** "app": the browser built into the HumHub app, whatever engine it uses. */
    public const BROWSERS = ['chrome', 'edge', 'firefox', 'safari', 'samsung', 'opera', 'app', 'other'];

    /** Columns of the device table and their metrics. */
    public const COLUMNS = [
        'device' => Metrics::DEVICES_TYPE,
        'access' => Metrics::DEVICES_ACCESS,
        'browser' => Metrics::DEVICES_BROWSER,
        'os' => Metrics::DEVICES_OS,
    ];
    public const SYSTEMS = ['windows', 'macos', 'ios', 'android', 'linux', 'chromeos', 'other'];

    /** Setting: record the devices (1, default) or not (0). */
    public const SETTING_ENABLED = 'recordDevices';
    /** Setting: the first day with devices recorded (Y-m-d). */
    public const SETTING_SINCE = 'devicesSince';

    /** Key in the session: day and hash of the user agent already recorded. */
    private const SESSION_KEY = 'communityInsights.device';

    private Module $module;

    public function __construct(?Module $module = null)
    {
        $this->module = $module ?? Yii::$app->getModule('community-insights');
    }

    public function isEnabled(): bool
    {
        return (string)$this->module->settings->get(self::SETTING_ENABLED, '1') !== '0';
    }

    /**
     * Device, access, browser and system of a request, as categories.
     * $app: the request comes from the HumHub app (HumHub tells it); the
     * device is read from the user agent of its built-in browser as for any
     * other browser.
     *
     * @return array{device: string, access: string, browser: string, os: string}
     */
    public static function classify(string $userAgent, bool $app = false): array
    {
        $ua = $userAgent;
        $os = match (true) {
            str_contains($ua, 'Windows') => 'windows',
            str_contains($ua, 'CrOS') => 'chromeos',
            (bool)preg_match('/iPhone|iPad|iPod/', $ua) => 'ios',
            str_contains($ua, 'Android') => 'android',
            (bool)preg_match('/Macintosh|Mac OS X/', $ua) => 'macos',
            (bool)preg_match('/Linux|X11/', $ua) => 'linux',
            default => 'other',
        };
        // The order matters: Edge, Opera and Samsung Internet also say Chrome
        // and Safari; Chrome also says Safari.
        $browser = match (true) {
            $app => 'app',
            (bool)preg_match('#Edg(e|A|iOS)?/#', $ua) => 'edge',
            (bool)preg_match('#OPR/|Opera#', $ua) => 'opera',
            str_contains($ua, 'SamsungBrowser') => 'samsung',
            (bool)preg_match('#Firefox/|FxiOS/#', $ua) => 'firefox',
            (bool)preg_match('#Chrome/|CriOS/|Chromium/#', $ua) => 'chrome',
            str_contains($ua, 'Safari/') && str_contains($ua, 'Version/') => 'safari',
            default => 'other',
        };
        $device = match (true) {
            // No user agent, or a tool (curl, a script): unknown.
            trim($ua) === '' || !str_contains($ua, 'Mozilla/') => 'other',
            (bool)preg_match('/iPad|Tablet|PlayBook|Silk/', $ua) || ($os === 'android' && !str_contains($ua, 'Mobile')) => 'tablet',
            (bool)preg_match('/Mobi|iPhone|iPod|Android/', $ua) => 'mobile',
            default => 'desktop',
        };

        return ['device' => $device, 'access' => $app ? 'app' : 'browser', 'browser' => $browser, 'os' => $os];
    }

    /**
     * Called before every action of the web application: records the
     * signed-in user once per day and browser. Never throws.
     */
    public function recordRequest(): void
    {
        try {
            $app = Yii::$app;
            if (!$app instanceof \yii\web\Application || $app->user->isGuest || !$this->isEnabled()) {
                return;
            }
            $userAgent = (string)$app->request->userAgent;
            $userId = (int)$app->user->id;
            $today = date('Y-m-d');
            $mark = $today . '|' . md5($userAgent);
            // A request with a session asks the session; one without (an API
            // token) has nothing kept from the request before: it asks the
            // cache of HumHub, so that it does not try the insert every time.
            $useSession = $app->user->enableSession;
            $cacheKey = ['community-insights.device', $userId, $mark];
            if ($useSession ? $app->session->get(self::SESSION_KEY) === $mark : $app->cache->get($cacheKey) !== false) {
                return;
            }
            $this->record($userId, $userAgent, DeviceDetectorHelper::isAppRequest());
            if ($useSession) {
                $app->session->set(self::SESSION_KEY, $mark);
            } else {
                $app->cache->set($cacheKey, 1, max(60, strtotime('tomorrow') - time()));
            }
        } catch (Throwable $e) {
            Yii::error($e, 'community-insights');
        }
    }

    /**
     * Adds the row of a user, day and device (once: the key is unique).
     */
    public function record(int $userId, string $userAgent, bool $app = false, ?int $now = null): void
    {
        $kind = self::classify($userAgent, $app);
        $params = [];
        $sql = Yii::$app->db->getQueryBuilder()->insert(DeviceDay::tableName(), [
            'day' => date('Y-m-d', $now ?? time()),
            'user_id' => $userId,
            'device' => $kind['device'],
            'access' => $kind['access'],
            'browser' => $kind['browser'],
            'os' => $kind['os'],
        ], $params);
        Yii::$app->db->createCommand(preg_replace('/^INSERT INTO/', 'INSERT IGNORE INTO', $sql), $params)->execute();
    }

    /**
     * Users per device, access, browser and system on a day, each counted once per
     * category. Empty when nothing was recorded on that day (recording
     * switched off): nothing is written, not zeros.
     *
     * @return array<string, array<string, int>> metric => category => users
     */
    public function daily(string $day): array
    {
        $values = [];
        foreach (self::COLUMNS as $column => $metric) {
            $rows = (new Query())
                ->select([$column, 'n' => 'COUNT(DISTINCT user_id)'])
                ->from(DeviceDay::tableName())
                ->where(['day' => $day])
                ->groupBy($column)
                ->all();
            foreach ($rows as $row) {
                $key = self::known($column, (string)$row[$column]);
                $values[$metric][$key] = ($values[$metric][$key] ?? 0) + (int)$row['n'];
            }
        }

        return $values;
    }

    /**
     * Users per category in the 30 days up to $to, each counted once per
     * category, all the users with a recorded device, and the users per
     * device and access ("cross": device => access => users).
     *
     * @return array{users: int, device: array<string, int>, access: array<string, int>, browser: array<string, int>, os: array<string, int>, cross: array<string, array<string, int>>}
     */
    public function lastDays(string $to, int $days = 30): array
    {
        $from = date('Y-m-d', strtotime($to . ' -' . ($days - 1) . ' days'));
        $base = static fn() => (new Query())->from(DeviceDay::tableName())->where(['between', 'day', $from, $to]);
        $result = ['users' => (int)$base()->select('COUNT(DISTINCT user_id)')->scalar()];
        foreach (array_keys(self::COLUMNS) as $column) {
            $result[$column] = [];
            foreach ($base()->select([$column, 'n' => 'COUNT(DISTINCT user_id)'])->groupBy($column)->orderBy(['n' => SORT_DESC])->all() as $row) {
                $key = self::known($column, (string)$row[$column]);
                $result[$column][$key] = ($result[$column][$key] ?? 0) + (int)$row['n'];
            }
            arsort($result[$column]);
        }
        $result['cross'] = [];
        foreach ($base()->select(['device', 'access', 'n' => 'COUNT(DISTINCT user_id)'])->groupBy(['device', 'access'])->all() as $row) {
            $device = self::known('device', (string)$row['device']);
            $access = self::known('access', (string)$row['access']);
            $result['cross'][$device][$access] = ($result['cross'][$device][$access] ?? 0) + (int)$row['n'];
        }

        return $result;
    }

    /**
     * A category as recorded, or "other" when it is not one this version
     * knows (a row written by another version, a value changed by hand).
     */
    public static function known(string $kind, string $value): string
    {
        $known = match ($kind) {
            'device' => self::DEVICES,
            'access' => self::ACCESSES,
            'browser' => self::BROWSERS,
            'os' => self::SYSTEMS,
            default => [],
        };

        if (in_array($value, $known, true)) {
            return $value;
        }

        // The access is a browser unless HumHub said it was the app.
        return $kind === 'access' ? 'browser' : 'other';
    }

    /**
     * The first day with devices recorded, kept also after its rows are
     * deleted.
     */
    public function since(): ?string
    {
        $since = $this->module->settings->get(self::SETTING_SINCE);
        if (is_string($since) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $since) === 1) {
            return $since;
        }
        $first = (new Query())->from(DeviceDay::tableName())->min('day');
        if ($first === null || $first === false) {
            return null;
        }
        $this->module->settings->set(self::SETTING_SINCE, (string)$first);

        return (string)$first;
    }

    /**
     * @return int rows deleted
     */
    public function purge(int $now): int
    {
        return DeviceDay::deleteAll(['<', 'day', date('Y-m-d', $now - $this->module->deviceDayRetentionDays * 86400)]);
    }

    public static function label(string $kind, string $value): string
    {
        return match ($kind . '.' . self::known($kind, $value)) {
            'device.desktop' => Yii::t('CommunityInsightsModule.base', 'Computer'),
            'device.mobile' => Yii::t('CommunityInsightsModule.base', 'Smartphone'),
            'device.tablet' => Yii::t('CommunityInsightsModule.base', 'Tablet'),
            'device.other' => Yii::t('CommunityInsightsModule.base', 'Unknown'),
            'access.browser' => Yii::t('CommunityInsightsModule.base', 'Browser'),
            'access.app' => Yii::t('CommunityInsightsModule.base', 'HumHub app'),
            'browser.app' => Yii::t('CommunityInsightsModule.base', 'HumHub app'),
            'browser.chrome' => 'Chrome',
            'browser.edge' => 'Edge',
            'browser.firefox' => 'Firefox',
            'browser.safari' => 'Safari',
            'browser.samsung' => 'Samsung Internet',
            'browser.opera' => 'Opera',
            'os.windows' => 'Windows',
            'os.macos' => 'macOS',
            'os.ios' => 'iOS / iPadOS',
            'os.android' => 'Android',
            'os.linux' => 'Linux',
            'os.chromeos' => 'ChromeOS',
            default => Yii::t('CommunityInsightsModule.base', 'Other or unknown'),
        };
    }
}
