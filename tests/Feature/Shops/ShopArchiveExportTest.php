<?php

use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\AcceptShopDpa;
use App\Domain\Shops\Actions\CloseStocktake;
use App\Domain\Shops\Actions\ExportShopArchive;
use App\Domain\Shops\Actions\LinkOfferToStockItem;
use App\Domain\Shops\Actions\OpenStocktake;
use App\Domain\Shops\Actions\PseudonymizeOrders;
use App\Domain\Shops\Actions\PurgeShopArchives;
use App\Domain\Shops\Actions\ReceiveDelivery;
use App\Domain\Shops\Actions\RecordCashflowEntry;
use App\Domain\Shops\Actions\RecordCounterSale;
use App\Domain\Shops\Actions\RecordStockLoss;
use App\Domain\Shops\Actions\RecordStocktakeCount;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Actions\SaveStockItem;
use App\Domain\Shops\Actions\SendOrderMessage;
use App\Domain\Shops\Actions\SetOfferPromotion;
use App\Domain\Shops\Backoffice\CsvFormatter;
use App\Domain\Shops\Backoffice\ShopArchiveBuilder;
use App\Domain\Shops\Data\CloseStocktakeData;
use App\Domain\Shops\Data\CounterSaleLineData;
use App\Domain\Shops\Data\DeliveryData;
use App\Domain\Shops\Data\DeliveryLineData;
use App\Domain\Shops\Data\OfferData;
use App\Domain\Shops\Data\OpenStocktakeData;
use App\Domain\Shops\Data\OrderMessageData;
use App\Domain\Shops\Data\RecordCashflowEntryData;
use App\Domain\Shops\Data\RecordCounterSaleData;
use App\Domain\Shops\Data\RecordStockLossData;
use App\Domain\Shops\Data\RecordStocktakeCountData;
use App\Domain\Shops\Data\StockItemData;
use App\Domain\Shops\Jobs\BuildShopArchive;
use App\Domain\Shops\Models\CashflowCategory;
use App\Domain\Shops\Models\CashflowDirection;
use App\Domain\Shops\Models\Checkout;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderContact;
use App\Domain\Shops\Models\OrderInvoice;
use App\Domain\Shops\Models\OrderMessage;
use App\Domain\Shops\Models\OrderMessageAuthor;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopArchiveExport;
use App\Domain\Shops\Models\ShopArchiveState;
use App\Domain\Shops\Models\StockLossPool;
use App\Domain\Shops\Models\StockLossReason;
use App\Domain\Shops\Models\StocktakeCountMode;
use App\Domain\Shops\Models\StocktakeScope;
use App\Domain\Shops\Models\VatRate;
use App\Domain\Shops\Notifications\ShopArchiveReadyNotice;
use App\Domain\Shops\Policies\ShopArchivePolicy;
use App\Filament\Shop\Pages\ShopArchiveExportPage;
use App\Filament\Shop\Widgets\ShopArchiveExportWidget;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');
    app(ImportPackage::class)->handle(base_path('tests/Fixtures/KnowledgeBase'));
});

/**
 * Otwiera pobrany strumień ZIP (lub plik z dysku `local`) i zwraca mapę `nazwa_pliku => zawartość`.
 *
 * @return array<string, string>
 */
function readZipEntries(string $bytes): array
{
    $tmp = tempnam(sys_get_temp_dir(), 'test-zip-');
    expect($tmp)->not->toBeFalse();
    file_put_contents($tmp, $bytes);

    $zip = new ZipArchive;
    $opened = $zip->open($tmp);
    expect($opened)->toBeTrue();

    $entries = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        expect($name)->toBeString();
        $content = $zip->getFromIndex($i);
        expect($content)->toBeString();
        $entries[$name] = $content;
    }

    $zip->close();
    @unlink($tmp);

    return $entries;
}

/** @return array{0: Shop, 1: User, 2: Location} */
function archiveShop(string $nip = '5260250274', string $name = 'Sklep Archiwum'): array
{
    [$shop, $owner, $location] = openShop($nip, $name);
    app(AcceptShopDpa::class)->handle($owner, $shop);

    return [$shop, $owner, $location];
}

function createOrderForArchive(
    Shop $shop,
    Location $location,
    User $customer,
    int $offerId,
    string $legacyId,
    string $itemName = 'Neon Innesa',
    string $nick = 'JanAkwarysta',
    string $email = 'jan@example.test',
    string $phone = '500600700',
    ?string $ean13 = '2000100000018',
    OrderState $state = OrderState::Ready,
    ?Carbon $pseudonymizeAt = null,
    ?string $note = null,
): Order {
    $checkout = Checkout::create([
        'user_id' => $customer->id,
        'idempotency_key' => 'key-'.bin2hex(random_bytes(8)),
        'cart_hash' => hash('sha256', (string) $offerId),
        'business_date' => now()->toDateString(),
        'orders_count' => 1,
        'submitted_at' => now(),
    ]);

    $order = Order::create([
        'checkout_id' => $checkout->id,
        'shop_id' => $shop->id,
        'location_id' => $location->id,
        'user_id' => $customer->id,
        'state' => $state,
        'version' => 1,
        'total_grosze' => 4500,
        'ean13' => $ean13,
        'note' => $note,
        'pseudonymize_at' => $pseudonymizeAt,
    ]);

    $order->items()->create([
        'shop_id' => $shop->id,
        'offer_id' => $offerId,
        'area' => Area::Fauna,
        'legacy_id' => $legacyId,
        'name' => $itemName,
        'variant' => 'M',
        'price_grosze' => 1500,
        'regular_price_grosze' => 1800,
        'terms_version' => 1,
        'qty' => 3,
        'qty_confirmed' => 3,
    ]);

    OrderContact::create([
        'order_id' => $order->id,
        'nick' => $nick,
        'email' => $email,
        'phone' => $phone,
    ]);

    OrderInvoice::create([
        'order_id' => $order->id,
        'buyer_nip' => '5260250274',
        'company_name' => 'Akwarystyka Sp. z o.o.',
        'address' => 'ul. Rybna 5, Poznań',
        'created_at' => now(),
    ]);

    return $order->fresh(['items', 'contact', 'invoice']);
}

it('exports complete shop data to a private ZIP with BOM, Polish headers, amounts, display timezone, existing exporters and README', function () {
    Carbon::setTestNow('2026-06-15 10:00:00');
    Notification::fake();

    [$shop, $owner, $location] = archiveShop('5260250274', 'Sklep ../Niebezpieczna/Nazwa');
    $customer = aquarist();
    $faunaId = faunaIds(1)[0];

    // Oferta powiązana z pozycją kartoteki (kod EAN) + zmiana ceny i promocja (historia cen).
    $offer = publishedOffer($owner, $shop, $location, $faunaId, qty: 10);
    app(SaveOffer::class)->handle(
        $owner,
        $shop,
        new OfferData($location->id, Area::Fauna, $faunaId, '', 1850, now()->subHour(), now()->addDays(30), 10),
        $offer,
    );
    app(SetOfferPromotion::class)->handle($owner, $offer->refresh(), 1499, now()->addMinutes(5), now()->addDays(5));

    $stockItem = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Neon Innesa',
        area: Area::Fauna,
        legacyId: $faunaId,
        ean: '5901234567893',
        vatRate: VatRate::Rate8,
        retailPriceGrosze: 1850,
        lastCostNetGrosze: 620,
        sellableQty: 10,
    ));
    app(LinkOfferToStockItem::class)->handle($owner, $stockItem, $offer->refresh());

    // Dostawa PZ (tworzy partię) + strata RW + sprzedaż z lady + wpis cashflow + spis z natury.
    app(ReceiveDelivery::class)->handle($owner, $shop, new DeliveryData(
        locationId: $location->id,
        docNumber: 'FV/2026/06/99',
        issuedOn: Carbon::parse('2026-06-15'),
        lines: [
            new DeliveryLineData(
                stockItemId: $stockItem->id,
                qty: 5,
                unitCostNetGrosze: 650,
                batchCode: 'LOT-06',
                originDocRef: 'PLW/2026/12',
            ),
        ],
    ));

    app(RecordStockLoss::class)->handle($owner, $stockItem->refresh(), new RecordStockLossData(
        sourcePool: StockLossPool::Sellable,
        qty: 1,
        reason: StockLossReason::MortalityTank,
        note: 'Padła sztuka po transporcie',
    ));

    app(RecordCounterSale::class)->handle($owner, $shop, new RecordCounterSaleData(
        locationId: $location->id,
        lines: [new CounterSaleLineData(stockItemId: $stockItem->id, qty: 2)],
    ));

    app(RecordCashflowEntry::class)->handle($owner, $shop, new RecordCashflowEntryData(
        direction: CashflowDirection::Expense,
        category: CashflowCategory::Electricity,
        amountGrossGrosze: 24600,
        description: 'Rachunek za prąd czerwiec',
        vatRate: VatRate::Rate23,
    ));

    $stocktake = app(OpenStocktake::class)->handle($owner, $shop, new OpenStocktakeData(
        name: '../../Spis z natury 2026',
        stocktakeDate: Carbon::parse('2026-06-15'),
        scope: StocktakeScope::All,
    ));
    app(RecordStocktakeCount::class)->handle($owner, $stocktake, new RecordStocktakeCountData(
        stockItemId: $stockItem->id,
        qty: 12,
        mode: StocktakeCountMode::Set,
    ));
    app(CloseStocktake::class)->handle($owner, $stocktake, new CloseStocktakeData);

    $order = createOrderForArchive($shop, $location, $customer, $offer->id, $faunaId);
    app(SendOrderMessage::class)->handle($owner, $order, new OrderMessageData('Ryby są spakowane i czekają.'));

    $archive = app(ExportShopArchive::class)->handle($owner, $shop);

    expect($archive->state)->toBe(ShopArchiveState::Ready)
        ->and($archive->file_path)->not->toBeNull()
        ->and($archive->files_count)->toBeGreaterThanOrEqual(16)
        ->and($archive->rows_count)->toBeGreaterThan(0);

    // Zapis wyłącznie w prywatnym dysku `local` (nigdy `public`).
    Storage::disk('local')->assertExists($archive->file_path);
    expect(Storage::disk('public')->allFiles())->toBe([]);

    // Powiadomienie e-mail z modułu Notifications.
    Notification::assertSentTo($owner, ShopArchiveReadyNotice::class);

    // Pobranie przez podpisany link + audyt w activity_log.
    $signedUrl = app(ExportShopArchive::class)->signedDownloadUrl($archive);
    expect($signedUrl)->not->toBeNull();

    $response = $this->actingAs($owner)->get($signedUrl);
    $response->assertOk()
        ->assertHeader('Content-Type', 'application/zip')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertDownload("archiwum-sklepu-{$shop->id}-2026-06-15.zip");

    $downloadAudit = Activity::query()
        ->where('subject_id', $shop->id)
        ->where('causer_id', $owner->id)
        ->where('description', 'Pobrano pełne archiwum danych sklepu (ZIP).')
        ->first();
    expect($downloadAudit)->not->toBeNull()
        ->and($downloadAudit->properties['archive_id'])->toBe($archive->id)
        ->and($archive->refresh()->downloads_count)->toBe(1)
        ->and($archive->downloaded_at)->not->toBeNull();

    $entries = readZipEntries($response->streamedContent());

    // Zero danych użytkownika ani sekwencji `..` w nazwach plików w ZIP.
    foreach (array_keys($entries) as $fileName) {
        expect($fileName)->not->toContain('..')
            ->and($fileName)->not->toContain('Niebezpieczna')
            ->and($fileName)->not->toContain('Spis z natury');
    }

    expect($entries)->toHaveKeys([
        'CZYTAJ-MNIE.txt',
        '01-oferty.csv',
        '02-historia-cen.csv',
        '03-zamowienia.csv',
        '04-zamowienia-pozycje.csv',
        '05-wiadomosci-zamowien.csv',
        '06-kartoteka-magazynowa.csv',
        '07-dostawy.csv',
        '08-dostawy-pozycje.csv',
        '09-ruchy-magazynowe.csv',
        '10-partie.csv',
        '11-straty.csv',
        '12-inwentaryzacje.csv',
        "inwentaryzacje/spis-{$stocktake->id}.csv",
        '13-przychody-i-rozchody.csv',
        '14-sprzedaz-z-lady.csv',
        '15-sprzedaz-z-lady-pozycje.csv',
    ]);

    // Każdy plik CSV ma UTF-8 BOM dla Excela.
    foreach ($entries as $name => $content) {
        if (str_ends_with($name, '.csv')) {
            expect(str_starts_with($content, CsvFormatter::UTF8_BOM))->toBeTrue("Plik {$name} wymaga UTF-8 BOM.");
        }
    }

    // CZYTAJ-MNIE.txt: klauzula operacyjna, data w strefie Europe/Warsaw (10:00 UTC -> 12:00 CEST) i lista plików.
    expect($entries['CZYTAJ-MNIE.txt'])
        ->toContain('Zestawienie operacyjne — nie stanowi księgi podatkowej')
        ->toContain('2026-06-15 12:00:00 (Europe/Warsaw)')
        ->toContain('01-oferty.csv')
        ->toContain("inwentaryzacje/spis-{$stocktake->id}.csv");

    // Oferty z kodem EAN i kwotą w zł z groszami.
    expect($entries['01-oferty.csv'])
        ->toContain('id_oferty;placowka;obszar;id_katalogu;nazwa_katalogowa;wariant;kod_ean;')
        ->toContain('5901234567893')
        ->toContain('18,50')
        ->toContain('14,99');

    // Historia cen zawiera regularną i promocyjną.
    expect($entries['02-historia-cen.csv'])
        ->toContain('id_wpisu;id_oferty;placowka;id_katalogu;wariant;rodzaj_ceny;cena_zl;obowiazuje_od;obowiazuje_do')
        ->toContain('Regularna;18,50')
        ->toContain('Promocyjna;14,99');

    // Zamówienia z pozycjami i kontaktem widocznym dla sklepu oraz wiadomości.
    expect($entries['03-zamowienia.csv'])
        ->toContain('id_zamowienia;id_publiczne;numer_ean;placowka;status;')
        ->toContain('JanAkwarysta')
        ->toContain('jan@example.test')
        ->toContain('45,00')
        ->toContain('2026-06-15 12:00:00');
    expect($entries['04-zamowienia-pozycje.csv'])
        ->toContain('id_pozycji;id_zamowienia;numer_ean_zamowienia;')
        ->toContain('Neon Innesa')
        ->toContain('15,00');
    expect($entries['05-wiadomosci-zamowien.csv'])
        ->toContain('id_wiadomosci;id_zamowienia;numer_ean_zamowienia;autor;tresc;')
        ->toContain('Ryby są spakowane i czekają.');

    // Dostawy, partie, ruchy, straty.
    expect($entries['07-dostawy.csv'])->toContain('FV/2026/06/99');
    expect($entries['08-dostawy-pozycje.csv'])->toContain('LOT-06')->toContain('6,50');
    expect($entries['09-ruchy-magazynowe.csv'])->toContain('id_ruchu;data_ruchu;rodzaj;');
    expect($entries['10-partie.csv'])->toContain('LOT-06')->toContain('PLW/2026/12');
    expect($entries['11-straty.csv'])->toContain('Padła sztuka po transporcie')->toContain('6,50');

    // Istniejące eksportery: StocktakeCsvExporter i CashflowCsvExporter.
    expect($entries["inwentaryzacje/spis-{$stocktake->id}.csv"])
        ->toContain('Zestawienie operacyjne — nie stanowi księgi podatkowej')
        ->toContain('RAZEM');
    expect($entries['13-przychody-i-rozchody.csv'])
        ->toContain('PODSUMOWANIE OKRESU')
        ->toContain('Rachunek za prąd czerwiec')
        ->toContain('246,00');

    Carbon::setTestNow();
});

it('strictly isolates data and signed downloads between two shops', function () {
    Notification::fake();

    [$shopA, $ownerA, $locA] = archiveShop('5260250274', 'Sklep Alfa');
    [$shopB, $ownerB, $locB] = archiveShop('7740001454', 'Sklep Beta');
    $customer = aquarist();
    $faunaIds = faunaIds(2);

    $offerA = publishedOffer($ownerA, $shopA, $locA, $faunaIds[0], qty: 5);
    $offerB = publishedOffer($ownerB, $shopB, $locB, $faunaIds[1], qty: 7);

    app(SaveStockItem::class)->handle($ownerA, $shopA, new StockItemData(
        locationId: $locA->id,
        name: 'Towar Tylko Alfa',
        retailPriceGrosze: 1100,
        sellableQty: 4,
    ));
    app(SaveStockItem::class)->handle($ownerB, $shopB, new StockItemData(
        locationId: $locB->id,
        name: 'Tajny Towar Beta',
        retailPriceGrosze: 9900,
        sellableQty: 9,
    ));

    createOrderForArchive($shopA, $locA, $customer, $offerA->id, $faunaIds[0], itemName: 'Pozycja Alfa', nick: 'KlientAlfa', email: 'alfa@example.test', ean13: '2000100000117');
    createOrderForArchive($shopB, $locB, $customer, $offerB->id, $faunaIds[1], itemName: 'Pozycja Beta', nick: 'KlientBeta', email: 'beta@example.test', ean13: '2000200000222');

    $archiveA = app(ExportShopArchive::class)->handle($ownerA, $shopA);
    $signedUrlA = app(ExportShopArchive::class)->signedDownloadUrl($archiveA);
    expect($signedUrlA)->not->toBeNull();

    // Właściciel sklepu B nie może pobrać archiwum sklepu A (nawet znając podpisany link) ani zlecić dla sklepu A.
    $this->actingAs($ownerB)->get($signedUrlA)->assertForbidden();
    expect(fn () => app(ExportShopArchive::class)->handle($ownerB, $shopA))->toThrow(AuthorizationException::class);

    // Pobranie archiwum A nie zawiera żadnych danych sklepu B.
    $bytes = $this->actingAs($ownerA)->get($signedUrlA)->assertOk()->streamedContent();
    $entries = readZipEntries($bytes);
    $allContent = implode("\n", $entries);

    expect($allContent)
        ->toContain('Towar Tylko Alfa')
        ->toContain('KlientAlfa')
        ->not->toContain('Tajny Towar Beta')
        ->not->toContain('KlientBeta')
        ->not->toContain('beta@example.test');
});

it('enforces ShopArchivePolicy for owners vs staff and allows export in export-only expired subscription state', function () {
    Carbon::setTestNow('2026-06-15 12:00:00');
    Notification::fake();

    [$shop, $owner] = openShop('5260250274', 'Sklep Wygasły');
    $staff = staffOf($shop, $owner);
    $outsider = aquarist();
    $policy = app(ShopArchivePolicy::class);

    // Pracownik sklepu i osoba spoza sklepu nie mają uprawnienia.
    expect($policy->request($owner, $shop)->allowed())->toBeTrue()
        ->and($policy->request($staff, $shop)->allowed())->toBeFalse()
        ->and($policy->request($outsider, $shop)->allowed())->toBeFalse();

    expect(fn () => app(ExportShopArchive::class)->handle($staff, $shop))->toThrow(AuthorizationException::class);

    // Wyłączamy pilot i ustawiamy wygasły abonament (po karencji 14 dni → stan „Tylko odczyt i eksport”), bez DPA.
    $billing = SettingKey::ShopBilling->default();
    $billing['pilot_free'] = false;
    shopSetting(SettingKey::ShopBilling, $billing);

    Shop::whereKey($shop->id)->update([
        'billing_plan' => 'backoffice',
        'plan_ends_at' => now()->subDays(30),
    ]);
    $shop->refresh();

    // Właściciel nadal może wejść na stronę eksportu, wygenerować i pobrać archiwum ZIP.
    $exportUrl = ShopArchiveExportPage::getUrl(panel: 'shop', tenant: $shop);
    $this->actingAs($owner)->get($exportUrl)
        ->assertOk()
        ->assertSee('Pobierz wszystkie dane (ZIP)')
        ->assertSee('Tylko odczyt i eksport');

    // Pracownik nie ma dostępu do strony ani widżetu.
    inShopPanel($shop, $staff);
    expect(ShopArchiveExportPage::canAccess())->toBeFalse()
        ->and(ShopArchiveExportWidget::canView())->toBeFalse();

    // Właściciel generuje i pobiera paczkę mimo wygasłego abonamentu.
    $archive = app(ExportShopArchive::class)->handle($owner, $shop);
    $signedUrl = app(ExportShopArchive::class)->signedDownloadUrl($archive);
    expect($signedUrl)->not->toBeNull();

    $this->actingAs($owner)->get($signedUrl)->assertOk();
    $this->actingAs($staff)->get($signedUrl)->assertForbidden();

    // Zawieszony właściciel traci dostęp.
    $owner->forceFill(['suspended_at' => now()])->save();
    expect($policy->download($owner->fresh(), $archive)->allowed())->toBeFalse();

    Carbon::setTestNow();
});

it('expires signed links and purges expired archive files from private disk', function () {
    Carbon::setTestNow('2026-06-15 08:00:00');
    Notification::fake();

    shopSetting(SettingKey::ShopArchiveExport, ['retention_hours' => 2, 'cooldown_minutes' => 60]);
    [$shop, $owner] = archiveShop();

    $archive = app(ExportShopArchive::class)->handle($owner, $shop);
    $path = $archive->file_path;
    $signedUrl = app(ExportShopArchive::class)->signedDownloadUrl($archive);

    expect($path)->not->toBeNull()
        ->and($signedUrl)->not->toBeNull();
    Storage::disk('local')->assertExists($path);

    // Manipulacja podpisem zwraca 403.
    $this->actingAs($owner)->get($signedUrl.'x')->assertForbidden();

    // Po upływie retencji link wygasa (403 od middleware signed), a zadanie sprzątania usuwa plik i rekord.
    $this->travel(3)->hours();
    $this->actingAs($owner)->get($signedUrl)->assertForbidden();

    $purged = app(PurgeShopArchives::class)->handle();
    expect($purged)->toBe(1)
        ->and(ShopArchiveExport::find($archive->id))->toBeNull();
    Storage::disk('local')->assertMissing($path);

    Carbon::setTestNow();
});

it('enforces generation cooldown from SettingKey::ShopArchiveExport', function () {
    Carbon::setTestNow('2026-06-15 10:00:00');
    Notification::fake();

    shopSetting(SettingKey::ShopArchiveExport, ['retention_hours' => 24, 'cooldown_minutes' => 30]);
    [$shop, $owner] = archiveShop();

    $first = app(ExportShopArchive::class)->handle($owner, $shop);
    expect($first->state)->toBe(ShopArchiveState::Ready);

    // Drugie żądanie w trakcie okna cooldown zostaje odrzucone.
    expect(fn () => app(ExportShopArchive::class)->handle($owner, $shop))
        ->toThrow(ValidationException::class);

    // Po upływie 31 minut można wygenerować kolejną paczkę.
    $this->travel(31)->minutes();
    $second = app(ExportShopArchive::class)->handle($owner, $shop);
    expect($second->id)->not->toBe($first->id)
        ->and($second->state)->toBe(ShopArchiveState::Ready);

    Carbon::setTestNow();
});

it('neutralizes CSV injection payloads starting with =, +, -, @', function () {
    Notification::fake();

    [$shop, $owner, $location] = archiveShop();
    $customer = aquarist();
    $faunaId = faunaIds(1)[0];

    $offer = publishedOffer($owner, $shop, $location, $faunaId, qty: 5);

    app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: '=CMD|\' /C calc\'!A0',
        variant: '+1+1',
        retailPriceGrosze: 1500,
        sellableQty: 5,
    ));

    app(RecordCashflowEntry::class)->handle($owner, $shop, new RecordCashflowEntryData(
        direction: CashflowDirection::Expense,
        category: CashflowCategory::Other,
        amountGrossGrosze: 5000,
        description: '@SUM(A1:A10)',
    ));

    $order = createOrderForArchive(
        $shop,
        $location,
        $customer,
        $offer->id,
        $faunaId,
        itemName: '-2+3',
        nick: '=HYPERLINK("http://evil.test")',
    );
    app(SendOrderMessage::class)->handle($owner, $order, new OrderMessageData('-SUM(1,2) zła formuła'));

    $archive = app(ExportShopArchive::class)->handle($owner, $shop);
    $signedUrl = app(ExportShopArchive::class)->signedDownloadUrl($archive);
    $entries = readZipEntries($this->actingAs($owner)->get($signedUrl)->assertOk()->streamedContent());

    expect($entries['06-kartoteka-magazynowa.csv'])
        ->toContain("'=CMD|' /C calc'!A0")
        ->toContain("'+1+1");
    expect($entries['13-przychody-i-rozchody.csv'])
        ->toContain("'@SUM(A1:A10)");
    expect($entries['03-zamowienia.csv'])
        ->toContain("'=HYPERLINK(\"\"http://evil.test\"\")");
    expect($entries['04-zamowienia-pozycje.csv'])
        ->toContain("'-2+3");
    expect($entries['05-wiadomosci-zamowien.csv'])
        ->toContain("'-SUM(1,2) zła formuła");
});

it('exports anonymized values for pseudonymized orders and orders past pseudonymize_at deadline', function () {
    Carbon::setTestNow('2026-06-15 10:00:00');
    Notification::fake();

    [$shop, $owner, $location] = archiveShop();
    $customer = aquarist();
    $faunaId = faunaIds(1)[0];
    $offer = publishedOffer($owner, $shop, $location, $faunaId, qty: 10);

    // Zamówienie 1: pełna pseudonimizacja wykonana przez PseudonymizeOrders.
    $orderPseudonymized = createOrderForArchive(
        $shop,
        $location,
        $customer,
        $offer->id,
        $faunaId,
        nick: 'TajnyKlient1',
        email: 'tajny1@example.test',
        phone: '501111222',
        ean13: '2000100000338',
        state: OrderState::PickedUp,
        pseudonymizeAt: now()->subDay(),
        note: 'Prywatna notatka klienta 1',
    );
    OrderMessage::create([
        'order_id' => $orderPseudonymized->id,
        'shop_id' => $shop->id,
        'author_role' => OrderMessageAuthor::Customer,
        'author_id' => $customer->id,
        'body' => 'Prywatna treść wiadomości 1',
    ]);
    app(PseudonymizeOrders::class)->handle();

    // Zamówienie 2: termin pseudonymize_at już minął, ale zadanie cron jeszcze nie zdążyło go wyczyścić.
    $orderOverdue = createOrderForArchive(
        $shop,
        $location,
        $customer,
        $offer->id,
        $faunaId,
        nick: 'TajnyKlient2',
        email: 'tajny2@example.test',
        phone: '502333444',
        ean13: '2000100000444',
        state: OrderState::PickedUp,
        pseudonymizeAt: now()->subMinute(),
        note: 'Prywatna notatka klienta 2',
    );
    OrderMessage::create([
        'order_id' => $orderOverdue->id,
        'shop_id' => $shop->id,
        'author_role' => OrderMessageAuthor::Customer,
        'author_id' => $customer->id,
        'body' => 'Prywatna treść wiadomości 2',
    ]);

    $archive = app(ExportShopArchive::class)->handle($owner, $shop);
    $signedUrl = app(ExportShopArchive::class)->signedDownloadUrl($archive);
    $entries = readZipEntries($this->actingAs($owner)->get($signedUrl)->assertOk()->streamedContent());

    $ordersCsv = $entries['03-zamowienia.csv'];
    $messagesCsv = $entries['05-wiadomosci-zamowien.csv'];

    expect($ordersCsv)
        ->toContain('2000100000338')
        ->toContain('2000100000444')
        ->toContain(ShopArchiveBuilder::ANONYMIZED)
        ->not->toContain('TajnyKlient1')
        ->not->toContain('tajny1@example.test')
        ->not->toContain('501111222')
        ->not->toContain('Prywatna notatka klienta 1')
        ->not->toContain('TajnyKlient2')
        ->not->toContain('tajny2@example.test')
        ->not->toContain('502333444')
        ->not->toContain('Prywatna notatka klienta 2')
        ->not->toContain('Akwarystyka Sp. z o.o.');

    expect($messagesCsv)
        ->toContain(ShopArchiveBuilder::ANONYMIZED)
        ->not->toContain('Prywatna treść wiadomości 1')
        ->not->toContain('Prywatna treść wiadomości 2');

    Carbon::setTestNow();
});

it('queues archive generation, displays progress in Filament UI and notifies the shop owner when ready', function () {
    Queue::fake();

    [$shop, $owner] = archiveShop();
    $staff = staffOf($shop, $owner);
    inShopPanel($shop, $owner);

    // Zlecenie z widżetu pulpitu kolejkuje zadanie.
    Livewire::test(ShopArchiveExportWidget::class)
        ->assertSuccessful()
        ->assertSee('Pobierz wszystkie dane (ZIP)')
        ->call('generateArchive')
        ->assertSee('Trwa generowanie archiwum ZIP');

    Queue::assertPushed(BuildShopArchive::class, 1);
    $archive = ShopArchiveExport::firstOrFail();
    expect($archive->state)->toBe(ShopArchiveState::Queued);

    // Strona eksportu pokazuje stan generowania.
    $page = Livewire::test(ShopArchiveExportPage::class)
        ->assertSuccessful()
        ->assertSet('waiting', true)
        ->assertSee('Trwa generowanie archiwum ZIP');

    // Wykonanie zadania kolejki generuje archiwum i wysyła powiadomienie (dzwonek w bazie) wyłącznie właścicielowi.
    $job = new BuildShopArchive($archive->id);
    $job->handle(app(ExportShopArchive::class));

    expect($archive->refresh()->state)->toBe(ShopArchiveState::Ready)
        ->and($owner->notifications()->count())->toBe(1)
        ->and($staff->notifications()->count())->toBe(0);

    $page->call('refreshStatus')
        ->assertSet('waiting', false)
        ->assertSee('Pobierz gotowe archiwum ZIP');
});
