<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\dev;

use humhub\modules\communityInsights\models\ActiveDay;
use humhub\modules\communityInsights\models\DailyValue;
use humhub\modules\communityInsights\models\Sample;
use humhub\modules\communityInsights\Module;
use humhub\modules\communityInsights\services\Backfill;
use humhub\modules\communityInsights\services\DailyStore;
use humhub\modules\communityInsights\services\Devices;
use humhub\modules\communityInsights\services\Metrics;
use humhub\modules\communityInsights\services\Snapshot;
use humhub\modules\content\models\Content;
use humhub\modules\post\models\Post;
use humhub\modules\space\models\Space;
use humhub\modules\user\models\Profile;
use humhub\modules\user\models\Group;
use humhub\modules\user\models\User;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Demo data for the development environment (tests/docker-compose.yml): a
 * community of two years, with four months of recording. Registered only in
 * that container by tests/bin/dev-setup.sh; never shipped.
 *
 * The data holds together, so that the charts can be checked against each
 * other: who writes was registered, a member of the space and active on that
 * day; an answer comes after its content; who is online is one of the active
 * users of the day; who left does not come back.
 *
 * Usage: php yii community-insights-demo
 */
class DemoDataController extends Controller
{
    private const USERS = 90;
    private const POSTS = 700;
    private const FILES = 300;
    private const DAYS = 730;
    /** Days of recording: users online, active users, devices. */
    private const RECORDED = 120;

    /** Name => visibility, days ago it was created, weight of its posts, days ago of the last post. */
    private const SPACES = [
        'Welcome' => [Space::VISIBILITY_ALL, 729, 34, 0],
        'Projects' => [Space::VISIBILITY_REGISTERED_ONLY, 700, 30, 0],
        'Board' => [Space::VISIBILITY_NONE, 650, 14, 0],
        'Events' => [Space::VISIBILITY_REGISTERED_ONLY, 540, 26, 0],
        'Photo club' => [Space::VISIBILITY_ALL, 430, 8, 48],
        'Archive 2024' => [Space::VISIBILITY_NONE, 725, 8, 380],
        'Book exchange' => [Space::VISIBILITY_ALL, 150, 0, 0],
    ];

    /** Weight of each hour of the day. */
    private const HOURS = [0, 0, 0, 0, 0, 1, 3, 7, 12, 15, 15, 13, 9, 9, 12, 13, 12, 10, 8, 8, 9, 7, 3, 1];

    /** @var array<int, array{id: int, joined: int, left: int, active: int, writes: int}> by user id */
    private array $people = [];
    /** @var array<int, array{space: Space, created: int, weight: int, last: int}> */
    private array $places = [];
    /** @var array<int, array<int, int>> space id => user id => member since */
    private array $members = [];
    /** @var array<string, array<int, true>> day => users who wrote or reacted */
    private array $wrote = [];

    public function actionIndex(): int
    {
        if (User::find()->where(['like', 'username', 'demo%', false])->exists()) {
            $this->stdout("Demo data already there.\n");
            return ExitCode::OK;
        }
        mt_srand(42);
        $admin = User::findOne(['id' => 1]);
        Yii::$app->user->setIdentity($admin);
        $users = $this->users($admin);
        $this->spaces($users);
        $this->groups($users);
        $posts = $this->posts();
        Yii::$app->user->setIdentity($admin);
        $this->files($posts);
        $this->saveMembers();
        $this->firstSteps();
        $this->interactions($posts);

        /** @var Module $module */
        $module = Yii::$app->getModule('community-insights');
        $this->recording();
        $this->currentSessions();
        $this->profiles($users);
        $this->devices($users);
        // Off by default: the demo shows it on.
        $module->settings->set('recordDevices', 1);
        $module->settings->set('firstDay', $this->day(self::RECORDED));
        foreach (['lastCompletedDay', 'devicesSince'] as $name) {
            $module->settings->delete($name);
        }
        // The daily run fills all the days recorded, as if it had run on each.
        $module->catchUpDays = self::RECORDED;
        $module->activeDayRetentionDays = $module->deviceDayRetentionDays = self::RECORDED + 1;
        (new Backfill($module))->run(true);
        (new Snapshot($module))->run();
        $this->states();
        Yii::$app->cache->flush();
        $this->stdout(sprintf("Demo data added: %d users, %d spaces, %d posts, %d files.\n", self::USERS, count(self::SPACES), count($posts), self::FILES));

        return ExitCode::OK;
    }

    /**
     * @return User[]
     */
    private function users(User $admin): array
    {
        $users = [$admin];
        $start = strtotime('today 09:00') - self::DAYS * 86400;
        $this->setCreated('user', 1, date('Y-m-d H:i:s', $start));
        $this->people[1] = ['id' => 1, 'joined' => $start, 'left' => PHP_INT_MAX, 'active' => 80, 'writes' => 14];
        $first = ['Anna', 'Luca', 'Marco', 'Giulia', 'Sara', 'Paolo', 'Elena', 'Davide', 'Chiara', 'Matteo', 'Laura', 'Fabio'];
        $last = ['Rossi', 'Bianchi', 'Verdi', 'Neri', 'Russo', 'Ferrari', 'Esposito', 'Romano', 'Colombo', 'Ricci', 'Greco', 'Conti', 'Gallo'];
        for ($i = 1; $i <= self::USERS; $i++) {
            $user = new User(['username' => 'demo' . $i, 'email' => "demo$i@example.com", 'status' => User::STATUS_ENABLED]);
            $user->save(false);
            $profile = new Profile();
            $profile->user_id = $user->id;
            $profile->firstname = $first[$i % count($first)];
            $profile->lastname = $last[$i % count($last)];
            $profile->save(false);
            $users[] = $user;
            $joined = $this->moment(1.25);
            $this->setCreated('user', $user->id, date('Y-m-d H:i:s', $joined));
            if ($i % 30 === 0 || $i % 41 === 0) {
                // Waiting for approval, disabled: they never came in.
                User::updateAll(['status' => $i % 30 === 0 ? User::STATUS_NEED_APPROVAL : User::STATUS_DISABLED], ['id' => $user->id]);
                continue;
            }
            if ($i % 13 === 0) {
                continue; // Registered and never signed in.
            }
            // A few come every day, most now and then; one in four leaves,
            // some of them come back (see recording()).
            $active = [70, 55, 40, 30, 22, 15, 10, 6][$this->weighted([1, 2, 3, 4, 4, 3, 2, 1])];
            $left = mt_rand(0, 3) === 0 ? $joined + mt_rand(20, 400) * 86400 : PHP_INT_MAX;
            // Few write much, many write little.
            $writes = [12, 6, 3, 1][$this->weighted([1, 3, 6, 6])];
            $this->people[(int)$user->id] = ['id' => (int)$user->id, 'joined' => $joined, 'left' => $left, 'active' => $active, 'writes' => $writes];
        }

        return $users;
    }

    /**
     * @param User[] $users
     */
    private function spaces(array $users): void
    {
        foreach (self::SPACES as $name => [$visibility, $created, $weight, $last]) {
            // A description is needed: HumHub shows it in the header of the
            // space and fails on NULL (Space::getDisplayNameSub() returns a string).
            $space = new Space(['name' => $name, 'description' => 'Demo space: ' . $name,
                'visibility' => $visibility, 'join_policy' => Space::JOIN_POLICY_FREE]);
            $space->save();
            $created = strtotime('today 10:00') - $created * 86400;
            $this->setCreated('space', $space->id, date('Y-m-d H:i:s', $created));
            $this->places[(int)$space->id] = ['space' => $space, 'created' => $created, 'weight' => $weight, 'last' => time() - $last * 86400];
            $share = $visibility === Space::VISIBILITY_NONE ? 25 : ($name === 'Welcome' ? 95 : 55);
            foreach ($users as $user) {
                $person = $this->people[$user->id] ?? null;
                if ((int)$user->id === 1) {
                    $this->members[$space->id][1] = $created;
                } elseif ($person !== null && mt_rand(0, 99) < $share && $person['left'] > $created
                    // Nobody joins the archive.
                    && ($name !== 'Archive 2024' || $person['joined'] < $created + 200 * 86400)) {
                    $space->addMember($user->id);
                    $this->members[$space->id][$user->id] = min(time(), max($person['joined'], $created) + mt_rand(0, 25 * 86400));
                }
            }
        }
    }

    /**
     * Two new users out of five write in their first days: their first
     * comment comes 1 to 5 days after the registration.
     */
    private function firstSteps(): void
    {
        $db = Yii::$app->db;
        foreach ($this->people as $id => $person) {
            if ($id === 1 || $id % 5 > 1) {
                continue;
            }
            $at = date('Y-m-d H:i:s', $person['joined'] + (1 + $id % 5) * 86400 + 3600);
            $comment = $db->createCommand('SELECT id FROM comment WHERE created_by = :id ORDER BY created_at LIMIT 1', [':id' => $id])->queryScalar();
            $content = $db->createCommand('SELECT id FROM content WHERE created_at < :at AND created_by <> :id ORDER BY created_at DESC LIMIT 1', [':at' => $at, ':id' => $id])->queryScalar();
            if ($comment && $content && $at < date('Y-m-d H:i:s')) {
                $db->createCommand()->update('comment', ['created_at' => $at, 'content_id' => $content], ['id' => $comment])->execute();
            }
        }
    }

    /**
     * Two groups, to compare them in the tab "Groups".
     *
     * @param User[] $users
     */
    private function groups(array $users): void
    {
        foreach (['Editors' => [7, 2], 'Support' => [5, 3]] as $name => [$every, $first]) {
            $group = new Group(['name' => $name]);
            $group->save(false);
            foreach ($users as $user) {
                if ($user->id % $every === $first) {
                    $group->addUser($user);
                }
            }
        }
    }

    /**
     * @return array<int, array{id: int, content: int, at: int, author: int}>
     */
    private function posts(): array
    {
        $posts = [];
        while (count($posts) < self::POSTS) {
            $at = $this->moment(1.2);
            $weights = [];
            foreach ($this->places as $id => $place) {
                $weight = $at > $place['created'] && $at < $place['last'] ? $place['weight'] : 0;
                // Events lost its public in the last month.
                $weights[$id] = $place['space']->name === 'Events' && $at > time() - 32 * 86400 ? intdiv($weight, 6) : $weight;
            }
            $spaceId = array_keys($weights)[$this->weighted(array_values($weights))];
            $present = $this->present($spaceId, $at);
            if ($present === []) {
                continue;
            }
            $author = $this->pick($present);
            Yii::$app->user->setIdentity(User::findOne(['id' => $author]));
            $post = new Post($this->places[$spaceId]['space'], ['message' => 'Demo post ' . count($posts)]);
            $post->save();
            $contentId = (int)$post->content->id;
            $created = date('Y-m-d H:i:s', $at);
            // Written with the date it has: no answer from the notifications.
            Content::updateAll(['created_at' => $created, 'updated_at' => $created, 'created_by' => $author], ['id' => $contentId]);
            $this->wrote[date('Y-m-d', $at)][$author] = true;
            $this->answers($contentId, $author, $spaceId, $at);
            $posts[] = ['id' => (int)$post->id, 'content' => $contentId, 'at' => $at, 'author' => $author];
        }

        return $posts;
    }

    /**
     * Comments and likes of the members of the space, after the post: most
     * within hours, some after days, none for about one post in five.
     */
    private function answers(int $content, int $author, int $spaceId, int $at): void
    {
        if (mt_rand(0, 99) < 17) {
            return;
        }
        $comments = [0, 1, 2, 3, 5][$this->weighted([38, 26, 18, 12, 6])];
        for ($i = 0; $i < $comments; $i++) {
            // After somebody else wrote, the author answers now and then.
            $this->answer('comment', $content, $i > 0 && mt_rand(0, 2) === 0 ? $author : null, $author, $spaceId, $at);
        }
        $likes = [0, 1, 2, 3, 5, 8][$this->weighted([12, 20, 24, 22, 16, 6])];
        $liked = [];
        for ($i = 0; $i < $likes; $i++) {
            $liked[] = $this->answer('like', $content, null, $author, $spaceId, $at, $liked);
        }
    }

    private function answer(string $table, int $content, ?int $user, int $author, int $spaceId, int $at, array $not = []): ?int
    {
        // Log-normal: half within about two hours, a long tail.
        $normal = sqrt(-2 * log(mt_rand(1, 10000) / 10001)) * cos(2 * M_PI * mt_rand(0, 9999) / 10000);
        $when = $at + (int)(60 * exp(log(120) + 1.6 * $normal));
        // Nobody answers in the night: the next morning.
        $hour = (int)date('G', $when);
        if ($hour < 6) {
            $when += (7 - $hour) * 3600 + mt_rand(0, 3600);
        }
        if ($when > time() - 60) {
            return null;
        }
        $user ??= $this->pick(array_diff($this->present($spaceId, $when), [$author], $not));
        if ($user === null) {
            return null;
        }
        $row = ['content_id' => $content, 'created_at' => date('Y-m-d H:i:s', $when), 'created_by' => $user];
        Yii::$app->db->createCommand()->insert($table, $table === 'comment' ? $row + ['message' => 'Demo comment'] : $row)->execute();
        $this->wrote[date('Y-m-d', $when)][$user] = true;

        return $user;
    }

    /**
     * Files: rows only (enough for the statistics; they cannot be
     * downloaded), each attached to a post and created with it: HumHub
     * deletes the files attached to nothing at its daily cleanup.
     */
    private function files(array $posts): void
    {
        $types = [
            ['image/jpeg', 'jpg', 2500000], ['image/png', 'png', 800000], ['application/pdf', 'pdf', 1200000],
            ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'docx', 300000],
            ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'xlsx', 200000],
            ['video/mp4', 'mp4', 40000000], ['audio/mpeg', 'mp3', 5000000], ['application/zip', 'zip', 9000000], ['text/plain', 'txt', 5000],
        ];
        $weights = [30, 12, 15, 10, 6, 3, 2, 2, 3];
        for ($i = 0; $i < self::FILES; $i++) {
            $type = $types[$this->weighted($weights)];
            $post = $posts[mt_rand(0, count($posts) - 1)];
            Yii::$app->db->createCommand()->insert('file', [
                'guid' => sprintf('demo-%04d-%s', $i, md5((string)$i)),
                'file_name' => "demo$i.{$type[1]}",
                'title' => "demo$i.{$type[1]}",
                'mime_type' => $type[0],
                'size' => (string)(int)($type[2] * (0.3 + mt_rand(0, 140) / 100)),
                'object_model' => Post::class,
                'object_id' => $post['id'],
                'created_at' => date('Y-m-d H:i:s', $post['at']),
                'created_by' => $post['author'],
            ])->execute();
        }
    }

    private function saveMembers(): void
    {
        foreach ($this->members as $space => $members) {
            foreach ($members as $user => $since) {
                Yii::$app->db->createCommand()->update('space_membership', ['created_at' => date('Y-m-d H:i:s', $since)],
                    ['space_id' => $space, 'user_id' => $user])->execute();
            }
        }
        Space::updateAll(['status' => Space::STATUS_ARCHIVED], ['name' => 'Archive 2024']);
    }

    /**
     * Private messages, reports and friendships, when their modules are enabled.
     */
    private function interactions(array $posts): void
    {
        $db = Yii::$app->db;
        Yii::$app->getModule('friendship')->settings->set('enable', 1);
        for ($i = 0; $i < 70; $i++) {
            $at = $this->moment(1.2);
            $two = $this->two($at);
            if ($two !== null && !(new \yii\db\Query())->from('user_friendship')->where(['user_id' => $two[0], 'friend_user_id' => $two[1]])->exists()) {
                $accepted = min(time() - 60, $at + mt_rand(600, 3 * 86400));
                $db->createCommand()->insert('user_friendship', ['user_id' => $two[0], 'friend_user_id' => $two[1], 'created_at' => date('Y-m-d H:i:s', $at)])->execute();
                $db->createCommand()->insert('user_friendship', ['user_id' => $two[1], 'friend_user_id' => $two[0], 'created_at' => date('Y-m-d H:i:s', $accepted)])->execute();
            }
        }
        if (Yii::$app->hasModule('mail')) {
            for ($i = 0; $i < 480; $i++) {
                $at = $this->moment(1.2);
                $two = $this->two($at);
                if ($two === null) {
                    continue;
                }
                $date = date('Y-m-d H:i:s', $at);
                $db->createCommand()->insert('message', ['title' => 'Demo conversation ' . $i, 'created_at' => $date, 'created_by' => $two[0], 'updated_at' => $date, 'updated_by' => $two[0]])->execute();
                $id = (int)$db->getLastInsertID();
                foreach ($two as $k => $user) {
                    $db->createCommand()->insert('user_message', ['message_id' => $id, 'user_id' => $user, 'is_originator' => $k === 0 ? 1 : null, 'last_viewed' => $date, 'created_at' => $date])->execute();
                }
                for ($k = mt_rand(1, 8), $n = 0; $n < $k && $at < time() - 60; $n++, $at += mt_rand(60, 5 * 3600)) {
                    $sender = $two[$n % 2];
                    $db->createCommand()->insert('message_entry', ['message_id' => $id, 'user_id' => $sender, 'content' => 'Demo message', 'created_at' => date('Y-m-d H:i:s', $at), 'created_by' => $sender])->execute();
                    $this->wrote[date('Y-m-d', $at)][$sender] = true;
                }
            }
        }
        if (Yii::$app->hasModule('reportcontent')) {
            // Handled reports are deleted: only recent ones are still there.
            $recent = array_values(array_filter($posts, static fn(array $post) => $post['at'] > time() - 150 * 86400));
            for ($i = 0; $i < 14; $i++) {
                $post = $recent[mt_rand(0, count($recent) - 1)];
                $db->createCommand()->insert('report_content', ['content_id' => $post['content'], 'reason' => [1, 2, 3, 4][$this->weighted([3, 3, 5, 1])],
                    'created_at' => date('Y-m-d H:i:s', min(time() - 60, $post['at'] + mt_rand(600, 86400))), 'created_by' => 1])->execute();
            }
        }
    }

    /**
     * The days of recording: who was active on each day (who wrote always
     * was), and the samples of the users online among them.
     */
    private function recording(): void
    {
        $last = [];
        $samples = [];
        for ($d = self::RECORDED; $d >= 0; $d--) {
            $day = $this->day($d);
            $start = strtotime($day);
            $weekend = (int)date('N', $start) > 5;
            $active = array_keys(array_intersect_key($this->wrote[$day] ?? [], $this->people));
            foreach ($this->people as $person) {
                // Some of who left has a look after a couple of months.
                $back = $person['left'] < $start && $start - $person['left'] > 45 * 86400 && $person['id'] % 3 === 0 && mt_rand(0, 99) < 3;
                if ($person['joined'] < $start + 86400 && ($back
                    || ($person['left'] > $start && mt_rand(0, 99) < $person['active'] * ($weekend ? 0.45 : 1)))) {
                    $active[] = $person['id'];
                }
            }
            $active = array_unique($active);
            foreach ($active as $user) {
                (new ActiveDay(['day' => $day, 'user_id' => $user]))->save(false);
                $last[$user] = min(time() - 60, $start + 8 * 3600 + mt_rand(0, 12 * 3600));
            }
            // Never more online than active on the day.
            $peak = max(1, (int)round(count($active) * 0.6));
            for ($t = $start; $t < $start + 86400 && $t < time(); $t += 600) {
                $curve = self::HOURS[(int)date('G', $t)] / 15;
                $online = min(count($active), (int)round($peak * $curve + mt_rand(0, 2) * ($curve > 0.2 ? 1 : 0)));
                $now = (int)round($online * (0.25 + mt_rand(0, 25) / 100));
                $guests = (int)round(4 * $curve + mt_rand(0, 3));
                $samples[] = [date('Y-m-d H:i:s', $t), $online + mt_rand(0, 2) + $guests, $online, $now, $guests];
            }
        }
        // The cron job of the container may have counted while the data was made.
        Sample::deleteAll();
        foreach (array_chunk($samples, 500) as $chunk) {
            Yii::$app->db->createCommand()->batchInsert(Sample::tableName(), ['sampled_at', 'sessions', 'users', 'active_users', 'guests'], $chunk)->execute();
        }
        // Last sign-in: the last active day, or when they left.
        foreach ($this->people as $id => $person) {
            $at = $last[$id] ?? max($person['joined'], min($person['left'], strtotime($this->day(self::RECORDED + 5))));
            User::updateAll(['last_login' => date('Y-m-d H:i:s', $at)], ['id' => $id]);
        }
    }

    /**
     * The states nobody can rebuild (status, language, time zone, reports
     * open), as the daily runs of the recorded days would have seen them:
     * the ones of today, of what already existed on the day.
     */
    private function states(): void
    {
        $rows = static fn(string $table) => (new \yii\db\Query())->from($table)->all();
        $users = $rows('user');
        $spaces = $rows('space');
        $reports = Yii::$app->hasModule('reportcontent') ? $rows('report_content') : null;
        // The totals too: a daily run writes all of them, the rebuild only the changes.
        $totals = (new \yii\db\Query())->from(DailyValue::tableName())->orderBy(['day' => SORT_ASC])
            ->where(['metric' => [Metrics::USERS_TOTAL, Metrics::SPACES_TOTAL, Metrics::CONTENT_TOTAL, Metrics::COMMENTS_TOTAL, Metrics::LIKES_TOTAL, Metrics::FILES_COUNT, Metrics::FILES_SIZE]])->all();
        for ($d = self::RECORDED; $d > 0; $d--) {
            $day = $this->day($d);
            $there = static fn(array $row) => substr((string)$row['created_at'], 0, 10) <= $day;
            $values = [
                Metrics::USERS_STATUS => array_fill_keys(Metrics::USER_STATUSES, 0),
                Metrics::USERS_NEVER_LOGGED_IN => ['' => 0],
                Metrics::SPACES_STATUS => array_fill_keys(Metrics::SPACE_STATUSES, 0),
                Metrics::SPACES_VISIBILITY => array_fill_keys(Metrics::SPACE_VISIBILITIES, 0),
            ];
            foreach ($totals as $total) {
                if ($total['day'] <= $day) {
                    $values[$total['metric']][$total['dimension']] = (int)$total['value'];
                }
            }
            foreach (array_filter($users, $there) as $user) {
                $values[Metrics::USERS_STATUS][Metrics::USER_STATUSES[$user['status']]]++;
                if ((int)$user['status'] !== User::STATUS_ENABLED) {
                    continue;
                }
                $values[Metrics::USERS_NEVER_LOGGED_IN][''] += $user['last_login'] === null ? 1 : 0;
                foreach (['language' => Metrics::USERS_LANGUAGE, 'time_zone' => Metrics::USERS_TIMEZONE] as $column => $metric) {
                    $key = (string)$user[$column] === '' ? 'default' : $user[$column];
                    $values[$metric][$key] = ($values[$metric][$key] ?? 0) + 1;
                }
            }
            foreach (array_filter($spaces, $there) as $space) {
                $values[Metrics::SPACES_STATUS][Metrics::SPACE_STATUSES[$space['status']]]++;
                $values[Metrics::SPACES_VISIBILITY][Metrics::SPACE_VISIBILITIES[$space['visibility']]]++;
            }
            if ($reports !== null) {
                $values[Metrics::REPORTS_OPEN][''] = count(array_filter($reports, $there));
            }
            DailyStore::put($day, $values);
        }
        // Recorded day by day, not rebuilt.
        DailyValue::updateAll(['source' => DailyValue::SOURCE_MEASURED], ['>=', 'day', $this->day(self::RECORDED)]);
    }

    /**
     * Members of a space at a moment who had not left the community.
     *
     * @return int[]
     */
    private function present(int $space, int $at): array
    {
        return array_keys(array_filter($this->members[$space] ?? [], fn(int $since, int $user) => $since <= $at && $this->people[$user]['left'] > $at, ARRAY_FILTER_USE_BOTH));
    }

    /** @return int[]|null two different users registered at that moment */
    private function two(int $at): ?array
    {
        $here = array_keys(array_filter($this->people, static fn(array $one) => $one['joined'] <= $at && $one['left'] > $at));
        $a = $this->pick($here);
        $b = $this->pick(array_diff($here, [$a]));

        return $a === null || $b === null ? null : [$a, $b];
    }

    /** One of the users, who writes more more often. */
    private function pick(array $users): ?int
    {
        $users = array_values($users);

        return $users === [] ? null : $users[$this->weighted(array_map(fn(int $id) => $this->people[$id]['writes'], $users))];
    }

    private function day(int $ago): string
    {
        return date('Y-m-d', strtotime("-$ago days"));
    }

    /**
     * Languages and time zones of the demo users (the admin keeps its own).
     */
    private function profiles(array $users): void
    {
        $languages = ['' => 30, 'it' => 35, 'en-US' => 15, 'de' => 10, 'fr' => 6, 'es' => 4];
        $zones = ['' => 35, 'Europe/Rome' => 40, 'Europe/Berlin' => 10, 'Europe/London' => 6, 'Europe/Paris' => 5, 'America/New_York' => 4];
        foreach ($users as $user) {
            if ((int)$user->id === 1) {
                // The language of the screenshots.
                User::updateAll(['language' => 'en-US'], ['id' => 1]);
                continue;
            }
            User::updateAll([
                'language' => array_keys($languages)[$this->weighted(array_values($languages))],
                'time_zone' => array_keys($zones)[$this->weighted(array_values($zones))] ?: null,
            ], ['id' => $user->id]);
        }
    }

    /**
     * A device per active day: each user has a usual
     * device, some use a second one now and then.
     */
    private function devices(array $users): void
    {
        $agents = [
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0',
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_6) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:133.0) Gecko/20100101 Firefox/133.0',
            'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1',
            'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36',
            'Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/26.0 Chrome/122.0.0.0 Mobile Safari/537.36',
            'Mozilla/5.0 (iPad; CPU OS 17_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.6 Mobile/15E148 Safari/604.1',
            'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        ];
        $weights = [28, 10, 8, 6, 18, 12, 8, 6, 4];
        $devices = new Devices(Yii::$app->getModule('community-insights'));
        $usual = [];
        foreach ($users as $user) {
            $usual[$user->id] = [$this->weighted($weights), mt_rand(0, 99) < 40 ? $this->weighted($weights) : null];
        }
        $rows = ActiveDay::find()->asArray()->all();
        foreach ($rows as $row) {
            [$first, $second] = $usual[$row['user_id']] ?? [0, null];
            $at = strtotime($row['day'] . ' 10:00');
            // The app runs on phones and tablets (agents 4 to 7).
            $app = $first >= 4 && $first <= 7 && mt_rand(0, 99) < 40;
            $devices->record((int)$row['user_id'], $agents[$first], $app, $at);
            if ($second !== null && mt_rand(0, 99) < 35) {
                $devices->record((int)$row['user_id'], $agents[$second], false, $at);
            }
        }
    }

    /**
     * Sessions of users online now (some active in the last minutes) and
     * of guests, so that the figures of "now" match the history. They
     * expire like real ones.
     */
    private function currentSessions(): void
    {
        $timeout = 14400; // authTimeout of the development image
        // Some of the users active today.
        $today = ActiveDay::find()->select('user_id')->where(['day' => date('Y-m-d')])->andWhere(['>', 'user_id', 1])->limit(14)->column();
        foreach ($today as $i => $user) {
            $idle = $i < 5 ? mt_rand(0, 180) : mt_rand(600, 3600);
            Yii::$app->db->createCommand()->insert('user_http_session', [
                'id' => bin2hex(random_bytes(16)),
                'expire' => time() + $timeout - $idle,
                'user_id' => $user,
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
     * A moment of the two years, more often recent, on the days and at the
     * hours people write.
     */
    private function moment(float $growth): int
    {
        do {
            $day = strtotime($this->day((int)(self::DAYS * pow(mt_rand(0, 100000) / 100000, $growth))));
            $at = $day + $this->weighted(self::HOURS) * 3600 + mt_rand(0, 3599);
        } while ($at > time() - 60 || $at < time() - (self::DAYS - 1) * 86400 || ((int)date('N', $day) > 5 && mt_rand(0, 99) < 55));

        return $at;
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
