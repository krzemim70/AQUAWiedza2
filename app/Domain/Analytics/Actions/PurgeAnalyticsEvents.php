<?php

namespace App\Domain\Analytics\Actions;

use App\Domain\Analytics\Models\AnalyticsEvent;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;

/** Usuwa zdarzenia telemetryczne starsze niż okres retencji z ustawień. */
class PurgeAnalyticsEvents
{
    public function __construct(private Settings $settings) {}

    public function handle(): int
    {
        $months = max(1, (int) $this->settings->get(SettingKey::AnalyticsRetentionMonths));
        $cutoff = now()->utc()->subMonthsNoOverflow($months);

        return (int) AnalyticsEvent::where('occurred_at', '<', $cutoff)->delete();
    }
}
