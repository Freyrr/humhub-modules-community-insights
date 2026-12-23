<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights;

use yii\log\Logger;

/**
 * Keeps what is logged while a test runs: the SQL statements, and the
 * errors that the module catches so as not to break a page of HumHub. Those
 * are invisible otherwise: a query that a new version of HumHub broke would
 * only leave a figure empty.
 */
class LogRecorder extends Logger
{
    /** @var string[] */
    public array $queries = [];
    /** @var string[] */
    public array $errors = [];

    public function log($message, $level, $category = 'application')
    {
        if (str_starts_with($category, 'yii\db\Command::') && is_string($message)) {
            $this->queries[$message] = $message;
        }
        if ($level === Logger::LEVEL_ERROR || ($level === Logger::LEVEL_WARNING && $category === 'community-insights')) {
            $this->errors[] = $category . ': ' . ($message instanceof \Throwable ? get_class($message) . ': ' . $message->getMessage() : print_r($message, true));
        }
        parent::log($message, $level, $category);
    }

    /**
     * The tables read or written by the statements recorded.
     *
     * @return string[]
     */
    public function tables(): array
    {
        $tables = [];
        foreach ($this->queries as $sql) {
            preg_match_all('/\b(?:FROM|JOIN|INTO|UPDATE)\s+`(\w+)`/i', $sql, $matches);
            foreach ($matches[1] as $table) {
                $tables[$table] = $table;
            }
        }
        sort($tables);

        return $tables;
    }
}
