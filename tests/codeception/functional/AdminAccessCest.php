<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\functional;

use communityInsights\FunctionalTester;
use humhub\libs\BasePermission;
use humhub\modules\admin\permissions\ManageModules;
use humhub\modules\admin\permissions\ManageSpaces;
use humhub\modules\admin\permissions\SeeAdminInformation;
use humhub\modules\communityInsights\models\DailyValue;
use humhub\modules\communityInsights\services\Metrics;
use humhub\modules\space\models\Space;
use humhub\modules\user\components\PermissionManager;
use PHPUnit\Framework\Assert;
use Yii;
use yii\helpers\Url;

/**
 * The module page: tabs, settings, export and access.
 */
class AdminAccessCest
{
    public function testAdminSeesEveryTab(FunctionalTester $I): void
    {
        Yii::$app->db->createCommand()->upsert(DailyValue::tableName(), [
            'day' => date('Y-m-d'),
            'metric' => Metrics::USERS_TOTAL,
            'dimension' => '',
            'value' => 1234,
            'source' => DailyValue::SOURCE_MEASURED,
            'updated_at' => date('Y-m-d H:i:s'),
        ])->execute();
        $I->amAdmin();
        $I->amOnRoute('/admin/user');
        $I->see('Community Insights');

        $I->amOnRoute('/community-insights/admin');
        $I->see('Active now');
        $I->see('1,234');
        foreach (['users' => 'Users by status', 'groups' => 'Groups compared', 'online' => 'Average users online by weekday and hour',
                     'engagement' => 'Cohorts by month of registration',
                     'content' => 'Content without answers', 'interactions' => 'not recorded', 'files' => 'Files by type',
                     'spaces' => 'Spaces by visibility'] as $tab => $text) {
            $I->amOnRoute('/community-insights/admin', ['tab' => $tab, 'range' => '1y']);
            $I->see($text);
        }
        $I->amOnRoute('/community-insights/admin', ['tab' => 'files', 'range' => 'all']);
        $I->see('Since the start');
    }

    public function testAGroupCanBeChosen(FunctionalTester $I): void
    {
        $group = new \humhub\modules\user\models\Group(['name' => 'Readers <b>']);
        $group->save(false);
        \Yii::$app->db->createCommand()->update('user', ['status' => 1], ['id' => [1, 2, 3, 4, 5]])->execute();
        $I->amAdmin();
        foreach ([1, 2, 3, 4, 5] as $user) {
            // Fewer than five members are not shown.
            $I->amOnRoute('/community-insights/admin', ['tab' => 'groups', 'group' => $group->id]);
            $I->seeResponseCodeIs(200);
            $I->see('fewer than 5 members');
            $I->dontSee('Readers <b>');
            \Yii::$app->db->createCommand()->insert('group_user', ['user_id' => $user, 'group_id' => $group->id])->execute();
        }
        $I->amOnRoute('/community-insights/admin', ['tab' => 'groups', 'group' => $group->id, 'range' => '90d']);
        $I->see('Readers <b>', '#community-insights-group');
        $I->dontSee('fewer than 5 members: all');
        // The periods and the export keep the group.
        $I->seeElement('.ci-periods a[href*="group=' . $group->id . '"]');
        $I->seeElement('a[href*="export"][href*="group=' . $group->id . '"]');
        // Another tab knows no group.
        $I->dontSeeElement('#community-insights-tab-users[href*="group="]');
        $I->amOnRoute('/community-insights/admin', ['tab' => 'groups', 'group' => 'x']);
        $I->seeResponseCodeIs(200);
    }

    public function testAdminCanChangeTheSettings(FunctionalTester $I): void
    {
        $I->amAdmin();
        $I->amOnRoute('/community-insights/admin/settings');
        $I->see('Count the users online every');
        $I->see('Rebuild the history');
        $I->submitForm('#community-insights-settings', [
            'ConfigureForm[sampleInterval]' => '30',
            'ConfigureForm[activeMinutes]' => '5',
            'ConfigureForm[sampleRetentionDays]' => '60',
            'ConfigureForm[csvDelimiter]' => ';',
        ]);
        $I->seeElement('#configureform-sampleinterval option[value="30"][selected]');
    }

    public function testExportSendsTheFile(FunctionalTester $I): void
    {
        $I->amAdmin();
        $I->amOnRoute('/community-insights/admin/export', ['tab' => 'users', 'range' => '30d', 'format' => 'csv']);
        $I->seeResponseCodeIs(200);
        $I->see('Period start');
        $I->see('New users');
    }

    public function testUsersWithoutPermissionAreRefused(FunctionalTester $I): void
    {
        $I->amUser2();
        $I->amOnRoute('/community-insights/admin');
        $I->seeResponseCodeIs(403);
        $I->amOnRoute('/community-insights/admin/export', ['tab' => 'users']);
        $I->seeResponseCodeIs(403);
        $I->amOnRoute('/community-insights/admin/settings');
        $I->seeResponseCodeIs(403);
    }

    /**
     * A community manager: "See admin information" without "Manage modules"
     * sees the figures and cannot change the module.
     */
    public function testADelegatedUserCannotChangeTheModule(FunctionalTester $I): void
    {
        $settings = Yii::$app->getModule('community-insights')->settings;
        $settings->set('sampleInterval', 10);
        $settings->delete('backfillQueuedAt');
        $this->allow(SeeAdminInformation::class);
        $I->amUser2();

        $I->amOnRoute('/community-insights/admin');
        $I->seeResponseCodeIs(200);
        $I->see('Active now');
        $I->dontSeeElement('#community-insights-tab-settings');

        $I->amOnRoute('/community-insights/admin/settings');
        $I->seeResponseCodeIs(403);
        $I->amOnRoute('/community-insights/admin', ['tab' => 'settings']);
        $I->seeResponseCodeIs(403);
        $I->sendAjaxPostRequest(Url::to(['/community-insights/admin/settings']), ['ConfigureForm' => [
            'sampleInterval' => '60', 'activeMinutes' => '5', 'sampleRetentionDays' => '60', 'csvDelimiter' => ';', 'recordDevices' => '1',
        ]]);
        $I->seeResponseCodeIs(403);
        $I->sendAjaxPostRequest(Url::to(['/community-insights/admin/rebuild']));
        $I->seeResponseCodeIs(403);

        $settings = Yii::$app->getModule('community-insights')->settings;
        $settings->reload();
        Assert::assertSame(10, (int)$settings->get('sampleInterval'));
        Assert::assertNotSame('1', (string)$settings->get('recordDevices'));
        Assert::assertEmpty($settings->getUncached('backfillQueuedAt'));
    }

    public function testManageModulesAloneIsNotEnough(FunctionalTester $I): void
    {
        $this->allow(ManageModules::class);
        $I->amUser2();
        $I->amOnRoute('/community-insights/admin/settings');
        $I->seeResponseCodeIs(403);
    }

    public function testBothPermissionsOpenTheSettings(FunctionalTester $I): void
    {
        $this->allow(SeeAdminInformation::class);
        $this->allow(ManageModules::class);
        $I->amUser2();
        $I->amOnRoute('/community-insights/admin/settings');
        $I->seeResponseCodeIs(200);
        $I->see('Count the users online every');
    }

    public function testADelegatedUserDoesNotSeePrivateSpaces(FunctionalTester $I): void
    {
        $private = Space::findOne(['visibility' => Space::VISIBILITY_NONE]);
        Yii::$app->db->createCommand()->delete('space_membership', ['space_id' => $private->id, 'user_id' => 3])->execute();
        $this->allow(SeeAdminInformation::class);
        $I->amUser2();
        $I->amOnRoute('/community-insights/admin', ['tab' => 'spaces']);
        $I->seeResponseCodeIs(200);
        $I->see('Space 2', '#community-insights-table-spaces-activity');
        $I->dontSee($private->name, '#community-insights-table-spaces-activity');
        // Its statistics page answers as the space itself: not found.
        $I->amOnRoute('/community-insights/space/index', ['cguid' => $private->guid]);
        $I->seeResponseCodeIs(404);
    }

    public function testWhoManagesTheSpacesGetsNoLinkToTheOnesTheyCannotOpen(FunctionalTester $I): void
    {
        $private = Space::findOne(['visibility' => Space::VISIBILITY_NONE]);
        Yii::$app->db->createCommand()->delete('space_membership', ['space_id' => $private->id, 'user_id' => 3])->execute();
        $this->allow(SeeAdminInformation::class);
        $this->allow(ManageSpaces::class);
        $I->amUser2();
        $table = '#community-insights-table-spaces-activity';
        $I->amOnRoute('/community-insights/admin', ['tab' => 'spaces']);
        $I->see($private->name, $table);
        $I->dontSee($private->name, $table . ' a');
        $I->see('Space 2', $table . ' a');
        // The page the link would open.
        $I->amOnRoute('/community-insights/space/index', ['cguid' => $private->guid]);
        $I->seeResponseCodeIs(404);
    }

    public function testAMemberOfAPrivateSpaceGetsTheLink(FunctionalTester $I): void
    {
        $private = Space::findOne(['visibility' => Space::VISIBILITY_NONE]);
        $member = ['space_id' => $private->id, 'user_id' => 3];
        Yii::$app->db->createCommand()->delete('space_membership', $member)->execute();
        Yii::$app->db->createCommand()->insert('space_membership', $member + ['status' => 3, 'group_id' => 'member'])->execute();
        $this->allow(SeeAdminInformation::class);
        $I->amUser2();
        $table = '#community-insights-table-spaces-activity';
        $I->amOnRoute('/community-insights/admin', ['tab' => 'spaces']);
        $I->click($private->name, $table);
        $I->seeResponseCodeIs(200);
    }

    public function testAParameterSentAsAnArrayIsABadRequest(FunctionalTester $I): void
    {
        $I->amAdmin();
        foreach (['index' => ['tab', 'range', 'from', 'to', 'group'], 'export' => ['tab', 'range', 'format', 'group']] as $action => $names) {
            foreach ($names as $name) {
                $I->amOnRoute('/community-insights/admin/' . $action, [$name => ['x']]);
                $I->seeResponseCodeIs(400);
            }
        }
        foreach (['range', 'from', 'to'] as $name) {
            $I->amOnRoute('/community-insights/space/index', ['cguid' => Space::findOne(2)->guid, $name => ['x']]);
            $I->seeResponseCodeIs(400);
        }
    }

    public function testTheAdministratorSeesPrivateSpaces(FunctionalTester $I): void
    {
        $I->amAdmin();
        $I->amOnRoute('/community-insights/admin', ['tab' => 'spaces']);
        $I->see(Space::findOne(['visibility' => Space::VISIBILITY_NONE])->name, '#community-insights-table-spaces-activity a');
    }

    public function testACustomPeriod(FunctionalTester $I): void
    {
        $I->amAdmin();
        $I->amOnRoute('/community-insights/admin', ['tab' => 'content']);
        $I->submitForm('#community-insights-period-form', ['from' => '2020-02-01', 'to' => '2020-02-10']);
        $I->seeResponseCodeIs(200);
        $I->see('Feb 1, 2020 – Feb 10, 2020', '#community-insights-period');
        $I->see('Published at the end of the period');
        // The other tabs and the export keep it.
        $I->seeInSource('range=2020-02-01_2020-02-10');
        $I->click('#community-insights-tab-users');
        $I->see('Feb 1, 2020 – Feb 10, 2020', '#community-insights-period');

        foreach ([['from' => '2020-02-31', 'to' => '2020-03-10'], ['from' => '2020-02-01'], ['range' => '<b>x</b>']] as $wrong) {
            $I->amOnRoute('/community-insights/admin', $wrong);
            $I->seeResponseCodeIs(200);
            $I->see('The dates are not valid');
        }
        $I->amOnRoute('/community-insights/space/index', ['cguid' => Space::findOne(2)->guid, 'from' => '2020-02-01', 'to' => '2020-02-10']);
        $I->see('Feb 1, 2020 – Feb 10, 2020', '#community-insights-period');
    }

    /** Gives a permission to the group of User2 (Moderators). */
    private function allow(string $permission): void
    {
        (new PermissionManager())->setGroupState(3, $permission, BasePermission::STATE_ALLOW);
    }

    public function _after(FunctionalTester $I): void
    {
        foreach ([SeeAdminInformation::class, ManageModules::class] as $permission) {
            (new PermissionManager())->setGroupState(3, $permission, null);
        }
    }
}
