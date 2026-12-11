<?php

use App\Domain\IdentityAccess\Contracts\MarketingConsent;
use App\Domain\Notifications\Actions\SaveNotificationPreference;
use App\Domain\Notifications\Models\NotificationUserSetting;
use App\Domain\Notifications\NotificationGate;
use App\Domain\Notifications\Topic;
use App\Domain\Settings\SettingKey;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

afterEach(function (): void {
    Carbon::setTestNow();
});

function queuedTestNotice(string $subject = 'Test powiadomienia'): Notification
{
    return new class($subject) extends Notification implements ShouldQueue
    {
        use Queueable;

        public function __construct(public string $subject) {}

        /** @return list<string> */
        public function via(object $notifiable): array
        {
            return ['mail'];
        }

        public function toMail(object $notifiable): MailMessage
        {
            return (new MailMessage)
                ->subject($this->subject)
                ->line('Treść testowa powiadomienia.');
        }
    };
}

test('cofnięcie zgody marketingowej w kolejce zatrzymuje wysyłkę i zwalnia limit dzienny', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00', 'Europe/Warsaw')->utc());
    shopSetting(SettingKey::NotificationPolicy, [
        'quiet_hours_start' => '22:00',
        'quiet_hours_end' => '08:00',
        'daily_limit' => 2,
        'unsubscribe_link_days' => 60,
    ]);

    $user = aquarist();
    app(SaveNotificationPreference::class)->handle($user, Topic::Marketing, email: true);
    expect(app(MarketingConsent::class)->isGranted($user->id))->toBeTrue();

    $sentSubjects = [];
    Event::listen(MessageSent::class, static function (MessageSent $event) use (&$sentSubjects): void {
        $sentSubjects[] = (string) $event->message->getSubject();
    });

    Queue::fake();

    $gate = app(NotificationGate::class);
    $result = $gate->send(
        $user,
        queuedTestNotice('Kampania promocyjna'),
        Topic::Marketing,
        idempotencyKey: 'marketing:campaign-1',
    );
    expect($result->isDispatched())->toBeTrue();

    /** @var SendQueuedNotifications $job */
    $job = Queue::pushed(SendQueuedNotifications::class)->first();
    expect($job)->toBeInstanceOf(SendQueuedNotifications::class);

    // Użytkownik cofa zgodę marketingową zanim worker uruchomi zadanie z kolejki.
    app(MarketingConsent::class)->set($user, false);

    $job->handle(app(ChannelManager::class));

    expect($sentSubjects)->toBe([]);
    expect((int) DB::table('notification_daily_counts')->where('user_id', $user->id)->value('sent_count'))->toBe(0);
    expect(DB::table('notification_dispatches')
        ->where('user_id', $user->id)
        ->where('idempotency_key', 'marketing:campaign-1')
        ->value('status'))->toBe('skipped');
});

test('wyłączenie preferencji kategorii lub zmniejszenie dziennego limitu w kolejce zatrzymuje wysyłkę', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-10 11:00:00', 'Europe/Warsaw')->utc());
    shopSetting(SettingKey::NotificationPolicy, [
        'quiet_hours_start' => '22:00',
        'quiet_hours_end' => '08:00',
        'daily_limit' => 3,
        'unsubscribe_link_days' => 60,
    ]);

    $user = aquarist();
    app(SaveNotificationPreference::class)->handle($user, Topic::LowStock, email: true);

    $sentSubjects = [];
    Event::listen(MessageSent::class, static function (MessageSent $event) use (&$sentSubjects): void {
        $sentSubjects[] = (string) $event->message->getSubject();
    });

    Queue::fake();

    $gate = app(NotificationGate::class);
    $gate->send($user, queuedTestNotice('Alert 1'), Topic::LowStock, idempotencyKey: 'low:1');
    $gate->send($user, queuedTestNotice('Alert 2'), Topic::LowStock, idempotencyKey: 'low:2');

    $jobs = Queue::pushed(SendQueuedNotifications::class)->values();
    expect($jobs)->toHaveCount(2);

    // Obniżenie limitu dziennego do 1 przed wykonaniem drugiego zadania.
    NotificationUserSetting::updateOrCreate(
        ['user_id' => $user->id],
        ['quiet_hours_enabled' => true, 'quiet_hours_start' => '22:00', 'quiet_hours_end' => '08:00', 'daily_limit' => 1],
    );

    // Pierwsze zadanie ma już sent_count = 2 > limit = 1, więc jedno z nich zostanie odrzucone, a drugie (po zwolnieniu slotu) przejdzie.
    $jobs[0]->handle(app(ChannelManager::class));
    $jobs[1]->handle(app(ChannelManager::class));

    expect($sentSubjects)->toHaveCount(1);
    expect((int) DB::table('notification_daily_counts')->where('user_id', $user->id)->value('sent_count'))->toBe(1);

    // Kolejne zadanie po wyłączeniu preferencji kategorii nie wyjdzie.
    $gate->send($user, queuedTestNotice('Alert 3'), Topic::LowStock, idempotencyKey: 'low:3');
    // Limit = 1 już wykorzystany, więc od razu pominięty.
    expect($sentSubjects)->toHaveCount(1);

    // Podnosimy limit, kolejkujemy, potem wyłączamy preferencję w kolejce.
    NotificationUserSetting::where('user_id', $user->id)->update(['daily_limit' => 3]);
    $res = $gate->send($user, queuedTestNotice('Alert 4'), Topic::LowStock, idempotencyKey: 'low:4');
    expect($res->isDispatched())->toBeTrue();

    /** @var SendQueuedNotifications $fourthJob */
    $fourthJob = Queue::pushed(SendQueuedNotifications::class)->last();
    app(SaveNotificationPreference::class)->handle($user, Topic::LowStock, email: false);
    $fourthJob->handle(app(ChannelManager::class));

    expect($sentSubjects)->toHaveCount(1);
});

test('idempotencja po kluczu zdarzenia i powtórzeniu zadania kolejki nie wysyła duplikatów', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-10 13:00:00', 'Europe/Warsaw')->utc());
    $user = aquarist();
    app(SaveNotificationPreference::class)->handle($user, Topic::LowStock, email: true);

    $sentCount = 0;
    Event::listen(MessageSent::class, static function () use (&$sentCount): void {
        $sentCount++;
    });

    Queue::fake();
    $gate = app(NotificationGate::class);

    $first = $gate->send($user, queuedTestNotice('Jeden raz'), Topic::LowStock, idempotencyKey: 'event:unique-1');
    $second = $gate->send($user, queuedTestNotice('Jeden raz'), Topic::LowStock, idempotencyKey: 'event:unique-1');

    expect($first->isDispatched())->toBeTrue();
    expect($second->isSkipped())->toBeTrue();
    expect($second->reason)->toBe('duplicate');
    expect(Queue::pushed(SendQueuedNotifications::class))->toHaveCount(1);

    /** @var SendQueuedNotifications $job */
    $job = Queue::pushed(SendQueuedNotifications::class)->first();
    $job->handle(app(ChannelManager::class));
    // Powtórne uruchomienie tego samego zadania kolejki nie wysyła drugiej wiadomości.
    $job->handle(app(ChannelManager::class));

    expect($sentCount)->toBe(1);
    expect((int) DB::table('notification_daily_counts')->where('user_id', $user->id)->value('sent_count'))->toBe(1);
});

test('wielokrotne wysyłki respektują dzienny limit, ciszę nocną i zwalniają slot po błędzie dostarczenia', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-10 23:15:00', 'Europe/Warsaw')->utc());
    shopSetting(SettingKey::NotificationPolicy, [
        'quiet_hours_start' => '22:00',
        'quiet_hours_end' => '08:00',
        'daily_limit' => 2,
        'unsubscribe_link_days' => 60,
    ]);

    $user = aquarist();
    app(SaveNotificationPreference::class)->handle($user, Topic::LowStock, email: true);

    Queue::fake();
    $gate = app(NotificationGate::class);

    $results = [];
    for ($i = 1; $i <= 5; $i++) {
        $results[] = $gate->send(
            $user,
            queuedTestNotice("Równoległa {$i}"),
            Topic::LowStock,
            idempotencyKey: "parallel:{$i}",
        );
    }

    $dispatched = array_values(array_filter($results, static fn ($r): bool => $r->isDispatched()));
    $skipped = array_values(array_filter($results, static fn ($r): bool => $r->isSkipped()));

    expect($dispatched)->toHaveCount(2);
    expect($skipped)->toHaveCount(3);
    expect($dispatched[0]->isDelayed())->toBeTrue();
    expect($dispatched[0]->delayUntil?->setTimezone('Europe/Warsaw')->format('Y-m-d H:i'))->toBe('2026-12-11 08:00');
    expect($skipped[0]->reason)->toBe('daily_limit_reached');

    $daily = DB::table('notification_daily_counts')
        ->where('user_id', $user->id)
        ->where('local_date', '2026-12-11')
        ->first();
    expect((int) $daily->sent_count)->toBe(2);
    expect((int) $daily->skipped_count)->toBe(3);

    // Symulacja błędu dostarczenia dla pierwszego zakolejkowanego zadania zwalnia slot i pozwala na ponowienie po kluczu.
    /** @var SendQueuedNotifications $firstJob */
    $firstJob = Queue::pushed(SendQueuedNotifications::class)->first();
    $gate->afterFailed(new NotificationFailed($user, $firstJob->notification, 'mail', ['exception' => new RuntimeException('SMTP error')]));

    $dailyAfterFailure = DB::table('notification_daily_counts')
        ->where('user_id', $user->id)
        ->where('local_date', '2026-12-11')
        ->first();
    expect((int) $dailyAfterFailure->sent_count)->toBe(1);

    $retry = $gate->send(
        $user,
        queuedTestNotice('Ponowiona 1'),
        Topic::LowStock,
        idempotencyKey: 'parallel:1',
    );
    expect($retry->isDispatched())->toBeTrue();
});
