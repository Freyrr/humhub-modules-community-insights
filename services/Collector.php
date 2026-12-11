<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\services;

use humhub\modules\content\models\Content;
use humhub\modules\user\models\User;
use yii\db\Expression;
use yii\db\Query;

/**
 * Reads the figures from the tables of HumHub. Read only: one grouped
 * query per table, never a query per record.
 *
 * Content counts only published content: drafts, scheduled content,
 * deleted content and content hidden by other modules are left out. Users
 * count every account except the deleted ones whose profile is kept.
 */
class Collector
{
    /**
     * The state now.
     *
     * @return array<string, array<string, int>> metric => dimension => value
     */
    /**
     * Enabled users by language and by time zone, from their profile;
     * "default" for the users who never chose one (they have the ones of
     * the platform).
     *
     * @return array<string, array<string, int>>
     */
    public static function profiles(): array
    {
        $values = [Metrics::USERS_LANGUAGE => [], Metrics::USERS_TIMEZONE => []];
        foreach (['language' => Metrics::USERS_LANGUAGE, 'time_zone' => Metrics::USERS_TIMEZONE] as $column => $metric) {
            $rows = (new Query())->select(['value' => $column, 'n' => 'COUNT(*)'])->from('user')
                ->where(['status' => User::STATUS_ENABLED])->groupBy($column)->all();
            foreach ($rows as $row) {
                $value = trim((string)$row['value']);
                // Empty: the one of the platform. Kept short enough for the
                // key of the daily table.
                $key = $value === '' ? 'default' : mb_substr($value, 0, 100);
                $values[$metric][$key] = ($values[$metric][$key] ?? 0) + (int)$row['n'];
            }
        }

        return $values;
    }

    public function totals(): array
    {
        $values = [];

        $byStatus = $this->column((new Query())->select(['status', 'n' => 'COUNT(*)'])->from('user')->groupBy('status'), 'status');
        foreach (Metrics::USER_STATUSES as $status => $name) {
            $values[Metrics::USERS_STATUS][$name] = (int)($byStatus[$status] ?? 0);
        }
        $values[Metrics::USERS_TOTAL][''] = (int)(new Query())->from('user')
            ->where(['!=', 'status', User::STATUS_SOFT_DELETED])->count();
        $values[Metrics::USERS_NEVER_LOGGED_IN][''] = (int)(new Query())->from('user')
            ->where(['status' => User::STATUS_ENABLED, 'last_login' => null])->count();
        $values += self::profiles();

        $byStatus = $this->column((new Query())->select(['status', 'n' => 'COUNT(*)'])->from('space')->groupBy('status'), 'status');
        foreach (Metrics::SPACE_STATUSES as $status => $name) {
            $values[Metrics::SPACES_STATUS][$name] = (int)($byStatus[$status] ?? 0);
        }
        $values[Metrics::SPACES_TOTAL][''] = (int)(new Query())->from('space')->count();
        $byVisibility = $this->column((new Query())->select(['visibility', 'n' => 'COUNT(*)'])->from('space')->groupBy('visibility'), 'visibility');
        foreach (Metrics::SPACE_VISIBILITIES as $visibility => $name) {
            $values[Metrics::SPACES_VISIBILITY][$name] = (int)($byVisibility[$visibility] ?? 0);
        }

        $values[Metrics::CONTENT_TOTAL] = $this->column((new Query())
            ->select(['object_model', 'n' => 'COUNT(*)'])->from('content')
            ->where(['state' => Content::STATE_PUBLISHED])->groupBy('object_model'), 'object_model');
        $values[Metrics::COMMENTS_TOTAL][''] = (int)(new Query())->from('comment')->count();
        $values[Metrics::LIKES_TOTAL][''] = (int)(new Query())->from('like')->count();

        foreach (FileCategory::ALL as $category) {
            $values[Metrics::FILES_COUNT][$category] = 0;
            $values[Metrics::FILES_SIZE][$category] = 0;
        }
        foreach ($this->fileGroups(new Query()) as $row) {
            $category = FileCategory::of($row['mime_type'], 'file.' . $row['ext']);
            $values[Metrics::FILES_COUNT][$category] += (int)$row['n'];
            $values[Metrics::FILES_SIZE][$category] += (int)$row['size'];
        }

        // Other modules: only when they are there and readable.
        return $values + (new Interactions())->totals();
    }

    /**
     * About the first day something counted by flows() was created (Y-m-d),
     * or null when nothing was: the creation date of the first row of each
     * table, read by primary key (created_at has no index in every table).
     * Rows created earlier but stored later (imports) can be older: the
     * rebuild reads its first year without a lower bound.
     */
    public function firstDay(): ?string
    {
        $first = null;
        foreach (['user', 'space', 'content', 'comment', 'like', 'file'] as $table) {
            $min = (new Query())->select('created_at')->from($table)
                ->where(['IS NOT', 'created_at', null])->orderBy(['id' => SORT_ASC])->limit(1)->scalar();
            if ($min !== null && $min !== false && ($first === null || $min < $first)) {
                $first = (string)$min;
            }
        }

        return $first === null ? null : substr($first, 0, 10);
    }

    /**
     * What was created on each day from $from to $to (Y-m-d, both
     * included; null: from the beginning). Days without anything new are
     * left out. Only what still exists is counted.
     *
     * @return array<string, array<string, array<string, int>>> day => metric => dimension => value
     */
    public function flows(?string $from, string $to): array
    {
        $days = [];
        $add = static function (string $day, string $metric, string $dimension, int $value) use (&$days): void {
            if ($value !== 0) {
                $days[$day][$metric][$dimension] = ($days[$day][$metric][$dimension] ?? 0) + $value;
            }
        };
        $byDay = function (string $table, array $where = [], array $groupBy = []) use ($from, $to): Query {
            $query = (new Query())
                ->select(array_merge(['day' => new Expression('DATE(created_at)'), 'n' => 'COUNT(*)'], $groupBy))
                ->from($table)
                ->where(['<', 'created_at', date('Y-m-d', strtotime($to . ' +1 day'))])
                ->andWhere(['IS NOT', 'created_at', null])
                ->andWhere($where)
                ->groupBy(array_merge(['day'], array_keys($groupBy) ?: []));
            if ($from !== null) {
                $query->andWhere(['>=', 'created_at', $from]);
            }

            return $query;
        };

        foreach ($byDay('user', ['!=', 'status', User::STATUS_SOFT_DELETED])->each(1000) as $row) {
            $add($row['day'], Metrics::USERS_NEW, '', (int)$row['n']);
        }
        foreach ($byDay('space')->each(1000) as $row) {
            $add($row['day'], Metrics::SPACES_NEW, '', (int)$row['n']);
        }
        foreach ($byDay('content', ['state' => Content::STATE_PUBLISHED], ['object_model' => 'object_model'])->each(1000) as $row) {
            $add($row['day'], Metrics::CONTENT_NEW, (string)$row['object_model'], (int)$row['n']);
        }
        foreach ($byDay('comment')->each(1000) as $row) {
            $add($row['day'], Metrics::COMMENTS_NEW, '', (int)$row['n']);
        }
        foreach ($byDay('like')->each(1000) as $row) {
            $add($row['day'], Metrics::LIKES_NEW, '', (int)$row['n']);
        }

        $files = (new Query())
            ->where(['<', 'created_at', date('Y-m-d', strtotime($to . ' +1 day'))])
            ->andWhere(['IS NOT', 'created_at', null]);
        if ($from !== null) {
            $files->andWhere(['>=', 'created_at', $from]);
        }
        foreach ($this->fileGroups($files, true) as $row) {
            $category = FileCategory::of($row['mime_type'], 'file.' . $row['ext']);
            $add($row['day'], Metrics::FILES_NEW, $category, (int)$row['n']);
            $add($row['day'], Metrics::FILES_NEW_SIZE, $category, (int)$row['size']);
        }

        // Other modules: only when they are there and readable.
        foreach ((new Interactions())->flows($from, $to) as $day => $metrics) {
            foreach ($metrics as $metric => $dimensions) {
                foreach ($dimensions as $dimension => $value) {
                    $add($day, $metric, (string)$dimension, $value);
                }
            }
        }

        ksort($days);

        return $days;
    }

    /**
     * The files grouped by MIME type and extension (and day): few groups
     * even with many files.
     *
     * @return iterable<array{mime_type: string|null, ext: string|null, n: string, size: string|null, day?: string}>
     */
    private function fileGroups(Query $query, bool $byDay = false): iterable
    {
        // The extension, when the name has one.
        $ext = new Expression("CASE WHEN file_name LIKE '%.%' THEN LOWER(SUBSTRING_INDEX(file_name, '.', -1)) ELSE '' END");
        $select = ['mime_type', 'ext' => $ext, 'n' => 'COUNT(*)', 'size' => 'SUM(CAST(size AS UNSIGNED))'];
        $groupBy = ['mime_type', 'ext'];
        if ($byDay) {
            $select['day'] = new Expression('DATE(created_at)');
            $groupBy[] = 'day';
        }

        return $query->select($select)->from('file')->groupBy($groupBy)->each(1000);
    }

    /**
     * @return array<string, int> key column => n
     */
    private function column(Query $query, string $key): array
    {
        $values = [];
        foreach ($query->all() as $row) {
            $values[(string)$row[$key]] = (int)$row['n'];
        }

        return $values;
    }
}
