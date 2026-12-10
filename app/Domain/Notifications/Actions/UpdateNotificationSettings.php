<?php

namespace App\Domain\Notifications\Actions;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Notifications\Contracts\Preferences;
use App\Domain\Notifications\Data\NotificationSettingsData;
use App\Domain\Notifications\Data\NotificationSettingsView;
use App\Domain\Notifications\Models\NotificationUserSetting;
use App\Domain\Notifications\Topic;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class UpdateNotificationSettings
{
    public function __construct(
        private Preferences $preferences,
        private SaveNotificationPreference $savePreference,
        private GetNotificationSettings $getSettings,
        private ResolveAccess $access,
    ) {}

    public function handle(User $actor, NotificationSettingsData $data): NotificationSettingsView
    {
        Gate::forUser($actor)->authorize('update', [NotificationUserSetting::class, $actor]);

        $policy = $this->preferences->policyConfig();
        $adminLimit = $policy['daily_limit'];
        $manageable = array_fill_keys(
            array_map(static fn (Topic $topic): string => $topic->value, Topic::manageable()),
            true,
        );

        /** @var array<string, list<string>> $errors */
        $errors = [];

        /** @var list<array{topic: Topic, email: bool|null, push: bool|null}> $categoryUpdates */
        $categoryUpdates = [];
        $canPush = $this->access->handle($actor, Feature::PushNotifications)->allowed;

        foreach ($data->categories as $code => $channels) {
            $topic = Topic::tryFrom($code);
            if ($topic === null || ! isset($manageable[$code])) {
                $errors["categories.{$code}"][] = 'Nieznana kategoria powiadomień.';

                continue;
            }

            $email = array_key_exists('email', $channels) ? $channels['email'] : null;
            $push = $canPush && array_key_exists('push', $channels) ? $channels['push'] : null;

            if ($topic->isTransactional() && $email === false) {
                $errors["categories.{$code}"][] = 'Powiadomienia o zamówieniach i dostawach są transakcyjne i nie można ich wyłączyć.';

                continue;
            }

            if ($topic->isTransactional()) {
                $email = null;
            }

            if ($email !== null || $push !== null) {
                $categoryUpdates[] = ['topic' => $topic, 'email' => $email, 'push' => $push];
            }
        }

        if ($data->hasQuietHoursStart && ($data->quietHoursStart === null || ! self::isValidHourMinute($data->quietHoursStart))) {
            $errors['quiet_hours_start'][] = 'Podaj godzinę początku ciszy nocnej w formacie GG:MM.';
        }

        if ($data->hasQuietHoursEnd && ($data->quietHoursEnd === null || ! self::isValidHourMinute($data->quietHoursEnd))) {
            $errors['quiet_hours_end'][] = 'Podaj godzinę końca ciszy nocnej w formacie GG:MM.';
        }

        if ($data->hasDailyLimit && $data->dailyLimit !== null) {
            if ($data->dailyLimit < 0 || $data->dailyLimit > $adminLimit) {
                $errors['daily_limit'][] = "Dzienny limit powiadomień musi mieścić się w przedziale od 0 do {$adminLimit}.";
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        DB::transaction(function () use ($actor, $data, $categoryUpdates, $policy): void {
            foreach ($categoryUpdates as $update) {
                $this->savePreference->handle(
                    $actor,
                    $update['topic'],
                    email: $update['email'],
                    push: $update['push'],
                    ip: $data->ip,
                );
            }

            if (
                $data->hasQuietHoursEnabled
                || $data->hasQuietHoursStart
                || $data->hasQuietHoursEnd
                || $data->hasDailyLimit
            ) {
                $existing = NotificationUserSetting::query()->find($actor->id);
                $values = [
                    'quiet_hours_enabled' => $data->hasQuietHoursEnabled
                        ? $data->quietHoursEnabled
                        : ($existing !== null ? (bool) $existing->quiet_hours_enabled : true),
                    'quiet_hours_start' => $data->hasQuietHoursStart
                        ? $data->quietHoursStart
                        : ($existing->quiet_hours_start ?? $policy['quiet_hours_start']),
                    'quiet_hours_end' => $data->hasQuietHoursEnd
                        ? $data->quietHoursEnd
                        : ($existing->quiet_hours_end ?? $policy['quiet_hours_end']),
                    'daily_limit' => $data->hasDailyLimit
                        ? $data->dailyLimit
                        : $existing?->daily_limit,
                ];

                NotificationUserSetting::query()->updateOrCreate(
                    ['user_id' => $actor->id],
                    $values,
                );
            }
        });

        return $this->getSettings->handle($actor);
    }

    private static function isValidHourMinute(string $value): bool
    {
        return preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])$/', trim($value)) === 1;
    }
}
