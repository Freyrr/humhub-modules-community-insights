<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\dev;

use humhub\modules\communityInsights\models\ActiveDay;
use humhub\modules\communityInsights\models\Sample;
use humhub\modules\communityInsights\Module;
use humhub\modules\communityInsights\services\Backfill;
use humhub\modules\communityInsights\services\Snapshot;
use humhub\modules\content\models\Content;
use humhub\modules\post\models\Post;
use humhub\modules\space\models\Space;
use humhub\modules\user\models\Profile;
use humhub\modules\user\models\User;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Demo data for the development environment (tests/docker-compose.yml):
 * users, spaces, posts, comments, likes and files spread over two years,
 * a month of users online and some sessions of now. Registered only in
 * that container by tests/bin/dev-setup.sh; never shipped.
 *
 * Usage: php yii community-insights-demo
 */
class DemoDataController extends Controller
{
    private const USERS = 60;
    private const POSTS = 400;
    private const DAYS = 730;

    public function actionIndex(): int
    {
        if (User::find()->where(['like', 'username', 'demo%', false])->exists()) {
            $this->stdout("Demo data already there.\n");
            return ExitCode::OK;
        }
        mt_srand(42);
        $admin = User::findOne(['id' => 1]);
        Yii::$app->user->setIdentity($admin);

        // Growth: more users in the recent months.
        $users = [$admin];
        $first = ['Anna', 'Luca', 'Marco', 'Giulia', 'Sara', 'Paolo', 'Elena', 'Davide', 'Chiara', 'Matteo', 'Laura', 'Fabio'];
        $last = ['Rossi', 'Bianchi', 'Verdi', 'Neri', 'Russo', 'Ferrari', 'Esposito', 'Romano', 'Colombo', 'Ricci'];
        for ($i = 1; $i <= self::USERS; $i++) {
            $user = new User(['username' => 'demo' . $i, 'email' => "demo$i@example.com", 'status' => User::STATUS_ENABLED]);
            $user->save(false);
            $profile = new Profile();
            $profile->user_id = $user->id;
            $profile->firstname = $first[$i % count($first)];
            $profile->lastname = $last[$i % count($last)];
            $profile->save(false);
            $this->setCreated('user', $user->id, $this->recentDate());
            if ($i % 17 === 0) {
                User::updateAll(['status' => User::STATUS_NEED_APPROVAL], ['id' => $user->id]);
            } elseif ($i % 3 === 0) {
                User::updateAll(['last_login' => date('Y-m-d H:i:s', time() - mt_rand(0, 30) * 86400)], ['id' => $user->id]);
            }
            $users[] = $user;
        }

        $spaces = [];
        foreach (['Welcome' => Space::VISIBILITY_ALL, 'Projects' => Space::VISIBILITY_REGISTERED_ONLY, 'Events' => Space::VISIBILITY_REGISTERED_ONLY,
                     'Board' => Space::VISIBILITY_NONE, 'Archive 2024' => Space::VISIBILITY_NONE] as $name => $visibility) {
            // A description is needed: HumHub shows it in the header of the
            // space and fails on NULL (Space::getDisplayNameSub() returns a string).
            $space = new Space(['name' => $name, 'description' => 'Demo space: ' . $name,
                'visibility' => $visibility, 'join_policy' => Space::JOIN_POLICY_FREE]);
            $space->save();
            foreach ($users as $user) {
                if (!$space->isMember($user->id) && mt_rand(0, 2) > 0) {
                    $space->addMember($user->id);
                }
            }
            $this->setCreated('space', $space->id, date('Y-m-d H:i:s', time() - mt_rand(30, self::DAYS) * 86400));
            $spaces[] = $space;
        }
        Space::updateAll(['status' => Space::STATUS_ARCHIVED], ['id' => end($spaces)->id]);

        $posts = [];
        for ($i = 0; $i < self::POSTS; $i++) {
            $author = $users[mt_rand(0, count($users) - 1)];
            $space = $spaces[mt_rand(0, count($spaces) - 2)];
            if (!$space->isMember($author->id)) {
                $space->addMember($author->id);
            }
            Yii::$app->user->setIdentity($author);
            $post = new Post($space, ['message' => 'Demo post ' . $i]);
            $post->save();
            $created = $this->recentDate();
            Content::updateAll(['created_at' => $created, 'updated_at' => $created], ['id' => $post->content->id]);
            $posts[] = [$post->id, $created];
            // Comments and likes (HumHub 1.19: attached to the content).
            for ($c = mt_rand(0, 3); $c > 0; $c--) {
                Yii::$app->db->createCommand()->insert('comment', [
                    'message' => 'Demo comment',
                    'content_id' => $post->content->id,
                    'created_at' => $created,
                    'created_by' => $users[mt_rand(0, count($users) - 1)]->id,
                ])->execute();
            }
            $likers = array_rand($users, mt_rand(2, 6));
            foreach ((array)$likers as $index) {
                Yii::$app->db->createCommand()->insert('like', [
                    'content_id' => $post->content->id,
                    'created_at' => $created,
                    'created_by' => $users[$index]->id,
                ])->execute();
            }
        }
        Yii::$app->user->setIdentity($admin);

        // Files: rows only (enough for the statistics; they cannot be
        // downloaded), each attached to a post and created with it: HumHub
        // deletes the files attached to nothing at its daily cleanup.
        $types = [
            ['image/jpeg', 'jpg', 2500000], ['image/png', 'png', 800000], ['application/pdf', 'pdf', 1200000],
            ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'docx', 300000],
            ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'xlsx', 200000],
            ['video/mp4', 'mp4', 40000000], ['audio/mpeg', 'mp3', 5000000], ['application/zip', 'zip', 9000000], ['text/plain', 'txt', 5000],
        ];
        $weights = [30, 12, 15, 10, 6, 3, 2, 2, 3];
        for ($i = 0; $i < 300; $i++) {
            $type = $types[$this->weighted($weights)];
            [$postId, $created] = $posts[mt_rand(0, count($posts) - 1)];
            Yii::$app->db->createCommand()->insert('file', [
                'guid' => sprintf('demo-%04d-%s', $i, md5((string)$i)),
                'file_name' => "demo$i.{$type[1]}",
                'title' => "demo$i.{$type[1]}",
                'mime_type' => $type[0],
                'size' => (string)(int)($type[2] * (0.3 + mt_rand(0, 140) / 100)),
                'object_model' => Post::class,
                'object_id' => $postId,
                'created_at' => $created,
                'created_by' => 1,
            ])->execute();
        }

        $this->onlineHistory($users);
        $this->currentSessions($users);

        /** @var Module $module */
        $module = Yii::$app->getModule('community-insights');
        $module->settings->set('firstDay', date('Y-m-d', time() - 30 * 86400));
        $module->settings->delete('lastCompletedDay');
        (new Backfill($module))->run(true);
        (new Snapshot($module))->run();
        $this->stdout('Demo data added: ' . self::USERS . ' users, ' . count($spaces) . ' spaces, ' . self::POSTS . " posts, 300 files.\n");

        return ExitCode::OK;
    }

    /**
     * A month of samples every 10 minutes, busier on weekdays and in the
     * working hours, and the users active per day.
     */
    private function onlineHistory(array $users): void
    {
        $start = strtotime('today') - 30 * 86400;
        $rows = [];
        for ($t = $start; $t < time(); $t += 600) {
            $hour = (int)date('G', $t);
            $weekday = (int)date('N', $t) <= 5;
            $curve = max(0, sin(($hour - 6) / 16 * M_PI));
            $online = (int)round(($weekday ? 14 : 5) * $curve + mt_rand(0, 2));
            $active = (int)round($online * (0.3 + mt_rand(0, 30) / 100));
            $rows[] = [date('Y-m-d H:i:s', $t), $online + 3, $online, $active, mt_rand(0, 3)];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            Yii::$app->db->createCommand()->batchInsert(Sample::tableName(), ['sampled_at', 'sessions', 'users', 'active_users', 'guests'], $chunk)->execute();
        }
        for ($d = 30; $d >= 1; $d--) {
            $day = date('Y-m-d', strtotime("-$d days"));
            $weekday = (int)date('N', strtotime($day)) <= 5;
            foreach ($users as $user) {
                if (mt_rand(0, 99) < ($weekday ? 35 : 12)) {
                    (new ActiveDay(['day' => $day, 'user_id' => $user->id]))->save(false);
                }
            }
        }
    }

    /**
     * Sessions of users online now (some active in the last minutes) and
     * of guests, so that the figures of "now" match the history. They
     * expire like real ones.
     */
    private function currentSessions(array $users): void
    {
        $timeout = 14400; // authTimeout of the development image
        foreach (array_slice($users, 1, 14) as $i => $user) {
            $idle = $i < 5 ? mt_rand(0, 180) : mt_rand(600, 3600);
            Yii::$app->db->createCommand()->insert('user_http_session', [
                'id' => bin2hex(random_bytes(16)),
                'expire' => time() + $timeout - $idle,
                'user_id' => $user->id,
                'data' => '',
            ])->execute();
        }
        for ($i = 0; $i < 3; $i++) {
            Yii::$app->db->createCommand()->insert('user_http_session', [
                'id' => bin2hex(random_bytes(16)),
                'expire' => time() + $timeout - mt_rand(0, 1800),
                'user_id' => null,
                'data' => '',
            ])->execute();
        }
    }

    /**
     * A date of the last two years, more often recent.
     */
    private function recentDate(): string
    {
        $days = (int)(self::DAYS * pow(mt_rand(0, 1000) / 1000, 1.8));

        return date('Y-m-d H:i:s', time() - $days * 86400 - mt_rand(0, 86399));
    }

    private function weighted(array $weights): int
    {
        $pick = mt_rand(1, array_sum($weights));
        foreach ($weights as $i => $weight) {
            $pick -= $weight;
            if ($pick <= 0) {
                return $i;
            }
        }

        return 0;
    }

    private function setCreated(string $table, int $id, string $date): void
    {
        Yii::$app->db->createCommand()->update($table, ['created_at' => $date], ['id' => $id])->execute();
    }
}
