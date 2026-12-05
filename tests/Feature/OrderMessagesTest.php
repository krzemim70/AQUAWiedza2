<?php

use App\Domain\IdentityAccess\Actions\DeleteAccount;
use App\Domain\IdentityAccess\Actions\ExportAccount;
use App\Domain\Notifications\Actions\SaveNotificationPreference;
use App\Domain\Notifications\Contracts\Preferences;
use App\Domain\Notifications\Models\PushSubscription;
use App\Domain\Notifications\Topic;
use App\Domain\Notifications\WebPushChannel;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\MarkOrderMessagesRead;
use App\Domain\Shops\Actions\PseudonymizeOrders;
use App\Domain\Shops\Actions\SendOrderMessage;
use App\Domain\Shops\Data\OrderMessageData;
use App\Domain\Shops\Models\Checkout;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderMessage;
use App\Domain\Shops\Models\OrderMessageAuthor;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentMode;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Notifications\OrderMessageNotice;
use App\Domain\Shops\OrderMessages;
use App\Filament\Shop\Resources\Orders\OrderResource;
use App\Livewire\Shop\OrderMessagesThread;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function makeOrderForMessages(Shop $shop, Location $location, User $customer, OrderState $state = OrderState::Confirmed): Order
{
    $checkout = Checkout::create([
        'user_id' => $customer->id,
        'idempotency_key' => 'msg-test-'.Str::lower(Str::random(12)),
        'business_date' => now()->toDateString(),
        'orders_count' => 1,
        'submitted_at' => now(),
    ]);

    $finishedAt = $state->isFinal() ? now() : null;
    $pseudonymizeAt = $state->isFinal() ? now()->addDays(90) : null;

    $order = Order::create([
        'checkout_id' => $checkout->id,
        'shop_id' => $shop->id,
        'location_id' => $location->id,
        'user_id' => $customer->id,
        'state' => $state,
        'version' => 1,
        'total_grosze' => 4500,
        'payment_mode' => PaymentMode::AtPickup,
        'finished_at' => $finishedAt,
        'pseudonymize_at' => $pseudonymizeAt,
    ]);

    $order->contact()->create([
        'nick' => $customer->name,
        'email' => $customer->email,
        'phone' => '600100200',
    ]);

    return $order;
}

afterEach(function () {
    Carbon::setTestNow();
});

it('pozwala pisać wyłącznie klientowi zamówienia i członkom właściwego sklepu', function () {
    Notification::fake();

    [$shopA, $ownerA, $locationA] = openShop('5260250274', 'Sklep A');
    $staffA = staffOf($shopA, $ownerA);
    [$shopB, $ownerB] = openShop('7740001454', 'Sklep B');

    $customer = aquarist();
    $otherCustomer = aquarist();
    $admin = User::factory()->admin()->create();
    $order = makeOrderForMessages($shopA, $locationA, $customer);

    $send = app(SendOrderMessage::class);

    $msgFromCustomer = $send->handle($customer, $order, new OrderMessageData('Czy mogę odebrać jutro?'));
    $msgFromOwner = $send->handle($ownerA, $order, new OrderMessageData('Tak, zapraszamy od 10:00.'));
    $msgFromStaff = $send->handle($staffA, $order, new OrderMessageData('Ryby po aklimatyzacji gotowe w piątek.'));

    expect($msgFromCustomer->author_role)->toBe(OrderMessageAuthor::Customer);
    expect($msgFromOwner->author_role)->toBe(OrderMessageAuthor::Shop);
    expect($msgFromStaff->author_role)->toBe(OrderMessageAuthor::Shop);

    expect(fn () => $send->handle($otherCustomer, $order, new OrderMessageData('Podszywam się')))
        ->toThrow(AuthorizationException::class);

    expect(fn () => $send->handle($ownerB, $order, new OrderMessageData('Obcy sklep')))
        ->toThrow(AuthorizationException::class);

    expect(fn () => $send->handle($admin, $order, new OrderMessageData('Admin bez członkostwa')))
        ->toThrow(AuthorizationException::class);

    $this->actingAs($otherCustomer)
        ->post(route('orders.messages.store', $order->id), ['body' => 'Nieuprawniona'])
        ->assertNotFound();

    $this->actingAs($ownerB)
        ->post(route('orders.messages.store', $order->id), ['body' => 'Obcy sklep HTTP'])
        ->assertNotFound();
});

it('egzekwuje limit długości, limit wysyłki oraz okno czasowe po zakończeniu zamówienia', function () {
    Notification::fake();
    Carbon::setTestNow('2026-12-01 12:00:00');

    shopSetting(SettingKey::ShopOrderMessages, [
        'max_length' => 60,
        'after_finish_days' => 7,
        'rate_limit_max' => 2,
        'rate_limit_window_minutes' => 30,
        'notify_throttle_minutes' => 15,
    ]);

    [$shop, $owner, $location] = openShop();
    $customer = aquarist();
    $order = makeOrderForMessages($shop, $location, $customer, OrderState::PickedUp);
    $send = app(SendOrderMessage::class);

    expect(fn () => $send->handle($customer, $order, new OrderMessageData(str_repeat('a', 61))))
        ->toThrow(ValidationException::class);

    $send->handle($customer, $order, new OrderMessageData('Pierwsza wiadomość'));
    $send->handle($customer, $order, new OrderMessageData('Druga wiadomość'));

    expect(fn () => $send->handle($customer, $order, new OrderMessageData('Trzecia za szybko')))
        ->toThrow(ValidationException::class);

    Carbon::setTestNow('2026-12-01 12:31:00');
    $send->handle($customer, $order, new OrderMessageData('Po oknie limitu'));
    expect(OrderMessage::where('order_id', $order->id)->count())->toBe(3);

    // W 7. dniu nadal można pisać, po upływie 7 dni wątek jest tylko do odczytu.
    Carbon::setTestNow('2026-12-08 11:59:00');
    $send->handle($owner, $order, new OrderMessageData('Ostatnia odpowiedź sklepu w oknie'));

    Carbon::setTestNow('2026-12-08 12:01:00');
    expect(fn () => $send->handle($customer, $order, new OrderMessageData('Po terminie')))
        ->toThrow(AuthorizationException::class);
    expect(fn () => $send->handle($owner, $order, new OrderMessageData('Sklep po terminie')))
        ->toThrow(AuthorizationException::class);

    // Odczyt i oznaczenie jako przeczytane nadal działają w trybie tylko do odczytu.
    $this->actingAs($customer)
        ->get(route('orders.show', $order->id))
        ->assertOk()
        ->assertSee('Ostatnia odpowiedź sklepu w oknie')
        ->assertSee('wyłącznie do odczytu')
        ->assertDontSee('name="body"', false);
});

it('wysyła powiadomienia e-mail i push zgodnie z preferencjami, bez treści w temacie i ze zbiorczym throttlingiem', function () {
    Notification::fake();
    Carbon::setTestNow('2026-12-01 10:00:00');

    shopSetting(SettingKey::ShopOrderMessages, [
        'max_length' => 1000,
        'after_finish_days' => 14,
        'rate_limit_max' => 20,
        'rate_limit_window_minutes' => 60,
        'notify_throttle_minutes' => 15,
    ]);
    shopSetting(SettingKey::PushNotifications, [
        'enabled' => true,
        'reminder_hour' => 8,
        'low_stock_default' => false,
    ]);

    [$shop, $owner, $location] = openShop();
    $customer = aquarist();
    $order = makeOrderForMessages($shop, $location, $customer);

    PushSubscription::create([
        'user_id' => $customer->id,
        'endpoint' => 'https://push.example.test/sub-1',
        'endpoint_hash' => PushSubscription::hashEndpoint('https://push.example.test/sub-1'),
        'p256dh' => 'key-p256dh',
        'auth_token' => 'key-auth',
        'content_encoding' => 'aes128gcm',
    ]);

    // Klient włącza push i wyłącza e-mail dla wiadomości w zamówieniach przez endpoint preferencji.
    $this->actingAs($customer)
        ->post(route('account.order-messages-preferences'), [
            'order_messages_email' => '0',
            'order_messages_push' => '1',
        ])
        ->assertRedirect(route('account'));

    expect(app(Preferences::class)->allowsEmail($customer->id, Topic::OrderMessages))->toBeFalse();
    expect(app(Preferences::class)->allowsPush($customer->id, Topic::OrderMessages))->toBeTrue();

    $send = app(SendOrderMessage::class);
    $secretText = 'Tajna treść z numerem 999888777';

    // Klient pisze do sklepu: sklep ma domyślnie e-mail=tak, push=nie.
    $send->handle($customer, $order, new OrderMessageData($secretText));

    Notification::assertSentTo($owner, OrderMessageNotice::class, function (OrderMessageNotice $notice, array $channels) use ($owner, $secretText): bool {
        $mail = $notice->toMail($owner);

        return $channels === ['mail']
            && ! str_contains((string) $mail->subject, $secretText)
            && ! str_contains(implode(' ', $mail->introLines), $secretText);
    });

    // Druga wiadomość klienta po 5 minutach jest wstrzymana przez throttling wątku.
    Carbon::setTestNow('2026-12-01 10:05:00');
    $send->handle($customer, $order, new OrderMessageData('Jeszcze jedno pytanie'));
    Notification::assertSentToTimes($owner, OrderMessageNotice::class, 1);

    // Po 15 minutach kolejna wiadomość uruchamia kolejne powiadomienie.
    Carbon::setTestNow('2026-12-01 10:15:00');
    $send->handle($customer, $order, new OrderMessageData('Dopisuję po 15 minutach'));
    Notification::assertSentToTimes($owner, OrderMessageNotice::class, 2);

    // Sklep odpowiada klientowi: klient dostaje wyłącznie push (e-mail wyłączony w preferencjach).
    $send->handle($owner, $order, new OrderMessageData('Gotowe do odbioru'));

    Notification::assertSentTo($customer, OrderMessageNotice::class, function (OrderMessageNotice $notice, array $channels) use ($customer): bool {
        $payload = $notice->toWebPush($customer);

        return $channels === [WebPushChannel::class]
            && $payload !== null
            && str_contains($payload->url, '/zamowienia/');
    });

    // Gdy klient wyłączy oba kanały, powiadomienie nie wychodzi.
    app(SaveNotificationPreference::class)->handle($customer, Topic::OrderMessages, email: false, push: false);
    Carbon::setTestNow('2026-12-01 10:35:00');
    $send->handle($owner, $order, new OrderMessageData('Kolejna odpowiedź bez powiadomień'));
    Notification::assertSentToTimes($customer, OrderMessageNotice::class, 1);
});

it('liczy nieprzeczytane wiadomości w nawigacji sklepu i klienta, escape-uje HTML i nie zamienia linków w klikalne', function () {
    Notification::fake();

    [$shop, $owner, $location] = openShop();
    $customer = aquarist();
    $order = makeOrderForMessages($shop, $location, $customer, OrderState::Confirmed);
    $send = app(SendOrderMessage::class);

    $unsafeBody = '<script>alert(1)</script> Sprawdź https://example.test/link';
    $send->handle($customer, $order, new OrderMessageData($unsafeBody));

    expect(app(OrderMessages::class)->unreadCountForShop($shop->id))->toBe(1);

    inShopPanel($shop, $owner);
    expect(OrderResource::getNavigationBadge())->toBe('1 wiad.');

    // Otwarcie wątku w panelu sklepu oznacza wiadomości klienta jako przeczytane i bezpiecznie wyświetla treść.
    Livewire::test(OrderMessagesThread::class, ['record' => $order])
        ->assertSee('Sprawdź https://example.test/link')
        ->assertDontSee('<script>alert(1)</script>', false)
        ->assertDontSee('<a href="https://example.test/link"', false)
        ->assertSeeHtml('aria-live="polite"')
        ->set('body', '<b>Odpowiedź</b> zobacz https://sklep.test/info')
        ->call('send')
        ->assertHasNoErrors()
        ->assertSee('Wiadomość została wysłana.');

    expect(app(OrderMessages::class)->unreadCountForShop($shop->id))->toBe(0);
    expect(OrderResource::getNavigationBadge())->toBeNull();
    expect(app(OrderMessages::class)->unreadCountForCustomer($customer->id))->toBe(1);

    // Klient widzi licznik w „Moje zamówienia” i w nagłówku; wejście na zamówienie zeruje licznik i ucieka HTML.
    $this->actingAs($customer)
        ->get(route('orders.index'))
        ->assertOk()
        ->assertSee('Nieprzeczytane wiadomości: 1')
        ->assertSee('1 nowe');

    $this->actingAs($customer)
        ->get(route('orders.show', $order->id))
        ->assertOk()
        ->assertSee('zobacz https://sklep.test/info')
        ->assertDontSee('<b>Odpowiedź</b>', false)
        ->assertDontSee('<a href="https://sklep.test/info"', false)
        ->assertSee('aria-live="polite"', false);

    expect(app(OrderMessages::class)->unreadCountForCustomer($customer->id))->toBe(0);
    expect(app(MarkOrderMessagesRead::class)->handle($customer, $order, OrderMessageAuthor::Customer))->toBe(0);
});

it('pseudonimizuje wiadomości z kontaktem zamówienia oraz obejmuje je w eksporcie i usunięciu konta', function () {
    Notification::fake();
    Carbon::setTestNow('2026-12-01 12:00:00');

    [$shop, $owner, $location] = openShop();
    $customer = aquarist();
    $order = makeOrderForMessages($shop, $location, $customer, OrderState::PickedUp);

    $send = app(SendOrderMessage::class);
    $customerMsg = $send->handle($customer, $order, new OrderMessageData('Odbiorę o 17:00'));
    $shopMsg = $send->handle($owner, $order, new OrderMessageData('Zapisane, czekamy'));

    // Eksport zawiera wiadomości zamówienia i wiadomości autora.
    $export = app(ExportAccount::class)->handle($customer);
    expect($export['orders'][0]['messages'])->toHaveCount(2);
    expect($export['orders'][0]['messages'][0]['body'])->toBe('Odbiorę o 17:00');
    expect($export['order_messages'])->toHaveCount(1);
    expect($export['order_messages'][0]['body'])->toBe('Odbiorę o 17:00');

    // Po 90 dniach pseudonimizacja czyści treść i author_id obu wiadomości.
    Carbon::setTestNow('2027-03-05 12:00:00');
    $processed = app(PseudonymizeOrders::class)->handle();
    expect($processed)->toBe(1);

    $customerMsg->refresh();
    $shopMsg->refresh();

    expect($customerMsg->body)->toBeNull();
    expect($customerMsg->author_id)->toBeNull();
    expect($customerMsg->pseudonymized_at)->not->toBeNull();
    expect($shopMsg->body)->toBeNull();
    expect($shopMsg->author_id)->toBeNull();
    expect($shopMsg->pseudonymized_at)->not->toBeNull();
    expect(app(OrderMessages::class)->unreadCountForShop($shop->id))->toBe(0);

    // Usunięcie konta klienta od razu pseudonimizuje wiadomości z jego otwartego zamówienia.
    Carbon::setTestNow('2026-12-01 12:00:00');
    $secondCustomer = aquarist();
    $openOrder = makeOrderForMessages($shop, $location, $secondCustomer, OrderState::Confirmed);
    $openMsg = $send->handle($secondCustomer, $openOrder, new OrderMessageData('Wiadomość przed usunięciem konta'));

    $deleted = app(DeleteAccount::class)->handle($secondCustomer, 'password');
    expect($deleted)->toBeTrue();

    $openMsg->refresh();
    expect($openMsg->body)->toBeNull();
    expect($openMsg->author_id)->toBeNull();
    expect($openMsg->pseudonymized_at)->not->toBeNull();
});
