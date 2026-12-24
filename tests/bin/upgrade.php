<?php

/**
 * @license AGPL-3.0-or-later
 *
 * The two halves of the upgrade test (see run-upgrade-tests.sh), run inside
 * the test installation of HumHub:
 *
 *   php upgrade.php record FILE         with the old version: a community and
 *                                       45 days recorded by its own daily run
 *   php upgrade.php check FILE SCHEMA   with the current version, after the
 *                                       migrations: nothing lost, everything works
 *   php upgrade.php schema FILE         the tables of the module, to compare
 *
 * The first half must work with every published version: it uses only what
 * 1.0.0 already had (Snapshot::run(), Backfill::run(), Sampler::sample()).
 */

use humhub\modules\communityInsights\services\Backfill;
use humhub\modules\communityInsights\services\Exporter;
use humhub\modules\communityInsights\services\Report;
use humhub\modules\communityInsights\services\Sampler;
use humhub\modules\communityInsights\services\Series;
use humhub\modules\communityInsights\services\Signals;
use humhub\modules\communityInsights\services\Snapshot;
use humhub\modules\communityInsights\services\SpaceStats;
use humhub\modules\post\models\Post;
use humhub\modules\space\models\Space;
use humhub\modules\user\models\User;
use yii\db\Query;
use yii\helpers\ArrayHelper;

$humhub = (getenv('HUMHUB_PATH') ?: '/opt/humhub') . '/protected/humhub';
require_once $humhub . '/tests/codeception/bin/_bootstrap.php';
// Before the application: they set the paths its classes are loaded from.
$config = ArrayHelper::merge(
    require $humhub . '/config/common.php',
    require $humhub . '/config/console.php',
    require $humhub . '/tests/codeception/config/config.php',
);
new humhub\components\console\Application($config);

const RECORDED_DAYS = 45;
const SETTINGS = ['sampleInterval' => '10', 'activeMinutes' => '7', 'sampleRetentionDays' => '60', 'csvDelimiter' => ';'];
const TABLES = ['community_insights_sample', 'community_insights_daily', 'community_insights_active_day', 'community_insights_device_day'];

[, $command, $file] = $argv + [null, '', ''];
$db = Yii::$app->db;
$module = Yii::$app->getModule('community-insights');
if ($module === null) {
    fwrite(STDERR, "The module is not enabled.\n");
    exit(1);
}
$day = static fn(int $ago): string => date('Y-m-d', strtotime("-$ago days"));
$exists = static fn(string $table): bool => $db->schema->getTableSchema($table, true) !== null;

/** The tables of the module as the database describes them. */
$schema = static function () use ($db, $exists): array {
    $tables = [];
    foreach (TABLES as $table) {
        $tables[$table] = $exists($table)
            ? preg_replace('/ AUTO_INCREMENT=\d+/', '', $db->createCommand("SHOW CREATE TABLE `$table`")->queryOne()['Create Table'])
            : null;
    }

    return $tables;
};

/** Everything the module keeps: what an update must not lose. */
$kept = static function () use ($db, $exists): array {
    $daily = [];
    foreach ((new Query())->from('community_insights_daily')->orderBy(['day' => SORT_ASC, 'metric' => SORT_ASC, 'dimension' => SORT_ASC])->each(5000) as $row) {
        $daily[$row['day'] . '|' . $row['metric'] . '|' . $row['dimension']] = $row['value'] . '|' . $row['source'];
    }
    $rows = [];
    foreach (TABLES as $table) {
        $rows[$table] = $exists($table) ? (int)(new Query())->from($table)->count() : 0;
    }

    return [
        'daily' => $daily,
        'rows' => $rows,
        'settings' => (new Query())->select(['value', 'name'])->from('setting')->where(['module_id' => 'community-insights'])->indexBy('name')->column(),
    ];
};

if ($command === 'schema') {
    file_put_contents($file, json_encode($schema()));
    exit(0);
}

if ($command === 'record') {
    foreach (SETTINGS as $name => $value) {
        $module->settings->set($name, $value);
    }
    $module->settings->set('recordDevices', 1);
    $module->settings->set('sessionTimeout', 1400);
    $module->settings->set('firstDay', $day(RECORDED_DAYS));

    // Two years of a small community.
    $users = [];
    for ($i = 1; $i <= 12; $i++) {
        $user = new User(['username' => "upgrade$i", 'email' => "upgrade$i@example.com", 'status' => User::STATUS_ENABLED]);
        if (!$user->save(false)) {
            throw new RuntimeException('User not saved');
        }
        $db->createCommand()->update('user', ['created_at' => $day(700 - $i * 50) . ' 09:00:00'], ['id' => $user->id])->execute();
        $users[] = $user;
    }
    $space = new Space(['name' => 'Upgrade', 'visibility' => Space::VISIBILITY_ALL, 'created_by' => $users[0]->id]);
    $space->save(false);
    $db->createCommand()->update('space', ['created_at' => $day(690) . ' 09:00:00'], ['id' => $space->id])->execute();
    for ($i = 0; $i < 60; $i++) {
        $post = new Post($space, null, ['message' => "Post $i"]);
        $post->content->created_by = $users[$i % 12]->id;
        $post->save(false);
        $db->createCommand()->update('content', ['created_at' => $day(1 + $i * 9) . ' 10:00:00', 'created_by' => $users[$i % 12]->id], ['id' => $post->content->id])->execute();
    }
    if ($exists('message_entry')) {
        // Every other day: two messages, one who joins and one who leaves.
        $db->createCommand()->insert('message', ['title' => 'Upgrade', 'created_at' => $day(60) . ' 10:00:00', 'created_by' => $users[0]->id])->execute();
        $message = (int)$db->getLastInsertID();
        for ($ago = 60; $ago > 0; $ago -= 2) {
            foreach ([[0, 0], [0, 0], [1, 1], [2, 2]] as [$user, $type]) {
                $db->createCommand()->insert('message_entry', ['message_id' => $message, 'user_id' => $users[$user]->id, 'content' => 'x',
                    'created_at' => $day($ago) . ' 11:00:00', 'type' => $type])->execute();
            }
        }
    }

    // The samples and the active users of the cron jobs, day by day, and the
    // daily run of the old version at 18:00.
    for ($ago = RECORDED_DAYS; $ago >= 0; $ago--) {
        $samples = [];
        for ($minute = 0; $minute < 1440; $minute += 20) {
            $samples[] = [date('Y-m-d H:i:s', strtotime($day($ago)) + $minute * 60), 5, 3 + $minute % 7, 2, 1];
        }
        $db->createCommand()->batchInsert('community_insights_sample', ['sampled_at', 'sessions', 'users', 'active_users', 'guests'], $samples)->execute();
        $active = [];
        for ($i = 0; $i < 6 + $ago % 5; $i++) {
            $active[] = [$day($ago), $users[$i]->id];
        }
        $db->createCommand()->batchInsert('community_insights_active_day', ['day', 'user_id'], $active)->execute();
        if ((new Snapshot($module))->run(strtotime($day($ago) . ' 18:00:00')) === null) {
            throw new RuntimeException('The daily run is locked');
        }
    }
    (new Backfill($module))->run();
    (new Sampler($module))->sample();
    file_put_contents($file, json_encode($kept()));
    printf("  recorded: %d daily values\n", count($kept()['daily']));
    exit(0);
}

if ($command !== 'check') {
    fwrite(STDERR, "Usage: php upgrade.php record|check|schema FILE [SCHEMA]\n");
    exit(1);
}

$failed = 0;
$check = static function (string $what, bool $ok, $detail = '') use (&$failed): void {
    $failed += $ok ? 0 : 1;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $what . ($ok ? '' : ': ' . mb_strimwidth(is_string($detail) ? $detail : json_encode($detail), 0, 900, '...')) . "\n";
};
require_once dirname(__DIR__) . '/codeception/_support/LogRecorder.php';
$log = new communityInsights\LogRecorder();
Yii::setLogger($log);
$old = json_decode(file_get_contents($file), true);

// 1. The database.
$expected = json_decode(file_get_contents($argv[3]), true);
$check('the tables are the ones of a new installation', $schema() === $expected, array_diff_assoc($schema(), $expected));
$applied = (new Query())->select('version')->from('migration')->column();
$files = array_map(static fn(string $path) => basename($path, '.php'), glob($module->getBasePath() . '/migrations/m*.php'));
$check('every migration is applied', array_diff($files, $applied) === [], array_diff($files, $applied));

// 2. What was recorded.
$now = $kept();
$changed = [];
$corrected = 0;
foreach ($old['daily'] as $key => $value) {
    [$date, $metric] = explode('|', $key);
    if (in_array($metric, ['messages.new', 'messages.senders'], true) && $exists('message_entry')) {
        // Counted wrong by 1.0.2 and 1.0.3: now what the messages say.
        $messages = (new Query())->from('message_entry')->where(['type' => 0])->andWhere(['between', 'created_at', $date . ' 00:00:00', $date . ' 23:59:59']);
        $right = (int)($metric === 'messages.new' ? $messages->count() : $messages->count('DISTINCT user_id'));
        $corrected++;
        if (($now['daily'][$key] ?? null) !== $right . '|' . explode('|', $value)[1]) {
            $changed[$key] = [$value, $now['daily'][$key] ?? null, $right];
        }
    } elseif (($now['daily'][$key] ?? null) !== $value) {
        $changed[$key] = [$value, $now['daily'][$key] ?? null];
    }
}
$check(sprintf('the history is the one recorded (%d values, %d of the messages)', count($old['daily']), $corrected), $changed === [], $changed);
$check('no value was added', array_diff_key($now['daily'], $old['daily']) === [], array_keys(array_diff_key($now['daily'], $old['daily'])));
$check('samples and active users are kept', $now['rows'] === $old['rows'], [$old['rows'], $now['rows']]);
$check('the settings are kept', $now['settings'] === $old['settings'], array_diff_assoc($old['settings'], $now['settings']));

// 3. The pages and the exports, before the first daily run of the new version.
$pages = static function (string $when) use ($module, $check): void {
    $problems = [];
    foreach (array_merge(Series::RANGES, [Series::customRange(date('Y-m-d', strtotime('-20 days')), date('Y-m-d', strtotime('-10 days')))]) as $range) {
        foreach (Report::TABS as $tab) {
            try {
                $data = (new Report($range, $module, null, true))->tab($tab);
                foreach ($data['alerts'] ?? [] as $alert) {
                    if ($alert['level'] === 'warning') {
                        $problems[] = "$tab, $range: " . $alert['text'];
                    }
                }
                // 45 days recorded: nothing waits for more of them.
                foreach (array_merge($data['charts'], $data['tables']) as $one) {
                    if (!empty($one['waiting']) && $one['id'] !== 'cohorts-triangle') {
                        $problems[] = "$tab, $range: " . $one['id'] . ' has no data yet';
                    }
                }
            } catch (Throwable $e) {
                $problems[] = "$tab, $range: " . $e->getMessage();
            }
        }
    }
    try {
        (new SpaceStats(new Series('90d')))->report(Space::findOne(['name' => 'Upgrade']));
        (new Signals())->compute();
        $export = (new Exporter($module))->export('all', '90d', Exporter::FORMAT_XLSX, null, true);
        if (filesize($export['path']) < 1000) {
            $problems[] = 'empty export';
        }
        unlink($export['path']);
    } catch (Throwable $e) {
        $problems[] = $e->getMessage();
    }
    $check("every tab, period and export works $when", $problems === [], $problems);
};
$pages('after the update');
$users = (int)(new Query())->from('user')->where(['!=', 'status', User::STATUS_SOFT_DELETED])->count();
$check('the total of the users is right', (new Series('30d'))->latest('users.total') === $users, [(new Series('30d'))->latest('users.total'), $users]);
// The figures shown are the ones the old version stored, up to its last daily run.
$stored = static function (string $metric, string $from, string $to) use ($old): int {
    $sum = 0;
    foreach ($old['daily'] as $key => $value) {
        [$date, $name] = explode('|', $key);
        $sum += $name === $metric && $date >= $from && $date <= $to ? (int)$value : 0;
    }

    return $sum;
};
$shown = $right = [];
foreach (['users.new', 'content.new', 'comments.new', 'likes.new', 'spaces.new'] as $metric) {
    foreach (['30d', '90d', '1y'] as $range) {
        $series = new Series($range);
        $shown[$metric . ' ' . $range] = $series->total($metric);
        $right[$metric . ' ' . $range] = $stored($metric, $series->from, $day(1));
    }
}
$check('the new figures shown are the ones stored by the old version', $shown === $right && array_sum($right) > 0, [$shown, $right]);
$check('the last day recorded by the old version counts', (new Series('30d'))->lastComplete === $day(1) && (new Series('30d'))->pendingNote() === null,
    [(new Series('30d'))->lastComplete, $old['settings']['lastCompletedDay'] ?? null]);
// The morning after the update, before the first daily run of the new version.
$morning = new Series('30d', strtotime('+1 day 09:00'));
$values = $morning->sum('content.new')['values'];
$check('the day of the update is a gap until the next daily run, not 0', $morning->lastComplete === $day(1) && array_slice($values, -2) === [null, null] && $morning->pendingNote() !== null, array_slice($values, -4));
$users30 = array_column((new Report('30d', $module, null, true))->tab(Report::TAB_USERS)['kpis'], 'value', 'label');
$check('stickiness and enabled users come from the recorded days', ($users30['Stickiness'] ?? 0) > 0 && ($users30['Enabled users'] ?? 0) > 0, $users30);

$active = (new Series('90d'))->sum('active.day')['values'];
$check('the active users of the days recorded are shown', count(array_filter($active, 'is_int')) === RECORDED_DAYS, $active);

// 4. The new version goes on recording from there.
(new Sampler($module))->sample();
$result = (new Snapshot($module))->run(strtotime('+1 day 18:00'));
$check('the next daily run completes the day', ($result['completedDays'] ?? null) === 1, $result);
$after = $kept();
$today = date('Y-m-d');
$lost = array_filter($now['daily'], static fn(string $value, string $key) => substr($key, 0, 10) < $today && ($after['daily'][$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH);
$check('the days before are not touched by it', $lost === [], $lost);
$check('and closes the gap', (new Series('30d', strtotime('+1 day 19:00')))->lastComplete === date('Y-m-d'));
$pages('after the daily run');
$check('a rebuild of the history works', (new Backfill($module))->run(true) !== null);
$measured = array_filter($after['daily'], static fn(string $value) => str_ends_with($value, '|1'));
$check('and leaves the measured values', array_diff_assoc($measured, $kept()['daily']) === [], array_diff_assoc($measured, $kept()['daily']));

$check('no error was logged', $log->errors === [], $log->errors);
exit($failed === 0 ? 0 : 1);
