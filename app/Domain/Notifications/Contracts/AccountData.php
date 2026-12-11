<?php

namespace App\Domain\Notifications\Contracts;

use App\Domain\Notifications\Models\MobilePushDevice;
use App\Domain\Notifications\Models\NotificationUserSetting;
use App\Domain\Notifications\Models\PushSubscription;
use Illuminate\Support\Facades\DB;

class AccountData
{
    /** @return array<string, bool> */
    public function exportFor(int $userId): array
    {
        return DB::table('notification_preferences')->where('user_id', $userId)->orderBy('topic')
            ->pluck('email', 'topic')->map(fn ($email) => (bool) $email)->all();
    }

    /** @return array<string, bool> */
    public function pushPreferencesFor(int $userId): array
    {
        return DB::table('notification_preferences')->where('user_id', $userId)->orderBy('topic')
            ->pluck('push', 'topic')->map(fn ($push) => (bool) $push)->all();
    }

    /** @return array{quiet_hours_enabled: bool, quiet_hours_start: string|null, quiet_hours_end: string|null, daily_limit: int|null}|null */
    public function settingsFor(int $userId): ?array
    {
        $row = NotificationUserSetting::query()->find($userId);
        if ($row === null) {
            return null;
        }

        return [
            'quiet_hours_enabled' => (bool) $row->quiet_hours_enabled,
            'quiet_hours_start' => $row->quiet_hours_start,
            'quiet_hours_end' => $row->quiet_hours_end,
            'daily_limit' => $row->daily_limit,
        ];
    }

    /** @return list<array<string, mixed>> */
    public function pushSubscriptionsFor(int $userId): array
    {
        return array_values(PushSubscription::where('user_id', $userId)
            ->orderBy('id')
            ->get(['endpoint', 'content_encoding', 'last_used_at', 'created_at', 'updated_at'])
            ->toArray());
    }

    /** @return list<array<string, mixed>> */
    public function mobilePushDevicesFor(int $userId): array
    {
        return array_values(MobilePushDevice::where('user_id', $userId)
            ->orderBy('id')
            ->get(['platform', 'device_name', 'last_used_at', 'created_at', 'updated_at'])
            ->toArray());
    }

    /** Wywołać w transakcji usuwającej konto. */
    public function eraseFor(int $userId): void
    {
        MobilePushDevice::where('user_id', $userId)->delete();
        PushSubscription::where('user_id', $userId)->delete();
        DB::table('notification_dispatches')->where('user_id', $userId)->delete();
        DB::table('notification_preferences')->where('user_id', $userId)->delete();
        DB::table('notification_user_settings')->where('user_id', $userId)->delete();
        DB::table('notification_daily_counts')->where('user_id', $userId)->delete();
    }
}
