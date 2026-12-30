<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights;

use yii\db\Command;

/**
 * Keeps what the database remarks about each query. A name that is both a
 * column of the table and an alias of the query (GROUP BY takes the column)
 * is only a warning: the query runs, and its figures are wrong.
 */
class WarningsCommand extends Command
{
    /** @var array<string, string> query => remark */
    public static array $warnings = [];

    public static int $queries = 0;

    protected function queryInternal($method, $fetchMode = null)
    {
        $result = parent::queryInternal($method, $fetchMode);
        $sql = $this->getRawSql();
        if (stripos($sql, 'GROUP BY') === false && stripos($sql, 'ORDER BY') === false) {
            return $result;
        }
        self::$queries++;
        foreach ($this->db->pdo->query('SHOW WARNINGS')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            self::$warnings[$sql] = $row['Code'] . ' ' . $row['Message'];
        }

        return $result;
    }
}
