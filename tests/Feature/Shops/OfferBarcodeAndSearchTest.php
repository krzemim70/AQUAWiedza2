<?php

use App\Domain\Advisor\Actions\FindProduct;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\KnowledgeBase\Models\RecordSpec;
use App\Domain\KnowledgeBase\Models\RecordSpecStatus;
use App\Domain\KnowledgeBase\Models\SpecSourceKind;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\AcceptShopDpa;
use App\Domain\Shops\Actions\LinkOfferToStockItem;
use App\Domain\Shops\Actions\PreviewOfferImport;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Actions\SaveStockItem;
use App\Domain\Shops\Actions\StartOfferImport;
use App\Domain\Shops\Data\OfferData;
use App\Domain\Shops\Data\StockItemData;
use App\Domain\Shops\Models\Delivery;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\VatRate;
use App\Filament\Shop\Pages\CounterSalePage;
use App\Filament\Shop\Pages\ReceiveDeliveryPage;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function (): void {
    Storage::fake('local');
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 100]);
});

it('validates EAN-13, EAN-8 and UPC-A on SaveOffer and rejects invalid check digits', function (): void {
    [$shop, $owner, $location] = openShop();
    [$id1, $id2, $id3] = faunaIds(3);

    $offer13 = app(SaveOffer::class)->handle(
        $owner,
        $shop,
        new OfferData($location->id, Area::Fauna, $id1, '', 1500, now()->subHour(), now()->addDays(30), 4, ean: '5901234567893'),
    );
    $offer8 = app(SaveOffer::class)->handle(
        $owner,
        $shop,
        new OfferData($location->id, Area::Fauna, $id2, '', 1500, now()->subHour(), now()->addDays(30), 4, ean: '96385074'),
    );
    $offerUpc = app(SaveOffer::class)->handle(
        $owner,
        $shop,
        new OfferData($location->id, Area::Fauna, $id3, '', 1500, now()->subHour(), now()->addDays(30), 4, ean: '036000291452'),
    );

    expect($offer13->ean)->toBe('5901234567893')
        ->and($offer8->ean)->toBe('96385074')
        ->and($offerUpc->ean)->toBe('036000291452');

    expect(fn () => app(SaveOffer::class)->handle(
        $owner,
        $shop,
        new OfferData($location->id, Area::Fauna, $id1, 'Zły kod', 1500, now()->subHour(), now()->addDays(30), 4, ean: '5901234567890'),
    ))->toThrow(ValidationException::class);

    // Edycja oferty może zmienić lub wyczyścić kod EAN.
    $updated = app(SaveOffer::class)->handle(
        $owner,
        $shop,
        new OfferData($location->id, Area::Fauna, $id1, '', 1600, now()->subHour(), now()->addDays(30), 4, ean: null, updateEan: true),
        $offer13,
    );

    expect($updated->ean)->toBeNull();
});

it('inherits valid ean from StockItem when linking an offer without overriding an existing offer ean', function (): void {
    [$shop, $owner, $location] = openShop();
    app(AcceptShopDpa::class)->handle($owner, $shop);
    [$id1, $id2] = faunaIds(2);

    $offerWithoutEan = publishedOffer($owner, $shop, $location, $id1, qty: 3);
    $item1 = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Pozycja z EAN',
        area: Area::Fauna,
        legacyId: $id1,
        ean: '5901234567893',
        vatRate: VatRate::Rate8,
        retailPriceGrosze: 1500,
        sellableQty: 5,
    ));

    $linked1 = app(LinkOfferToStockItem::class)->handle($owner, $item1, $offerWithoutEan);
    expect($linked1->ean)->toBe('5901234567893');

    // Jeśli oferta ma już własny kod EAN, linkowanie go zachowuje.
    $offerWithOwnEan = app(SaveOffer::class)->handle(
        $owner,
        $shop,
        new OfferData($location->id, Area::Fauna, $id2, '', 1500, now()->subHour(), now()->addDays(30), 3, ean: '96385074'),
    );
    $item2 = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Pozycja z innym EAN',
        area: Area::Fauna,
        legacyId: $id2,
        ean: '4004218733619',
        vatRate: VatRate::Rate8,
        retailPriceGrosze: 1500,
        sellableQty: 5,
    ));

    $linked2 = app(LinkOfferToStockItem::class)->handle($owner, $item2, $offerWithOwnEan);
    expect($linked2->ean)->toBe('96385074');
});

it('imports valid offer ean from optional CSV column and reports invalid check digits', function (): void {
    Notification::fake();
    [$shop, $owner] = openShop();

    $csv = "id_rekordu;wariant;cena;ilosc;publikuj;ean\n"
        ."FN0001;;15,00;4;tak;5901234567893\n"
        ."SP0046;;129,90;2;tak;96385074\n"
        ."CH0047;;27,50;3;tak;5901234567890\n";

    $batch = app(PreviewOfferImport::class)->handle($owner, $shop, $csv);
    expect($batch->counts['added'])->toBe(2)
        ->and($batch->counts['errors'])->toBe(1)
        ->and($batch->report['errors'][4][0])->toContain('cyfrą kontrolną');

    app(StartOfferImport::class)->handle($owner, $shop, $batch->id, true);

    expect(Offer::where('legacy_id', 'FN0001')->sole()->ean)->toBe('5901234567893')
        ->and(Offer::where('legacy_id', 'SP0046')->sole()->ean)->toBe('96385074')
        ->and(Offer::where('legacy_id', 'CH0047')->exists())->toBeFalse();

    // Aktualizacja samego kodu EAN przez CSV (na istniejącej ofercie) wykrywa zmianę i zapisuje nowy kod.
    $updateCsv = "id_rekordu;wariant;cena;ilosc;publikuj;ean\n"
        ."FN0001;;15,00;4;tak;036000291452\n";
    $updateBatch = app(PreviewOfferImport::class)->handle($owner, $shop, $updateCsv);
    expect($updateBatch->counts['updated'])->toBe(1);

    app(StartOfferImport::class)->handle($owner, $shop, $updateBatch->id, true);
    expect(Offer::where('legacy_id', 'FN0001')->sole()->ean)->toBe('036000291452');
});

it('finds products by valid barcode in public offers and verified specs without exposing private stock items', function (): void {
    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Publiczny');
    app(AcceptShopDpa::class)->handle($owner, $shop);
    [$idOffer, $idSpec, $idDraftSpec] = faunaIds(3);

    // 1. Aktywna publiczna oferta z kodem EAN-13
    $publicOffer = publishedOffer($owner, $shop, $location, $idOffer, qty: 6);
    $publicOffer->forceFill(['ean' => '5901234567893'])->save();

    // 2. Zweryfikowana specyfikacja catalog_record_specs z kodem UPC-A
    $specRecord = Record::where('area', Area::Fauna->value)->where('legacy_id', $idSpec)->firstOrFail();
    RecordSpec::create([
        'record_id' => $specRecord->id,
        'status' => RecordSpecStatus::Verified,
        'source_kind' => SpecSourceKind::CatalogQuote,
        'source_ref' => null,
        'evidence_quote' => 'Testowy cytat zweryfikowany.',
        'ean' => '036000291452',
        'attributes' => ['ph' => ['min' => 6.0, 'max' => 7.5]],
        'verified_at' => now(),
    ]);

    // 3. Niezweryfikowana (szkic) specyfikacja — nie może być zwracana
    $draftSpecRecord = Record::where('area', Area::Fauna->value)->where('legacy_id', $idDraftSpec)->firstOrFail();
    RecordSpec::create([
        'record_id' => $draftSpecRecord->id,
        'status' => RecordSpecStatus::Draft,
        'source_kind' => SpecSourceKind::CatalogQuote,
        'source_ref' => null,
        'evidence_quote' => 'Szkic bez weryfikacji.',
        'ean' => '4004218733619',
        'attributes' => ['ph' => ['min' => 6.0, 'max' => 7.5]],
    ]);

    // 4. Prywatna pozycja kartoteki sklepu z poprawnym kodem EAN-8 — nigdy nieujawniana publicznie
    app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Prywatny towar spoza katalogu',
        ean: '96385074',
        retailPriceGrosze: 3500,
        sellableQty: 10,
    ));

    // Trafienie przez publiczną ofertę
    $this->get(route('catalog.search', ['q' => '5901234567893']))
        ->assertOk()
        ->assertSee(route('catalog.show', [Area::Fauna->value, $idOffer]))
        ->assertSee('Sklep Publiczny')
        ->assertDontSee('Nie znaleziono produktu o tym kodzie');

    // Trafienie przez zweryfikowane catalog_record_specs
    $this->get(route('catalog.search', ['q' => '036000291452']))
        ->assertOk()
        ->assertSee(route('catalog.show', [Area::Fauna->value, $idSpec]))
        ->assertDontSee('Nie znaleziono produktu o tym kodzie');

    // FindProduct również rozpoznaje kod kreskowy
    expect(app(FindProduct::class)->handle('5901234567893'))->toHaveCount(1)
        ->and(app(FindProduct::class)->handle('5901234567893')[0]->id)->toBe($idOffer);

    // Brak trafienia dla nieznanego poprawnego kodu — bez zgadywania
    $this->get(route('catalog.search', ['q' => '5905546141239']))
        ->assertOk()
        ->assertSee('Nie znaleziono produktu o tym kodzie')
        ->assertDontSee(route('catalog.show', [Area::Fauna->value, $idOffer]));

    // Niezweryfikowana specyfikacja niewidoczna
    $this->get(route('catalog.search', ['q' => '4004218733619']))
        ->assertOk()
        ->assertSee('Nie znaleziono produktu o tym kodzie');

    // Prywatna pozycja kartoteki niewidoczna w publicznej wyszukiwarce
    $this->get(route('catalog.search', ['q' => '96385074']))
        ->assertOk()
        ->assertSee('Nie znaleziono produktu o tym kodzie')
        ->assertDontSee('Prywatny towar spoza katalogu');
});

it('renders camera barcode scanner controls on CounterSalePage and ReceiveDeliveryPage and receives scanned deliveries', function (): void {
    [$shop, $owner, $location] = openShop();
    app(AcceptShopDpa::class)->handle($owner, $shop);

    $item = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Filtr kaskadowy FZN-2',
        ean: '5901234567893',
        vatRate: VatRate::Rate23,
        retailPriceGrosze: 12990,
        lastCostNetGrosze: 6500,
        sellableQty: 2,
    ));

    inShopPanel($shop, $owner);

    Livewire::test(CounterSalePage::class)
        ->assertSuccessful()
        ->assertSee('Skanuj aparatem')
        ->assertSeeHtml('data-barcode-scanner')
        ->assertSeeHtml('data-barcode-trigger');

    Livewire::test(ReceiveDeliveryPage::class)
        ->assertSuccessful()
        ->assertSee('Skanuj aparatem')
        ->assertSeeHtml('data-barcode-scanner')
        ->assertSeeHtml('data-barcode-trigger')
        ->set('docNumber', 'FV/2026/12/SK5')
        ->set('barcodeInput', '5901234567893')
        ->call('scanBarcode')
        ->set('barcodeInput', (string) $item->internal_ean13)
        ->call('scanBarcode')
        ->assertSet('lines.'.$item->id.'.qty', 2)
        ->call('submitDelivery')
        ->assertHasNoErrors();

    expect(Delivery::where('shop_id', $shop->id)->where('doc_number', 'FV/2026/12/SK5')->exists())->toBeTrue()
        ->and($item->refresh()->sellable_qty)->toBe(4);
});
