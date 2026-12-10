<?php

namespace App\Domain\Aquarium\Actions;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Contracts\LowStockNotifier;
use App\Domain\Aquarium\Models\Reminder;
use App\Domain\Aquarium\Models\ReminderOccurrence;
use App\Domain\Aquarium\Notifications\ReminderDueNotice;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Contracts\Accounts;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Notifications\Contracts\MobilePushDevices;
use App\Domain\Notifications\Contracts\Preferences;
use App\Domain\Notifications\Contracts\PushSubscriptions;
use App\Domain\Notifications\NotificationGate;
use App\Domain\Notifications\Topic;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Dzienna wysyłka powiadomień (e-mail i push) o przypomnieniach z terminem na dziś przez bramę NotificationGate
 * (idempotentnie przez `reminder_notices`) oraz wywołanie punktu rozszerzenia dla kończących się zapasów.
 */
class SendDueReminders
{
    public function __construct(
        private Settings $settings,
        private ResolveAccess $access,
        private Accounts $accounts,
        private Preferences $preferences,
        private PushSubscriptions $pushSubscriptions,
        private LowStockNotifier $lowStockNotifier,
        private ?NotificationGate $gate = null,
        private ?Access $aquariumAccess = null,
        private ?MobilePushDevices $mobilePushDevices = null,
    ) {}

    public function handle(?CarbonInterface $now = null): int
    {
        $config = (array) $this->settings->get(SettingKey::PushNotifications);
        $pushGlobalEnabled = (bool) ($config['enabled'] ?? false);
        $mobilePushConfig = (array) $this->settings->get(SettingKey::MobilePush);
        $mobilePushEnabled = (bool) ($mobilePushConfig['enabled'] ?? false);

        $moment = Carbon::instance($now ?? now());
        $local = $moment->copy()->timezone((string) config('app.display_timezone', 'Europe/Warsaw'));
        if ($local->hour < (int) ($config['reminder_hour'] ?? 8)) {
            return 0;
        }

        $today = $local->toDateString();
        $sentAt = $moment->copy()->utc();

        $occurrences = ReminderOccurrence::query()
            ->where('state', ReminderOccurrence::PENDING)
            ->whereDate('due_on', $today)
            ->whereDoesntHave('notice')
            ->whereHas('reminder', fn ($query) => $query->where('state', Reminder::ACTIVE))
            ->with('reminder.tank')
            ->orderBy('id')
            ->get();

        /** @var array<int, list<ReminderOccurrence>> $byUser */
        $byUser = [];
        foreach ($occurrences as $occurrence) {
            $tank = $occurrence->reminder->tank;
            if ($tank === null) {
                continue;
            }
            $byUser[$tank->user_id][] = $occurrence;
        }

        $gate = $this->gate ?? app(NotificationGate::class);
        $aquariumAccess = $this->aquariumAccess ?? app(Access::class);
        $sent = 0;

        if ($byUser !== []) {
            $userIds = array_keys($byUser);
            $subscribedIds = $pushGlobalEnabled
                ? array_flip($this->pushSubscriptions->userIdsWithSubscriptions($userIds))
                : [];
            $mobileDeviceIds = $mobilePushEnabled
                ? array_flip(($this->mobilePushDevices ?? app(MobilePushDevices::class))->userIdsWithDevices($userIds))
                : [];
            $users = $this->accounts->forIds($userIds);

            foreach ($byUser as $userId => $userOccurrences) {
                $user = $users->get($userId);
                if ($user === null || $user->isSuspended()) {
                    continue;
                }

                if (! $this->access->handle($user, Feature::Reminders)->allowed) {
                    continue;
                }

                $canEmail = $this->preferences->allowsEmail($user->id, Topic::Reminders);
                $hasPushTarget = isset($subscribedIds[$userId]) || isset($mobileDeviceIds[$userId]);
                $canPush = $hasPushTarget
                    && $this->access->handle($user, Feature::PushNotifications)->allowed
                    && $this->preferences->allowsPush($user->id, Topic::Reminders);

                if (! $canEmail && ! $canPush) {
                    continue;
                }

                if (! $gate->hasDailyQuota($user->id, $moment)) {
                    continue;
                }

                $eligibleOccurrences = array_values(array_filter(
                    $userOccurrences,
                    static fn (ReminderOccurrence $occurrence): bool => ! $aquariumAccess->isReminderReadOnly($user, $occurrence->reminder),
                ));

                if ($eligibleOccurrences === []) {
                    continue;
                }

                /** @var list<array{tank_id: int, tank_name: string, title: string}> $items */
                $items = DB::transaction(function () use ($eligibleOccurrences, $sentAt): array {
                    $claimed = [];
                    foreach ($eligibleOccurrences as $occurrence) {
                        $tank = $occurrence->reminder->tank;
                        if ($tank === null) {
                            continue;
                        }
                        $inserted = DB::table('reminder_notices')->insertOrIgnore([
                            'occurrence_id' => $occurrence->id,
                            'sent_at' => $sentAt,
                        ]);
                        if ($inserted === 1) {
                            $claimed[] = [
                                'tank_id' => $tank->id,
                                'tank_name' => $tank->name,
                                'title' => $occurrence->reminder->title(),
                            ];
                        }
                    }

                    return $claimed;
                });

                if ($items !== []) {
                    $result = $gate->send(
                        $user,
                        new ReminderDueNotice($items),
                        Topic::Reminders,
                        now: $moment,
                        allowPushOnly: $canPush,
                    );
                    if ($result->isDispatched()) {
                        $sent += count($items);
                    }
                }
            }
        }

        return $sent + $this->lowStockNotifier->handle($local);
    }
}
