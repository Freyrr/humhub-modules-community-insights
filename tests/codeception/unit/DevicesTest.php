<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\unit;

use communityInsights\InsightsTestCase;
use humhub\modules\communityInsights\models\ConfigureForm;
use humhub\modules\communityInsights\models\DailyValue;
use humhub\modules\communityInsights\models\DeviceDay;
use humhub\modules\communityInsights\services\Devices;
use humhub\modules\communityInsights\services\Metrics;
use humhub\modules\communityInsights\services\Report;
use humhub\modules\communityInsights\services\Snapshot;
use yii\db\Query;

/**
 * Devices, browsers and systems: categories only, once per user and day,
 * counted every night, kept per user only for a few weeks.
 */
class DevicesTest extends InsightsTestCase
{
    private const WINDOWS_CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
    private const WINDOWS_EDGE = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0';
    private const IPHONE_SAFARI = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1';
    private const IPAD_SAFARI = 'Mozilla/5.0 (iPad; CPU OS 17_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.6 Mobile/15E148 Safari/604.1';
    private const ANDROID_SAMSUNG = 'Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/26.0 Chrome/122.0.0.0 Mobile Safari/537.36';
    private const ANDROID_TABLET = 'Mozilla/5.0 (Linux; Android 13; SM-X700) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
    private const MAC_FIREFOX = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14.6; rv:133.0) Gecko/20100101 Firefox/133.0';
    private const LINUX_OPERA = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36 OPR/115.0.0.0';
    private const CHROMEBOOK = 'Mozilla/5.0 (X11; CrOS x86_64 14541.0.0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    protected function _before()
    {
        parent::_before();
        // Off by default (see testTheRecordingIsOptIn()).
        $this->module()->settings->set(Devices::SETTING_ENABLED, 1);
    }

    public function testUserAgentsAreReducedToCategories(): void
    {
        $cases = [
            [self::WINDOWS_CHROME, false, 'desktop', 'browser', 'chrome', 'windows'],
            [self::WINDOWS_EDGE, false, 'desktop', 'browser', 'edge', 'windows'],
            [self::IPHONE_SAFARI, false, 'mobile', 'browser', 'safari', 'ios'],
            [self::IPAD_SAFARI, false, 'tablet', 'browser', 'safari', 'ios'],
            [self::ANDROID_SAMSUNG, false, 'mobile', 'browser', 'samsung', 'android'],
            [self::ANDROID_TABLET, false, 'tablet', 'browser', 'chrome', 'android'],
            [self::MAC_FIREFOX, false, 'desktop', 'browser', 'firefox', 'macos'],
            [self::LINUX_OPERA, false, 'desktop', 'browser', 'opera', 'linux'],
            [self::CHROMEBOOK, false, 'desktop', 'browser', 'chrome', 'chromeos'],
            // The HumHub app: the device from the user agent of its built-in
            // browser, a phone or a tablet like any other.
            [self::IPHONE_SAFARI, true, 'mobile', 'app', 'app', 'ios'],
            [self::IPAD_SAFARI, true, 'tablet', 'app', 'app', 'ios'],
            [self::ANDROID_TABLET, true, 'tablet', 'app', 'app', 'android'],
            ['', true, 'other', 'app', 'app', 'other'],
            ['', false, 'other', 'browser', 'other', 'other'],
            ['curl/8.5.0', false, 'other', 'browser', 'other', 'other'],
            ['Mozilla/5.0 (PlayStation 5) AppleWebKit/605.1.15', false, 'desktop', 'browser', 'other', 'other'],
        ];
        foreach ($cases as [$ua, $app, $device, $access, $browser, $os]) {
            $this->assertSame(['device' => $device, 'access' => $access, 'browser' => $browser, 'os' => $os], Devices::classify($ua, $app), $ua);
        }
    }

    public function testAUserIsRecordedOncePerDayAndDeviceWithoutTheUserAgent(): void
    {
        $devices = new Devices($this->module());
        $day = strtotime('2026-03-01 09:00');
        $devices->record(1, self::WINDOWS_CHROME, false, $day);
        $devices->record(1, self::WINDOWS_CHROME, false, $day + 3600);
        $devices->record(1, self::IPHONE_SAFARI, false, $day + 7200);
        $devices->record(2, self::IPHONE_SAFARI, false, $day);
        $devices->record(2, self::IPHONE_SAFARI, true, $day + 600);
        $devices->record(2, self::IPHONE_SAFARI, false, strtotime('2026-03-02 09:00'));

        $this->assertSame(4, (int)DeviceDay::find()->where(['day' => '2026-03-01'])->count());
        $columns = array_keys(\Yii::$app->db->getTableSchema(DeviceDay::tableName(), true)->columns);
        $this->assertSame(['day', 'user_id', 'device', 'access', 'browser', 'os'], $columns);

        $daily = $devices->daily('2026-03-01');
        $this->assertSame(['desktop' => 1, 'mobile' => 2], $this->sorted($daily[Metrics::DEVICES_TYPE]));
        $this->assertSame(['app' => 1, 'browser' => 2], $this->sorted($daily[Metrics::DEVICES_ACCESS]));
        $this->assertSame(['app' => 1, 'chrome' => 1, 'safari' => 2], $this->sorted($daily[Metrics::DEVICES_BROWSER]));
        $this->assertSame(['ios' => 2, 'windows' => 1], $this->sorted($daily[Metrics::DEVICES_OS]));
        $this->assertSame([], $devices->daily('2026-02-28'));

        $last = $devices->lastDays('2026-03-02');
        $this->assertSame(2, $last['users']);
        $this->assertSame(['mobile' => 2, 'desktop' => 1], $last['device']);
        // User 2 used the phone with the browser and with the app.
        $this->assertSame(['app' => 1, 'browser' => 2], $this->sorted($last['cross']['mobile']));
    }

    /**
     * Many users, phones and computers, browser and app, some on two devices
     * or both ways on the same day: every count is checked against one made
     * here from the same visits, and the two splits (by device, by access)
     * must add up with their cross table.
     */
    public function testTheSumsAreConsistentAcrossDeviceAndAccess(): void
    {
        mt_srand(7);
        $agents = [self::WINDOWS_CHROME, self::MAC_FIREFOX, self::IPHONE_SAFARI, self::ANDROID_SAMSUNG, self::IPAD_SAFARI, self::ANDROID_TABLET, 'curl/8.5.0'];
        $userIds = array_map('intval', (new Query())->select('id')->from('user')->column());
        $days = ['2026-02-24', '2026-02-25', '2026-02-26', '2026-02-27', '2026-02-28'];
        $devices = new Devices($this->module());
        $seen = [];
        foreach ($days as $day) {
            foreach ($userIds as $userId) {
                // 0 to 3 visits a day: same or another device, browser or app.
                for ($v = mt_rand(0, 3); $v > 0; $v--) {
                    $ua = $agents[mt_rand(0, count($agents) - 1)];
                    $app = mt_rand(0, 2) === 0;
                    $devices->record($userId, $ua, $app, strtotime($day . ' 08:00') + $v * 60);
                    $seen[] = [$day, $userId] + Devices::classify($ua, $app);
                }
            }
        }
        $this->assertNotEmpty($seen);

        // Expected, counted here: distinct users per day and category.
        $count = static function (array $visits, callable $key): array {
            $users = [];
            foreach ($visits as $visit) {
                $users[$key($visit)][$visit[1]] = true;
            }

            return array_map('count', $users);
        };
        foreach ($days as $day) {
            $visits = array_values(array_filter($seen, static fn($v) => $v[0] === $day));
            $daily = $devices->daily($day);
            foreach (Devices::COLUMNS as $column => $metric) {
                $expected = $count($visits, static fn($v) => $v[$column]);
                $this->assertSame($this->sorted($expected), $this->sorted($daily[$metric] ?? []), "$day $column");
            }
            $users = count(array_unique(array_column($visits, 1)));
            $this->assertCoherent($daily[Metrics::DEVICES_TYPE], $daily[Metrics::DEVICES_ACCESS], $count($visits, static fn($v) => $v['device'] . '|' . $v['access']), $users, $day);
            // The browser "HumHub app" is the access "app", nothing else.
            $this->assertSame($daily[Metrics::DEVICES_ACCESS]['app'] ?? 0, $daily[Metrics::DEVICES_BROWSER]['app'] ?? 0, $day);
        }

        // The 30 days: each user once per category over all the days.
        $last = $devices->lastDays('2026-02-28');
        $this->assertSame(count(array_unique(array_column($seen, 1))), $last['users']);
        foreach (array_keys(Devices::COLUMNS) as $column) {
            $this->assertSame($this->sorted($count($seen, static fn($v) => $v[$column])), $this->sorted($last[$column]), $column);
        }
        $cross = [];
        foreach ($last['cross'] as $device => $byAccess) {
            foreach ($byAccess as $access => $users) {
                $cross[$device . '|' . $access] = $users;
            }
        }
        $this->assertSame($this->sorted($count($seen, static fn($v) => $v['device'] . '|' . $v['access'])), $this->sorted($cross));
        $this->assertCoherent($last['device'], $last['access'], $cross, $last['users'], '30 days');

        // The daily run stores the same counts, and the Online tab shows them.
        $this->module()->settings->set('firstDay', '2026-02-01');
        (new Snapshot($this->module()))->run(strtotime('2026-03-01 12:00'));
        foreach ($days as $day) {
            $stored = [];
            foreach (DailyValue::find()->where(['day' => $day])->andWhere(['like', 'metric', 'devices.%', false])->all() as $row) {
                $stored[$row->metric][$row->dimension] = (int)$row->value;
            }
            $expected = array_map(fn($values) => $this->sorted($values), $devices->daily($day));
            $this->assertSame($this->sorted($expected), $this->sorted(array_map(fn($values) => $this->sorted($values), $stored)), $day);
        }
    }

    /**
     * The rules between the users by device, by access and their cross
     * table (device|access => users), whatever the visits:
     * - a device has at least the users of its busiest access and at most
     *   the sum of its accesses (equal when nobody used both on it);
     * - the same for an access over the devices;
     * - each split has at least all the users and at most the sum of the
     *   cross table; no category has more than all the users.
     *
     * @param array<string, int> $byDevice
     * @param array<string, int> $byAccess
     * @param array<string, int> $cross
     */
    private function assertCoherent(array $byDevice, array $byAccess, array $cross, int $users, string $where): void
    {
        $crossTotal = array_sum($cross);
        foreach ([[$byDevice, 0], [$byAccess, 1]] as [$split, $part]) {
            foreach ($split as $value => $n) {
                $cells = array_filter($cross, static fn($key) => explode('|', $key)[$part] === (string)$value, ARRAY_FILTER_USE_KEY);
                $this->assertGreaterThanOrEqual(max($cells), $n, "$where: $value against its cells");
                $this->assertLessThanOrEqual(array_sum($cells), $n, "$where: $value against its cells");
                $this->assertLessThanOrEqual($users, $n, "$where: $value against all the users");
            }
            $this->assertGreaterThanOrEqual($users, array_sum($split), "$where: a split covers every user");
            $this->assertLessThanOrEqual($crossTotal, array_sum($split), "$where: a split is within the cross table");
        }
        $this->assertSame(array_keys($this->sorted(array_fill_keys(array_map(static fn($k) => explode('|', $k)[0], array_keys($cross)), 0))), array_keys($this->sorted($byDevice)), "$where: same devices");
    }

    public function testWithOneWayPerUserTheSplitsAddUpExactly(): void
    {
        // Each user on one device and one access: no double counting, so
        // the devices, the accesses and the cross table all sum to the users.
        $devices = new Devices($this->module());
        $plan = [1 => [self::WINDOWS_CHROME, false], 2 => [self::IPHONE_SAFARI, true], 3 => [self::IPHONE_SAFARI, false],
            4 => [self::IPAD_SAFARI, true], 5 => [self::ANDROID_SAMSUNG, false], 6 => [self::ANDROID_TABLET, true]];
        foreach ($plan as $userId => [$ua, $app]) {
            $devices->record($userId, $ua, $app, strtotime('2026-02-28 09:00'));
            $devices->record($userId, $ua, $app, strtotime('2026-02-28 18:00'));
        }
        $daily = $devices->daily('2026-02-28');
        $this->assertSame(6, array_sum($daily[Metrics::DEVICES_TYPE]));
        $this->assertSame(6, array_sum($daily[Metrics::DEVICES_ACCESS]));
        $this->assertSame(6, array_sum($daily[Metrics::DEVICES_BROWSER]));
        $this->assertSame(6, array_sum($daily[Metrics::DEVICES_OS]));
        $this->assertSame(['desktop' => 1, 'mobile' => 3, 'tablet' => 2], $this->sorted($daily[Metrics::DEVICES_TYPE]));
        $this->assertSame(['app' => 3, 'browser' => 3], $this->sorted($daily[Metrics::DEVICES_ACCESS]));
        $last = $devices->lastDays('2026-02-28');
        $this->assertSame(['desktop' => ['browser' => 1], 'mobile' => ['app' => 1, 'browser' => 2], 'tablet' => ['app' => 2]],
            array_map(fn($a) => $this->sorted($a), $this->sorted($last['cross'])));
        foreach ($last['device'] as $device => $n) {
            $this->assertSame($n, array_sum($last['cross'][$device]), $device);
        }
        foreach ($last['access'] as $access => $n) {
            $this->assertSame($n, array_sum(array_column($last['cross'], $access)), $access);
        }

        // Per week the daily counts are averaged, never summed: one user a
        // day for a week is 1, not 7.
        $this->module()->settings->set('firstDay', '2026-02-01');
        foreach (['2026-02-23', '2026-02-24', '2026-02-25', '2026-02-26', '2026-02-27'] as $day) {
            $devices->record(1, self::WINDOWS_CHROME, false, strtotime($day . ' 09:00'));
        }
        (new Snapshot($this->module()))->run(strtotime('2026-03-01 12:00'));
        $this->assertSame(Metrics::AGG_AVG, Metrics::aggregation(Metrics::DEVICES_TYPE));
        $this->assertSame(Metrics::AGG_AVG, Metrics::aggregation(Metrics::DEVICES_ACCESS));
    }

    public function testTheDailyRunCountsAndPurges(): void
    {
        $this->module()->settings->set('firstDay', '2026-01-01');
        $devices = new Devices($this->module());
        $devices->record(1, self::WINDOWS_CHROME, false, strtotime('2026-01-10 09:00'));
        $devices->record(1, self::ANDROID_SAMSUNG, false, strtotime('2026-02-28 09:00'));
        $devices->record(2, self::ANDROID_SAMSUNG, false, strtotime('2026-02-28 10:00'));

        $result = (new Snapshot($this->module()))->run(strtotime('2026-03-01 12:00'));
        $this->assertNotNull($result);
        $this->assertSame(1, $result['deviceDaysDeleted']);
        $this->assertSame('2026-01-10', $devices->since(), 'The first day stays known after its rows are deleted');

        $value = (new Query())->select('value')->from(DailyValue::tableName())
            ->where(['day' => '2026-02-28', 'metric' => Metrics::DEVICES_TYPE, 'dimension' => 'mobile'])->scalar();
        $this->assertSame(2, (int)$value);
        // A day without rows has no values, not zeros.
        $this->assertFalse(DailyValue::find()->where(['day' => '2026-02-27', 'metric' => Metrics::DEVICES_TYPE])->exists());
    }

    public function testTheTabsShowDevicesLanguagesAndTimeZones(): void
    {
        (new Devices($this->module()))->record(1, self::IPHONE_SAFARI, true, strtotime('-2 days'));
        // The same user on the same phone with the browser too: one user of
        // the smartphone, all of them with the app (100%, not 50%).
        (new Devices($this->module()))->record(1, self::IPHONE_SAFARI, false, strtotime('-3 days'));

        $online = (new Report('30d', $this->module()))->tab(Report::TAB_ONLINE);
        $tables = array_column($online['tables'], null, 'id');
        $this->assertSame(['devices-device', 'devices-access', 'devices-cross', 'devices-browser', 'devices-os'], array_keys($tables));
        $this->assertSame([[Devices::label('device', 'mobile'), 1, 100.0]], $tables['devices-device']['rows']);
        $this->assertEqualsCanonicalizing([[Devices::label('access', 'browser'), 1, 100.0], [Devices::label('access', 'app'), 1, 100.0]], $tables['devices-access']['rows']);
        $this->assertSame([[Devices::label('device', 'mobile'), 1, 1, 100.0]], $tables['devices-cross']['rows']);
        $this->assertContains('devices-type', array_column($online['charts'], 'id'));
        $this->assertContains('devices-access', array_column($online['charts'], 'id'));
        $this->assertSame([], $online['alerts']);

        $users = (new Report('30d', $this->module()))->tab(Report::TAB_USERS);
        $tables = array_column($users['tables'], null, 'id');
        $this->assertArrayHasKey('users-language', $tables);
        $this->assertArrayHasKey('users-timezone', $tables);
        $enabled = (int)(new Query())->from('user')->where(['status' => 1])->count();
        $this->assertSame($enabled, array_sum(array_column($tables['users-language']['rows'], 1)));
        $this->assertSame($enabled, array_sum(array_column($tables['users-timezone']['rows'], 1)));
    }

    public function testTheRecordingIsOptIn(): void
    {
        $this->module()->settings->delete(Devices::SETTING_ENABLED);
        $this->assertFalse((new Devices($this->module()))->isEnabled());
        $form = new ConfigureForm($this->module());
        $this->assertSame(0, $form->recordDevices);
        // Saving the other settings does not switch it on.
        $this->assertTrue($form->save());
        $this->assertFalse((new Devices($this->module()))->isEnabled());
        $online = (new Report('30d', $this->module()))->tab(Report::TAB_ONLINE);
        $this->assertSame([], $online['tables']);
        $this->assertSame('info', $online['alerts'][0]['level']);

        $form->recordDevices = 1;
        $this->assertTrue($form->save());
        $this->assertTrue((new Devices($this->module()))->isEnabled());
    }

    public function testRecordingCanBeSwitchedOff(): void
    {
        $form = new ConfigureForm($this->module());
        $this->assertSame(1, $form->recordDevices);
        $form->recordDevices = 0;
        $this->assertTrue($form->save());

        $devices = new Devices($this->module());
        $this->assertFalse($devices->isEnabled());
        $online = (new Report('30d', $this->module()))->tab(Report::TAB_ONLINE);
        $this->assertSame([], $online['tables']);
        $this->assertCount(1, $online['alerts']);
    }

    public function testUnknownValuesAreShownAsSuchAndNeverBreakThePage(): void
    {
        // Rows written by hand or by another version, with values this
        // version does not know.
        \Yii::$app->db->createCommand()->insert(DeviceDay::tableName(),
            ['day' => date('Y-m-d', strtotime('-1 day')), 'user_id' => 1, 'device' => 'watch', 'access' => 'kiosk', 'browser' => 'netscape', 'os' => 'beos'])->execute();
        $last = (new Devices($this->module()))->lastDays(date('Y-m-d', strtotime('-1 day')));
        $this->assertSame(['other' => 1], $last['device']);
        $this->assertSame(['other' => 1], $last['browser']);
        $this->assertSame(['other' => 1], $last['os']);
        $this->assertSame(['browser' => 1], $last['access']);
        $this->assertSame(Devices::label('device', 'other'), Devices::label('device', 'watch'));

        \Yii::$app->db->createCommand()->update('user', ['language' => 'xx-unknown', 'time_zone' => 'Mars/Olympus'], ['id' => 1])->execute();
        $users = (new Report('30d', $this->module()))->tab(Report::TAB_USERS);
        $tables = array_column($users['tables'], null, 'id');
        $this->assertContains(Metrics::languageLabel('xx-unknown'), array_column($tables['users-language']['rows'], 0));
        $this->assertStringContainsString('Mars/Olympus', implode('|', array_column($tables['users-timezone']['rows'], 0)));
        $this->assertNotSame('Mars/Olympus', Metrics::dimensionLabel(Metrics::USERS_TIMEZONE, 'Mars/Olympus'));
        \Yii::$app->db->createCommand()->update('user', ['language' => 'en-US', 'time_zone' => null], ['id' => 1])->execute();

        // The language of the platform was never chosen: the one HumHub speaks, not an unknown code.
        $language = \Yii::$app->settings->get('defaultLanguage');
        \Yii::$app->settings->delete('defaultLanguage');
        try {
            $this->assertSame('Language of the platform (English (US))', Metrics::languageLabel('default'));
        } finally {
            if ($language !== null) {
                \Yii::$app->settings->set('defaultLanguage', $language);
            }
        }
    }

    public function testATableOfDevicesThatCannotBeReadGivesAWarningNotAnError(): void
    {
        \Yii::$app->db->createCommand()->renameTable(DeviceDay::tableName(), 'ci_device_day_away')->execute();
        try {
            $online = (new Report('30d', $this->module()))->tab(Report::TAB_ONLINE);
            $this->assertSame([], $online['tables']);
            $this->assertSame('warning', $online['alerts'][0]['level']);
            // The daily run goes on too.
            $this->assertNotNull((new Snapshot($this->module()))->run(strtotime('2026-03-01 12:00')));
            // And a request is not broken.
            (new Devices($this->module()))->recordRequest();
        } finally {
            \Yii::$app->db->createCommand()->renameTable('ci_device_day_away', DeviceDay::tableName())->execute();
        }
    }

    /**
     * @param array<string, int> $values
     * @return array<string, int>
     */
    private function sorted(array $values): array
    {
        ksort($values);

        return $values;
    }
}
