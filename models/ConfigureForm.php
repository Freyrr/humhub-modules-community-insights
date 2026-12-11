<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\models;

use humhub\modules\communityInsights\Module;
use humhub\modules\communityInsights\services\Devices;
use Yii;
use yii\base\Model;

/**
 * Settings tab of the module page.
 */
class ConfigureForm extends Model
{
    public $sampleInterval;
    public $activeMinutes;
    public $sampleRetentionDays;
    public $csvDelimiter;
    public $recordDevices;

    private Module $module;

    public function __construct(Module $module, $config = [])
    {
        $this->module = $module;
        parent::__construct($config);
    }

    public function init()
    {
        parent::init();
        $this->sampleInterval = $this->module->getSampleInterval();
        $this->activeMinutes = $this->module->getActiveMinutes();
        $this->sampleRetentionDays = $this->module->getSampleRetentionDays();
        $this->csvDelimiter = $this->module->getCsvDelimiter();
        $this->recordDevices = (new Devices($this->module))->isEnabled() ? 1 : 0;
    }

    public function rules()
    {
        return [
            [['sampleInterval', 'activeMinutes', 'sampleRetentionDays', 'csvDelimiter'], 'required'],
            ['sampleInterval', 'in', 'range' => Module::SAMPLE_INTERVALS],
            ['sampleInterval', 'filter', 'filter' => 'intval'],
            ['activeMinutes', 'integer', 'min' => 1, 'max' => 60],
            ['sampleRetentionDays', 'integer', 'min' => Module::MIN_SAMPLE_RETENTION_DAYS, 'max' => Module::MAX_SAMPLE_RETENTION_DAYS],
            ['csvDelimiter', 'in', 'range' => Module::CSV_DELIMITERS],
            ['recordDevices', 'boolean'],
        ];
    }

    public function attributeLabels()
    {
        return [
            'sampleInterval' => Yii::t('CommunityInsightsModule.base', 'Count the users online every'),
            'activeMinutes' => Yii::t('CommunityInsightsModule.base', 'A user is active with a request in the last'),
            'sampleRetentionDays' => Yii::t('CommunityInsightsModule.base', 'Keep the samples of the users online for'),
            'csvDelimiter' => Yii::t('CommunityInsightsModule.base', 'Separator of the CSV export'),
            'recordDevices' => Yii::t('CommunityInsightsModule.base', 'Record the devices and browsers of the signed-in users'),
        ];
    }

    public function attributeHints()
    {
        return [
            'sampleInterval' => Yii::t('CommunityInsightsModule.base', 'The cron job of HumHub (php yii cron/run) must run every minute.'),
            'activeMinutes' => Yii::t('CommunityInsightsModule.base', '"Active now" counts the users who made a request in the minutes set here. "Online" counts the users whose session has not ended: they may have left up to {minutes} minutes ago. Both are counted at each sample. The active users per day, week and month do not depend on this setting.', [
                'minutes' => (int)round($this->module->getSessionTimeout() / 60),
            ]),
            'sampleRetentionDays' => Yii::t('CommunityInsightsModule.base', 'Used for the last 24 hours and the weekly pattern. The daily peak and average are kept for good.'),
            'csvDelimiter' => Yii::t('CommunityInsightsModule.base', 'Excel in Italian, German, French, Spanish and Portuguese opens CSV files separated by semicolons.'),
            'recordDevices' => Yii::t('CommunityInsightsModule.base', 'Once a day per user, only the kind of device, the browser and the system (no user agent, no IP address); kept for {days} days per user, then only as daily counts.', [
                'days' => $this->module->deviceDayRetentionDays,
            ]),
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function sampleIntervalOptions(): array
    {
        $options = [];
        foreach (Module::SAMPLE_INTERVALS as $minutes) {
            $options[$minutes] = Yii::t('CommunityInsightsModule.base', '{minutes} minutes', ['minutes' => $minutes]);
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    public static function csvDelimiterOptions(): array
    {
        return [
            ',' => Yii::t('CommunityInsightsModule.base', 'Comma (,)'),
            ';' => Yii::t('CommunityInsightsModule.base', 'Semicolon (;)'),
        ];
    }

    public function save(): bool
    {
        if (!$this->validate()) {
            return false;
        }
        $settings = $this->module->settings;
        $settings->set('sampleInterval', (int)$this->sampleInterval);
        $settings->set('activeMinutes', (int)$this->activeMinutes);
        $settings->set('sampleRetentionDays', (int)$this->sampleRetentionDays);
        $settings->set('csvDelimiter', $this->csvDelimiter);
        $settings->set(Devices::SETTING_ENABLED, $this->recordDevices ? 1 : 0);

        return true;
    }
}
