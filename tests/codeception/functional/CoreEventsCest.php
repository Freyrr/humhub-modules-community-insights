<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\functional;

use communityInsights\FunctionalTester;
use humhub\modules\communityInsights\models\DeviceDay;
use humhub\modules\communityInsights\services\Devices;
use humhub\modules\space\models\Space;
use PHPUnit\Framework\Assert;
use Yii;

/**
 * The three web events of config.php, through real requests of the core:
 * the admin menu, the menu of a space and the action of every controller.
 * An event that the core stops triggering fails nowhere else — the entry
 * disappears or the devices are no longer recorded — so this is the
 * regression test of a new HumHub release for them (tests/bin/run-humhub-
 * matrix.sh runs it on every version). The two events of the cron are in
 * unit/HumHubContractTest.
 */
class CoreEventsCest
{
    public function testTheAdminMenuHasTheEntry(FunctionalTester $I): void
    {
        $I->amAdmin();
        $I->amOnRoute('/admin/information');
        $I->seeElement('a[href*="r=community-insights%2Fadmin"]');
    }

    public function testTheMenuOfASpaceHasTheStatistics(FunctionalTester $I): void
    {
        // User1 is administrator of space 4.
        $I->amUser1();
        $I->amOnSpace(Space::findOne(4)->guid);
        $I->seeElement('a[href*="r=community-insights%2Fspace"]');
    }

    public function testARequestRecordsTheDevice(FunctionalTester $I): void
    {
        Yii::$app->getModule('community-insights')->settings->set(Devices::SETTING_ENABLED, '1');
        DeviceDay::deleteAll();
        try {
            $I->amUser1();
            $I->amOnRoute('/dashboard/dashboard');
            $I->seeResponseCodeIs(200);
            Assert::assertGreaterThan(0, (int)DeviceDay::find()->count(), 'EVENT_BEFORE_ACTION recorded no device.');
        } finally {
            Yii::$app->getModule('community-insights')->settings->delete(Devices::SETTING_ENABLED);
            DeviceDay::deleteAll();
        }
    }
}
