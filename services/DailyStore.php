<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\services;

use humhub\modules\communityInsights\models\DailyValue;
use Yii;
use yii\db\Query;

/**
 * Writes the daily values.
 *
 * Values are passed as [metric => [dimension => value]]; a metric without
 * dimension uses the dimension ''.
 */
class DailyStore
{
    private const BATCH = 500;

    /** Length of the column "dimension". */
    private const DIMENSION_LENGTH = 190;

    /**
     * Measured values: replace what is there for the day (a run repeated on
     * the same day updates its values).
     *
     * @param array<string, array<string, int>> $values
     */
    public static function put(string $day, array $values, int $source = DailyValue::SOURCE_MEASURED): void
    {
        self::write(self::rows($day, $values, $source), true);
    }

    /**
     * The totals of a day (the state at that moment). A dimension with a
     * value before and none now (the last content of a type deleted) gets
     * an explicit 0: without a row, the charts would carry its old value
     * forward, and a day with no row at all for a metric (all its content
     * deleted) would not be seen as measured.
     *
     * @param array<string, array<string, int>> $values
     */
    public static function putTotals(string $day, array $values): void
    {
        foreach (array_keys($values) as $metric) {
            $last = (new Query())->from(DailyValue::tableName())
                ->where(['metric' => $metric])->andWhere(['<=', 'day', $day])->max('day');
            if ($last === null || $last === false) {
                continue;
            }
            $before = (new Query())->select('dimension')->from(DailyValue::tableName())
                ->where(['metric' => $metric, 'day' => $last])->andWhere(['>', 'value', 0])->column();
            $stored = array_map([self::class, 'dimension'], array_map('strval', array_keys($values[$metric])));
            foreach (array_diff($before, $stored) as $dimension) {
                $values[$metric][$dimension] = 0;
            }
        }
        self::put($day, $values);
    }

    /**
     * Rebuilt values: added only where the day has no value yet, so that
     * a measured value is never replaced by a rebuilt one.
     *
     * @param array<string, array<string, array<string, int>>> $days day => metric => dimension => value
     */
    public static function addMissing(array $days, int $source = DailyValue::SOURCE_REBUILT): void
    {
        $rows = [];
        foreach ($days as $day => $values) {
            array_push($rows, ...self::rows((string)$day, $values, $source));
        }
        self::write($rows, false);
    }

    /**
     * @param array<string, array<string, int>> $values
     * @return array<int, array<int, mixed>>
     */
    private static function rows(string $day, array $values, int $source): array
    {
        $now = date('Y-m-d H:i:s');
        $rows = [];
        foreach ($values as $metric => $dimensions) {
            foreach ($dimensions as $dimension => $value) {
                $rows[] = [$day, $metric, self::dimension((string)$dimension), (int)$value, $source, $now];
            }
        }

        return $rows;
    }

    /**
     * The dimension as stored (190 characters at most): a longer one is
     * cut and ends with a hash of the whole, so that two long names never
     * end up in the same row.
     */
    public static function dimension(string $dimension): string
    {
        return mb_strlen($dimension) <= self::DIMENSION_LENGTH
            ? $dimension
            : mb_substr($dimension, 0, self::DIMENSION_LENGTH - 33) . '#' . md5($dimension);
    }

    /**
     * @param array<int, array<int, mixed>> $rows
     */
    private static function write(array $rows, bool $replace): void
    {
        $db = Yii::$app->db;
        $columns = ['day', 'metric', 'dimension', 'value', 'source', 'updated_at'];
        foreach (array_chunk($rows, self::BATCH) as $chunk) {
            $params = [];
            $sql = $db->getQueryBuilder()->batchInsert(DailyValue::tableName(), $columns, $chunk, $params);
            // A measured value is never replaced by a rebuilt one (e.g. a
            // day completed again after its state was lost). MySQL applies
            // the assignments in order: "source" comes last.
            $sql = $replace
                ? $sql . ' ON DUPLICATE KEY UPDATE'
                    . ' value = IF(source < VALUES(source), value, VALUES(value)),'
                    . ' updated_at = IF(source < VALUES(source), updated_at, VALUES(updated_at)),'
                    . ' source = LEAST(source, VALUES(source))'
                : preg_replace('/^INSERT INTO/', 'INSERT IGNORE INTO', $sql);
            $db->createCommand($sql, $params)->execute();
        }
    }
}
