<?php

namespace App\Domain\Notifications\Data;

/**
 * Spójny widok preferencji powiadomień użytkownika dla ekranu `/moje-konto` i API v1.
 */
final readonly class NotificationSettingsView
{
    /**
     * @param  array<string, array{
     *     topic: string,
     *     label: string,
     *     description: string,
     *     email: bool,
     *     push: bool,
     *     transactional: bool,
     *     decided: bool,
     *     requires_marketing_consent: bool,
     *     marketing_consent_granted: bool,
     * }>  $categories
     */
    public function __construct(
        public array $categories,
        public bool $quietHoursEnabled,
        public string $quietHoursStart,
        public string $quietHoursEnd,
        public string $timezone,
        public int $dailyLimit,
        public int $maxDailyLimit,
        public int $defaultDailyLimit,
    ) {}

    /** @return array<string, mixed> */
    public function toApiArray(): array
    {
        $categories = [];
        foreach ($this->categories as $code => $item) {
            $entry = [
                'email' => $item['email'],
                'push' => $item['push'],
                'transactional' => $item['transactional'],
                'decided' => $item['decided'],
                'label' => $item['label'],
            ];

            if ($item['requires_marketing_consent']) {
                $entry['requires_marketing_consent'] = true;
                $entry['marketing_consent_granted'] = $item['marketing_consent_granted'];
            }

            $categories[$code] = $entry;
        }

        return [
            'categories' => $categories,
            'quiet_hours' => [
                'enabled' => $this->quietHoursEnabled,
                'start' => $this->quietHoursStart,
                'end' => $this->quietHoursEnd,
                'timezone' => $this->timezone,
            ],
            'daily_limit' => [
                'limit' => $this->dailyLimit,
                'max_limit' => $this->maxDailyLimit,
                'default_limit' => $this->defaultDailyLimit,
            ],
        ];
    }
}
