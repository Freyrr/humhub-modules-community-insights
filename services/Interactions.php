<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\services;

use humhub\modules\communityInsights\Module;
use Throwable;
use Yii;
use yii\db\Expression;
use yii\db\Query;

/**
 * Figures of other modules: private messages (module "mail"), reported
 * content (module "reportcontent") and friendships (friendship system of
 * HumHub). Each is a source that may be missing: not installed, disabled,
 * or enabled with tables that cannot be read. A missing source is never an
 * error and never a zero: nothing is recorded for it, the page says why,
 * and the other figures are recorded as usual.
 *
 * Messages and friendships keep their creation dates: they are rebuilt for
 * the past too. A report is deleted when an administrator handles it: the
 * rebuilt reports are only the ones still open, and the reports open at
 * each daily run are measured only.
 */
class Interactions
{
    public const SOURCE_MESSAGES = 'messages';
    public const SOURCE_REPORTS = 'reports';
    public const SOURCE_FRIENDSHIPS = 'friendships';
    public const SOURCES = [self::SOURCE_MESSAGES, self::SOURCE_REPORTS, self::SOURCE_FRIENDSHIPS];

    /** Read and recorded. */
    public const STATE_ACTIVE = 'active';
    /** The module is not installed. */
    public const STATE_MISSING = 'missing';
    /** The module is installed but not enabled (friendships: switched off in HumHub). */
    public const STATE_DISABLED = 'disabled';
    /** Enabled, but its tables are missing or reading them failed recently. */
    public const STATE_BROKEN = 'broken';

    /** Dimension values of reports.new, by reason (constants of the module reportcontent). */
    public const REPORT_REASONS = [1 => 'wrong_space', 2 => 'offensive', 3 => 'spam', 4 => 'misleading', 10 => 'filter'];

    /** Type of the entries of a conversation that are messages (module mail). */
    private const MESSAGE_TYPE = 0;

    /** Module and tables of each source. */
    private const MODULES = [
        self::SOURCE_MESSAGES => ['module' => 'mail', 'tables' => ['message', 'message_entry']],
        self::SOURCE_REPORTS => ['module' => 'reportcontent', 'tables' => ['report_content']],
        self::SOURCE_FRIENDSHIPS => ['module' => 'friendship', 'tables' => ['user_friendship']],
    ];

    /** Setting prefix: unix time of the last error reading a source. */
    private const ERROR_SETTING = 'interactionsError.';

    /** A source whose last reading failed less than this ago is shown as broken. */
    private const ERROR_SECONDS = 2 * 86400;

    private Module $module;

    /** @var array<string, string>|null */
    private ?array $status = null;

    public function __construct(?Module $module = null)
    {
        $this->module = $module ?? Yii::$app->getModule('community-insights');
    }

    /**
     * @return array<string, string> source => STATE_*
     */
    public function status(): array
    {
        if ($this->status === null) {
            $this->status = [];
            foreach (self::MODULES as $source => $definition) {
                try {
                    $state = $this->moduleState($definition['module']);
                    if ($state === self::STATE_ACTIVE) {
                        $error = (int)$this->module->settings->getUncached(self::ERROR_SETTING . $source);
                        if (!$this->tablesExist($definition['tables']) || ($error > 0 && time() - $error < self::ERROR_SECONDS)) {
                            $state = self::STATE_BROKEN;
                        }
                    }
                } catch (Throwable $e) {
                    Yii::error($e, 'community-insights');
                    $state = self::STATE_BROKEN;
                }
                $this->status[$source] = $state;
            }
        }

        return $this->status;
    }

    public function isActive(string $source): bool
    {
        return ($this->status()[$source] ?? null) === self::STATE_ACTIVE;
    }

    /**
     * What was created on each day by the active sources.
     *
     * @return array<string, array<string, array<string, int>>> day => metric => dimension => value
     */
    public function flows(?string $from, string $to): array
    {
        $days = [];
        $add = static function (iterable $rows, string $metric, ?string $dimensionColumn = null, ?callable $dimension = null) use (&$days): void {
            foreach ($rows as $row) {
                $value = (int)$row['n'];
                if ($value !== 0) {
                    $key = $dimensionColumn === null ? '' : $dimension($row[$dimensionColumn]);
                    $days[$row['day']][$metric][$key] = ($days[$row['day']][$metric][$key] ?? 0) + $value;
                }
            }
        };
        $byDay = static function (string $table, string $column, array $select = [], array $groupBy = []) use ($from, $to): Query {
            $query = (new Query())
                ->select(array_merge(['day' => new Expression('DATE(' . $column . ')')], $select ?: ['n' => 'COUNT(*)']))
                ->from($table)
                ->where(['<', $column, date('Y-m-d', strtotime($to . ' +1 day'))])
                ->andWhere(['IS NOT', $column, null])
                ->groupBy(array_merge(['day'], $groupBy));
            if ($from !== null) {
                $query->andWhere(['>=', $column, $from]);
            }

            return $query;
        };

        $before = $days;
        $ok = $this->read(self::SOURCE_MESSAGES, static function () use ($add, $byDay): void {
            // Who joins or leaves a conversation is an entry too (type 1 and
            // 2), and not a message. Old versions of Mail have no type.
            $typed = Yii::$app->db->schema->getTableSchema('message_entry')?->getColumn('type') !== null;
            $where = $typed ? ['type' => self::MESSAGE_TYPE] : [];
            $add($byDay('message_entry', 'created_at')->andWhere($where)->all(), Metrics::MESSAGES_NEW);
            $add($byDay('message_entry', 'created_at', ['n' => 'COUNT(DISTINCT user_id)'])->andWhere($where)->all(), Metrics::MESSAGES_SENDERS);
            $add($byDay('message', 'created_at')->all(), Metrics::MESSAGES_CONVERSATIONS);
        });
        if (!$ok) {
            $days = $before;
        }
        $before = $days;
        $ok = $this->read(self::SOURCE_REPORTS, static function () use ($add, $byDay): void {
            $add($byDay('report_content', 'created_at', ['n' => 'COUNT(*)', 'reason' => 'reason'], ['reason'])->all(),
                Metrics::REPORTS_NEW, 'reason', static fn($reason) => self::REPORT_REASONS[(int)$reason] ?? 'other');
        });
        if (!$ok) {
            $days = $before;
        }
        $before = $days;
        $ok = $this->read(self::SOURCE_FRIENDSHIPS, static function () use ($add, $from, $to): void {
            // A friendship is two rows, one per direction: the second one
            // (the acceptance) dates it. A request not accepted is one row.
            $accepted = new Expression('GREATEST(a.created_at, b.created_at)');
            $query = (new Query())
                ->select(['day' => new Expression('DATE(GREATEST(a.created_at, b.created_at))'), 'n' => 'COUNT(*)'])
                ->from(['a' => 'user_friendship'])
                ->innerJoin(['b' => 'user_friendship'], 'b.user_id = a.friend_user_id AND b.friend_user_id = a.user_id')
                ->where(new Expression('a.user_id < a.friend_user_id'))
                ->andWhere(['IS NOT', 'a.created_at', null])
                ->andWhere(['IS NOT', 'b.created_at', null])
                ->andWhere(['<', $accepted, date('Y-m-d', strtotime($to . ' +1 day'))])
                ->groupBy(['day']);
            if ($from !== null) {
                $query->andWhere(['>=', $accepted, $from]);
            }
            $add($query->all(), Metrics::FRIENDSHIPS_NEW);
        });
        if (!$ok) {
            $days = $before;
        }
        ksort($days);

        return $days;
    }

    /**
     * The state at the daily run: the reports still open.
     *
     * @return array<string, array<string, int>> metric => dimension => value
     */
    public function totals(): array
    {
        $totals = [];
        $this->read(self::SOURCE_REPORTS, static function () use (&$totals): void {
            $totals[Metrics::REPORTS_OPEN] = ['' => (int)(new Query())->from('report_content')->count()];
        });

        return $totals;
    }

    /**
     * Label of a source for the page ("Private messages").
     */
    public static function label(string $source): string
    {
        return match ($source) {
            self::SOURCE_MESSAGES => Yii::t('CommunityInsightsModule.base', 'Private messages'),
            self::SOURCE_REPORTS => Yii::t('CommunityInsightsModule.base', 'Reported content'),
            default => Yii::t('CommunityInsightsModule.base', 'Friendships'),
        };
    }

    /**
     * Why the sources not active are not recorded, one line each.
     *
     * @return array<int, array{level: string, text: string}>
     */
    public function alerts(): array
    {
        $alerts = [];
        foreach ($this->status() as $source => $state) {
            if ($state === self::STATE_ACTIVE) {
                continue;
            }
            $params = ['figures' => self::label($source), 'module' => $this->moduleName(self::MODULES[$source]['module'])];
            $alerts[] = match (true) {
                $state === self::STATE_BROKEN => ['level' => 'warning', 'text' => Yii::t('CommunityInsightsModule.base',
                    '{figures}: not recorded, the module "{module}" is enabled but its data cannot be read. The error was logged.', $params)],
                $source === self::SOURCE_FRIENDSHIPS => ['level' => 'info', 'text' => Yii::t('CommunityInsightsModule.base',
                    '{figures}: not recorded, the friendship system is switched off in the settings of HumHub.', $params)],
                $state === self::STATE_DISABLED => ['level' => 'info', 'text' => Yii::t('CommunityInsightsModule.base',
                    '{figures}: not recorded, the module "{module}" is not enabled.', $params)],
                default => ['level' => 'info', 'text' => Yii::t('CommunityInsightsModule.base',
                    '{figures}: not recorded, the module "{module}" is not installed.', $params)],
            };
        }

        return $alerts;
    }

    /**
     * Installed, enabled or switched on: overridden in the tests.
     */
    protected function moduleState(string $id): string
    {
        if ($id === 'friendship') {
            $friendship = Yii::$app->getModule('friendship');

            return $friendship !== null && $friendship->settings->get('enable') ? self::STATE_ACTIVE : self::STATE_DISABLED;
        }
        if (Yii::$app->hasModule($id)) {
            return self::STATE_ACTIVE;
        }

        return Yii::$app->moduleManager->hasModule($id) ? self::STATE_DISABLED : self::STATE_MISSING;
    }

    /**
     * @param string[] $tables
     */
    private function tablesExist(array $tables): bool
    {
        $schema = Yii::$app->db->schema;
        foreach ($tables as $table) {
            if ($schema->getTableSchema($table, true) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * Runs the reading of an active source. An error is logged and marks
     * the source as broken for a while; nothing of it is recorded (the
     * caller drops what it read before the error), and the other sources
     * and figures go on.
     *
     * @return bool false when the reading failed
     */
    private function read(string $source, callable $read): bool
    {
        if (!$this->isActive($source)) {
            return true;
        }
        try {
            $read();
            if ($this->module->settings->getUncached(self::ERROR_SETTING . $source) !== null) {
                $this->module->settings->delete(self::ERROR_SETTING . $source);
            }

            return true;
        } catch (Throwable $e) {
            Yii::error($e, 'community-insights');
            $this->module->settings->set(self::ERROR_SETTING . $source, time());
            $this->status[$source] = self::STATE_BROKEN;

            return false;
        }
    }

    private function moduleName(string $id): string
    {
        try {
            $module = Yii::$app->moduleManager->getModule($id, false);
            $name = $module?->getName();
            if (is_string($name) && $name !== '') {
                return $name;
            }
        } catch (Throwable) {
        }

        return match ($id) {
            'mail' => 'Mail',
            'reportcontent' => 'Reported Content',
            default => $id,
        };
    }
}
