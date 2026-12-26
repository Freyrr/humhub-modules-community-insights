<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\unit;

use communityInsights\InsightsTestCase;
use humhub\commands\CronController;
use humhub\modules\communityInsights\models\Sample;
use humhub\modules\communityInsights\services\Metrics;
use humhub\modules\content\models\Content;
use humhub\modules\space\models\Membership;
use humhub\modules\space\models\Space;
use humhub\modules\user\models\User;
use ReflectionClass;
use Yii;
use yii\db\ColumnSchema;

/**
 * What the module takes for granted in HumHub: tables, columns, values and
 * classes. The first thing to run with a new version of HumHub: a failure
 * here names what changed, where the other tests would only show a wrong
 * figure (tests/bin/run-compatibility-tests.sh runs them all).
 *
 * A query of the module that reads something new has to be added here.
 */
class HumHubContractTest extends InsightsTestCase
{
    private const INT = 'integer';
    private const TEXT = 'text';
    private const DATE_TIME = 'date and time';
    /** Read with a CAST, whatever the type. */
    private const ANY = 'any';

    /** Tables of HumHub read by the module => columns => what they hold. */
    public const TABLES = [
        'user' => ['id' => self::INT, 'status' => self::INT, 'created_at' => self::DATE_TIME, 'last_login' => self::DATE_TIME,
            'language' => self::TEXT, 'time_zone' => self::TEXT],
        'user_http_session' => ['id' => self::TEXT, 'expire' => self::INT, 'user_id' => self::INT],
        'space' => ['id' => self::INT, 'guid' => self::TEXT, 'name' => self::TEXT, 'status' => self::INT, 'visibility' => self::INT,
            'created_at' => self::DATE_TIME, 'contentcontainer_id' => self::INT],
        'space_membership' => ['space_id' => self::INT, 'user_id' => self::INT, 'status' => self::INT, 'created_at' => self::DATE_TIME],
        'contentcontainer' => ['id' => self::INT, 'class' => self::TEXT, 'pk' => self::INT],
        'content' => ['id' => self::INT, 'object_model' => self::TEXT, 'state' => self::INT, 'created_at' => self::DATE_TIME,
            'created_by' => self::INT, 'contentcontainer_id' => self::INT],
        'comment' => ['id' => self::INT, 'content_id' => self::INT, 'created_at' => self::DATE_TIME, 'created_by' => self::INT],
        'like' => ['id' => self::INT, 'content_id' => self::INT, 'content_addon_record_id' => self::INT, 'created_at' => self::DATE_TIME,
            'created_by' => self::INT],
        'file' => ['id' => self::INT, 'file_name' => self::TEXT, 'mime_type' => self::TEXT, 'size' => self::ANY, 'created_at' => self::DATE_TIME],
        'group' => ['id' => self::INT, 'name' => self::TEXT],
        'group_user' => ['user_id' => self::INT, 'group_id' => self::INT],
        'user_friendship' => ['user_id' => self::INT, 'friend_user_id' => self::INT, 'created_at' => self::DATE_TIME],
    ];

    /** Tables of other modules, checked when the module is there. */
    public const OPTIONAL_TABLES = [
        'message' => ['id' => self::INT, 'created_at' => self::DATE_TIME],
        'message_entry' => ['id' => self::INT, 'user_id' => self::INT, 'created_at' => self::DATE_TIME],
        'report_content' => ['id' => self::INT, 'reason' => self::INT, 'created_at' => self::DATE_TIME],
    ];

    /** Classes => methods and constants called or extended. */
    private const CLASSES = [
        \humhub\commands\CronController::class => ['EVENT_ON_DAILY_RUN', 'actionRun'],
        \humhub\components\ActiveRecord::class => [],
        \humhub\components\Controller::class => ['EVENT_BEFORE_ACTION'],
        \humhub\components\Migration::class => ['safeCreateTable', 'safeDropTable', 'safeCreateIndex', 'safeAddPrimaryKey', 'safeAddForeignKey'],
        \humhub\components\assets\AssetBundle::class => [],
        \humhub\helpers\ControllerHelper::class => ['isActivePath'],
        \humhub\helpers\DeviceDetectorHelper::class => [],
        \humhub\helpers\Html::class => ['encode', 'a', 'beginForm', 'endForm', 'input'],
        \humhub\libs\BasePermission::class => [],
        \humhub\modules\admin\components\Controller::class => ['getAccessRules'],
        \humhub\modules\admin\permissions\ManageModules::class => [],
        \humhub\modules\admin\permissions\ManageSpaces::class => [],
        \humhub\modules\admin\permissions\SeeAdminInformation::class => [],
        \humhub\modules\admin\widgets\AdminMenu::class => ['EVENT_INIT', 'addEntry'],
        \humhub\modules\content\components\ContentActiveRecord::class => ['getContentName'],
        \humhub\modules\content\components\ContentContainerController::class => ['forbidden'],
        \humhub\modules\queue\LongRunningActiveJob::class => ['run'],
        \humhub\modules\space\widgets\HeaderControlsMenu::class => ['EVENT_INIT', 'addEntry'],
        \humhub\modules\space\widgets\Menu::class => ['EVENT_INIT', 'addEntry'],
        \humhub\modules\content\models\Content::class => ['canView', 'getModel', 'getContentDescription', 'getContentName', 'getContainer', 'getUrl'],
        \humhub\modules\ui\menu\MenuLink::class => [],
        \humhub\modules\user\components\PermissionManager::class => ['can'],
        \humhub\widgets\form\ActiveForm::class => [],
        Space::class => ['find', 'getPermissionManager', 'createUrl'],
    ];

    public function testTheColumnsReadByTheModuleExist(): void
    {
        $problems = [];
        foreach (self::TABLES as $table => $columns) {
            $problems = array_merge($problems, $this->problems($table, $columns, true));
        }
        foreach (self::OPTIONAL_TABLES as $table => $columns) {
            $problems = array_merge($problems, $this->problems($table, $columns, false));
        }
        $this->assertSame([], $problems, 'HumHub ' . Yii::$app->version . ' changed the tables read by the module');
    }

    /**
     * The contract cannot fall behind the code: a table named in a query of
     * the module is one of the lists above.
     */
    public function testEveryTableNamedInTheCodeIsListed(): void
    {
        $known = array_merge(array_keys(self::TABLES), array_keys(self::OPTIONAL_TABLES));
        $found = [];
        foreach (['services', 'models', 'commands', 'controllers', 'jobs'] as $directory) {
            foreach (glob(dirname(__DIR__, 3) . '/' . $directory . '/*.php') as $file) {
                $code = file_get_contents($file);
                // ->from('user'), ->from(['c' => 'content']), ->innerJoin(['s' => 'space'], ...)
                preg_match_all('/(?:->from|[jJ]oin)\(\s*(?:\[\s*\'\w+\'\s*=>\s*)?\'(\w+)\'/', $code, $matches);
                foreach ($matches[1] as $table) {
                    $found[$table] = basename($file);
                }
            }
        }
        $this->assertGreaterThan(5, count($found), 'The queries are not found any more: how they are written changed.');
        $this->assertSame([], array_diff_key($found, array_flip($known)), 'Tables read by the module and not listed in this test');
    }

    /**
     * The values are stored in the database: a number with another meaning
     * would be counted wrong without any error.
     */
    public function testTheStoredValuesHaveTheSameMeaning(): void
    {
        $this->assertSame([0, 1, 2, 3], [User::STATUS_DISABLED, User::STATUS_ENABLED, User::STATUS_NEED_APPROVAL, User::STATUS_SOFT_DELETED]);
        $this->assertSame([0, 1, 2], [Space::STATUS_DISABLED, Space::STATUS_ENABLED, Space::STATUS_ARCHIVED]);
        $this->assertSame([0, 1, 2], [Space::VISIBILITY_NONE, Space::VISIBILITY_REGISTERED_ONLY, Space::VISIBILITY_ALL]);
        $this->assertSame(1, Content::STATE_PUBLISHED);
        $this->assertSame(3, Membership::STATUS_MEMBER);
    }

    /**
     * A status added by HumHub has to be shown: the figures by status would
     * not add up to the total.
     */
    public function testNoStatusOfHumHubIsUnknown(): void
    {
        $this->assertSame([], array_diff($this->constants(User::class, 'STATUS_'), array_keys(Metrics::USER_STATUSES)));
        $this->assertSame([], array_diff($this->constants(Space::class, 'STATUS_'), array_keys(Metrics::SPACE_STATUSES)));
        $this->assertSame([], array_diff($this->constants(Space::class, 'VISIBILITY_'), array_keys(Metrics::SPACE_VISIBILITIES)));
    }

    public function testTheClassesUsedByTheModuleExist(): void
    {
        $missing = [];
        foreach (self::CLASSES as $class => $members) {
            if (!class_exists($class)) {
                $missing[] = $class;
                continue;
            }
            foreach ($members as $member) {
                if (!method_exists($class, $member) && !defined($class . '::' . $member)) {
                    $missing[] = $class . '::' . $member;
                }
            }
        }
        $this->assertSame([], $missing, 'HumHub ' . Yii::$app->version . ' does not have them any more');
    }

    /**
     * Every class of HumHub imported by the code, also the ones not above.
     */
    public function testEveryImportedClassExists(): void
    {
        $root = dirname(__DIR__, 3);
        $missing = [];
        $n = 0;
        foreach (array_merge(glob($root . '/*.php'), glob($root . '/{services,models,commands,controllers,jobs,assets,permissions,migrations}/*.php', GLOB_BRACE),
            glob($root . '/views/{*,*/*,*/*/*}.php', GLOB_BRACE)) as $file) {
            preg_match_all('/^use ((?:humhub|yii|PhpOffice)\\\\[\w\\\\]+)/m', file_get_contents($file), $matches);
            foreach ($matches[1] as $class) {
                $n++;
                if (!class_exists($class) && !interface_exists($class) && !trait_exists($class)) {
                    $missing[] = basename($file) . ': ' . $class;
                }
            }
        }
        $this->assertGreaterThan(50, $n);
        $this->assertSame([], $missing);
    }

    /**
     * The two events of the cron in config.php, through a real controller of
     * the core: a constant renamed fails at the loading, but an event the
     * core stops triggering, or triggers with another shape, fails nowhere —
     * the module just stops recording. The web events are exercised by
     * functional/CoreEventsCest.
     *
     * "cron/run" ends with afterAction() of the controller, the method of
     * Yii that triggers EVENT_AFTER_ACTION with the action: createAction()
     * also says that the action "run" still exists.
     */
    public function testTheRunOfTheCronTakesASample(): void
    {
        $cron = new CronController('cron', Yii::$app);
        $action = $cron->createAction('run');
        $this->assertNotNull($action, 'CronController has no action "run" any more.');
        $this->assertSame(0, (int)Sample::find()->count());
        $cron->afterAction($action, null);
        $this->assertSame(1, (int)Sample::find()->count(), 'The handler of EVENT_AFTER_ACTION took no sample.');
    }

    /**
     * A queue that does not work never stops "cron/run", is not asked again
     * every minute, and the daily cron job counts the day later.
     */
    public function testABrokenQueueLeavesTheCronAloneAndTheDailyRunMakesUpForIt(): void
    {
        if (date('H:i') < '00:05') {
            $this->markTestSkipped('Yesterday is counted from 00:05.');
        }
        $yesterday = date('Y-m-d', strtotime('yesterday'));
        $this->module()->settings->set('firstDay', $yesterday);
        $queue = Yii::$app->get('queue');
        $broken = new class extends \yii\base\Component {
            public int $asked = 0;

            public function push($job)
            {
                $this->asked++;
                throw new \RuntimeException('The queue is down.');
            }
        };
        $cron = new CronController('cron', Yii::$app);
        Yii::$app->set('queue', $broken);
        try {
            $cron->afterAction($cron->createAction('run'), null);
            $cron->afterAction($cron->createAction('run'), null);
        } finally {
            Yii::$app->set('queue', $queue);
        }
        $this->assertSame(1, $broken->asked);
        $this->assertSame(1, (int)Sample::find()->count());
        $this->assertNull($this->module()->settings->getUncached('lastCompletedDay'));
        $cron->trigger(CronController::EVENT_ON_DAILY_RUN);
        $this->assertSame($yesterday, $this->module()->settings->getUncached('lastCompletedDay'));
    }

    /**
     * The same event has yesterday counted, without the daily cron job (the
     * job runs at once in the tests).
     */
    public function testTheRunOfTheCronCountsYesterday(): void
    {
        if (date('H:i') < '00:05') {
            $this->markTestSkipped('Yesterday is counted from 00:05.');
        }
        $yesterday = date('Y-m-d', strtotime('yesterday'));
        $this->module()->settings->set('firstDay', $yesterday);
        $cron = new CronController('cron', Yii::$app);
        $cron->afterAction($cron->createAction('run'), null);
        $this->assertSame($yesterday, $this->module()->settings->getUncached('lastCompletedDay'));
    }

    /**
     * Triggered by a controller of the cron, as "cron/run" does: the other
     * handlers of the core write to its output. The job pushed by the
     * handler runs at once in the tests (Instant queue).
     */
    public function testTheDailyRunOfTheCronTakesTheSnapshot(): void
    {
        $this->assertSame(0, (int)$this->module()->settings->getUncached('lastSnapshotAt'));
        (new CronController('cron', Yii::$app))->trigger(CronController::EVENT_ON_DAILY_RUN);
        $this->assertGreaterThan(0, (int)$this->module()->settings->getUncached('lastSnapshotAt'), 'The daily run took no snapshot.');
    }

    /**
     * @param array<string, string> $columns
     * @return string[]
     */
    private function problems(string $table, array $columns, bool $required): array
    {
        $schema = Yii::$app->db->getSchema()->getTableSchema($table, true);
        if ($schema === null) {
            return $required ? ["table $table is missing"] : [];
        }
        $problems = [];
        foreach ($columns as $name => $holds) {
            $column = $schema->getColumn($name);
            if ($column === null) {
                $problems[] = "column $table.$name is missing";
            } elseif (!$this->holds($column, $holds)) {
                $problems[] = "column $table.$name is \"$column->dbType\" and not $holds";
            }
        }

        return $problems;
    }

    private function holds(ColumnSchema $column, string $holds): bool
    {
        return match ($holds) {
            self::INT => in_array($column->type, ['tinyint', 'smallint', 'integer', 'bigint', 'boolean'], true),
            self::TEXT => in_array($column->type, ['char', 'string', 'text'], true),
            self::DATE_TIME => in_array($column->type, ['datetime', 'timestamp'], true),
            default => true,
        };
    }

    /**
     * @return array<string, int>
     */
    private function constants(string $class, string $prefix): array
    {
        return array_filter((new ReflectionClass($class))->getConstants(),
            static fn($value, string $name) => str_starts_with($name, $prefix) && is_int($value), ARRAY_FILTER_USE_BOTH);
    }
}
