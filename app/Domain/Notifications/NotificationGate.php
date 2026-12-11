<?php

namespace App\Domain\Notifications;

use App\Domain\Notifications\Contracts\NotifiesOnSkip;
use App\Domain\Notifications\Contracts\Preferences;
use App\Domain\Notifications\Data\NotificationDispatchResult;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\Events\NotificationSkipped;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Jedna brama wysyłki powiadomień: sprawdza preferencje, zgodę, ciszę nocną (opóźnienie w kolejce),
 * dzienny limit powiadomień nietransakcyjnych (nadmiar jest pomijany) oraz idempotencję po kluczu zdarzenia.
 * Ponownie weryfikuje zgodę, preferencje i limit w zadaniu kolejki tuż przed faktycznym wysłaniem.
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
        ?string $idempotencyKey = null,
    ): NotificationDispatchResult {
        if ($user->isSuspended() && $topic !== Topic::AccountSecurity) {
            return NotificationDispatchResult::skipped('account_suspended');
        }

        $moment = CarbonImmutable::instance($now ?? now());
        $normalizedKey = self::normalizeIdempotencyKey($idempotencyKey);

        if (! $topic->isTransactional()) {
            $allowsEmail = $this->preferences->allowsEmail($user->id, $topic);
            $allowsPush = $allowPushOnly && $this->preferences->allowsPush($user->id, $topic);
            if (! $allowsEmail && ! $allowsPush) {
                return NotificationDispatchResult::skipped('preference_disabled');
            }
        }

        $instance = clone $notification;
        $plannedChannels = $this->resolvePlannedChannels($instance, $user);
        if ($plannedChannels === 0) {
            return NotificationDispatchResult::skipped('no_channel');
        }

        $delayUntil = $urgent ? null : $this->preferences->quietHoursEndFor($user->id, $moment);
        $effectiveAt = $delayUntil ?? $moment;
        $shouldCountLimit = ! $topic->isTransactional() && $countsTowardsDailyLimit;
        $localDate = $shouldCountLimit ? $this->localDateFor($effectiveAt) : null;
        $limit = $shouldCountLimit ? $this->preferences->effectiveDailyLimit($user->id) : 0;
        $notificationUuid = (string) Str::uuid();

        $claim = $this->claimDispatch(
            userId: $user->id,
            topic: $topic,
            notificationUuid: $notificationUuid,
            idempotencyKey: $normalizedKey,
            shouldCountLimit: $shouldCountLimit,
            localDate: $localDate,
            dailyLimit: $limit,
            plannedChannels: $plannedChannels,
            scheduledFor: $delayUntil,
        );

        if ($claim !== 'dispatch') {
            return NotificationDispatchResult::skipped($claim);
        }

        $this->dispatch($user, $instance, $notificationUuid, $delayUntil);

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

    /**
     * Ponowna weryfikacja w zadaniu kolejki tuż przed faktycznym wysłaniem kanałem (listener `NotificationSending`).
     * Zwraca `false`, aby zatrzymać wysyłkę; `true` albo `null` pozwala kontynuować.
     */
    public function beforeDeliver(NotificationSending $event): ?bool
    {
        if (! $event->notifiable instanceof User) {
            return null;
        }

        $notificationId = is_string($event->notification->id ?? null) ? trim($event->notification->id) : '';
        if ($notificationId === '') {
            return null;
        }

        $userId = $event->notifiable->id;
        $channel = $event->channel;
        $shouldNotifySkip = false;
        $freshUser = User::query()->find($userId);

        $allowed = DB::transaction(function () use (
            $notificationId,
            $userId,
            $channel,
            $freshUser,
            &$shouldNotifySkip,
        ): ?bool {
            $dispatch = DB::table('notification_dispatches')
                ->where('notification_id', $notificationId)
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->first();

            if ($dispatch === null) {
                return null;
            }

            $dispatchId = (int) $dispatch->id;
            $topic = Topic::tryFrom((string) $dispatch->topic);
            if ($topic === null) {
                return null;
            }

            $existingDelivery = DB::table('notification_deliveries')
                ->where('dispatch_id', $dispatchId)
                ->where('channel', $channel)
                ->first();
            if ($existingDelivery !== null && $existingDelivery->status === 'sent') {
                return false;
            }

            if ($freshUser === null || ($freshUser->isSuspended() && $topic !== Topic::AccountSecurity)) {
                $shouldNotifySkip = $this->recordChannelSkipped(
                    $dispatch,
                    $channel,
                    'account_suspended',
                    incrementSkippedCounter: false,
                );

                return false;
            }

            if (! $topic->isTransactional() && ! $this->channelAllowed($freshUser->id, $topic, $channel)) {
                $reason = $topic->requiresMarketingConsent() && ! $this->preferences->hasMarketingConsent($freshUser->id)
                    ? 'consent_withdrawn'
                    : 'preference_disabled';
                $shouldNotifySkip = $this->recordChannelSkipped(
                    $dispatch,
                    $channel,
                    $reason,
                    incrementSkippedCounter: false,
                );

                return false;
            }

            if ((bool) $dispatch->counts_towards_daily_limit) {
                $limit = $this->preferences->effectiveDailyLimit($freshUser->id);
                $deliveryDate = $this->localDateFor(CarbonImmutable::instance(now()));
                $quotaDate = is_string($dispatch->local_date) && $dispatch->local_date !== ''
                    ? $dispatch->local_date
                    : $deliveryDate;

                if ((bool) $dispatch->quota_consumed) {
                    if ($dispatch->status !== 'sent') {
                        if ($limit <= 0) {
                            $shouldNotifySkip = $this->recordChannelSkipped(
                                $dispatch,
                                $channel,
                                'daily_limit_reached',
                                incrementSkippedCounter: true,
                            );

                            return false;
                        }

                        if ($deliveryDate > $quotaDate) {
                            $this->releaseDailyQuotaInTransaction($userId, $quotaDate, incrementSkipped: false);
                            if (! $this->consumeDailyQuotaInTransaction($userId, $deliveryDate, $limit)) {
                                DB::table('notification_dispatches')
                                    ->where('id', $dispatchId)
                                    ->update(['quota_consumed' => false, 'updated_at' => now()]);
                                $dispatch->quota_consumed = false;
                                $shouldNotifySkip = $this->recordChannelSkipped(
                                    $dispatch,
                                    $channel,
                                    'daily_limit_reached',
                                    incrementSkippedCounter: false,
                                );

                                return false;
                            }

                            DB::table('notification_dispatches')
                                ->where('id', $dispatchId)
                                ->update(['local_date' => $deliveryDate, 'updated_at' => now()]);
                            $dispatch->local_date = $deliveryDate;
                        } else {
                            $sentCount = (int) (DB::table('notification_daily_counts')
                                ->where('user_id', $userId)
                                ->where('local_date', $quotaDate)
                                ->lockForUpdate()
                                ->value('sent_count') ?? 0);

                            if ($sentCount > $limit) {
                                $shouldNotifySkip = $this->recordChannelSkipped(
                                    $dispatch,
                                    $channel,
                                    'daily_limit_reached',
                                    incrementSkippedCounter: true,
                                );

                                return false;
                            }
                        }
                    }
                } else {
                    if (! $this->consumeDailyQuotaInTransaction($userId, $deliveryDate, $limit)) {
                        $shouldNotifySkip = $this->recordChannelSkipped(
                            $dispatch,
                            $channel,
                            'daily_limit_reached',
                            incrementSkippedCounter: false,
                        );

                        return false;
                    }

                    DB::table('notification_dispatches')
                        ->where('id', $dispatchId)
                        ->update([
                            'quota_consumed' => true,
                            'local_date' => $deliveryDate,
                            'updated_at' => now(),
                        ]);
                }
            }

            $this->upsertDelivery($dispatchId, $channel, 'sending', null, null);

            return true;
        }, 3);

        if ($shouldNotifySkip && $freshUser instanceof User && $event->notification instanceof NotifiesOnSkip) {
            $event->notification->handleGateSkipped($freshUser);
        }

        return $allowed;
    }

    /** Oznacza udane wysłanie kanału (listener `NotificationSent`). */
    public function afterDelivered(NotificationSent $event): void
    {
        if (! $event->notifiable instanceof User) {
            return;
        }

        $notificationId = is_string($event->notification->id ?? null) ? trim($event->notification->id) : '';
        if ($notificationId === '') {
            return;
        }

        $userId = $event->notifiable->id;
        $channel = $event->channel;

        DB::transaction(function () use ($notificationId, $userId, $channel): void {
            $dispatch = DB::table('notification_dispatches')
                ->where('notification_id', $notificationId)
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->first();

            if ($dispatch === null) {
                return;
            }

            $now = now();
            $this->upsertDelivery((int) $dispatch->id, $channel, 'sent', null, $now);

            DB::table('notification_dispatches')
                ->where('id', (int) $dispatch->id)
                ->update([
                    'status' => 'sent',
                    'skip_reason' => null,
                    'sent_at' => $dispatch->sent_at ?? $now,
                    'updated_at' => $now,
                ]);
        }, 3);
    }

    /** Rozlicza pominięcie kanału, w tym przez `Notification::shouldSend()` (listener `NotificationSkipped`). */
    public function afterSkipped(NotificationSkipped $event): void
    {
        if (! $event->notifiable instanceof User) {
            return;
        }

        $notificationId = is_string($event->notification->id ?? null) ? trim($event->notification->id) : '';
        if ($notificationId === '') {
            return;
        }

        $userId = $event->notifiable->id;
        $channel = $event->channel;
        $shouldNotifySkip = false;

        DB::transaction(function () use ($notificationId, $userId, $channel, &$shouldNotifySkip): void {
            $dispatch = DB::table('notification_dispatches')
                ->where('notification_id', $notificationId)
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->first();

            if ($dispatch === null) {
                return;
            }

            $existing = DB::table('notification_deliveries')
                ->where('dispatch_id', (int) $dispatch->id)
                ->where('channel', $channel)
                ->first();

            if ($existing !== null && ($existing->status === 'sent' || $existing->status === 'skipped')) {
                return;
            }

            $shouldNotifySkip = $this->recordChannelSkipped(
                $dispatch,
                $channel,
                'should_send_false',
                incrementSkippedCounter: false,
            );
        }, 3);

        if ($shouldNotifySkip && $event->notification instanceof NotifiesOnSkip) {
            $event->notification->handleGateSkipped($event->notifiable);
        }
    }

    /** Rozlicza błąd dostarczenia kanału bez trwałego blokowania idempotencji i limitu (listener `NotificationFailed`). */
    public function afterFailed(NotificationFailed $event): void
    {
        if (! $event->notifiable instanceof User) {
            return;
        }

        $notificationId = is_string($event->notification->id ?? null) ? trim($event->notification->id) : '';
        if ($notificationId === '') {
            return;
        }

        $userId = $event->notifiable->id;
        $channel = $event->channel;

        DB::transaction(function () use ($notificationId, $userId, $channel): void {
            $dispatch = DB::table('notification_dispatches')
                ->where('notification_id', $notificationId)
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->first();

            if ($dispatch === null) {
                return;
            }

            $dispatchId = (int) $dispatch->id;
            $this->upsertDelivery($dispatchId, $channel, 'failed', 'delivery_failed', null);

            $hasSentOrSending = DB::table('notification_deliveries')
                ->where('dispatch_id', $dispatchId)
                ->whereIn('status', ['sent', 'sending'])
                ->exists();

            if (! $hasSentOrSending) {
                if ((bool) $dispatch->quota_consumed && is_string($dispatch->local_date) && $dispatch->local_date !== '') {
                    $this->releaseDailyQuotaInTransaction($userId, $dispatch->local_date, incrementSkipped: false);
                }

                DB::table('notification_dispatches')
                    ->where('id', $dispatchId)
                    ->update([
                        'status' => 'failed',
                        'quota_consumed' => false,
                        'updated_at' => now(),
                    ]);
            }
        }, 3);
    }

    private function claimDispatch(
        int $userId,
        Topic $topic,
        string $notificationUuid,
        ?string $idempotencyKey,
        bool $shouldCountLimit,
        ?string $localDate,
        int $dailyLimit,
        int $plannedChannels,
        ?CarbonImmutable $scheduledFor,
    ): string {
        return DB::transaction(function () use (
            $userId,
            $topic,
            $notificationUuid,
            $idempotencyKey,
            $shouldCountLimit,
            $localDate,
            $dailyLimit,
            $plannedChannels,
            $scheduledFor,
        ): string {
            $now = now();

            if ($idempotencyKey !== null) {
                $inserted = DB::table('notification_dispatches')->insertOrIgnore([
                    'notification_id' => $notificationUuid,
                    'user_id' => $userId,
                    'topic' => $topic->value,
                    'idempotency_key' => $idempotencyKey,
                    'counts_towards_daily_limit' => $shouldCountLimit,
                    'quota_consumed' => false,
                    'local_date' => $localDate,
                    'planned_channels' => $plannedChannels,
                    'status' => 'pending_claim',
                    'skip_reason' => null,
                    'scheduled_for' => $scheduledFor,
                    'sent_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $row = DB::table('notification_dispatches')
                    ->where('user_id', $userId)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($row === null) {
                    return 'duplicate';
                }

                if ($inserted === 0 && in_array((string) $row->status, ['queued', 'sent', 'pending_claim'], true)) {
                    return 'duplicate';
                }

                $dispatchId = (int) $row->id;

                if ($shouldCountLimit && $localDate !== null && ! $this->consumeDailyQuotaInTransaction($userId, $localDate, $dailyLimit)) {
                    DB::table('notification_dispatches')
                        ->where('id', $dispatchId)
                        ->update([
                            'status' => 'skipped',
                            'skip_reason' => 'daily_limit_reached',
                            'quota_consumed' => false,
                            'updated_at' => $now,
                        ]);

                    return 'daily_limit_reached';
                }

                if ($inserted === 0) {
                    DB::table('notification_deliveries')->where('dispatch_id', $dispatchId)->delete();
                }

                DB::table('notification_dispatches')
                    ->where('id', $dispatchId)
                    ->update([
                        'notification_id' => $notificationUuid,
                        'topic' => $topic->value,
                        'counts_towards_daily_limit' => $shouldCountLimit,
                        'quota_consumed' => $shouldCountLimit,
                        'local_date' => $localDate,
                        'planned_channels' => $plannedChannels,
                        'status' => 'queued',
                        'skip_reason' => null,
                        'scheduled_for' => $scheduledFor,
                        'sent_at' => null,
                        'updated_at' => $now,
                    ]);

                return 'dispatch';
            }

            if ($shouldCountLimit && $localDate !== null && ! $this->consumeDailyQuotaInTransaction($userId, $localDate, $dailyLimit)) {
                return 'daily_limit_reached';
            }

            DB::table('notification_dispatches')->insert([
                'notification_id' => $notificationUuid,
                'user_id' => $userId,
                'topic' => $topic->value,
                'idempotency_key' => null,
                'counts_towards_daily_limit' => $shouldCountLimit,
                'quota_consumed' => $shouldCountLimit,
                'local_date' => $localDate,
                'planned_channels' => $plannedChannels,
                'status' => 'queued',
                'skip_reason' => null,
                'scheduled_for' => $scheduledFor,
                'sent_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return 'dispatch';
        }, 3);
    }

    private function dispatch(User $user, Notification $instance, string $notificationUuid, ?CarbonImmutable $delayUntil): void
    {
        $instance->id = $notificationUuid;
        if ($delayUntil !== null && method_exists($instance, 'delay')) {
            $instance->delay($delayUntil);
        }

        $user->notify($instance);
    }

    private function resolvePlannedChannels(Notification $notification, User $user): int
    {
        if (! method_exists($notification, 'via')) {
            return 1;
        }

        $raw = (array) $notification->via($user);
        $channels = array_values(array_filter(
            array_map(static fn (mixed $channel): string => is_string($channel) ? trim($channel) : '', $raw),
            static fn (string $channel): bool => $channel !== '',
        ));

        return count($channels);
    }

    private function channelAllowed(int $userId, Topic $topic, string $channel): bool
    {
        if ($channel === 'mail') {
            return $this->preferences->allowsEmail($userId, $topic);
        }

        if ($channel === WebPushChannel::class || $channel === ExpoPushChannel::class) {
            return $this->preferences->allowsPush($userId, $topic);
        }

        return $this->preferences->allowsEmail($userId, $topic)
            || $this->preferences->allowsPush($userId, $topic);
    }

    private function recordChannelSkipped(
        stdClass $dispatch,
        string $channel,
        string $reason,
        bool $incrementSkippedCounter,
    ): bool {
        $dispatchId = (int) $dispatch->id;
        $this->upsertDelivery($dispatchId, $channel, 'skipped', $reason, null);

        $deliveries = DB::table('notification_deliveries')
            ->where('dispatch_id', $dispatchId)
            ->get(['status']);

        $hasSentOrSending = $deliveries->contains(
            static fn (stdClass $row): bool => $row->status === 'sent' || $row->status === 'sending',
        );
        $planned = max(1, (int) $dispatch->planned_channels);

        if ($hasSentOrSending || $deliveries->count() < $planned) {
            return false;
        }

        $alreadySkipped = $dispatch->status === 'skipped';
        if ((bool) $dispatch->quota_consumed && is_string($dispatch->local_date) && $dispatch->local_date !== '') {
            $this->releaseDailyQuotaInTransaction(
                (int) $dispatch->user_id,
                $dispatch->local_date,
                incrementSkipped: $incrementSkippedCounter,
            );
        }

        DB::table('notification_dispatches')
            ->where('id', $dispatchId)
            ->update([
                'status' => 'skipped',
                'skip_reason' => $reason,
                'quota_consumed' => false,
                'updated_at' => now(),
            ]);

        return ! $alreadySkipped;
    }

    private function upsertDelivery(
        int $dispatchId,
        string $channel,
        string $status,
        ?string $skipReason,
        ?CarbonInterface $sentAt,
    ): void {
        $now = now();
        DB::table('notification_deliveries')->upsert([
            [
                'dispatch_id' => $dispatchId,
                'channel' => $channel,
                'status' => $status,
                'skip_reason' => $skipReason,
                'sent_at' => $sentAt,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ], ['dispatch_id', 'channel'], ['status', 'skip_reason', 'sent_at', 'updated_at']);
    }

    private function localDateFor(CarbonImmutable $moment): string
    {
        $timezone = (string) config('app.display_timezone', 'Europe/Warsaw');

        return $moment->setTimezone($timezone)->toDateString();
    }

    private function consumeDailyQuotaInTransaction(int $userId, string $localDate, int $limit): bool
    {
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
    }

    private function releaseDailyQuotaInTransaction(int $userId, string $localDate, bool $incrementSkipped): void
    {
        $row = DB::table('notification_daily_counts')
            ->where('user_id', $userId)
            ->where('local_date', $localDate)
            ->lockForUpdate()
            ->first();

        if ($row === null) {
            return;
        }

        $sent = max(0, (int) $row->sent_count - 1);
        $skipped = (int) $row->skipped_count + ($incrementSkipped ? 1 : 0);

        DB::table('notification_daily_counts')
            ->where('user_id', $userId)
            ->where('local_date', $localDate)
            ->update([
                'sent_count' => $sent,
                'skipped_count' => $skipped,
                'updated_at' => now(),
            ]);
    }

    private static function normalizeIdempotencyKey(?string $key): ?string
    {
        if ($key === null) {
            return null;
        }

        $trimmed = trim($key);
        if ($trimmed === '') {
            return null;
        }

        return strlen($trimmed) <= 128 ? $trimmed : hash('sha256', $trimmed);
    }
}
