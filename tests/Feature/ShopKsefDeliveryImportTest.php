<?php

use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\AcceptShopDpa;
use App\Domain\Shops\Actions\PrepareKsefDeliveryDraft;
use App\Domain\Shops\Actions\ReceiveDeliveryFromKsefXml;
use App\Domain\Shops\Actions\SaveStockItem;
use App\Domain\Shops\Backoffice\KsefPurchaseXml;
use App\Domain\Shops\Data\ConfirmKsefDeliveryData;
use App\Domain\Shops\Data\ConfirmKsefDeliveryLineData;
use App\Domain\Shops\Data\StockItemData;
use App\Domain\Shops\Models\CashflowEntry;
use App\Domain\Shops\Models\Delivery;
use App\Domain\Shops\Models\DeliverySource;
use App\Domain\Shops\Models\StockBatch;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockUnit;
use App\Domain\Shops\Models\Supplier;
use App\Domain\Shops\Models\SupplierItemMapping;
use App\Domain\Shops\Models\VatRate;
use App\Filament\Shop\Pages\ImportKsefDeliveryPage;
use App\Filament\Shop\Resources\Deliveries\DeliveryResource;
use App\Filament\Shop\Resources\Deliveries\Pages\ListDeliveries;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function ksefFixture(string $name): string
{
    $bytes = file_get_contents(base_path('tests/Fixtures/KsefXml/'.$name));
    expect($bytes)->toBeString();

    return (string) $bytes;
}

it('parsuje fakturę FA(3) z EAN, pokazuje zmianę ceny zakupu, tworzy dostawcę po NIP i przyjmuje dostawę PZ', function (): void {
    [$shop, $owner, $location] = openShop();
    app(AcceptShopDpa::class)->handle($owner, $shop);

    $existingFood = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Pokarm płatkowy 250 ml',
        ean: '5901234567893',
        unit: StockUnit::Pack,
        vatRate: VatRate::Rate5,
        retailPriceGrosze: 2490,
        lastCostNetGrosze: 1400,
        lastCostGrossGrosze: 1470,
        sellableQty: 4,
    ));

    $draft = app(PrepareKsefDeliveryDraft::class)->handle(
        $owner,
        $shop,
        $location->id,
        ksefFixture('fa3-with-ean.xml'),
    );

    expect($draft->invoice->docNumber)->toBe('FV/2026/12/001')
        ->and($draft->invoice->issuedOn)->toBe('2026-12-01')
        ->and($draft->invoice->dueOn)->toBe('2026-12-15')
        ->and($draft->invoice->ksefRef)->toBe('7740001454-20261201-AABBCCDD11-01')
        ->and($draft->invoice->sellerNip)->toBe('7740001454')
        ->and($draft->invoice->sellerName)->toBe('AquaHurt Sp. z o.o.')
        ->and($draft->supplierWillBeCreated)->toBeTrue()
        ->and($draft->matchedSupplierId)->toBeNull()
        ->and($draft->lines)->toHaveCount(2);

    $foodLine = $draft->lines[0];
    expect($foodLine->matchSource)->toBe('ean')
        ->and($foodLine->matchedStockItemId)->toBe($existingFood->id)
        ->and($foodLine->previousCostNetGrosze)->toBe(1400)
        ->and($foodLine->costDiffNetGrosze)->toBe(200)
        ->and($foodLine->costDiffPercent)->toBe(14.3);

    $filterLine = $draft->lines[1];
    expect($filterLine->matchSource)->toBe('unmatched')
        ->and($filterLine->matchedStockItemId)->toBeNull()
        ->and($filterLine->source->ean)->toBe('5900000000121')
        ->and($filterLine->source->sku)->toBe('FLT-300');

    $delivery = app(ReceiveDeliveryFromKsefXml::class)->handle(
        $owner,
        $shop,
        new ConfirmKsefDeliveryData(
            locationId: $location->id,
            docNumber: $draft->invoice->docNumber,
            issuedOn: Carbon::parse($draft->invoice->issuedOn),
            sellerNip: $draft->invoice->sellerNip,
            sellerName: $draft->invoice->sellerName,
            lines: [
                new ConfirmKsefDeliveryLineData(
                    supplierItemName: $foodLine->source->name,
                    qty: $foodLine->source->qty,
                    unitCostNetGrosze: $foodLine->source->unitCostNetGrosze,
                    unitCostGrossGrosze: $foodLine->source->unitCostGrossGrosze,
                    vatRate: $foodLine->source->vatRate,
                    stockItemId: $existingFood->id,
                    saveMapping: false,
                ),
                new ConfirmKsefDeliveryLineData(
                    supplierItemName: $filterLine->source->name,
                    qty: $filterLine->source->qty,
                    unitCostNetGrosze: $filterLine->source->unitCostNetGrosze,
                    unitCostGrossGrosze: $filterLine->source->unitCostGrossGrosze,
                    vatRate: $filterLine->source->vatRate,
                    createPrivateItem: true,
                    newItemName: $filterLine->source->name,
                    newItemEan: $filterLine->source->ean,
                    newItemSku: $filterLine->source->sku,
                    newItemUnit: $filterLine->source->unit,
                    saveMapping: true,
                ),
            ],
            sellerEmail: $draft->invoice->sellerEmail,
            sellerPhone: $draft->invoice->sellerPhone,
            dueOn: $draft->invoice->dueOn !== null ? Carbon::parse($draft->invoice->dueOn) : null,
            ksefRef: $draft->invoice->ksefRef,
        ),
    );

    expect($delivery->source)->toBe(DeliverySource::KsefXml)
        ->and($delivery->ksef_ref)->toBe('7740001454-20261201-AABBCCDD11-01')
        ->and($delivery->doc_number)->toBe('FV/2026/12/001')
        ->and($delivery->total_net_grosze)->toBe(52000)
        ->and($delivery->items)->toHaveCount(2);

    $supplier = Supplier::where('shop_id', $shop->id)->where('nip', '7740001454')->first();
    expect($supplier)->not->toBeNull()
        ->and($supplier?->name)->toBe('AquaHurt Sp. z o.o.')
        ->and($supplier?->email)->toBe('biuro@aquahurt.example')
        ->and($supplier?->default_payment_days)->toBe(14);

    $existingFood->refresh();
    expect($existingFood->sellable_qty)->toBe(14)
        ->and($existingFood->last_cost_net_grosze)->toBe(1600);

    $createdFilter = StockItem::where('shop_id', $shop->id)->where('ean', '5900000000121')->first();
    expect($createdFilter)->not->toBeNull()
        ->and($createdFilter?->isPrivate())->toBeTrue()
        ->and($createdFilter?->sellable_qty)->toBe(2)
        ->and($createdFilter?->sku)->toBe('FLT-300');

    expect(StockBatch::where('shop_id', $shop->id)->count())->toBe(2)
        ->and(CashflowEntry::where('shop_id', $shop->id)->where('source_type', CashflowEntry::SOURCE_DELIVERY)->where('source_id', $delivery->id)->exists())->toBeTrue();
});

it('obsługuje prefiksowaną przestrzeń nazw FA(3) bez EAN, zapamiętuje ręczne dopasowanie nazwy i reużywa je przy kolejnej fakturze', function (): void {
    [$shop, $owner, $location] = openShop();
    app(AcceptShopDpa::class)->handle($owner, $shop);

    $neon = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Neon Innesa',
        variant: 'M',
        unit: StockUnit::Pcs,
        vatRate: VatRate::Rate8,
        retailPriceGrosze: 750,
        lastCostNetGrosze: 300,
    ));

    $firstXml = ksefFixture('fa3-without-ean.xml');
    $draft1 = app(PrepareKsefDeliveryDraft::class)->handle($owner, $shop, $location->id, $firstXml);

    expect($draft1->lines)->toHaveCount(2)
        ->and($draft1->lines[0]->matchSource)->toBe('unmatched')
        ->and($draft1->lines[1]->matchSource)->toBe('unmatched');

    $delivery1 = app(ReceiveDeliveryFromKsefXml::class)->handle(
        $owner,
        $shop,
        new ConfirmKsefDeliveryData(
            locationId: $location->id,
            docNumber: $draft1->invoice->docNumber,
            issuedOn: Carbon::parse($draft1->invoice->issuedOn),
            sellerNip: $draft1->invoice->sellerNip,
            sellerName: $draft1->invoice->sellerName,
            lines: [
                new ConfirmKsefDeliveryLineData(
                    supplierItemName: $draft1->lines[0]->source->name,
                    qty: $draft1->lines[0]->source->qty,
                    unitCostNetGrosze: $draft1->lines[0]->source->unitCostNetGrosze,
                    unitCostGrossGrosze: $draft1->lines[0]->source->unitCostGrossGrosze,
                    vatRate: $draft1->lines[0]->source->vatRate,
                    stockItemId: $neon->id,
                    toQuarantine: true,
                    saveMapping: true,
                ),
                new ConfirmKsefDeliveryLineData(
                    supplierItemName: $draft1->lines[1]->source->name,
                    qty: $draft1->lines[1]->source->qty,
                    unitCostNetGrosze: $draft1->lines[1]->source->unitCostNetGrosze,
                    unitCostGrossGrosze: $draft1->lines[1]->source->unitCostGrossGrosze,
                    vatRate: $draft1->lines[1]->source->vatRate,
                    createPrivateItem: true,
                    newItemName: 'Korzeń Red Moor naturalny',
                    newItemUnit: StockUnit::Kg,
                    saveMapping: true,
                ),
            ],
        ),
    );

    expect($delivery1->source)->toBe(DeliverySource::KsefXml)
        ->and(SupplierItemMapping::where('shop_id', $shop->id)->count())->toBe(2);

    $neon->refresh();
    expect($neon->quarantine_qty)->toBe(20)
        ->and($neon->last_cost_net_grosze)->toBe(350);

    $secondXml = str_replace(
        ['FV/HT/2026/045', '<fa:P_9A>3.50</fa:P_9A>', '<fa:P_11>70.00</fa:P_11>'],
        ['FV/HT/2026/046', '<fa:P_9A>4.20</fa:P_9A>', '<fa:P_11>84.00</fa:P_11>'],
        $firstXml,
    );

    $draft2 = app(PrepareKsefDeliveryDraft::class)->handle($owner, $shop, $location->id, $secondXml);

    expect($draft2->supplierWillBeCreated)->toBeFalse()
        ->and($draft2->matchedSupplierId)->toBe($delivery1->supplier_id)
        ->and($draft2->lines[0]->matchSource)->toBe('mapping')
        ->and($draft2->lines[0]->matchedStockItemId)->toBe($neon->id)
        ->and($draft2->lines[0]->previousCostNetGrosze)->toBe(350)
        ->and($draft2->lines[0]->costDiffNetGrosze)->toBe(70)
        ->and($draft2->lines[0]->costDiffPercent)->toBe(20.0)
        ->and($draft2->lines[1]->matchSource)->toBe('mapping')
        ->and($draft2->lines[1]->matchedStockItemId)->not->toBeNull();
});

it('uwzględnia rabat na pozycji oraz ceny fakturowane od brutto w FA(3)', function (): void {
    $parsed = app(KsefPurchaseXml::class)->parse(
        xmlBytes: ksefFixture('fa3-with-discount.xml'),
        maxBytes: 1_048_576,
        maxRows: 1000,
        maxQty: 1000,
        maxPriceGrosze: 10_000_000,
    );

    expect($parsed->lines)->toHaveCount(2);

    $discountedLine = $parsed->lines[0];
    expect($discountedLine->name)->toBe('Lampa LED 60 cm')
        ->and($discountedLine->qty)->toBe(4)
        ->and($discountedLine->discountGrosze)->toBe(10000)
        ->and($discountedLine->unitCostNetGrosze)->toBe(22500)
        ->and($discountedLine->unitCostGrossGrosze)->toBe(27675)
        ->and($discountedLine->vatRate)->toBe(VatRate::Rate23);

    $grossLine = $parsed->lines[1];
    expect($grossLine->name)->toBe('Roślina in-vitro koszyk')
        ->and($grossLine->qty)->toBe(5)
        ->and($grossLine->unitCostGrossGrosze)->toBe(2160)
        ->and($grossLine->unitCostNetGrosze)->toBe(2000)
        ->and($grossLine->vatRate)->toBe(VatRate::Rate8);
});

it('odrzuca fakturę korygującą FA(3) z wymaganym komunikatem', function (): void {
    [$shop, $owner, $location] = openShop();
    app(AcceptShopDpa::class)->handle($owner, $shop);

    try {
        app(PrepareKsefDeliveryDraft::class)->handle(
            $owner,
            $shop,
            $location->id,
            ksefFixture('fa3-correction.xml'),
        );
        $this->fail('Oczekiwano odrzucenia faktury korygującej.');
    } catch (ValidationException $e) {
        $messages = collect($e->errors())->flatten()->implode(' ');
        expect($messages)->toContain('Faktury korygujące nie są obsługiwane');
    }
});

it('blokuje ataki XXE i limit rozmiaru pliku XML z ustawień', function (): void {
    [$shop, $owner, $location] = openShop();
    app(AcceptShopDpa::class)->handle($owner, $shop);

    try {
        app(PrepareKsefDeliveryDraft::class)->handle(
            $owner,
            $shop,
            $location->id,
            ksefFixture('fa3-xxe.xml'),
        );
        $this->fail('Oczekiwano zablokowania XML z encją zewnętrzną XXE.');
    } catch (ValidationException $e) {
        $messages = collect($e->errors())->flatten()->implode(' ');
        expect($messages)->toContain('DTD');
    }

    shopSetting(SettingKey::ShopCsvImport, [
        'max_bytes' => 256,
        'max_rows' => 100,
        'validity_days' => 30,
        'retention_hours' => 24,
    ]);

    expect(fn () => app(PrepareKsefDeliveryDraft::class)->handle(
        $owner,
        $shop,
        $location->id,
        ksefFixture('fa3-with-ean.xml'),
    ))->toThrow(ValidationException::class);
});

it('odrzuca duplikat tej samej faktury od tego samego dostawcy i po numerze KSeF, ale dopuszcza ten sam numer od innego dostawcy', function (): void {
    [$shop, $owner, $location] = openShop();
    app(AcceptShopDpa::class)->handle($owner, $shop);

    $xml = ksefFixture('fa3-with-ean.xml');
    $draft = app(PrepareKsefDeliveryDraft::class)->handle($owner, $shop, $location->id, $xml);

    app(ReceiveDeliveryFromKsefXml::class)->handle(
        $owner,
        $shop,
        new ConfirmKsefDeliveryData(
            locationId: $location->id,
            docNumber: $draft->invoice->docNumber,
            issuedOn: Carbon::parse($draft->invoice->issuedOn),
            sellerNip: $draft->invoice->sellerNip,
            sellerName: $draft->invoice->sellerName,
            lines: [
                new ConfirmKsefDeliveryLineData(
                    supplierItemName: $draft->lines[0]->source->name,
                    qty: $draft->lines[0]->source->qty,
                    unitCostNetGrosze: $draft->lines[0]->source->unitCostNetGrosze,
                    vatRate: $draft->lines[0]->source->vatRate,
                    createPrivateItem: true,
                ),
            ],
            ksefRef: $draft->invoice->ksefRef,
        ),
    );

    // Duplikat po tym samym numerze KSeF i numerze dokumentu
    expect(fn () => app(PrepareKsefDeliveryDraft::class)->handle($owner, $shop, $location->id, $xml))
        ->toThrow(ValidationException::class);

    // Duplikat tej samej faktury bez numeru KSeF (po dostawcy i doc_number)
    $xmlWithoutKsefRef = str_replace('7740001454-20261201-AABBCCDD11-01', '', $xml);
    expect(fn () => app(PrepareKsefDeliveryDraft::class)->handle($owner, $shop, $location->id, $xmlWithoutKsefRef))
        ->toThrow(ValidationException::class);

    // Ten sam numer dokumentu, ale inny dostawca (inny NIP) i brak duplikatu ksef_ref -> dozwolone
    $otherSupplierXml = str_replace(
        ['<NIP>7740001454</NIP>', '7740001454-20261201-AABBCCDD11-01'],
        ['<NIP>5250001090</NIP>', '5250001090-20261201-ZZZZZZZZ99-01'],
        $xml,
    );

    $otherDraft = app(PrepareKsefDeliveryDraft::class)->handle($owner, $shop, $location->id, $otherSupplierXml);
    expect($otherDraft->invoice->sellerNip)->toBe('5250001090')
        ->and($otherDraft->invoice->docNumber)->toBe('FV/2026/12/001');
});

it('egzekwuje uprawnienia sklepu, akceptację DPA i izolację tenantów', function (): void {
    [$shop, $owner, $location] = openShop('5260250274', 'Sklep A');
    [$otherShop, $otherOwner] = openShop('1234563218', 'Sklep B');
    $outsider = aquarist();
    $staff = staffOf($shop, $owner);
    $xml = ksefFixture('fa3-with-ean.xml');

    // Brak DPA -> właściciel nie może wczytać faktury
    expect(fn () => app(PrepareKsefDeliveryDraft::class)->handle($owner, $shop, $location->id, $xml))
        ->toThrow(AuthorizationException::class);

    app(AcceptShopDpa::class)->handle($owner, $shop);
    app(AcceptShopDpa::class)->handle($otherOwner, $otherShop);

    // Obcy użytkownik i właściciel innego sklepu -> AuthorizationException
    expect(fn () => app(PrepareKsefDeliveryDraft::class)->handle($outsider, $shop, $location->id, $xml))
        ->toThrow(AuthorizationException::class);

    expect(fn () => app(PrepareKsefDeliveryDraft::class)->handle($otherOwner, $shop, $location->id, $xml))
        ->toThrow(AuthorizationException::class);

    // Pracownik sklepu z zaakceptowanym DPA może wczytywać faktury
    $staffDraft = app(PrepareKsefDeliveryDraft::class)->handle($staff, $shop, $location->id, $xml);
    expect($staffDraft->invoice->docNumber)->toBe('FV/2026/12/001');

    // W panelu sklepu obcy nie ma dostępu
    inShopPanel($shop, $otherOwner);
    expect(ImportKsefDeliveryPage::canAccess())->toBeFalse();
});

it('obsługuje pełny przepływ w panelu sklepu: przycisk przy dostawach, dopasowanie pozycji, zmiana ceny zakupu i zatwierdzenie', function (): void {
    [$shop, $owner, $location] = openShop();
    app(AcceptShopDpa::class)->handle($owner, $shop);

    $existingFood = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Pokarm płatkowy 250 ml',
        ean: '5901234567893',
        unit: StockUnit::Pack,
        vatRate: VatRate::Rate5,
        retailPriceGrosze: 2490,
        lastCostNetGrosze: 1400,
    ));

    inShopPanel($shop, $owner);

    Livewire::test(ListDeliveries::class)
        ->assertActionVisible('importKsefXml')
        ->assertSee('Wczytaj fakturę XML');

    // Korekta w UI zwraca komunikat błędu
    Livewire::test(ImportKsefDeliveryPage::class)
        ->set('locationId', $location->id)
        ->set('xmlFile', UploadedFile::fake()->createWithContent('korekta.xml', ksefFixture('fa3-correction.xml')))
        ->call('parseXml')
        ->assertSet('hasDraft', false)
        ->assertSee('Faktury korygujące nie są obsługiwane');

    // Poprawna faktura FA(3) -> podgląd zmiany ceny zakupu -> utworzenie pozycji prywatnej -> zatwierdzenie
    $component = Livewire::test(ImportKsefDeliveryPage::class)
        ->set('locationId', $location->id)
        ->set('xmlFile', UploadedFile::fake()->createWithContent('faktura.xml', ksefFixture('fa3-with-ean.xml')))
        ->call('parseXml')
        ->assertSet('hasDraft', true)
        ->assertSet('docNumber', 'FV/2026/12/001')
        ->assertSet('lines.0.target', (string) $existingFood->id)
        ->assertSet('lines.0.cost_diff_net_grosze', 200)
        ->assertSee('Poprzednio: 14,00 zł netto')
        ->assertSee('+2,00 zł')
        ->assertSee('Dopasowano po EAN')
        ->assertSee('Wymaga dopasowania')
        ->set('lines.1.target', ImportKsefDeliveryPage::TARGET_CREATE_PRIVATE)
        ->call('confirmDelivery');

    $delivery = Delivery::where('shop_id', $shop->id)->where('doc_number', 'FV/2026/12/001')->first();
    expect($delivery)->not->toBeNull()
        ->and($delivery?->source)->toBe(DeliverySource::KsefXml)
        ->and($delivery?->ksef_ref)->toBe('7740001454-20261201-AABBCCDD11-01');

    $component->assertRedirect(DeliveryResource::getUrl('view', ['record' => $delivery], tenant: $shop));
});
