<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\functional;

use communityInsights\FunctionalTester;
use humhub\modules\communityInsights\models\DailyValue;
use humhub\modules\communityInsights\services\Metrics;
use Yii;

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
        $I->see('Online now');
        $I->see('1,234');
        foreach (['users' => 'Users by status', 'online' => 'Average users online by weekday and hour',
                     'engagement' => 'Cohorts by month of registration',
                     'content' => 'Content by type', 'interactions' => 'not recorded', 'files' => 'Files by type',
                     'spaces' => 'Spaces by visibility'] as $tab => $text) {
            $I->amOnRoute('/community-insights/admin', ['tab' => $tab, 'range' => '1y']);
            $I->see($text);
        }
        $I->amOnRoute('/community-insights/admin', ['tab' => 'files', 'range' => 'all']);
        $I->see('Since the start');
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
}
