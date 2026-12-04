<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\unit;

use communityInsights\InsightsTestCase;
use humhub\modules\communityInsights\models\ConfigureForm;
use humhub\modules\communityInsights\Module;

class ConfigureFormTest extends InsightsTestCase
{
    public function testDefaults(): void
    {
        $form = new ConfigureForm($this->module());

        $this->assertSame(Module::DEFAULT_SAMPLE_INTERVAL, $form->sampleInterval);
        $this->assertSame(Module::DEFAULT_ACTIVE_MINUTES, $form->activeMinutes);
        $this->assertSame(Module::DEFAULT_SAMPLE_RETENTION_DAYS, $form->sampleRetentionDays);
        $this->assertSame(',', $form->csvDelimiter);
    }

    public function testValidation(): void
    {
        $form = new ConfigureForm($this->module());
        $form->sampleInterval = '7';
        $form->activeMinutes = 0;
        $form->sampleRetentionDays = 3;
        $form->csvDelimiter = '|';

        $this->assertFalse($form->save());
        $this->assertSame(['sampleInterval', 'activeMinutes', 'sampleRetentionDays', 'csvDelimiter'], array_keys($form->getErrors()));
    }

    public function testSave(): void
    {
        $form = new ConfigureForm($this->module());
        $form->load(['ConfigureForm' => ['sampleInterval' => '15', 'activeMinutes' => '10', 'sampleRetentionDays' => '180', 'csvDelimiter' => ';']]);

        $this->assertTrue($form->save());

        $this->assertSame(15, $this->module()->getSampleInterval());
        $this->assertSame(10, $this->module()->getActiveMinutes());
        $this->assertSame(180, $this->module()->getSampleRetentionDays());
        $this->assertSame(';', $this->module()->getCsvDelimiter());
    }

    public function testInvalidStoredValuesFallBackToTheDefaults(): void
    {
        $this->module()->settings->set('sampleInterval', 7);
        $this->module()->settings->set('sampleRetentionDays', 99999);
        $this->module()->settings->set('csvDelimiter', '|');

        $this->assertSame(Module::DEFAULT_SAMPLE_INTERVAL, $this->module()->getSampleInterval());
        $this->assertSame(Module::MAX_SAMPLE_RETENTION_DAYS, $this->module()->getSampleRetentionDays());
        $this->assertSame(',', $this->module()->getCsvDelimiter());
    }
}
