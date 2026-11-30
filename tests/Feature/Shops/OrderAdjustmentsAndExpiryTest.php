<?php

use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\AcceptOrderAdjustment;
use App\Domain\Shops\Actions\AdvanceOrder;
use App\Domain\Shops\Actions\ApproveOrder;
use App\Domain\Shops\Actions\ChangeCart;
use App\Domain\Shops\Actions\CloseOrder;
use App\Domain\Shops\Actions\ExpireOverdueOrders;
use App\Domain\Shops\Actions\ProposeOrderAdjustment;
use App\Domain\Shops\Actions\PseudonymizeOrders;
use App\Domain\Shops\Actions\SubmitCart;
use App\Domain\Shops\EanNumber;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentMode;
use App\Domain\Shops\Models\Reservation;
use App\Domain\Shops\Models\StockMovement;
use App\Domain\Shops\Notifications\OrderNotice;
use App\Domain\Shops\Policies\ReviewPolicy;
use App\Filament\Shop\Resources\Orders\Pages\ListOrders;
use App\Filament\Shop\Resources\Orders\Pages\ViewOrder;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->freezeSecond();
    Notification::fake();
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 20]);
    shopSetting(SettingKey::ShopOrderDeadlines, ['decision_hours' => 6, 'customer_adjustment_hours' => 3, 'pickup_hours' => 8, 'payment_hours' => 24]);
    [$this->shop, $this->owner, $location] = openShop();
    [$first, $second] = faunaIds(2);
    $this->firstOffer = publishedOffer($this->owner, $this->shop, $location, $first, 20);
    $this->secondOffer = publishedOffer($this->owner, $this->shop, $location, $second, 20);
    $this->customer = aquarist();
});

function placeAdjustableOrder(User $customer, Offer $first, Offer $second, string $key = 'korekta-0001'): Order
{
    app(ChangeCart::class)->handle($customer, $first->id, 5);
    app(ChangeCart::class)->handle($customer, $second->id, 3);

    return app(SubmitCart::class)->handle($customer, $key, '600 100 200', livingNoticeAccepted: true)[0];
}

it('reserves just the proposed quantities and notifies the customer after commit', function () {
    $order = placeAdjustableOrder($this->customer, $this->firstOffer, $this->secondOffer);
    [$first, $second] = $order->items;
    $propose = app(ProposeOrderAdjustment::class);

    expect($order->decision_due_at->equalTo(now()->addHours(6)))->toBeTrue()
        ->and($order->items->pluck('qty_confirmed')->all())->toBe([null, null]);
    foreach ([
        [$first->id => 5, $second->id => 3],
        [$first->id => 0, $second->id => 0],
        [$first->id => 3],
        [$first->id => 3, $second->id + 1000 => 0],
        [$first->id => 3.5, $second->id => 0],
        [$first->id => 6, $second->id => 0],
        [$first->id => 3, $second->id => -1],
    ] as $invalid) {
        expect(fn () => $propose->handle($this->owner, $order, $invalid, 'Częściowa dostępność'))->toThrow(ValidationException::class);
    }

    $quantities = [$first->id => 3, $second->id => 0];
    expect(fn () => $propose->handle($this->owner, $order, $quantities, ' '))->toThrow(ValidationException::class)
        ->and($order->refresh()->state)->toBe(OrderState::New)
        ->and(Reservation::count())->toBe(0);
    DB::transaction(function () use ($order, $propose, $quantities) {
        $propose->handle($this->owner, $order, $quantities, '  Dostępne są trzy sztuki.  ');
        Notification::assertNotSentTo($this->customer, OrderNotice::class);
    });
    $order->refresh();

    expect($order)->state->toBe(OrderState::AwaitingCustomer)->ean13->toBeNull()->decided_at->toBeNull()
        ->decision_due_at->toBeNull()->total_grosze->toBe(8 * 1500)->adjustment_reason->toBe('Dostępne są trzy sztuki.')
        ->and($order->customer_due_at->equalTo(now()->addHours(3)))->toBeTrue()
        ->and($order->items->pluck('qty_confirmed')->all())->toBe([3, 0])
        ->and($this->firstOffer->refresh())->free_qty->toBe(17)->reserved_qty->toBe(3)
        ->and($this->secondOffer->refresh())->free_qty->toBe(20)->reserved_qty->toBe(0)
        ->and(Reservation::sole())->order_item_id->toBe($first->id)->qty->toBe(3)->state->toBe('held');

    expect($propose->handle($this->owner, $order, $quantities, 'Inny powód ponowienia')->version)->toBe($order->version)
        ->and($order->fresh()->adjustment_reason)->toBe('Dostępne są trzy sztuki.')
        ->and(StockMovement::where('kind', 'reserve')->count())->toBe(1);
    Notification::assertSentToTimes($this->customer, OrderNotice::class, 1);
    Notification::assertSentTo($this->customer, OrderNotice::class, fn (OrderNotice $notice) => $notice->kind === 'adjusted'
        && $notice->toMail($this->customer)->actionUrl === route('orders.show', $order)
        && str_contains(implode(' ', $notice->toMail($this->customer)->introLines), 'Termin akceptacji korekty'));
});

it('accepts the adjustment for the customer and assigns an EAN just once', function () {
    $order = placeAdjustableOrder($this->customer, $this->firstOffer, $this->secondOffer);
    [$first, $second] = $order->items;
    app(ProposeOrderAdjustment::class)->handle($this->owner, $order, [$first->id => 3, $second->id => 0], 'Częściowa dostępność');
    $accept = app(AcceptOrderAdjustment::class);

    expect(fn () => $accept->handle(aquarist(), $order))->toThrow(AuthorizationException::class);
    $accepted = $accept->handle($this->customer, $order);
    expect($accepted)->state->toBe(OrderState::Confirmed)->total_grosze->toBe(4500)->customer_due_at->toBeNull()
        ->decided_at->not->toBeNull()->ean13->toMatch('/^2\d{12}$/')
        ->and(EanNumber::checkDigit(substr($accepted->ean13, 0, 12)))->toBe((int) substr($accepted->ean13, 12))
        ->and($accept->handle($this->customer, $order)->ean13)->toBe($accepted->ean13)
        ->and($order->events()->count())->toBe(3)
        ->and(Reservation::sole()->state)->toBe('held');

    Notification::assertSentToTimes($this->owner, OrderNotice::class, 2);
    Notification::assertSentTo($this->owner, OrderNotice::class, fn (OrderNotice $notice) => $notice->kind === 'adjustment_accepted'
        && $notice->toMail($this->owner)->actionUrl === route('filament.shop.resources.zamowienia.view', ['tenant' => $this->shop->id, 'record' => $order->id])
        && ! str_contains(implode(' ', $notice->toMail($this->owner)->introLines), $this->customer->email));
    Notification::assertSentToTimes($this->customer, OrderNotice::class, 2);
    Notification::assertSentTo($this->customer, OrderNotice::class, fn (OrderNotice $notice) => $notice->kind === 'confirmed'
        && str_contains(implode(' ', $notice->toMail($this->customer)->introLines), 'przy odbiorze: 45,00 zł')
        && ! str_contains(implode(' ', $notice->toMail($this->customer)->introLines), 'przelew'));

    $late = placeAdjustableOrder($this->customer, $this->firstOffer, $this->secondOffer, 'korekta-0002');
    [$first, $second] = $late->items;
    app(ProposeOrderAdjustment::class)->handle($this->owner, $late, [$first->id => 3, $second->id => 0], 'Częściowa dostępność');
    $this->travel(3)->hours();
    expect(fn () => $accept->handle($this->customer, $late))->toThrow(ValidationException::class, 'Upłynął termin akceptacji korekty.')
        ->and($late->refresh()->state)->toBe(OrderState::AwaitingCustomer);
});

it('releases a refused adjustment only once and removes its reason during pseudonymisation', function () {
    $order = placeAdjustableOrder($this->customer, $this->firstOffer, $this->secondOffer);
    [$first, $second] = $order->items;
    app(ProposeOrderAdjustment::class)->handle($this->owner, $order, [$first->id => 3, $second->id => 0], 'Częściowa dostępność');

    $close = app(CloseOrder::class);
    $close->handle($this->customer, $order, 'Rezygnuję');
    $close->handle($this->owner, $order, 'Rezygnacja klienta');

    expect($order->refresh())->state->toBe(OrderState::Closed)->customer_due_at->toBeNull()->ean13->toBeNull()
        ->and($this->firstOffer->refresh())->free_qty->toBe(20)->reserved_qty->toBe(0)
        ->and(Reservation::sole()->state)->toBe('released')
        ->and(StockMovement::where('kind', 'release')->sole()->delta_free)->toBe(3)
        ->and($order->events()->count())->toBe(3);
    expect(app(PseudonymizeOrders::class)->handle($this->customer->id))->toBe(1)
        ->and($order->refresh()->adjustment_reason)->toBeNull();
});

it('expires three overdue states once and keeps future and prepaid orders', function () {
    [$new, $adjusted, $pickup, $online, $future] = array_map(
        fn (int $number) => placeAdjustableOrder($this->customer, $this->firstOffer, $this->secondOffer, "termin-000{$number}"),
        range(1, 5),
    );
    [$first, $second] = $adjusted->items;
    app(ProposeOrderAdjustment::class)->handle($this->owner, $adjusted, [$first->id => 3, $second->id => 0], 'Częściowa dostępność');
    app(ApproveOrder::class)->handle($this->owner, $pickup);
    $ready = app(AdvanceOrder::class)->handle($this->owner, $pickup, OrderState::Ready);
    expect($ready->pickup_due_at->equalTo(now()->addHours(8)))->toBeTrue();

    $online->forceFill(['payment_mode' => PaymentMode::Online])->save();
    app(ApproveOrder::class)->handle($this->owner, $online);
    foreach ([OrderState::Paid, OrderState::Preparing, OrderState::Ready] as $state) {
        app(AdvanceOrder::class)->handle($this->owner, $online, $state);
    }
    expect($online->refresh()->pickup_due_at)->toBeNull();

    $this->travel(8)->hours();
    $online->forceFill(['pickup_due_at' => now()->subHour()])->save();
    $future->forceFill(['decision_due_at' => now()->addHour()])->save();
    $expire = app(ExpireOverdueOrders::class);
    expect($expire->handle())->toBe(3)->and($expire->handle())->toBe(0);

    $reasons = [];
    foreach ([$new, $adjusted, $pickup] as $expired) {
        expect($expired->refresh())->state->toBe(OrderState::Closed)->decision_due_at->toBeNull()->customer_due_at->toBeNull()
            ->payment_due_at->toBeNull()->pickup_due_at->toBeNull();
        $event = $expired->events()->reorder('id', 'desc')->firstOrFail();
        expect($event)->actor_id->toBeNull()->reason->toStartWith('Upłynął termin');
        $reasons[] = $event->reason;
        Notification::assertSentTo($this->customer, OrderNotice::class, fn (OrderNotice $notice) => $notice->kind === 'expired' && $notice->order->id === $expired->id);
    }
    expect(array_unique($reasons))->toHaveCount(3)
        ->and($online->refresh()->state)->toBe(OrderState::Ready)
        ->and($future->refresh()->state)->toBe(OrderState::New)
        ->and($this->firstOffer->refresh())->free_qty->toBe(15)->reserved_qty->toBe(5)
        ->and($this->secondOffer->refresh())->free_qty->toBe(17)->reserved_qty->toBe(3)
        ->and(Reservation::where('state', 'released')->count())->toBe(3)
        ->and(Reservation::where('state', 'held')->count())->toBe(2)
        ->and(StockMovement::where('kind', 'release')->count())->toBe(3);
});

it('proposes quantities and issues an order through the shop panel with review eligibility', function () {
    $order = placeAdjustableOrder($this->customer, $this->firstOffer, $this->secondOffer);
    [$first, $second] = $order->items;
    inShopPanel($this->shop, $this->owner);

    Livewire::test(ListOrders::class)->assertTableActionVisible('proposeAdjustment', $order)
        ->assertTableActionHidden('confirmPayment', $order)
        ->callTableAction('proposeAdjustment', $order, data: ["qty_{$first->id}" => 3, "qty_{$second->id}" => 0, 'reason' => 'Częściowa dostępność'])
        ->assertHasNoTableActionErrors();
    expect($order->refresh()->state)->toBe(OrderState::AwaitingCustomer);
    Livewire::test(ViewOrder::class, ['record' => $order->id])->assertActionHidden('proposeAdjustment')
        ->assertSee('Potwierdzono')->assertSee('Częściowa dostępność')->assertSee('Termin akceptacji korekty');

    app(AcceptOrderAdjustment::class)->handle($this->customer, $order);
    Livewire::test(ViewOrder::class, ['record' => $order->id])->assertActionHidden('confirmPayment')
        ->assertActionVisible('startPreparation')->assertActionVisible('markReady')
        ->callAction('markReady')->assertHasNoActionErrors();
    expect($order->refresh()->state)->toBe(OrderState::Ready);

    Livewire::test(ViewOrder::class, ['record' => $order->id])->assertSee('Wydano i opłacono w sklepie')
        ->assertSee('Termin odbioru')->callAction('markPickedUp')->assertHasNoActionErrors();
    expect($order->refresh()->state)->toBe(OrderState::PickedUp)
        ->and(app(ReviewPolicy::class)->submit($this->customer, $order)->allowed())->toBeTrue();
});
