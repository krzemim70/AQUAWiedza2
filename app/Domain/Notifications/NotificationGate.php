<?php

namespace App\Domain\Notifications;

use App\Domain\Notifications\Contracts\Preferences;
use App\Domain\Notifications\Data\NotificationDispatchResult;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;

/**
 * Jedna brama wysyłki powiadomień: sprawdza preferencje, ciszę nocną (opóźnienie w kolejce)
 * oraz dzienny limit powiadomień nietransakcyjnych (nadmiar jest pomijany).
 */
class NotificationGate
{
    public function __construct(private Preferences $preferences) {}

    public function send(
        User $user,
        Notification $notification,
        Topic $topic,
        bool $urgent = false,
        ?CarbonInterface $now = null,
        bool $allowPushOnly = false,
        bool $countsTowardsDailyLimit = true,
    ): NotificationDispatchResult {
        if ($user->isSuspended() && $topic !== Topic::AccountSecurity) {
            return NotificationDispatchResult::skipped('account_suspended');
        }

        $moment = CarbonImmutable::instance($now ?? now());

        if ($topic->isTransactional()) {
            $delayUntil = $urgent ? null : $this->preferences->quietHoursEndFor($user->id, $moment);
            $this->dispatch($user, $notification, $delayUntil);

            return $delayUntil !== null
                ? NotificationDispatchResult::delayed($delayUntil)
                : NotificationDispatchResult::sent();
        }

        $allowsEmail = $this->preferences->allowsEmail($user->id, $topic);
        $allowsPush = $allowPushOnly && $this->preferences->allowsPush($user->id, $topic);
        if (! $allowsEmail && ! $allowsPush) {
            return NotificationDispatchResult::skipped('preference_disabled');
        }

        $delayUntil = $urgent ? null : $this->preferences->quietHoursEndFor($user->id, $moment);
        $effectiveAt = $delayUntil ?? $moment;

        if ($countsTowardsDailyLimit) {
            $localDate = $this->localDateFor($effectiveAt);
            $limit = $this->preferences->effectiveDailyLimit($user->id);

            if (! $this->consumeDailyQuota($user->id, $localDate, $limit)) {
                return NotificationDispatchResult::skipped('daily_limit_reached');
            }
        }

        $this->dispatch($user, $notification, $delayUntil);

        return $delayUntil !== null
            ? NotificationDispatchResult::delayed($delayUntil)
            : NotificationDispatchResult::sent();
    }

    /** Sprawdza (tylko do odczytu), czy użytkownik ma jeszcze wolny slot dziennego limitu w dniu planowanej wysyłki. */
    public function hasDailyQuota(int $userId, ?CarbonInterface $now = null): bool
    {
        $moment = CarbonImmutable::instance($now ?? now());
        $effectiveAt = $this->preferences->quietHoursEndFor($userId, $moment) ?? $moment;
        $limit = $this->preferences->effectiveDailyLimit($userId);
        if ($limit <= 0) {
            return false;
        }

        $sent = (int) (DB::table('notification_daily_counts')
            ->where('user_id', $userId)
            ->where('local_date', $this->localDateFor($effectiveAt))
            ->value('sent_count') ?? 0);

        return $sent < $limit;
    }

    private function dispatch(User $user, Notification $notification, ?CarbonImmutable $delayUntil): void
    {
        $instance = clone $notification;
        if ($delayUntil !== null && method_exists($instance, 'delay')) {
            $instance->delay($delayUntil);
        }

        $user->notify($instance);
    }

    private function localDateFor(CarbonImmutable $moment): string
    {
        $timezone = (string) config('app.display_timezone', 'Europe/Warsaw');

        return $moment->setTimezone($timezone)->toDateString();
    }

    private function consumeDailyQuota(int $userId, string $localDate, int $limit): bool
    {
        return DB::transaction(static function () use ($userId, $localDate, $limit): bool {
            $now = now();
            DB::table('notification_daily_counts')->insertOrIgnore([
                'user_id' => $userId,
                'local_date' => $localDate,
                'sent_count' => 0,
                'skipped_count' => 0,
                'updated_at' => $now,
            ]);

            $row = DB::table('notification_daily_counts')
                ->where('user_id', $userId)
                ->where('local_date', $localDate)
                ->lockForUpdate()
                ->first();

            $sent = $row !== null ? (int) $row->sent_count : 0;
            $skipped = $row !== null ? (int) $row->skipped_count : 0;
            if ($limit <= 0 || $sent >= $limit) {
                DB::table('notification_daily_counts')
                    ->where('user_id', $userId)
                    ->where('local_date', $localDate)
                    ->update([
                        'skipped_count' => $skipped + 1,
                        'updated_at' => $now,
                    ]);

                return false;
            }

            DB::table('notification_daily_counts')
                ->where('user_id', $userId)
                ->where('local_date', $localDate)
                ->update([
                    'sent_count' => $sent + 1,
                    'updated_at' => $now,
                ]);

            return true;
        }, 3);
    }
}
