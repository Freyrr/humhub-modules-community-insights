<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\unit;

use communityInsights\InsightsTestCase;
use communityInsights\LogRecorder;
use humhub\modules\comment\models\Comment;
use humhub\modules\communityInsights\models\DailyValue;
use humhub\modules\communityInsights\services\Answers;
use humhub\modules\communityInsights\services\Backfill;
use humhub\modules\communityInsights\services\Collector;
use humhub\modules\communityInsights\services\Engagement;
use humhub\modules\communityInsights\services\Exporter;
use humhub\modules\communityInsights\services\FileCategory;
use humhub\modules\communityInsights\services\Metrics;
use humhub\modules\communityInsights\services\Report;
use humhub\modules\communityInsights\services\Sampler;
use humhub\modules\communityInsights\services\Series;
use humhub\modules\communityInsights\services\Signals;
use humhub\modules\communityInsights\services\Snapshot;
use humhub\modules\communityInsights\services\SpaceStats;
use humhub\modules\file\models\File;
use humhub\modules\friendship\models\Friendship;
use humhub\modules\like\services\LikeService;
use humhub\modules\post\models\Post;
use humhub\modules\space\models\Space;
use humhub\modules\user\components\Session;
use humhub\modules\user\models\User;
use Yii;
use yii\db\Query;

// Codeception loads one test class at a time.
require_once __DIR__ . '/HumHubContractTest.php';

/**
 * The figures on data created by HumHub itself (its models and services) and
 * not written in its tables by the test: when a new version stores
 * something in another way, the figures change and these tests say which.
 */
class HumHubRegressionTest extends InsightsTestCase
{
    private ?LogRecorder $log = null;
    private $logger;

    protected function _before()
    {
        parent::_before();
        $this->logger = Yii::getLogger();
        $this->log = new LogRecorder();
        Yii::setLogger($this->log);
        Yii::$app->db->enableLogging = true;
        Yii::$app->getModule('friendship')->settings->set('enable', 1);
    }

    protected function _after()
    {
        Yii::setLogger($this->logger);
        Yii::$app->getModule('friendship')->settings->delete('enable');
        parent::_after();
    }

    public function testTheFiguresCountWhatHumHubStores(): void
    {
        $today = date('Y-m-d');
        $before = $this->figures($today);
        $without = $this->answers();

        [$space] = $this->activity();

        $after = $this->figures($today);
        $this->assertSame([
            Metrics::USERS_TOTAL => 1,
            Metrics::USERS_NEW => 1,
            Metrics::USERS_NEVER_LOGGED_IN => 1,
            Metrics::SPACES_TOTAL => 1,
            Metrics::SPACES_NEW => 1,
            'content.total/' . Post::class => 2,
            'content.new/' . Post::class => 2,
            Metrics::COMMENTS_TOTAL => 2,
            Metrics::COMMENTS_NEW => 2,
            Metrics::LIKES_TOTAL => 2,
            Metrics::LIKES_NEW => 2,
            'files.count/image' => 1,
            'files.size/image' => 1234,
            'files.new/image' => 1,
            'files.new_size/image' => 1234,
            Metrics::FRIENDSHIPS_NEW => 1,
        ], $this->difference($before, $after));

        // The space, once the day has ended.
        $report = (new SpaceStats(new Series('30d', strtotime('+1 day'))))->report($space);
        $this->assertSame(['Members' => 4, 'New members' => 4, 'New content' => 2, 'New comments' => 2, 'New likes' => 2, 'Participants' => 3],
            array_column($report['kpis'], 'value', 'label'));

        // The first post has the comment of another user; on the second one
        // only the comment has a like, which does not answer the content.
        $with = $this->answers();
        $this->assertSame([Answers::COMMENT => 1, Answers::LIKE => 0, Answers::NONE => 1], [
            Answers::COMMENT => $with[Answers::COMMENT] - $without[Answers::COMMENT],
            Answers::LIKE => $with[Answers::LIKE] - $without[Answers::LIKE],
            Answers::NONE => $with[Answers::NONE] - $without[Answers::NONE],
        ]);
        $this->assertNoErrors();
    }

    public function testDeletedAndArchivedAsHumHubDoes(): void
    {
        [$space, $posts, $user] = $this->activity();
        $today = date('Y-m-d');
        $before = $this->figures($today);

        $this->assertNotFalse($posts[1]->delete());
        $space->archive();
        $this->assertNotFalse($user->softDelete());

        $difference = $this->difference($before, $this->figures($today));
        $this->assertSame(-1, $difference['content.total/' . Post::class] ?? 0, 'A deleted post is still counted');
        $this->assertSame(-1, $difference[Metrics::USERS_TOTAL] ?? 0, 'A deleted user is still counted');
        $status = (new Collector())->totals();
        $this->assertGreaterThanOrEqual(1, $status[Metrics::SPACES_STATUS]['archived']);
        $this->assertGreaterThanOrEqual(1, $status[Metrics::USERS_STATUS]['soft_deleted']);
        // The statuses add up to every row of the tables.
        $this->assertSame((int)(new Query())->from('user')->count(), array_sum($status[Metrics::USERS_STATUS]));
        $this->assertSame((int)(new Query())->from('space')->count(), array_sum($status[Metrics::SPACES_STATUS]));
        $this->assertSame((int)(new Query())->from('space')->count(), array_sum($status[Metrics::SPACES_VISIBILITY]));
        $this->assertNoErrors();
    }

    /**
     * The users online come from the row HumHub writes at every request.
     */
    public function testASessionOfHumHubIsAUserOnline(): void
    {
        $this->becomeUser('User1');
        $session = new Session(['db' => Yii::$app->db]);
        $timeout = $session->getTimeout();
        $this->assertGreaterThan(0, $timeout);
        $this->module()->settings->set('sessionTimeout', $timeout);

        $this->assertTrue($session->writeSession('community-insights-test', 'x'));

        $row = (new Query())->from('user_http_session')->where(['id' => 'community-insights-test'])->one();
        $this->assertSame((int)Yii::$app->user->id, (int)$row['user_id']);
        $this->assertEqualsWithDelta(time() + $timeout, (int)$row['expire'], 5, 'The expiry is not the last request plus the timeout any more');
        $counts = (new Sampler($this->module()))->count();
        $this->assertSame([1, 1, 0], [$counts['users'], $counts['active_users'], $counts['guests']]);
        $this->assertNoErrors();
    }

    /**
     * Everything the module does, on the data of HumHub: no query fails,
     * also where the module would only log it and leave a figure empty.
     */
    public function testEveryQueryRuns(): void
    {
        $this->activity();
        $this->becomeUser('Admin');
        $module = $this->module();
        $module->settings->set('recordDevices', 1);
        $module->settings->set('firstDay', self::day(-40));
        $this->session(1, time());

        (new Sampler($module))->sampleIfDue();
        $this->assertNotNull((new Backfill($module))->run(true));
        $this->assertNotNull((new Snapshot($module))->run());
        // The day after: the first day is completed.
        $this->assertGreaterThan(0, (new Snapshot($module))->run(strtotime('+1 day'))['completedDays']);
        $this->assertGreaterThan(0, (int)DailyValue::find()->count());

        foreach (array_merge(Series::RANGES, [Series::customRange(self::day(-20), self::day(-10))]) as $range) {
            foreach (Report::TABS as $tab) {
                $data = (new Report($range, $module))->tab($tab);
                foreach ($data['alerts'] ?? [] as $alert) {
                    $this->assertNotSame('warning', $alert['level'], "$tab, $range: " . $alert['text']);
                }
            }
            $space = Space::findOne(['id' => 1]);
            $this->assertNotEmpty((new SpaceStats(new Series($range)))->report($space)['charts']);
        }
        (new Signals())->compute();
        $this->assertGreaterThan(0, (new Engagement())->publishingHeatmap(90)['total']);
        foreach ([['all', Exporter::FORMAT_XLSX], [Report::TAB_CONTENT, Exporter::FORMAT_CSV]] as [$tab, $format]) {
            $file = (new Exporter($module))->export($tab, Series::RANGE_90D, $format, null, true);
            $this->assertGreaterThan(1000, filesize($file['path']));
            unlink($file['path']);
        }

        $this->assertNoErrors();
        // The queries were really recorded, on every table of the contract.
        $tables = $this->log->tables();
        $this->assertSame([], array_values(array_diff(array_keys(HumHubContractTest::TABLES), $tables)), 'Tables of the contract that nothing reads');
    }

    /**
     * A user writes a post with a comment and a like of others, and a second
     * one; also a file, a friendship and a new user.
     *
     * @return array{0: Space, 1: Post[], 2: User}
     */
    private function activity(): array
    {
        // Who may create public spaces.
        $this->becomeUser('Admin');
        $user1 = User::findOne(['username' => 'User1']);
        $user2 = User::findOne(['username' => 'User2']);
        $user3 = User::findOne(['username' => 'User3']);
        $space = new Space(['name' => 'Compatibility', 'visibility' => Space::VISIBILITY_ALL, 'join_policy' => Space::JOIN_POLICY_FREE]);
        $this->saved($space);
        $space->addMember($user1->id);
        $space->addMember($user2->id);
        $space->addMember($user3->id);

        $this->becomeUser('User1');
        $posts = [];
        foreach (['First', 'Second'] as $message) {
            $posts[] = $post = new Post($space);
            $post->message = $message;
            $this->saved($post);
        }
        $this->becomeUser('User2');
        $comment = new Comment(['message' => 'An answer', 'content_id' => $posts[0]->content->id]);
        $this->saved($comment);
        $this->becomeUser('User3');
        $this->assertTrue((new LikeService(Post::findOne(['id' => $posts[0]->id]), $user3))->like());
        // The author comments, and somebody likes the comment.
        $this->becomeUser('User1');
        $own = new Comment(['message' => 'More about it', 'content_id' => $posts[1]->content->id]);
        $this->saved($own);
        $this->becomeUser('User3');
        $this->assertTrue((new LikeService(Comment::findOne(['id' => $own->id]), $user3))->like());

        $file = new File(['file_name' => 'photo.png', 'mime_type' => 'image/png', 'size' => 1234]);
        $this->saved($file);
        Friendship::deleteAll();
        $this->assertTrue(Friendship::add($user1, $user2));
        $this->assertTrue(Friendship::add($user2, $user1));
        $new = new User(['username' => 'compatibility', 'email' => 'compatibility@example.com', 'status' => User::STATUS_ENABLED]);
        $this->saved($new);

        return [$space, $posts, $new];
    }

    private function saved(\yii\db\ActiveRecord $record): void
    {
        $this->assertTrue($record->save(), get_class($record) . ': ' . json_encode($record->getErrors()));
    }

    /**
     * @return array<string, int> content by kind of answer, once its days have passed
     */
    private function answers(): array
    {
        return array_map('array_sum', (new Answers(new Series('30d', strtotime('+9 days'))))->compute()['periods']);
    }

    /**
     * @return array<string, int> metric or metric/dimension => value
     */
    private function figures(string $day): array
    {
        $collector = new Collector();
        $flat = [];
        foreach ([$collector->totals(), $collector->flows($day, $day)[$day] ?? []] as $values) {
            foreach ($values as $metric => $dimensions) {
                foreach ($dimensions as $dimension => $value) {
                    $flat[$metric . ($dimension === '' ? '' : '/' . $dimension)] = $value;
                }
            }
        }

        return $flat;
    }

    /**
     * @return array<string, int> what changed, without the breakdowns by profile and status
     */
    private function difference(array $before, array $after): array
    {
        $changed = [];
        $order = [Metrics::USERS_TOTAL, Metrics::USERS_NEW, Metrics::USERS_NEVER_LOGGED_IN, Metrics::SPACES_TOTAL, Metrics::SPACES_NEW,
            'content.total/' . Post::class, 'content.new/' . Post::class, Metrics::COMMENTS_TOTAL, Metrics::COMMENTS_NEW, Metrics::LIKES_TOTAL, Metrics::LIKES_NEW,
            'files.count/' . FileCategory::IMAGE, 'files.size/' . FileCategory::IMAGE, 'files.new/' . FileCategory::IMAGE, 'files.new_size/' . FileCategory::IMAGE,
            Metrics::FRIENDSHIPS_NEW];
        foreach ($order as $key) {
            $value = ($after[$key] ?? 0) - ($before[$key] ?? 0);
            if ($value !== 0) {
                $changed[$key] = $value;
            }
        }

        return $changed;
    }

    private function assertNoErrors(): void
    {
        $this->assertNotEmpty($this->log->queries, 'The queries are not recorded');
        $this->assertSame([], $this->log->errors);
    }
}
