<?php

use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\AcceptShopDpa;
use App\Domain\Shops\Actions\AdvanceOrder;
use App\Domain\Shops\Actions\ApproveOrder;
use App\Domain\Shops\Actions\ChangeCart;
use App\Domain\Shops\Actions\GenerateLossProtocol;
use App\Domain\Shops\Actions\ReceiveDelivery;
use App\Domain\Shops\Actions\ReceiveDeliveryFromCsv;
use App\Domain\Shops\Actions\RecordStockLoss;
use App\Domain\Shops\Actions\ReleaseFromQuarantine;
use App\Domain\Shops\Actions\SaveStockItem;
use App\Domain\Shops\Actions\SaveSupplier;
use App\Domain\Shops\Actions\SetOfferPromotion;
use App\Domain\Shops\Actions\SubmitCart;
use App\Domain\Shops\Actions\WatchRecord;
use App\Domain\Shops\Backoffice\FefoAllocator;
use App\Domain\Shops\Contracts\MerchantVerification;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Contracts\ShopStock;
use App\Domain\Shops\Data\DeliveryCsvImportData;
use App\Domain\Shops\Data\DeliveryData;
use App\Domain\Shops\Data\DeliveryLineData;
use App\Domain\Shops\Data\FefoBatch;
use App\Domain\Shops\Data\GenerateLossProtocolData;
use App\Domain\Shops\Data\LossProtocol;
use App\Domain\Shops\Data\RecordStockLossData;
use App\Domain\Shops\Data\ReleaseFromQuarantineData;
use App\Domain\Shops\Data\StockItemData;
use App\Domain\Shops\Data\SupplierData;
use App\Domain\Shops\InStockEligibility;
use App\Domain\Shops\Models\Delivery;
use App\Domain\Shops\Models\DeliverySource;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\Reservation;
use App\Domain\Shops\Models\StockBatch;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockLoss;
use App\Domain\Shops\Models\StockLossPool;
use App\Domain\Shops\Models\StockLossReason;
use App\Domain\Shops\Models\StockMovement;
use App\Domain\Shops\Models\VatRate;
use App\Domain\Shops\Notifications\RecordAvailableNotice;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Carbon::setTestNow('2026-06-01 12:00:00');
    app(ImportPackage::class)->handle(kbPackage());
});

afterEach(fn () => Carbon::setTestNow());

/** @param  list<int>  $verifiedShopIds */
function bindVerifiedMerchantsForDeliveries(array $verifiedShopIds): void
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

it('keeps quarantine delivery out of Offer.free_qty, then ReleaseFromQuarantine enables In-Stock and triggers NotifyRecordWatchers', function () {
    Notification::fake();
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 50]);

    [$shop, $owner, $location] = openShop();
    $staff = staffOf($shop, $owner);
    app(AcceptShopDpa::class)->handle($owner, $shop);
    bindVerifiedMerchantsForDeliveries([$shop->id]);

    $faunaId = faunaIds(1)[0];
    $offer = publishedOffer($owner, $shop, $location, $faunaId, qty: 0);

    $stockItem = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Neon Innesa (dostawa)',
        area: Area::Fauna,
        legacyId: $faunaId,
        vatRate: VatRate::Rate8,
        retailPriceGrosze: 1500,
        sellableQty: 0,
        quarantineQty: 0,
        linkOfferId: $offer->id,
    ));

    // Akwarysta zakłada obserwację, bo oferta ma ilość 0
    $watcher = aquarist();
    $watcher->forceFill(['city' => 'Poznań'])->save();
    app(WatchRecord::class)->handle($watcher, Area::Fauna, $faunaId);

    $supplier = app(SaveSupplier::class)->handle($owner, $shop, new SupplierData(
        name: 'Hurtownia Fauna Polska',
        nip: '7740001454',
        email: 'dostawy@hurtownia.pl',
        defaultPaymentDays: 21,
    ));

    // Dostawa PZ z to_quarantine = true zwiększa wyłącznie quarantine_qty; Offer.free_qty pozostaje 0
    $delivery = app(ReceiveDelivery::class)->handle($staff, $shop, new DeliveryData(
        locationId: $location->id,
        docNumber: 'FV/2026/06/01',
        issuedOn: Carbon::parse('2026-06-01'),
        supplierId: $supplier->id,
        lines: [
            new DeliveryLineData(
                stockItemId: $stockItem->id,
                qty: 20,
                unitCostNetGrosze: 350,
                vatRate: VatRate::Rate8,
                toQuarantine: true,
                batchCode: 'KW-2026-01',
                originDocRef: 'PLW/2026/771',
            ),
        ],
        idempotencyKey: 'pz-quarantine-001',
    ));

    $stockItem->refresh();
    $offer->refresh();
    $batch = $delivery->items->sole()->batch;

    expect($delivery->due_on?->toDateString())->toBe('2026-06-22')
        ->and($delivery->total_net_grosze)->toBe(20 * 350)
        ->and($delivery->total_gross_grosze)->toBe(20 * 378)
        ->and($stockItem->quarantine_qty)->toBe(20)
        ->and($stockItem->sellable_qty)->toBe(0)
        ->and($offer->free_qty)->toBe(0)
        ->and($batch?->remaining_quarantine_qty)->toBe(20)
        ->and($batch?->remaining_sellable_qty)->toBe(0)
        ->and($batch?->origin_doc_ref)->toBe('PLW/2026/771')
        ->and(app(InStockEligibility::class)->isEligible($offer))->toBeFalse();

    Notification::assertNothingSent();

    // Zwolnienie z kwarantanny (z idempotencją) przenosi sztuki na sprzedaż, uwidacznia „Na stanie” i wysyła powiadomienie obserwującemu
    $release = app(ReleaseFromQuarantine::class);
    $released = $release->handle($staff, $stockItem, new ReleaseFromQuarantineData(
        qty: 12,
        batchId: $batch?->id,
        note: 'Po 7-dniowej aklimatyzacji',
        idempotencyKey: 'release-kw-001',
    ));
    $releasedRepeat = $release->handle($staff, $released, new ReleaseFromQuarantineData(
        qty: 12,
        batchId: $batch?->id,
        note: 'Po 7-dniowej aklimatyzacji',
        idempotencyKey: 'release-kw-001',
    ));

    $offer->refresh();
    $batch?->refresh();

    expect($released->id)->toBe($releasedRepeat->id)
        ->and($released->quarantine_qty)->toBe(8)
        ->and($released->sellable_qty)->toBe(12)
        ->and($batch?->remaining_quarantine_qty)->toBe(8)
        ->and($batch?->remaining_sellable_qty)->toBe(12)
        ->and($offer->free_qty)->toBe(12)
        ->and($offer->stock_synced_at)->not->toBeNull()
        ->and(app(InStockEligibility::class)->isEligible($offer))->toBeTrue();

    $public = app(PublicOffers::class)->forRecords(Area::Fauna, [$faunaId])[$faunaId];
    expect($public)->toHaveCount(1)
        ->and($public[0]->inStock)->toBeTrue()
        ->and($public[0]->freeQty)->toBe(12);

    Notification::assertSentTo($watcher, RecordAvailableNotice::class);
    expect(StockMovement::where('stock_item_id', $stockItem->id)->where('kind', 'quarantine_release')->count())->toBe(1);
});

it('handles manual and CSV deliveries idempotently, updates offer price via PriceHistory and blocks prices below active promo', function () {
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 50]);

    [$shop, $owner, $location] = openShop();
    app(AcceptShopDpa::class)->handle($owner, $shop);
    [$firstFauna, $secondFauna] = faunaIds(2);

    $offer = publishedOffer($owner, $shop, $location, $firstFauna, qty: 0);
    $stockItem = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Ryba katalogowa',
        area: Area::Fauna,
        legacyId: $firstFauna,
        ean: '5909998887776',
        vatRate: VatRate::Rate8,
        retailPriceGrosze: 1500,
        sellableQty: 0,
        linkOfferId: $offer->id,
    ));

    $termsBefore = $offer->refresh()->terms_version;
    $historyCountBefore = DB::table('shop_offer_price_history')->where('offer_id', $offer->id)->count();

    // Ręczna dostawa PZ z aktualizacją ceny regularnej oferty oraz powtórzenie z tym samym idempotency_key
    Carbon::setTestNow('2026-06-01 13:00:00');
    $receive = app(ReceiveDelivery::class);
    $deliveryData = new DeliveryData(
        locationId: $location->id,
        docNumber: 'FV/2026/06/10',
        issuedOn: Carbon::parse('2026-06-01'),
        lines: [
            new DeliveryLineData(
                stockItemId: $stockItem->id,
                qty: 10,
                unitCostNetGrosze: 800,
                retailPriceGrosze: 1990,
                updateOfferPrice: true,
            ),
        ],
        idempotencyKey: 'pz-manual-price-001',
    );

    $firstDelivery = $receive->handle($owner, $shop, $deliveryData);
    $repeatDelivery = $receive->handle($owner, $shop, $deliveryData);

    $offer->refresh();
    $stockItem->refresh();

    expect($firstDelivery->id)->toBe($repeatDelivery->id)
        ->and(Delivery::where('shop_id', $shop->id)->count())->toBe(1)
        ->and(StockBatch::where('stock_item_id', $stockItem->id)->count())->toBe(1)
        ->and($stockItem->sellable_qty)->toBe(10)
        ->and($offer->free_qty)->toBe(10)
        ->and($offer->price_grosze)->toBe(1990)
        ->and($offer->terms_version)->toBe($termsBefore + 1)
        ->and(DB::table('shop_offer_price_history')->where('offer_id', $offer->id)->count())->toBe($historyCountBefore + 1);

    // Aktywna promocja (1600 gr) blokuje obniżenie ceny regularnej przy dostawie do <= 1600 gr
    app(SetOfferPromotion::class)->handle($owner, $offer, 1600, now(), now()->addDays(7));
    expect(fn () => $receive->handle($owner, $shop, new DeliveryData(
        locationId: $location->id,
        docNumber: 'FV/2026/06/11',
        issuedOn: Carbon::parse('2026-06-01'),
        lines: [
            new DeliveryLineData(
                stockItemId: $stockItem->id,
                qty: 2,
                unitCostNetGrosze: 700,
                retailPriceGrosze: 1600,
                updateOfferPrice: true,
            ),
        ],
        idempotencyKey: 'pz-promo-blocked-001',
    )))->toThrow(ValidationException::class);

    // Import dostawy z CSV (Windows-1250): dopasowanie po EAN i automatyczne założenie nowej pozycji katalogowej i prywatnej
    $csvUtf8 = implode("\n", [
        'kod_ean;id_katalogu;nazwa;wariant;ilosc;cena_zakupu_netto;vat;cena_detaliczna_brutto;data_waznosci;kwarantanna;nr_partii;dokument_pochodzenia',
        '5909998887776;;; ;5;7,50;8;21,00;;nie;LOT-A;',
        ";{$secondFauna};Żyworódka z importu;M;8;4,00;8;12,00;;tak;LOT-KW;CITES/2026/09",
        ';;Korzeń Mangrowca;L;3;25,00;23;59,00;2027-01-15;nie;LOT-K;',
    ])."\n";
    $csvWin1250 = (string) iconv('UTF-8', 'Windows-1250', $csvUtf8);

    $csvData = new DeliveryCsvImportData(
        locationId: $location->id,
        docNumber: 'FV/CSV/2026/01',
        issuedOn: Carbon::parse('2026-06-01'),
        csvBytes: $csvWin1250,
        autoCreateStockItems: true,
        updateOfferPrices: true,
        idempotencyKey: 'pz-csv-import-001',
    );

    $csvDelivery = app(ReceiveDeliveryFromCsv::class)->handle($owner, $shop, $csvData);
    $csvRepeat = $receive->handleCsv($owner, $shop, $csvData);

    expect($csvDelivery->id)->toBe($csvRepeat->id)
        ->and($csvDelivery->source)->toBe(DeliverySource::Csv)
        ->and($csvDelivery->items)->toHaveCount(3)
        ->and($stockItem->refresh()->sellable_qty)->toBe(15)
        ->and($offer->refresh()->price_grosze)->toBe(2100);

    $createdCatalog = StockItem::where('shop_id', $shop->id)->where('legacy_id', $secondFauna)->sole();
    $createdPrivate = StockItem::where('shop_id', $shop->id)->where('name', 'Korzeń Mangrowca')->sole();

    expect($createdCatalog->quarantine_qty)->toBe(8)
        ->and($createdCatalog->sellable_qty)->toBe(0)
        ->and($createdPrivate->isPrivate())->toBeTrue()
        ->and($createdPrivate->sellable_qty)->toBe(3)
        ->and($createdPrivate->batches()->sole()->expires_at?->toDateString())->toBe('2027-01-15');
});

it('values losses accurately by FEFO batch cost, blocks silent reserved deductions, handles order cancellation losses and generates RW protocols', function () {
    Notification::fake();
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 50]);

    [$shop, $owner, $location] = openShop();
    $staff = staffOf($shop, $owner);
    app(AcceptShopDpa::class)->handle($owner, $shop);
    $faunaId = faunaIds(1)[0];

    $offer = publishedOffer($owner, $shop, $location, $faunaId, qty: 0);
    $stockItem = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Pokarm / Ryba partiami',
        area: Area::Fauna,
        legacyId: $faunaId,
        vatRate: VatRate::Rate8,
        retailPriceGrosze: 2000,
        sellableQty: 0,
        linkOfferId: $offer->id,
    ));

    // Przyjmujemy najpierw partię późniejszą (2026-12-01, 600 gr netto), potem partię wcześniejszą (2026-07-01, 400 gr netto)
    // oraz partię w kwarantannie (5 szt. po 550 gr netto)
    $receive = app(ReceiveDelivery::class);
    $deliveryLate = $receive->handle($owner, $shop, new DeliveryData(
        locationId: $location->id,
        docNumber: 'FV/2026/06/20',
        issuedOn: Carbon::parse('2026-06-01'),
        lines: [
            new DeliveryLineData(
                stockItemId: $stockItem->id,
                qty: 8,
                unitCostNetGrosze: 600,
                expiresAt: Carbon::parse('2026-12-01'),
                batchCode: 'LOT-LATE',
            ),
            new DeliveryLineData(
                stockItemId: $stockItem->id,
                qty: 5,
                unitCostNetGrosze: 550,
                toQuarantine: true,
                batchCode: 'LOT-KW',
                originDocRef: 'CITES/2026/42',
            ),
        ],
    ));

    $deliverySoon = $receive->handle($owner, $shop, new DeliveryData(
        locationId: $location->id,
        docNumber: 'FV/2026/06/21',
        issuedOn: Carbon::parse('2026-06-01'),
        lines: [
            new DeliveryLineData(
                stockItemId: $stockItem->id,
                qty: 3,
                unitCostNetGrosze: 400,
                expiresAt: Carbon::parse('2026-07-01'),
                batchCode: 'LOT-SOON',
            ),
        ],
    ));

    $batchLate = $deliveryLate->items->firstWhere('to_quarantine', false)?->batch;
    $batchKw = $deliveryLate->items->firstWhere('to_quarantine', true)?->batch;
    $batchSoon = $deliverySoon->items->sole()->batch;

    // 1) Strata z sellable (5 szt.) rozlicza FEFO: 3 szt. z LOT-SOON (3 * 400) + 2 szt. z LOT-LATE (2 * 600) = 2400 gr netto
    $recordLoss = app(RecordStockLoss::class);
    $sellableLossData = new RecordStockLossData(
        sourcePool: StockLossPool::Sellable,
        qty: 5,
        reason: StockLossReason::MortalityTank,
        note: 'Śnięcie po awarii napowietrzacza',
        idempotencyKey: 'loss-sellable-fefo-001',
    );
    $sellableLoss = $recordLoss->handle($staff, $stockItem, $sellableLossData);
    $sellableLossRepeat = $recordLoss->handle($staff, $stockItem, $sellableLossData);

    expect($sellableLoss->id)->toBe($sellableLossRepeat->id)
        ->and(StockLoss::where('shop_id', $shop->id)->count())->toBe(1)
        ->and($sellableLoss->total_cost_net_grosze)->toBe(3 * 400 + 2 * 600)
        ->and($sellableLoss->batch_id)->toBeNull()
        ->and($sellableLoss->batch_allocations)->toHaveCount(2)
        ->and($batchSoon?->refresh()->remaining_sellable_qty)->toBe(0)
        ->and($batchLate?->refresh()->remaining_sellable_qty)->toBe(6)
        ->and($stockItem->refresh()->sellable_qty)->toBe(6)
        ->and($offer->refresh()->free_qty)->toBe(6);

    // 2) Strata z kwarantanny (2 szt.) wyceniona po cenie zakupu netto partii KW (2 * 550 = 1100 gr), bez wpływu na Offer.free_qty
    $kwLoss = $recordLoss->handle($staff, $stockItem, new RecordStockLossData(
        sourcePool: StockLossPool::Quarantine,
        qty: 2,
        reason: StockLossReason::MortalityQuarantine,
        batchId: $batchKw?->id,
        idempotencyKey: 'loss-kw-001',
    ));

    expect($kwLoss->batch_id)->toBe($batchKw?->id)
        ->and($kwLoss->unit_cost_net_grosze)->toBe(550)
        ->and($kwLoss->total_cost_net_grosze)->toBe(1100)
        ->and($stockItem->refresh()->quarantine_qty)->toBe(3)
        ->and($batchKw?->refresh()->remaining_quarantine_qty)->toBe(3)
        ->and($offer->refresh()->free_qty)->toBe(6);

    // 3) Rezerwacja zamówienia (4 szt.) zostawia sellable_qty = 2, reserved_qty = 4
    $buyer = aquarist();
    app(ChangeCart::class)->handle($buyer, $offer->id, 4);
    $order = app(SubmitCart::class)->handle($buyer, 'cart-loss-guard-001', '+48 600 111 222', livingNoticeAccepted: true)[0];
    app(ApproveOrder::class)->handle($owner, $order);
    $order->refresh();

    expect($stockItem->refresh()->sellable_qty)->toBe(2)
        ->and($stockItem->reserved_qty)->toBe(4);

    // Próba zdjęcia 3 szt. z sellable (brakuje 1 szt., która jest w reserved) zostaje zablokowana ze wskazaniem numeru zamówienia
    try {
        $recordLoss->handle($staff, $stockItem, new RecordStockLossData(
            sourcePool: StockLossPool::Sellable,
            qty: 3,
            reason: StockLossReason::MortalityTank,
        ));
        test()->fail('Oczekiwano ValidationException przy próbie naruszenia stanu zarezerwowanego.');
    } catch (ValidationException $e) {
        expect($e->errors()['qty'][0])->toContain("#{$order->id}");
    }

    // Próba bezpośredniego zdjęcia z puli Reserved przez handle() również jest zablokowana
    expect(fn () => $recordLoss->handle($staff, $stockItem, new RecordStockLossData(
        sourcePool: StockLossPool::Reserved,
        qty: 2,
        reason: StockLossReason::MortalityTank,
        orderId: $order->id,
    )))->toThrow(ValidationException::class);

    expect($stockItem->refresh()->reserved_qty)->toBe(4)
        ->and($offer->refresh()->reserved_qty)->toBe(4);

    // 4) Legalne rozliczenie straty z reserved powiązanej z anulowaniem zamówienia (2 szt. z 4 zarezerwowanych)
    $reservedLossData = new RecordStockLossData(
        sourcePool: StockLossPool::Reserved,
        qty: 2,
        reason: StockLossReason::MortalityTank,
        orderId: $order->id,
        note: 'Śnięcie przed odłowem do zamówienia',
        idempotencyKey: 'loss-reserved-order-001',
    );
    $reservedLoss = $recordLoss->handleForOrderCancellation($staff, $order, $stockItem, $reservedLossData);
    $reservedLossRepeat = $recordLoss->handleForOrderCancellation($staff, $order, $stockItem, $reservedLossData);

    $reservation = Reservation::where('offer_id', $offer->id)->sole();
    expect($reservedLoss->id)->toBe($reservedLossRepeat->id)
        ->and($reservedLoss->source_pool)->toBe(StockLossPool::Reserved)
        ->and($reservedLoss->order_id)->toBe($order->id)
        ->and($reservedLoss->unit_cost_net_grosze)->toBe(600)
        ->and($reservedLoss->total_cost_net_grosze)->toBe(1200)
        ->and($stockItem->refresh()->reserved_qty)->toBe(2)
        ->and($stockItem->sellable_qty)->toBe(2)
        ->and($offer->refresh()->reserved_qty)->toBe(2)
        ->and($offer->free_qty)->toBe(2)
        ->and($reservation->qty)->toBe(2)
        ->and($reservation->state)->toBe('held')
        ->and($batchLate?->refresh()->remaining_sellable_qty)->toBe(4)
        ->and(StockMovement::where('stock_item_id', $stockItem->id)->where('kind', 'loss_from_reserved')->count())->toBe(1);

    // 5) Generowanie protokołu strat RW (idempotentne dla tych samych wpisów)
    $generateProtocol = app(GenerateLossProtocol::class);
    $protocol = $generateProtocol->handle($owner, $shop, new GenerateLossProtocolData(
        locationId: $location->id,
        disposalNote: 'Przekazano do utylizacji weterynaryjnej',
    ));
    $protocolRepeat = $generateProtocol->handle($owner, $shop, new GenerateLossProtocolData(
        locationId: $location->id,
        lossIds: [$sellableLoss->id, $kwLoss->id, $reservedLoss->id],
    ));

    expect($protocol->protocolNo)->toBe('RW/2026/06/0001')
        ->and($protocolRepeat->protocolNo)->toBe('RW/2026/06/0001')
        ->and($protocol->totalQty)->toBe(5 + 2 + 2)
        ->and($protocol->totalCostNetGrosze)->toBe(2400 + 1100 + 1200)
        ->and($protocol->lines)->toHaveCount(3)
        ->and($protocol->disclaimer)->toBe(LossProtocol::OPERATIONAL_DISCLAIMER)
        ->and($protocol->toCsv())->toContain('RW/2026/06/0001')
        ->and($protocol->toCsv())->toContain('CITES/2026/42');
});

it('deducts FEFO batches on PickedUp, enforces tenant isolation and exposes batches, deliveries and losses via ShopStock contract', function () {
    Notification::fake();
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 50]);

    [$shop, $owner, $location] = openShop('5260250274', 'Sklep A');
    [, $outsider] = openShop('7740001454', 'Sklep B');
    $faunaId = faunaIds(1)[0];

    // Bez DPA zapisy dostaw są zablokowane
    $offer = publishedOffer($owner, $shop, $location, $faunaId, qty: 0);
    expect(fn () => app(SaveSupplier::class)->handle($owner, $shop, new SupplierData('Hurtownia')))
        ->toThrow(AuthorizationException::class);

    app(AcceptShopDpa::class)->handle($owner, $shop);

    $stockItem = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Pokarm z datą ważności',
        area: Area::Fauna,
        legacyId: $faunaId,
        retailPriceGrosze: 2500,
        sellableQty: 0,
        linkOfferId: $offer->id,
    ));

    $delivery = app(ReceiveDelivery::class)->handle($owner, $shop, new DeliveryData(
        locationId: $location->id,
        docNumber: 'FV/2026/06/30',
        issuedOn: Carbon::parse('2026-06-01'),
        lines: [
            new DeliveryLineData(
                stockItemId: $stockItem->id,
                qty: 2,
                unitCostNetGrosze: 1000,
                expiresAt: Carbon::parse('2026-06-15'),
                batchCode: 'EXP-SOON',
            ),
            new DeliveryLineData(
                stockItemId: $stockItem->id,
                qty: 5,
                unitCostNetGrosze: 1100,
                expiresAt: Carbon::parse('2026-08-15'),
                batchCode: 'EXP-LATER',
            ),
            new DeliveryLineData(
                stockItemId: $stockItem->id,
                qty: 4,
                unitCostNetGrosze: 900,
                toQuarantine: true,
                batchCode: 'IN-KW',
            ),
        ],
    ));

    // Wydanie zamówienia (PickedUp) na 3 szt. zdejmuje 2 szt. z EXP-SOON i 1 szt. z EXP-LATER (FEFO)
    $buyer = aquarist();
    app(ChangeCart::class)->handle($buyer, $offer->id, 3);
    $order = app(SubmitCart::class)->handle($buyer, 'cart-fefo-pickup-001', '+48 600 333 444', livingNoticeAccepted: true)[0];
    app(ApproveOrder::class)->handle($owner, $order);
    app(AdvanceOrder::class)->handle($owner, $order, OrderState::Ready);
    app(AdvanceOrder::class)->handle($owner, $order, OrderState::PickedUp);

    $soonBatch = StockBatch::where('batch_code', 'EXP-SOON')->sole();
    $laterBatch = StockBatch::where('batch_code', 'EXP-LATER')->sole();

    expect($soonBatch->remaining_sellable_qty)->toBe(0)
        ->and($laterBatch->remaining_sellable_qty)->toBe(4)
        ->and($stockItem->refresh()->sellable_qty)->toBe(4)
        ->and($stockItem->reserved_qty)->toBe(0);

    // Odczyt przez kontrakt ShopStock (bez zapytań do cudzych tabel) i izolacja tenantów
    $contract = app(ShopStock::class);
    $expiring90 = $contract->expiringBatchesForShop($owner, $shop->id, withinDays: 90);
    $quarantine = $contract->quarantineBatchesForShop($owner, $shop->id);
    $deliveries = $contract->deliveriesForShop($owner, $shop->id);

    expect($expiring90)->toHaveCount(1)
        ->and($expiring90[0]->batchCode)->toBe('EXP-LATER')
        ->and($expiring90[0]->remainingSellableQty)->toBe(4)
        ->and($quarantine)->toHaveCount(1)
        ->and($quarantine[0]->batchCode)->toBe('IN-KW')
        ->and($deliveries)->toHaveCount(1)
        ->and($deliveries[0]->id)->toBe($delivery->id)
        ->and($deliveries[0]->itemsCount)->toBe(3);

    expect(fn () => $contract->deliveriesForShop($outsider, $shop->id))->toThrow(AuthorizationException::class)
        ->and(fn () => $contract->quarantineBatchesForShop($outsider, $shop->id))->toThrow(AuthorizationException::class)
        ->and(fn () => $contract->expiringBatchesForShop($outsider, $shop->id))->toThrow(AuthorizationException::class)
        ->and(fn () => $contract->lossesForShop($outsider, $shop->id))->toThrow(AuthorizationException::class);
});

it('persists StockBatch records with SQL FEFO ordering and excludes expired batches when requested', function () {
    [$shop, $owner, $location] = openShop();
    app(AcceptShopDpa::class)->handle($owner, $shop);

    $stockItem = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Test kropelkowy pH',
        retailPriceGrosze: 3500,
    ));

    $receive = app(ReceiveDelivery::class);
    $receive->handle($owner, $shop, new DeliveryData(
        locationId: $location->id,
        docNumber: 'FV/2026/06/40',
        issuedOn: Carbon::parse('2026-06-01'),
        receivedAt: Carbon::parse('2026-06-01 08:00:00', 'UTC'),
        lines: [
            new DeliveryLineData(
                stockItemId: $stockItem->id,
                qty: 4,
                unitCostNetGrosze: 1200,
                expiresAt: null,
                batchCode: 'BATCH-NO-EXP',
            ),
            new DeliveryLineData(
                stockItemId: $stockItem->id,
                qty: 5,
                unitCostNetGrosze: 1400,
                expiresAt: Carbon::parse('2026-09-01'),
                batchCode: 'BATCH-LATER',
            ),
            new DeliveryLineData(
                stockItemId: $stockItem->id,
                qty: 2,
                unitCostNetGrosze: 1100,
                expiresAt: Carbon::parse('2026-06-05'),
                batchCode: 'BATCH-EXPIRED',
            ),
            new DeliveryLineData(
                stockItemId: $stockItem->id,
                qty: 3,
                unitCostNetGrosze: 1300,
                expiresAt: Carbon::parse('2026-07-01'),
                batchCode: 'BATCH-SOON',
            ),
        ],
    ));

    Carbon::setTestNow('2026-06-15 12:00:00');

    $sqlFefo = StockBatch::where('stock_item_id', $stockItem->id)->fefo()->get();
    expect($sqlFefo->pluck('batch_code')->all())
        ->toBe(['BATCH-EXPIRED', 'BATCH-SOON', 'BATCH-LATER', 'BATCH-NO-EXP']);

    $expiredBatch = $sqlFefo->firstWhere('batch_code', 'BATCH-EXPIRED');
    $soonBatch = $sqlFefo->firstWhere('batch_code', 'BATCH-SOON');
    expect($expiredBatch?->isExpired())->toBeTrue()
        ->and($soonBatch?->isExpired())->toBeFalse();

    $fefoBatches = $sqlFefo->map(static fn (StockBatch $b): FefoBatch => FefoBatch::fromStockBatch($b))->all();
    $forSale = FefoAllocator::allocate(
        batches: $fefoBatches,
        qty: 5,
        pool: 'sellable',
        includeExpired: false,
        at: now(),
        timezone: (string) config('app.display_timezone', 'Europe/Warsaw'),
    );

    expect(array_map(static fn (array $a): ?string => $a['batch_code'], $forSale['allocations']))
        ->toBe(['BATCH-SOON', 'BATCH-LATER'])
        ->and($forSale['total_cost_net_grosze'])->toBe(3 * 1300 + 2 * 1400);
});
