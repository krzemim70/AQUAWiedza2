<?php

use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\AcceptShopDpa;
use App\Domain\Shops\Actions\AdjustStockItem;
use App\Domain\Shops\Actions\AdvanceOrder;
use App\Domain\Shops\Actions\ApproveOrder;
use App\Domain\Shops\Actions\ChangeCart;
use App\Domain\Shops\Actions\CloseOrder;
use App\Domain\Shops\Actions\LinkOfferToStockItem;
use App\Domain\Shops\Actions\PreviewOfferImport;
use App\Domain\Shops\Actions\PublishOffer;
use App\Domain\Shops\Actions\SaveLocation;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Actions\SaveStockItem;
use App\Domain\Shops\Actions\SetAvailableQuantity;
use App\Domain\Shops\Actions\StartOfferImport;
use App\Domain\Shops\Actions\SubmitCart;
use App\Domain\Shops\Actions\UnlinkOfferFromStockItem;
use App\Domain\Shops\Contracts\MerchantVerification;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Contracts\ShopStock;
use App\Domain\Shops\Data\AdjustStockItemData;
use App\Domain\Shops\Data\LocationData;
use App\Domain\Shops\Data\OfferData;
use App\Domain\Shops\Data\StockItemData;
use App\Domain\Shops\EanNumber;
use App\Domain\Shops\InStockEligibility;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\StockMovement;
use App\Domain\Shops\Models\StockSource;
use App\Domain\Shops\Models\StockUnit;
use App\Domain\Shops\Models\VatRate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Carbon::setTestNow('2026-06-01 12:00:00');
    Storage::fake('local');
    app(ImportPackage::class)->handle(kbPackage());
});

afterEach(fn () => Carbon::setTestNow());

/** @param  list<int>  $verifiedShopIds */
function fakeMerchantVerification(array $verifiedShopIds): void
{
    $verifier = new class($verifiedShopIds) implements MerchantVerification
    {
        /** @param  list<int>  $verifiedShopIds */
        public function __construct(private array $verifiedShopIds) {}

        public function verifiedByShopIds(array $shopIds): array
        {
            $result = [];
            foreach ($shopIds as $id) {
                $result[(int) $id] = in_array((int) $id, $this->verifiedShopIds, true);
            }

            return $result;
        }
    };

    app()->instance(MerchantVerification::class, $verifier);
}

it('requires DPA and shop membership for backoffice writes, supports private items and syncs linked offers atomically', function () {
    [$shop, $owner, $location] = openShop();
    $staff = staffOf($shop, $owner);
    [, $outsider] = openShop('7740001454', 'Inny');
    $faunaId = faunaIds(1)[0];

    $saveItem = app(SaveStockItem::class);
    $adjustItem = app(AdjustStockItem::class);
    $linkOffer = app(LinkOfferToStockItem::class);
    $stockContract = app(ShopStock::class);

    $privateData = new StockItemData(
        locationId: $location->id,
        name: 'Korzeń Red Moor (na wagę)',
        unit: StockUnit::Kg,
        vatRate: VatRate::Rate23,
        retailPriceGrosze: 4500,
        lastCostNetGrosze: 2200,
        lastCostGrossGrosze: 2706,
        sellableQty: 12,
        quarantineQty: 0,
        minQty: 3,
        ean: '5901234567893',
        idempotencyKey: 'open-private-item-001',
    );

    expect(fn () => $saveItem->handle($owner, $shop, $privateData))->toThrow(AuthorizationException::class)
        ->and(fn () => $saveItem->handle($outsider, $shop, $privateData))->toThrow(AuthorizationException::class);

    app(AcceptShopDpa::class)->handle($owner, $shop);

    $private = $saveItem->handle($staff, $shop, $privateData);
    $privateRepeat = $saveItem->handle($staff, $shop, $privateData);

    expect($private->id)->toBe($privateRepeat->id)
        ->and($private->isPrivate())->toBeTrue()
        ->and($private->offer)->toBeNull()
        ->and($private->internal_ean13)->toBe(EanNumber::forStockItem($private->id))
        ->and(EanNumber::isStockItemEan((string) $private->internal_ean13))->toBeTrue()
        ->and(StockMovement::where('stock_item_id', $private->id)->count())->toBe(1)
        ->and(StockMovement::where('stock_item_id', $private->id)->sole()->offer_id)->toBeNull();

    $offer = draftOffer($owner, $shop, $location, $faunaId, qty: 2);
    expect(fn () => $linkOffer->handle($owner, $private, $offer))->toThrow(ValidationException::class);

    $catalogItem = $saveItem->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Neon Innesa M',
        area: Area::Fauna,
        legacyId: $faunaId,
        vatRate: VatRate::Rate8,
        retailPriceGrosze: 1500,
        sellableQty: 14,
        quarantineQty: 6,
        linkOfferId: $offer->id,
        idempotencyKey: 'open-catalog-item-001',
    ));

    $offer->refresh();
    expect($offer->stock_item_id)->toBe($catalogItem->id)
        ->and($offer->stock_source)->toBe(StockSource::Backoffice)
        ->and($offer->free_qty)->toBe(14)
        ->and($offer->stock_synced_at)->not->toBeNull();

    $versionBefore = $offer->version;
    Carbon::setTestNow('2026-06-01 12:10:00');

    $adjusted = $adjustItem->handle($staff, $catalogItem, new AdjustStockItemData(
        expectedVersion: $catalogItem->version,
        newSellableQty: 9,
        newQuarantineQty: 8,
        reason: 'Korekta po obchodzie',
        idempotencyKey: 'adjust-item-001',
    ));

    $adjustedRepeat = $adjustItem->handle($staff, $catalogItem, new AdjustStockItemData(
        expectedVersion: $catalogItem->version,
        newSellableQty: 9,
        newQuarantineQty: 8,
        reason: 'Korekta po obchodzie',
        idempotencyKey: 'adjust-item-001',
    ));

    $offer->refresh();
    expect($adjusted->version)->toBe($adjustedRepeat->version)
        ->and($adjusted->sellable_qty)->toBe(9)
        ->and($adjusted->quarantine_qty)->toBe(8)
        ->and($offer->free_qty)->toBe(9)
        ->and($offer->version)->toBe($versionBefore + 1)
        ->and($offer->stock_synced_at?->toDateTimeString())->toBe('2026-06-01 12:10:00')
        ->and(StockMovement::where('stock_item_id', $catalogItem->id)->where('kind', 'adjust')->count())->toBe(1);

    $latestMovement = StockMovement::where('stock_item_id', $catalogItem->id)->where('kind', 'adjust')->sole();
    expect($latestMovement->offer_id)->toBe($offer->id)
        ->and($latestMovement->delta_free)->toBe(-5)
        ->and($latestMovement->delta_quarantine)->toBe(2)
        ->and($latestMovement->free_after)->toBe(9)
        ->and($latestMovement->quarantine_after)->toBe(8);

    // Zmiana wyłącznie kwarantanny nie zmienia Offer.free_qty
    $offerVersionBeforeQuarantine = $offer->version;
    $adjustItem->handle($staff, $adjusted, new AdjustStockItemData(
        expectedVersion: $adjusted->version,
        newSellableQty: 9,
        newQuarantineQty: 4,
        reason: 'Aktualizacja kwarantanny',
    ));
    expect($offer->refresh()->free_qty)->toBe(9)
        ->and($offer->version)->toBe($offerVersionBeforeQuarantine);

    // Odczyt przez kontrakt ShopStock po kodzie wewnętrznym 29... oraz fabrycznym EAN
    $byInternal = $stockContract->findByBarcode($staff, $shop->id, (string) $private->internal_ean13);
    $byManufacturer = $stockContract->findByBarcode($staff, $shop->id, '5901234567893');
    expect($byInternal?->id)->toBe($private->id)
        ->and($byManufacturer?->id)->toBe($private->id)
        ->and($stockContract->listForShop($staff, $shop->id))->toHaveCount(2)
        ->and(fn () => $stockContract->listForShop($outsider, $shop->id))->toThrow(AuthorizationException::class);
});

it('blocks manual quantity changes, CSV quantity overwrites and unlinking while reservations are held, and syncs reservations with StockItem', function () {
    Notification::fake();
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 50]);

    [$shop, $owner, $location] = openShop();
    app(AcceptShopDpa::class)->handle($owner, $shop);
    $faunaId = faunaIds(1)[0];

    $offer = publishedOffer($owner, $shop, $location, $faunaId, qty: 10);
    $stockItem = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Pozycja katalogowa',
        area: Area::Fauna,
        legacyId: $faunaId,
        retailPriceGrosze: 1500,
        sellableQty: 10,
        linkOfferId: $offer->id,
    ));

    $offer->refresh();

    // Ręczna zmiana ilości zablokowana dla oferty magazynowej
    expect(fn () => app(SetAvailableQuantity::class)->handle($owner, $offer, $offer->version, 4, true))
        ->toThrow(ValidationException::class);

    // Podgląd CSV odrzuca próbę zmiany ilości na ofercie magazynowej
    $previewBlocked = app(PreviewOfferImport::class)->handle($owner, $shop, "id_rekordu;cena;ilosc\n{$faunaId};15;3");
    expect($previewBlocked->counts['errors'])->toBe(1)
        ->and($previewBlocked->report['errors'][2][0])->toContain('magazyn');

    // Zabezpieczenie również bezpośrednio w ApplyOfferImport (gdy oferta zostaje spięta po podglądzie CSV)
    $secondFaunaId = faunaIds(2)[1];
    $secondOffer = publishedOffer($owner, $shop, $location, $secondFaunaId, qty: 5);
    $batchBeforeLink = app(PreviewOfferImport::class)->handle($owner, $shop, "id_rekordu;cena;ilosc\n{$secondFaunaId};15;9");
    expect($batchBeforeLink->counts['updated'])->toBe(1);

    app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Druga pozycja',
        area: Area::Fauna,
        legacyId: $secondFaunaId,
        retailPriceGrosze: 1500,
        sellableQty: 5,
        linkOfferId: $secondOffer->id,
    ));
    // Podpinamy na nowo wersję w zatwierdzonym wierszu importu, aby zweryfikować twardą blokadę w ApplyOfferImport
    $approved = $batchBeforeLink->approved;
    $approved[2]['version'] = $secondOffer->refresh()->version;
    $batchBeforeLink->update(['approved' => $approved]);

    app(StartOfferImport::class)->handle($owner, $shop, $batchBeforeLink->id, true);
    expect($batchBeforeLink->refresh()->counts['errors'])->toBe(1)
        ->and($secondOffer->refresh()->free_qty)->toBe(5);

    // Rezerwacja zamówienia z koszyka aktualizuje StockItem i Offer w globalnym porządku blokad
    $buyer = aquarist();
    app(ChangeCart::class)->handle($buyer, $offer->id, 4);
    $orders = app(SubmitCart::class)->handle($buyer, 'cart-stock-sync-001', '+48 600 100 200', livingNoticeAccepted: true);
    $order = $orders[0];

    app(ApproveOrder::class)->handle($owner, $order);

    $stockItem->refresh();
    $offer->refresh();
    expect($stockItem->sellable_qty)->toBe(6)
        ->and($stockItem->reserved_qty)->toBe(4)
        ->and($offer->free_qty)->toBe(6)
        ->and($offer->reserved_qty)->toBe(4)
        ->and(StockMovement::where('stock_item_id', $stockItem->id)->where('kind', 'reserve')->exists())->toBeTrue();

    // Odpięcie oferty przy reserved_qty > 0 jest zablokowane
    expect(fn () => app(UnlinkOfferFromStockItem::class)->handle($owner, $offer))
        ->toThrow(ValidationException::class);

    // Zamknięcie zamówienia zwalnia rezerwację na StockItem i Offer
    app(CloseOrder::class)->handle($owner, $order, 'Rezygnacja klienta');
    $stockItem->refresh();
    $offer->refresh();
    expect($stockItem->sellable_qty)->toBe(10)
        ->and($stockItem->reserved_qty)->toBe(0)
        ->and($offer->free_qty)->toBe(10)
        ->and($offer->reserved_qty)->toBe(0);

    // Drugie zamówienie: wydanie (PickedUp) konsumuje reserved_qty bez zwrotu do sellable_qty
    app(ChangeCart::class)->handle($buyer, $offer->id, 3);
    $secondOrder = app(SubmitCart::class)->handle($buyer, 'cart-stock-sync-002', '+48 600 100 200', livingNoticeAccepted: true)[0];
    app(ApproveOrder::class)->handle($owner, $secondOrder);
    app(AdvanceOrder::class)->handle($owner, $secondOrder, OrderState::Ready);
    app(AdvanceOrder::class)->handle($owner, $secondOrder, OrderState::PickedUp);

    $stockItem->refresh();
    $offer->refresh();
    expect($stockItem->sellable_qty)->toBe(7)
        ->and($stockItem->reserved_qty)->toBe(0)
        ->and($offer->free_qty)->toBe(7)
        ->and($offer->reserved_qty)->toBe(0);

    // Teraz (reserved_qty === 0) odpięcie oferty przełącza ją na manual i pozwala użyć SetAvailableQuantity
    $unlinked = app(UnlinkOfferFromStockItem::class)->handle($owner, $offer);
    expect($unlinked->stock_item_id)->toBeNull()
        ->and($unlinked->stock_source)->toBe(StockSource::Manual)
        ->and($unlinked->stock_synced_at)->toBeNull();

    $manualUpdated = app(SetAvailableQuantity::class)->handle($owner, $unlinked, $unlinked->version, 12, true, 'Ręczna zmiana po odpięciu');
    expect($manualUpdated->free_qty)->toBe(12)
        ->and($manualUpdated->stock_source)->toBe(StockSource::Manual);
});

it('evaluates InStockEligibility rules and ranks in-stock offers before to-confirm offers in PublicOffers', function () {
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 50]);

    [$shopBackoffice, $ownerA, $locA] = openShop('5260250274', 'Sklep Magazyn');
    [$shopManual, $ownerB, $locB] = openShop('7740001454', 'Sklep Ręczny');
    [$shopApi, $ownerC, $locC] = openShop('5252344078', 'Sklep API');

    app(AcceptShopDpa::class)->handle($ownerA, $shopBackoffice);
    $faunaId = faunaIds(1)[0];

    // Droższa oferta magazynowa (25 zł), tańsza ręczna (10 zł), średnia z integracji API (18 zł)
    $offerBackoffice = app(PublishOffer::class)->handle(
        $ownerA,
        app(SaveOffer::class)->handle($ownerA, $shopBackoffice, new OfferData($locA->id, Area::Fauna, $faunaId, '', 2500, now()->subHour(), now()->addDays(30), 5)),
    );
    app(SaveStockItem::class)->handle($ownerA, $shopBackoffice, new StockItemData(
        locationId: $locA->id,
        name: 'Ryba z magazynu',
        area: Area::Fauna,
        legacyId: $faunaId,
        retailPriceGrosze: 2500,
        sellableQty: 5,
        linkOfferId: $offerBackoffice->id,
    ));

    $offerManual = app(PublishOffer::class)->handle(
        $ownerB,
        app(SaveOffer::class)->handle($ownerB, $shopManual, new OfferData($locB->id, Area::Fauna, $faunaId, '', 1000, now()->subHour(), now()->addDays(30), 5)),
    );

    $offerApi = app(PublishOffer::class)->handle(
        $ownerC,
        app(SaveOffer::class)->handle($ownerC, $shopApi, new OfferData($locC->id, Area::Fauna, $faunaId, '', 1800, now()->subHour(), now()->addDays(30), 5)),
    );
    $offerApi->forceFill([
        'stock_source' => StockSource::Integration,
        'stock_synced_at' => now(),
    ])->save();

    $offerBackoffice->refresh();
    $offerApi->refresh();

    // Bez zweryfikowanego konta submerchanta (domyślny DatabaseMerchantVerification) żadna oferta nie jest „Na stanie”
    $eligibility = app(InStockEligibility::class);
    expect($eligibility->evaluate($offerBackoffice)->eligible)->toBeFalse()
        ->and($eligibility->evaluate($offerBackoffice)->reason)->toBe('merchant_kyc_unverified')
        ->and($eligibility->evaluate($offerApi)->eligible)->toBeFalse();

    // Zweryfikowane konto KYC dla sklepu magazynowego i sklepu API
    fakeMerchantVerification([$shopBackoffice->id, $shopManual->id, $shopApi->id]);
    $eligibility = app(InStockEligibility::class);

    expect($eligibility->isEligible($offerBackoffice))->toBeTrue()
        ->and($eligibility->isEligible($offerApi))->toBeTrue()
        ->and($eligibility->isEligible($offerManual))->toBeFalse();

    // W PublicOffers::forRecords oferty „Na stanie” stoją przed ofertą „Do potwierdzenia” (mimo wyższej ceny), a między sobą wg ceny
    $public = app(PublicOffers::class)->forRecords(Area::Fauna, [$faunaId])[$faunaId];
    expect(array_map(fn ($o) => [$o->id, $o->inStock], $public))->toBe([
        [$offerApi->id, true],
        [$offerBackoffice->id, true],
        [$offerManual->id, false],
    ]);

    // Po przekroczeniu progu świeżości integracji (15 min + 1 min) oferta API automatycznie spada do „Do potwierdzenia”
    Carbon::setTestNow('2026-06-01 12:15:00');
    expect($eligibility->isEligible($offerApi->refresh()))->toBeTrue();

    Carbon::setTestNow('2026-06-01 12:16:00');
    expect($eligibility->evaluate($offerApi->refresh())->eligible)->toBeFalse()
        ->and($eligibility->evaluate($offerApi)->reason)->toBe('integration_stale');

    $publicAfterStale = app(PublicOffers::class)->forRecords(Area::Fauna, [$faunaId])[$faunaId];
    expect(array_map(fn ($o) => [$o->id, $o->inStock], $publicAfterStale))->toBe([
        [$offerBackoffice->id, true],
        [$offerManual->id, false],
        [$offerApi->id, false],
    ]);

    // Podniesienie progu świeżości w ustawieniu przywraca status „Na stanie” bez edycji tabeli ofert
    shopSetting(SettingKey::ShopInStockPolicy, [
        ...SettingKey::ShopInStockPolicy->default(),
        'integration_freshness_minutes' => 30,
    ]);
    expect($eligibility->isEligible($offerApi->refresh()))->toBeTrue();

    // Zawieszenie sklepu za wskaźnik anulowań natychmiast odbiera status „Na stanie”
    $shopBackoffice->forceFill([
        'in_stock_suspended_at' => now(),
        'in_stock_suspension_reason' => 'Przekroczono próg anulowań.',
    ])->save();
    expect($eligibility->evaluate($offerBackoffice->refresh())->eligible)->toBeFalse()
        ->and($eligibility->evaluate($offerBackoffice)->reason)->toBe('shop_in_stock_suspended');

    // Przywrócenie zawieszenia i wygaśnięcie prawa zapisu w zapleczu po grace_days odbiera „Na stanie” ofercie magazynowej
    $shopBackoffice->forceFill([
        'in_stock_suspended_at' => null,
        'in_stock_restored_at' => now(),
        'billing_plan' => 'backoffice',
        'plan_ends_at' => now()->subDays(20),
    ])->save();
    shopSetting(SettingKey::ShopBilling, [
        ...SettingKey::ShopBilling->default(),
        'pilot_free' => false,
        'grace_days' => 14,
        'export_only_days' => 90,
    ]);
    expect($eligibility->evaluate($offerBackoffice->refresh())->eligible)->toBeFalse()
        ->and($eligibility->evaluate($offerBackoffice)->reason)->toBe('backoffice_write_blocked');
});

it('enforces the narrowed MAX_LOCATION 8999 limit in EanNumber to protect prefix 29 for stock items', function () {
    [$shop, $owner, $firstLocation] = openShop();
    $secondLocation = app(SaveLocation::class)->handle($owner, $shop, new LocationData('Filia', 'Polna 2', 'Poznań'));

    $firstLocation->forceFill(['ean_no' => 8999])->save();
    $ean = app(EanNumber::class);

    $orderCode = $ean->next($firstLocation);
    expect(EanNumber::isOrderEan($orderCode))->toBeTrue()
        ->and(str_starts_with($orderCode, '28999'))->toBeTrue();

    expect(fn () => $ean->next($secondLocation))->toThrow(ValidationException::class);
});
