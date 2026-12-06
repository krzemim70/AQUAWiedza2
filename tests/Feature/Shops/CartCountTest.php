<?php

use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\ChangeCart;
use App\Domain\Shops\Actions\ListCart;

it('liczy sztuki w koszyku klienta i pokazuje licznik z odmianą w nagłówku', function () {
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);

    [$shop, $owner, $location] = openShop();
    [$firstId, $secondId] = faunaIds(2);
    $firstOffer = publishedOffer($owner, $shop, $location, $firstId, qty: 5);
    $secondOffer = publishedOffer($owner, $shop, $location, $secondId, qty: 5);

    $customer = aquarist();
    $other = aquarist();
    $listCart = app(ListCart::class);
    $changeCart = app(ChangeCart::class);

    expect($listCart->countFor($customer->id))->toBe(0);
    $this->actingAs($customer)->get(route('home'))->assertOk()->assertDontSee('w koszyku');

    $changeCart->handle($customer, $firstOffer->id, 1);
    expect($listCart->countFor($customer->id))->toBe(1);
    $this->actingAs($customer)->get(route('home'))->assertOk()->assertSee('aria-label="1 sztuka w koszyku"', false);

    $changeCart->handle($customer, $secondOffer->id, 2);
    $changeCart->handle($other, $firstOffer->id, 4);
    expect($listCart->countFor($customer->id))->toBe(3);
    $this->actingAs($customer)->get(route('home'))->assertOk()->assertSee('aria-label="3 sztuki w koszyku"', false);
});
