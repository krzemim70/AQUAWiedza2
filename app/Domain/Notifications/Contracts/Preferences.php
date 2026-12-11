<?php

namespace App\Domain\Notifications\Contracts;

use App\Domain\IdentityAccess\Contracts\MarketingConsent;
use App\Domain\Notifications\Models\NotificationUserSetting;
use App\Domain\Notifications\Topic;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class Preferences
{
    public function __construct(
        private Settings $settings,
        private ?MarketingConsent $marketingConsent = null,
    ) {}

    public function allowsEmail(int $userId, Topic $topic): bool
    {
        if ($topic->isTransactional()) {
            return true;
        }

        if ($topic->requiresMarketingConsent()) {
            if (! $this->marketing()->isGranted($userId)) {
                return false;
            }

            $email = DB::table('notification_preferences')
                ->where('user_id', $userId)
                ->where('topic', $topic->value)
                ->value('email');

            return $email === null || (bool) $email;
        }

        $email = DB::table('notification_preferences')
            ->where('user_id', $userId)
            ->where('topic', $topic->value)
            ->value('email');

        if ($email === null) {
            return $topic->defaultEmail();
        }

        return (bool) $email;
    }

    public function allowsPush(int $userId, Topic $topic): bool
    {
        if ($topic->requiresMarketingConsent() && ! $this->marketing()->isGranted($userId)) {
            return false;
        }

        $push = DB::table('notification_preferences')
            ->where('user_id', $userId)
            ->where('topic', $topic->value)
            ->value('push');
        if ($push !== null) {
            return (bool) $push;
        }

        if ($topic === Topic::LowStock) {
            return (bool) (((array) $this->settings->get(SettingKey::PushNotifications))['low_stock_default'] ?? false);
        }

        return false;
    }

    public function hasEmailDecision(int $userId, Topic $topic): bool
    {
        if ($topic->isTransactional()) {
            return true;
        }

        return DB::table('notification_preferences')
            ->where('user_id', $userId)
            ->where('topic', $topic->value)
            ->whereNotNull('email_decided_at')
            ->exists();
    }

    public function hasMarketingConsent(int $userId): bool
    {
        return $this->marketing()->isGranted($userId);
    }

    /** @return array{quiet_hours_start: string, quiet_hours_end: string, daily_limit: int} */
    public function policyConfig(): array
    {
        /** @var array<string, mixed> $defaults */
        $defaults = (array) SettingKey::NotificationPolicy->default();
        /** @var array<string, mixed> $configured */
        $configured = (array) $this->settings->get(SettingKey::NotificationPolicy);

        $start = is_string($configured['quiet_hours_start'] ?? null)
            ? $configured['quiet_hours_start']
            : (string) ($defaults['quiet_hours_start'] ?? '22:00');
        $end = is_string($configured['quiet_hours_end'] ?? null)
            ? $configured['quiet_hours_end']
            : (string) ($defaults['quiet_hours_end'] ?? '08:00');
        $limit = max(1, (int) ($configured['daily_limit'] ?? $defaults['daily_limit'] ?? 3));

        return [
            'quiet_hours_start' => $start,
            'quiet_hours_end' => $end,
            'daily_limit' => $limit,
        ];
    }

    /**
     * @return array{
     *     quiet_hours_enabled: bool,
     *     quiet_hours_start: string,
     *     quiet_hours_end: string,
     *     daily_limit: int,
     *     max_daily_limit: int,
     *     default_daily_limit: int,
     * }
     */
    public function userSettings(int $userId): array
    {
        $policy = $this->policyConfig();
        $row = NotificationUserSetting::query()->find($userId);

        $enabled = $row !== null ? (bool) $row->quiet_hours_enabled : true;
        $start = ($row?->quiet_hours_start !== null && $row->quiet_hours_start !== '')
            ? $row->quiet_hours_start
            : $policy['quiet_hours_start'];
        $end = ($row?->quiet_hours_end !== null && $row->quiet_hours_end !== '')
            ? $row->quiet_hours_end
            : $policy['quiet_hours_end'];

        $adminLimit = $policy['daily_limit'];
        $effectiveLimit = $row?->daily_limit !== null
            ? max(0, min((int) $row->daily_limit, $adminLimit))
            : $adminLimit;

        return [
            'quiet_hours_enabled' => $enabled,
            'quiet_hours_start' => $start,
            'quiet_hours_end' => $end,
            'daily_limit' => $effectiveLimit,
            'max_daily_limit' => $adminLimit,
            'default_daily_limit' => $adminLimit,
        ];
    }

    public function effectiveDailyLimit(int $userId): int
    {
        return $this->userSettings($userId)['daily_limit'];
    }

    /**
     * Zwraca znacznik UTC końca ciszy nocnej, jeśli `$now` wypada w ciszy nocnej użytkownika; w przeciwnym razie `null`.
     */
    public function quietHoursEndFor(int $userId, CarbonInterface $now): ?CarbonImmutable
    {
        $userSettings = $this->userSettings($userId);
        if (! $userSettings['quiet_hours_enabled']) {
            return null;
        }

        $start = self::parseHourMinute($userSettings['quiet_hours_start']);
        $end = self::parseHourMinute($userSettings['quiet_hours_end']);
        if ($start === null || $end === null) {
            return null;
        }

        $startMinutes = $start[0] * 60 + $start[1];
        $endMinutes = $end[0] * 60 + $end[1];
        if ($startMinutes === $endMinutes) {
            return null;
        }

        $timezone = (string) config('app.display_timezone', 'Europe/Warsaw');
        $local = CarbonImmutable::instance($now)->setTimezone($timezone);
        $nowMinutes = $local->hour * 60 + $local->minute;

        if ($startMinutes > $endMinutes) {
            // Cisza przechodzi przez północ (np. 22:00 do 08:00).
            if ($nowMinutes >= $startMinutes) {
                return $local->addDay()->setTime($end[0], $end[1], 0)->utc();
            }

            if ($nowMinutes < $endMinutes) {
                return $local->setTime($end[0], $end[1], 0)->utc();
            }

            return null;
        }

        // Cisza w obrębie jednego dnia (np. 01:00 do 07:00).
        if ($nowMinutes >= $startMinutes && $nowMinutes < $endMinutes) {
            return $local->setTime($end[0], $end[1], 0)->utc();
        }

        return null;
    }

    /** @return array{0: int, 1: int}|null */
    private static function parseHourMinute(string $value): ?array
    {
        if (preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])$/', trim($value), $matches) !== 1) {
            return null;
        }

        return [(int) $matches[1], (int) $matches[2]];
    }

    private function marketing(): MarketingConsent
    {
        return $this->marketingConsent ?? app(MarketingConsent::class);
    }
}
