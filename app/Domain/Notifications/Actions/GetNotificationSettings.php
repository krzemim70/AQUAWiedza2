<?php

namespace App\Domain\Notifications\Actions;

use App\Domain\Notifications\Contracts\Preferences;
use App\Domain\Notifications\Data\NotificationSettingsView;
use App\Domain\Notifications\Topic;
use App\Models\User;

class GetNotificationSettings
{
    public function __construct(private Preferences $preferences) {}

    public function handle(User $user): NotificationSettingsView
    {
        $settings = $this->preferences->userSettings($user->id);
        $marketingConsent = $this->preferences->hasMarketingConsent($user->id);

        $categories = [];
        foreach (Topic::manageable() as $topic) {
            $categories[$topic->value] = [
                'topic' => $topic->value,
                'label' => $topic->label(),
                'description' => $topic->description(),
                'email' => $this->preferences->allowsEmail($user->id, $topic),
                'push' => $this->preferences->allowsPush($user->id, $topic),
                'transactional' => $topic->isTransactional(),
                'decided' => $this->preferences->hasEmailDecision($user->id, $topic),
                'requires_marketing_consent' => $topic->requiresMarketingConsent(),
                'marketing_consent_granted' => $topic->requiresMarketingConsent() && $marketingConsent,
            ];
        }

        return new NotificationSettingsView(
            categories: $categories,
            quietHoursEnabled: $settings['quiet_hours_enabled'],
            quietHoursStart: $settings['quiet_hours_start'],
            quietHoursEnd: $settings['quiet_hours_end'],
            timezone: (string) config('app.display_timezone', 'Europe/Warsaw'),
            dailyLimit: $settings['daily_limit'],
            maxDailyLimit: $settings['max_daily_limit'],
            defaultDailyLimit: $settings['default_daily_limit'],
        );
    }
}
