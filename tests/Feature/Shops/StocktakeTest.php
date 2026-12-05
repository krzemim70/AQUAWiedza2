<?php

use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\AcceptShopDpa;
use App\Domain\Shops\Actions\CancelStocktake;
use App\Domain\Shops\Actions\CloseStocktake;
use App\Domain\Shops\Actions\LinkOfferToStockItem;
use App\Domain\Shops\Actions\OpenStocktake;
use App\Domain\Shops\Actions\ReceiveDelivery;
use App\Domain\Shops\Actions\RecordCounterSale;
use App\Domain\Shops\Actions\RecordStocktakeCount;
use App\Domain\Shops\Actions\SaveStockItem;
use App\Domain\Shops\Data\CancelStocktakeData;
use App\Domain\Shops\Data\CloseStocktakeData;
use App\Domain\Shops\Data\CounterSaleLineData;
use App\Domain\Shops\Data\DeliveryData;
use App\Domain\Shops\Data\DeliveryLineData;
use App\Domain\Shops\Data\OpenStocktakeData;
use App\Domain\Shops\Data\RecordCounterSaleData;
use App\Domain\Shops\Data\RecordStocktakeCountData;
use App\Domain\Shops\Data\StockItemData;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\StockMovement;
use App\Domain\Shops\Models\Stocktake;
use App\Domain\Shops\Models\StocktakeCountMode;
use App\Domain\Shops\Models\StocktakeScope;
use App\Domain\Shops\Models\StocktakeState;
use App\Domain\Shops\Models\VatRate;
use App\Filament\Shop\Resources\Stocktakes\Pages\CountStocktake;
use App\Filament\Shop\Resources\Stocktakes\Pages\ListStocktakes;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    app(ImportPackage::class)->handle(base_path('tests/Fixtures/KnowledgeBase'));
});

function stocktakeShop(string $nip = '5260250274', string $name = 'Sklep Magazyn'): array
{
    [$shop, $owner, $location] = openShop($nip, $name);
    app(AcceptShopDpa::class)->handle($owner, $shop);

    return [$shop, $owner, $location];
}

it('opens a stocktake with snapshot quantities, last batch cost and category scope', function () {
    [$shop, $owner, $location] = stocktakeShop();
    $faunaId = faunaIds(1)[0];

    $fish = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Neon Innesa',
        area: Area::Fauna,
        legacyId: $faunaId,
        ean: '5901234567893',
        vatRate: VatRate::Rate8,
        retailPriceGrosze: 650,
        lastCostNetGrosze: 200,
        sellableQty: 4,
    ));

    // Przyjęcie dostawy PZ tworzy partię z nową ceną zakupu netto (320 gr) i podnosi stan z 4 do 10.
    app(ReceiveDelivery::class)->handle($owner, $shop, new DeliveryData(
        locationId: $location->id,
        docNumber: 'FV/2026/12/01',
        issuedOn: Carbon::parse('2026-12-20'),
        lines: [
            new DeliveryLineData(
                stockItemId: $fish->id,
                qty: 6,
                unitCostNetGrosze: 320,
            ),
        ],
    ));

    $privateItem = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Korzeń Red Moor',
        vatRate: VatRate::Rate23,
        retailPriceGrosze: 4500,
        lastCostNetGrosze: 1850,
        sellableQty: 5,
    ));

    $stocktake = app(OpenStocktake::class)->handle($owner, $shop, new OpenStocktakeData(
        name: 'Spis roczny 2026',
        stocktakeDate: Carbon::parse('2026-12-31'),
        scope: StocktakeScope::All,
    ));

    expect($stocktake->state)->toBe(StocktakeState::Open)
        ->and($stocktake->opened_by)->toBe($owner->id)
        ->and($stocktake->lines)->toHaveCount(2);

    $fishLine = $stocktake->lines->firstWhere('stock_item_id', $fish->id);
    $rootLine = $stocktake->lines->firstWhere('stock_item_id', $privateItem->id);

    expect($fishLine->expected_qty)->toBe(10)
        ->and($fishLine->counted_qty)->toBeNull()
        ->and($fishLine->unit_cost_net_grosze)->toBe(320)
        ->and($rootLine->expected_qty)->toBe(5)
        ->and($rootLine->unit_cost_net_grosze)->toBe(1850);

    // Po anulowaniu można otworzyć spis z zakresem tylko wybranych kategorii (np. prywatne).
    app(CancelStocktake::class)->handle($owner, $stocktake, new CancelStocktakeData('Zmiana zakresu'));

    $privateOnly = app(OpenStocktake::class)->handle($owner, $shop, new OpenStocktakeData(
        name: 'Spis pozycji prywatnych',
        stocktakeDate: Carbon::parse('2026-12-31'),
        scope: StocktakeScope::Categories,
        categories: [StocktakeScope::CATEGORY_PRIVATE],
    ));

    expect($privateOnly->lines)->toHaveCount(1)
        ->and($privateOnly->lines->first()->stock_item_id)->toBe($privateItem->id);
});

it('counts items by barcode scan (EAN, internal 29… and name) and manually with uncounted filter in Filament', function () {
    [$shop, $owner, $location] = stocktakeShop();

    $filter = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Filtr kaskadowy FZN-2',
        ean: '5905546141234',
        retailPriceGrosze: 12900,
        lastCostNetGrosze: 7500,
        sellableQty: 3,
    ));

    $heater = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Grzałka Ultra 100W',
        retailPriceGrosze: 8900,
        lastCostNetGrosze: 4800,
        sellableQty: 5,
    ));

    $stocktake = app(OpenStocktake::class)->handle($owner, $shop, new OpenStocktakeData(
        name: 'Spis sprzętu',
        stocktakeDate: Carbon::parse('2026-12-31'),
    ));

    inShopPanel($shop, $owner);

    Livewire::test(ListStocktakes::class)
        ->assertSuccessful()
        ->assertSee('Spis sprzętu');

    // Dwa skany fabrycznego EAN zwiększają licznik filtra do 2, potem skan internal_ean13 (29…) zwiększa do 3.
    Livewire::test(CountStocktake::class, ['record' => $stocktake->getRouteKey()])
        ->assertSuccessful()
        ->set('scanInput', '5905546141234')
        ->call('submitScan')
        ->set('scanInput', '5905546141234')
        ->call('submitScan')
        ->set('scanInput', (string) $filter->internal_ean13)
        ->call('submitScan')
        ->assertSet('countedInputs.'.$filter->id, '3')
        // Filtr „niepoliczone” ukrywa już policzony filtr i pokazuje tylko grzałkę.
        ->set('onlyUncounted', true)
        ->assertDontSee('Filtr kaskadowy FZN-2')
        ->assertSee('Grzałka Ultra 100W')
        // Skan po nazwie dodaje +1 dla grzałki, następnie ręczne ustawienie ilości i uwagi.
        ->set('onlyUncounted', false)
        ->set('scanInput', 'Grzałka Ultra')
        ->call('submitScan')
        ->assertSet('countedInputs.'.$heater->id, '1')
        ->set('countedInputs.'.$heater->id, '4')
        ->set('noteInputs.'.$heater->id, 'Uszkodzone pudełko 1 szt.')
        ->call('saveLine', $heater->id);

    $stocktake->refresh()->load('lines');
    $filterLine = $stocktake->lines->firstWhere('stock_item_id', $filter->id);
    $heaterLine = $stocktake->lines->firstWhere('stock_item_id', $heater->id);

    expect($filterLine->counted_qty)->toBe(3)
        ->and($heaterLine->counted_qty)->toBe(4)
        ->and($heaterLine->note)->toBe('Uszkodzone pudełko 1 szt.');
});

it('accounts for counter sales during stocktake and closes with INW movements and offer sync', function () {
    [$shop, $owner, $location] = stocktakeShop();
    $faunaId = faunaIds(1)[0];

    $offer = publishedOffer($owner, $shop, $location, $faunaId, qty: 10);
    $item = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Razbora klinowa',
        area: Area::Fauna,
        legacyId: $faunaId,
        vatRate: VatRate::Rate8,
        retailPriceGrosze: 900,
        lastCostNetGrosze: 350,
        sellableQty: 10,
    ));
    app(LinkOfferToStockItem::class)->handle($owner, $item, $offer);

    $unchangedItem = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Siatka do ryb 10cm',
        retailPriceGrosze: 1200,
        lastCostNetGrosze: 400,
        sellableQty: 8,
    ));

    // Otwarcie spisu: Razbora ma 10 szt., Siatka ma 8 szt.
    $stocktake = app(OpenStocktake::class)->handle($owner, $shop, new OpenStocktakeData(
        name: 'Spis na 31.12',
        stocktakeDate: Carbon::parse('2026-12-31'),
    ));

    // W trakcie spisu sprzedajemy 3 szt. Razbory z lady (stan spada z 10 do 7).
    app(RecordCounterSale::class)->handle($owner, $shop, new RecordCounterSaleData(
        locationId: $location->id,
        lines: [new CounterSaleLineData(stockItemId: $item->id, qty: 3)],
    ));

    expect($item->refresh()->sellable_qty)->toBe(7)
        ->and($offer->refresh()->free_qty)->toBe(7);

    // Na regale doliczono fizycznie 6 szt. Razbory (brakuje 1 szt. względem 10 - 3 = 7) oraz 8 szt. Siatki (bez różnicy).
    app(RecordStocktakeCount::class)->handle($owner, $stocktake, new RecordStocktakeCountData(
        stockItemId: $item->id,
        qty: 6,
        mode: StocktakeCountMode::Set,
    ));
    app(RecordStocktakeCount::class)->handle($owner, $stocktake, new RecordStocktakeCountData(
        stockItemId: $unchangedItem->id,
        qty: 8,
        mode: StocktakeCountMode::Set,
    ));

    $closed = app(CloseStocktake::class)->handle($owner, $stocktake, new CloseStocktakeData);

    expect($closed->state)->toBe(StocktakeState::Closed)
        ->and($closed->closed_by)->toBe($owner->id)
        ->and($closed->closed_at)->not->toBeNull()
        ->and($closed->open_shop_id)->toBeNull();

    $itemLine = $closed->lines->firstWhere('stock_item_id', $item->id);
    $netLine = $closed->lines->firstWhere('stock_item_id', $unchangedItem->id);

    // korekta = 6 - (10 + (-3)) = -1
    expect($itemLine->expected_qty)->toBe(10)
        ->and($itemLine->movements_qty)->toBe(-3)
        ->and($itemLine->diff_qty)->toBe(-1)
        ->and($itemLine->valuation_net_grosze)->toBe(6 * 350)
        ->and($netLine->diff_qty)->toBe(0);

    // Stan magazynowy oraz powiązana oferta zsynchronizowane do 6 szt.
    $item->refresh();
    $offer->refresh();
    expect($item->sellable_qty)->toBe(6)
        ->and($offer->free_qty)->toBe(6)
        ->and($offer->stock_synced_at)->not->toBeNull();

    // Utworzono ruch korekty typu INW wyłącznie dla pozycji z różnicą (Razbora), bez zbędnego ruchu dla Siatki.
    $inwMovements = StockMovement::query()
        ->where('shop_id', $shop->id)
        ->where('kind', StockMovement::KIND_STOCKTAKE)
        ->get();

    expect($inwMovements)->toHaveCount(1)
        ->and($inwMovements->first()->stock_item_id)->toBe($item->id)
        ->and($inwMovements->first()->offer_id)->toBe($offer->id)
        ->and($inwMovements->first()->delta_free)->toBe(-1)
        ->and($inwMovements->first()->free_after)->toBe(6);
});

it('enforces at most one open stocktake per shop and allows opening a new one after closing or cancelling', function () {
    [$shop, $owner, $location] = stocktakeShop();

    app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Podłoże aktywne 9l',
        retailPriceGrosze: 13500,
        lastCostNetGrosze: 8000,
        sellableQty: 4,
    ));

    $first = app(OpenStocktake::class)->handle($owner, $shop, new OpenStocktakeData(
        name: 'Spis 1',
        stocktakeDate: Carbon::parse('2026-12-30'),
    ));

    expect(fn () => app(OpenStocktake::class)->handle($owner, $shop, new OpenStocktakeData(
        name: 'Spis 2',
        stocktakeDate: Carbon::parse('2026-12-31'),
    )))->toThrow(ValidationException::class);

    app(CancelStocktake::class)->handle($owner, $first);

    $second = app(OpenStocktake::class)->handle($owner, $shop, new OpenStocktakeData(
        name: 'Spis 2 po anulowaniu',
        stocktakeDate: Carbon::parse('2026-12-31'),
    ));

    expect($second->state)->toBe(StocktakeState::Open)
        ->and($first->refresh()->state)->toBe(StocktakeState::Cancelled);
});

it('blocks unauthorized users from other shops and shops without an active backoffice plan', function () {
    [$shopA, $ownerA, $locationA] = stocktakeShop('5260250274', 'Sklep A');
    [$shopB, $ownerB] = stocktakeShop('7740001454', 'Sklep B');

    $itemA = app(SaveStockItem::class)->handle($ownerA, $shopA, new StockItemData(
        locationId: $locationA->id,
        name: 'Pokarm płatki 250ml',
        retailPriceGrosze: 2200,
        lastCostNetGrosze: 1000,
        sellableQty: 12,
    ));

    $stocktakeA = app(OpenStocktake::class)->handle($ownerA, $shopA, new OpenStocktakeData(
        name: 'Spis Sklepu A',
        stocktakeDate: Carbon::parse('2026-12-31'),
    ));

    // Właściciel cudzego sklepu nie może otworzyć, liczyć, zamknąć, anulować ani pobrać arkusza Sklepu A.
    expect(fn () => app(OpenStocktake::class)->handle($ownerB, $shopA, new OpenStocktakeData(
        name: 'Obcy spis',
        stocktakeDate: Carbon::parse('2026-12-31'),
    )))->toThrow(AuthorizationException::class);

    expect(fn () => app(RecordStocktakeCount::class)->handle($ownerB, $stocktakeA, new RecordStocktakeCountData(
        stockItemId: $itemA->id,
        qty: 5,
    )))->toThrow(AuthorizationException::class);

    expect(fn () => app(CloseStocktake::class)->handle($ownerB, $stocktakeA))
        ->toThrow(AuthorizationException::class);

    expect(fn () => app(CancelStocktake::class)->handle($ownerB, $stocktakeA))
        ->toThrow(AuthorizationException::class);

    $this->actingAs($ownerB)
        ->get(route('shop.backoffice.stocktake-csv', ['shop' => $shopA, 'stocktake' => $stocktakeA]))
        ->assertForbidden();

    // Brak aktywnego planu zaplecza (pilot wyłączony + plan „Wizytówka” bez backoffice_enabled).
    $billing = SettingKey::ShopBilling->default();
    $billing['pilot_free'] = false;
    shopSetting(SettingKey::ShopBilling, $billing);

    Shop::whereKey($shopA->id)->update([
        'billing_plan' => 'showcase',
        'plan_ends_at' => now()->addDays(30),
    ]);
    $shopA->refresh();

    expect(fn () => app(RecordStocktakeCount::class)->handle($ownerA, $stocktakeA, new RecordStocktakeCountData(
        stockItemId: $itemA->id,
        qty: 10,
    )))->toThrow(AuthorizationException::class);

    expect(fn () => app(CloseStocktake::class)->handle($ownerA, $stocktakeA))
        ->toThrow(AuthorizationException::class);
});

it('exports stocktake sheet as HTML print and CSV with items, totals, people and operational disclaimer', function () {
    [$shop, $owner, $location] = stocktakeShop('5260250274', 'Akwarium Centrum');
    $staff = staffOf($shop, $owner);

    $item1 = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Test NO3 kropelkowy',
        ean: '5909990001112',
        retailPriceGrosze: 3900,
        lastCostNetGrosze: 2050,
        sellableQty: 5,
    ));

    $item2 = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Uzdatniacz 250ml',
        retailPriceGrosze: 2800,
        lastCostNetGrosze: 1200,
        sellableQty: 10,
    ));

    $stocktake = app(OpenStocktake::class)->handle($owner, $shop, new OpenStocktakeData(
        name: 'Remanent 31.12.2026',
        stocktakeDate: Carbon::parse('2026-12-31'),
    ));

    app(RecordStocktakeCount::class)->handle($staff, $stocktake, new RecordStocktakeCountData(
        stockItemId: $item1->id,
        qty: 4,
        mode: StocktakeCountMode::Set,
        note: 'Brak 1 op.',
        updateNote: true,
    ));
    app(RecordStocktakeCount::class)->handle($staff, $stocktake, new RecordStocktakeCountData(
        stockItemId: $item2->id,
        qty: 11,
        mode: StocktakeCountMode::Set,
    ));

    $closed = app(CloseStocktake::class)->handle($staff, $stocktake, new CloseStocktakeData);

    // Wartość netto: 4 * 20,50 (82,00) + 11 * 12,00 (132,00) = 214,00 zł; różnica wartości: -20,50 + 12,00 = -8,50 zł.
    $html = $this->actingAs($owner)
        ->get(route('shop.backoffice.stocktake-print', ['shop' => $shop, 'stocktake' => $closed]))
        ->assertOk();

    $html->assertSee(Stocktake::OPERATIONAL_DISCLAIMER)
        ->assertSee('Remanent 31.12.2026')
        ->assertSee('31.12.2026')
        ->assertSee($owner->name)
        ->assertSee($staff->name)
        ->assertSee('Test NO3 kropelkowy')
        ->assertSee('Uzdatniacz 250ml')
        ->assertSee('214,00 zł');

    $csvResponse = $this->actingAs($owner)
        ->get(route('shop.backoffice.stocktake-csv', ['shop' => $shop, 'stocktake' => $closed]))
        ->assertOk();

    $csv = (string) $csvResponse->getContent();
    expect($csv)
        ->toContain(Stocktake::OPERATIONAL_DISCLAIMER)
        ->toContain('Remanent 31.12.2026')
        ->toContain('Data spisu: 2026-12-31')
        ->toContain($owner->name)
        ->toContain($staff->name)
        ->toContain('Test NO3 kropelkowy')
        ->toContain('20,50;82,00;-20,50')
        ->toContain('Uzdatniacz 250ml')
        ->toContain('12,00;132,00;12,00')
        ->toContain('RAZEM')
        ->toContain(';15;0;15;15;0;;214,00;-8,50;');
});
