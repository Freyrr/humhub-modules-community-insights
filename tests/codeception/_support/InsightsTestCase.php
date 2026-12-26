<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights;

use humhub\modules\communityInsights\models\ActiveDay;
use humhub\modules\communityInsights\models\DailyValue;
use humhub\modules\communityInsights\models\DeviceDay;
use humhub\modules\communityInsights\models\Sample;
use humhub\modules\communityInsights\Module;
use tests\codeception\_support\HumHubDbTestCase;
use Yii;
use yii\db\Query;

/**
 * Base of the unit tests: empty tables of the module, default settings, a
 * fixed session timeout, and helpers to add sessions, files and daily
 * values.
 */
abstract class InsightsTestCase extends HumHubDbTestCase
{
    protected const TIMEOUT = 1400;

    /** Every setting of the module, reset after each test. */
    private const SETTINGS = ['sampleInterval', 'activeMinutes', 'sampleRetentionDays', 'csvDelimiter', 'firstDay', 'lastSampleAt',
        'lastActiveDaysAt', 'lastSnapshotAt', 'lastCompletedDay', 'backfillAt', 'sessionTimeout', 'sessionHandler',
        'backfillQueuedAt', 'backfillStartedAt', 'backfillFailedAt', 'backfillAgain', 'recordDevices', 'devicesSince', 'dayQueued'];

    protected function _before()
    {
        parent::_before();
        foreach (self::SETTINGS as $name) {
            $this->module()->settings->delete($name);
        }
        $this->module()->settings->set('sessionTimeout', self::TIMEOUT);
        // The tests change the data and read it back at once.
        $this->module()->spaceRankingCacheSeconds = 0;
        // The tables of the module are not part of the HumHub fixtures.
        Sample::deleteAll();
        DailyValue::deleteAll();
        ActiveDay::deleteAll();
        DeviceDay::deleteAll();
        Yii::$app->db->createCommand()->delete('user_http_session')->execute();
    }

    protected function _after()
    {
        foreach (self::SETTINGS as $name) {
            $this->module()->settings->delete($name);
        }
        parent::_after();
    }

    protected function module(): Module
    {
        /** @var Module $module */
        $module = Yii::$app->getModule('community-insights');

        return $module;
    }

    /**
     * A session of a user (or of a guest), with its last request at $lastRequest.
     */
    protected function session(?int $userId, int $lastRequest): void
    {
        static $n = 0;
        Yii::$app->db->createCommand()->insert('user_http_session', [
            'id' => 'test-session-' . (++$n) . '-' . mt_rand(),
            'expire' => $lastRequest + self::TIMEOUT,
            'user_id' => $userId,
            'data' => '',
        ])->execute();
    }

    protected function file(string $mimeType, int $size, string $createdAt, string $name = 'file'): void
    {
        Yii::$app->db->createCommand()->insert('file', [
            'guid' => 'test-' . md5(uniqid('', true)),
            'file_name' => $name,
            'title' => $name,
            'mime_type' => $mimeType,
            'size' => (string)$size,
            'created_at' => $createdAt,
        ])->execute();
    }

    protected function value(string $day, string $metric, int $value, string $dimension = '', int $source = DailyValue::SOURCE_MEASURED): void
    {
        Yii::$app->db->createCommand()->upsert(DailyValue::tableName(), [
            'day' => $day,
            'metric' => $metric,
            'dimension' => $dimension,
            'value' => $value,
            'source' => $source,
            'updated_at' => date('Y-m-d H:i:s'),
        ])->execute();
    }

    protected function stored(string $day, string $metric, string $dimension = ''): ?int
    {
        $value = (new Query())->select('value')->from(DailyValue::tableName())
            ->where(['day' => $day, 'metric' => $metric, 'dimension' => $dimension])->scalar();

        return $value === false ? null : (int)$value;
    }

    protected function source(string $day, string $metric, string $dimension = ''): ?int
    {
        $value = (new Query())->select('source')->from(DailyValue::tableName())
            ->where(['day' => $day, 'metric' => $metric, 'dimension' => $dimension])->scalar();

        return $value === false ? null : (int)$value;
    }

    protected static function day(int $offset, ?int $now = null): string
    {
        return date('Y-m-d', strtotime(sprintf('%+d days', $offset), $now ?? time()));
    }
}
