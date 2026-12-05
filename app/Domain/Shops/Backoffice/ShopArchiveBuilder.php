<?php

namespace App\Domain\Shops\Backoffice;

use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Shops\Models\CashflowEntry;
use App\Domain\Shops\Models\CounterSale;
use App\Domain\Shops\Models\Delivery;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderMessage;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopArchiveExport;
use App\Domain\Shops\Models\StockBatch;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockLoss;
use App\Domain\Shops\Models\StockMovement;
use App\Domain\Shops\Models\Stocktake;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * Buduje pełne archiwum ZIP wszystkich danych operacyjnych jednego sklepu na dysku prywatnym (`local`).
 * Nazwy plików w archiwum są stałe (bez żadnych danych od użytkownika), a wszystkie CSV używają UTF-8 z BOM,
 * separatora `;`, kwot w złotych z groszami, dat w czasie wyświetlania oraz ochrony przed CSV injection.
 */
final class ShopArchiveBuilder
{
    public const DISCLAIMER = 'Zestawienie operacyjne — nie stanowi księgi podatkowej.';

    public const ANONYMIZED = 'Zanonimizowano';

    public function __construct(private Catalog $catalog) {}

    /**
     * @return array{file_path: string, file_size_bytes: int, file_sha256: string, files_count: int, rows_count: int}
     */
    public function build(Shop $shop, int $archiveId): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('Brak wymaganego rozszerzenia PHP zip (ZipArchive).');
        }

        $tz = (string) config('app.display_timezone', 'Europe/Warsaw');
        $generatedAt = now();
        $tmpPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.sprintf(
            'shop-archive-%d-%s.zip',
            $archiveId,
            bin2hex(random_bytes(12)),
        );

        $zip = new ZipArchive;
        $opened = $zip->open($tmpPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ($opened !== true) {
            if (is_file($tmpPath)) {
                unlink($tmpPath);
            }
            throw new RuntimeException("Nie udało się otworzyć archiwum ZIP (kod {$opened}).");
        }

        /** @var list<array{name: string, description: string, rows: int}> $manifest */
        $manifest = [];
        $totalRows = 0;

        try {
            $addCsv = static function (string $fileName, string $description, string $content, int $rowsCount) use ($zip, &$manifest, &$totalRows): void {
                if (! $zip->addFromString($fileName, $content)) {
                    throw new RuntimeException("Nie udało się zapisać pliku {$fileName} w archiwum ZIP.");
                }
                $manifest[] = [
                    'name' => $fileName,
                    'description' => $description,
                    'rows' => $rowsCount,
                ];
                $totalRows += $rowsCount;
            };

            [$offersCsv, $offersCount] = $this->buildOffersCsv($shop, $tz);
            $addCsv('01-oferty.csv', 'Oferty sklepu wraz z kodem EAN i bieżącymi cenami', $offersCsv, $offersCount);

            [$priceHistoryCsv, $priceHistoryCount] = $this->buildPriceHistoryCsv($shop, $tz);
            $addCsv('02-historia-cen.csv', 'Historia cen regularnych i promocyjnych ofert', $priceHistoryCsv, $priceHistoryCount);

            [$ordersCsv, $ordersCount, $orderItemsCsv, $orderItemsCount] = $this->buildOrdersCsv($shop, $tz);
            $addCsv('03-zamowienia.csv', 'Zamówienia sklepu (dane kontaktowe zgodnie z widocznością i pseudonimizacją RODO)', $ordersCsv, $ordersCount);
            $addCsv('04-zamowienia-pozycje.csv', 'Pozycje zamówień sklepu', $orderItemsCsv, $orderItemsCount);

            [$messagesCsv, $messagesCount] = $this->buildOrderMessagesCsv($shop, $tz);
            $addCsv('05-wiadomosci-zamowien.csv', 'Wiadomości w wątkach zamówień (z zachowaniem pseudonimizacji)', $messagesCsv, $messagesCount);

            [$stockItemsCsv, $stockItemsCount] = $this->buildStockItemsCsv($shop);
            $addCsv('06-kartoteka-magazynowa.csv', 'Kartoteka magazynowa placówek sklepu', $stockItemsCsv, $stockItemsCount);

            [$deliveriesCsv, $deliveriesCount, $deliveryItemsCsv, $deliveryItemsCount] = $this->buildDeliveriesCsv($shop, $tz);
            $addCsv('07-dostawy.csv', 'Dokumenty przyjęć dostaw (PZ)', $deliveriesCsv, $deliveriesCount);
            $addCsv('08-dostawy-pozycje.csv', 'Pozycje dostaw (PZ)', $deliveryItemsCsv, $deliveryItemsCount);

            [$movementsCsv, $movementsCount] = $this->buildStockMovementsCsv($shop, $tz);
            $addCsv('09-ruchy-magazynowe.csv', 'Historia ruchów magazynowych', $movementsCsv, $movementsCount);

            [$batchesCsv, $batchesCount] = $this->buildStockBatchesCsv($shop, $tz);
            $addCsv('10-partie.csv', 'Partie magazynowe (FEFO, kwarantanna, daty ważności)', $batchesCsv, $batchesCount);

            [$lossesCsv, $lossesCount] = $this->buildStockLossesCsv($shop, $tz);
            $addCsv('11-straty.csv', 'Rejestr strat magazynowych i protokołów RW', $lossesCsv, $lossesCount);

            [$stocktakesCsv, $stocktakesCount, $stocktakeSheets] = $this->buildStocktakesCsv($shop, $tz);
            $addCsv('12-inwentaryzacje.csv', 'Rejestr spisów z natury (inwentaryzacji)', $stocktakesCsv, $stocktakesCount);
            foreach ($stocktakeSheets as $sheet) {
                $addCsv($sheet['file_name'], $sheet['description'], $sheet['content'], $sheet['rows']);
            }

            [$cashflowCsv, $cashflowCount] = $this->buildCashflowCsv($shop, $tz);
            $addCsv('13-przychody-i-rozchody.csv', 'Operacyjny rejestr przychodów i rozchodów z podsumowaniem VAT', $cashflowCsv, $cashflowCount);

            [$counterSalesCsv, $counterSalesCount, $counterSaleItemsCsv, $counterSaleItemsCount] = $this->buildCounterSalesCsv($shop, $tz);
            $addCsv('14-sprzedaz-z-lady.csv', 'Dokumenty sprzedaży stacjonarnej z lady', $counterSalesCsv, $counterSalesCount);
            $addCsv('15-sprzedaz-z-lady-pozycje.csv', 'Pozycje sprzedaży stacjonarnej z lady', $counterSaleItemsCsv, $counterSaleItemsCount);

            $readme = $this->buildReadme($shop, $generatedAt, $tz, $manifest);
            if (! $zip->addFromString('CZYTAJ-MNIE.txt', $readme)) {
                throw new RuntimeException('Nie udało się zapisać pliku CZYTAJ-MNIE.txt w archiwum ZIP.');
            }

            $filesCount = count($manifest) + 1;

            if (! $zip->close()) {
                throw new RuntimeException('Nie udało się zamknąć archiwum ZIP.');
            }

            $fileSize = filesize($tmpPath);
            $sha256 = hash_file('sha256', $tmpPath);
            if ($fileSize === false || $sha256 === false) {
                throw new RuntimeException('Nie udało się odczytać metadanych wygenerowanego archiwum ZIP.');
            }

            $relativePath = sprintf(
                'shop-archives/shop-%d/archive-%d-%s.zip',
                $shop->id,
                $archiveId,
                bin2hex(random_bytes(8)),
            );

            $stream = fopen($tmpPath, 'rb');
            if ($stream === false) {
                throw new RuntimeException('Nie udało się otworzyć pliku tymczasowego archiwum ZIP do zapisu.');
            }

            try {
                $stored = Storage::disk(ShopArchiveExport::DISK)->writeStream($relativePath, $stream);
                if (! $stored) {
                    throw new RuntimeException('Nie udało się zapisać archiwum ZIP na dysku prywatnym.');
                }
            } finally {
                fclose($stream);
            }

            return [
                'file_path' => $relativePath,
                'file_size_bytes' => $fileSize,
                'file_sha256' => $sha256,
                'files_count' => $filesCount,
                'rows_count' => $totalRows,
            ];
        } finally {
            if (is_file($tmpPath)) {
                unlink($tmpPath);
            }
        }
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function buildOffersCsv(Shop $shop, string $tz): array
    {
        $offers = Offer::query()
            ->where('shop_id', $shop->id)
            ->with(['location:id,name', 'stockItem:id,ean,internal_ean13,sku,name'])
            ->orderBy('id')
            ->get();

        /** @var array<string, array<string, string>> $labelsByArea */
        $labelsByArea = [];
        foreach (Area::cases() as $area) {
            /** @var list<string> $ids */
            $ids = $offers
                ->filter(static fn (Offer $offer): bool => $offer->area === $area)
                ->map(static fn (Offer $offer): string => $offer->legacy_id)
                ->unique()
                ->values()
                ->all();
            if ($ids !== []) {
                $labelsByArea[$area->value] = $this->catalog->labels($area, $ids);
            }
        }

        $headers = [
            'id_oferty',
            'placowka',
            'obszar',
            'id_katalogu',
            'nazwa_katalogowa',
            'wariant',
            'kod_ean',
            'kod_wewnetrzny_ean13',
            'sku_zewnetrzne',
            'status',
            'zrodlo_stanu',
            'cena_regularna_zl',
            'cena_promocyjna_zl',
            'promocja_od',
            'promocja_do',
            'ilosc_dostepna',
            'ilosc_zarezerwowana',
            'wazna_od',
            'wazna_do',
            'id_pozycji_magazynowej',
            'utworzono',
            'zaktualizowano',
        ];

        $rows = [];
        foreach ($offers as $offer) {
            $rawOfferEan = $offer->getAttribute('ean');
            $ean = is_string($rawOfferEan) && trim($rawOfferEan) !== ''
                ? trim($rawOfferEan)
                : ($offer->stockItem->ean ?? '');

            $catalogName = $labelsByArea[$offer->area->value][$offer->legacy_id]
                ?? $offer->stockItem->name
                ?? '';

            $rows[] = [
                (string) $offer->id,
                self::text($offer->location->name),
                $offer->area->label(),
                self::text($offer->legacy_id),
                self::text($catalogName),
                self::text($offer->variant),
                self::text($ean),
                self::text($offer->stockItem->internal_ean13 ?? ''),
                self::text($offer->external_sku ?? ''),
                $offer->state->label(),
                $offer->stock_source->label(),
                CsvFormatter::zl($offer->price_grosze),
                $offer->promo_price_grosze !== null ? CsvFormatter::zl($offer->promo_price_grosze) : '',
                self::dt($offer->promo_from, $tz),
                self::dt($offer->promo_to, $tz),
                (string) $offer->free_qty,
                (string) $offer->reserved_qty,
                self::dt($offer->valid_from, $tz),
                self::dt($offer->valid_to, $tz),
                $offer->stock_item_id !== null ? (string) $offer->stock_item_id : '',
                self::dt($offer->created_at, $tz),
                self::dt($offer->updated_at, $tz),
            ];
        }

        return [CsvFormatter::document($headers, $rows, preserveSignedNumbers: true), count($rows)];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function buildPriceHistoryCsv(Shop $shop, string $tz): array
    {
        $entries = DB::table('shop_offer_price_history')
            ->join('shop_offers', 'shop_offers.id', '=', 'shop_offer_price_history.offer_id')
            ->leftJoin('shop_locations', 'shop_locations.id', '=', 'shop_offers.location_id')
            ->where('shop_offers.shop_id', $shop->id)
            ->orderBy('shop_offer_price_history.id')
            ->get([
                'shop_offer_price_history.id',
                'shop_offer_price_history.offer_id',
                'shop_offer_price_history.kind',
                'shop_offer_price_history.price_grosze',
                'shop_offer_price_history.valid_from',
                'shop_offer_price_history.valid_to',
                'shop_offers.legacy_id',
                'shop_offers.variant',
                'shop_locations.name as location_name',
            ]);

        $headers = [
            'id_wpisu',
            'id_oferty',
            'placowka',
            'id_katalogu',
            'wariant',
            'rodzaj_ceny',
            'cena_zl',
            'obowiazuje_od',
            'obowiazuje_do',
        ];

        $rows = [];
        foreach ($entries as $entry) {
            $kindLabel = match ((string) $entry->kind) {
                'regular' => 'Regularna',
                'promo' => 'Promocyjna',
                default => (string) $entry->kind,
            };

            $rows[] = [
                (string) $entry->id,
                (string) $entry->offer_id,
                self::text((string) ($entry->location_name ?? '')),
                self::text((string) $entry->legacy_id),
                self::text((string) $entry->variant),
                self::text($kindLabel),
                CsvFormatter::zl((int) $entry->price_grosze),
                self::rawDt($entry->valid_from, $tz),
                self::rawDt($entry->valid_to, $tz),
            ];
        }

        return [CsvFormatter::document($headers, $rows, preserveSignedNumbers: true), count($rows)];
    }

    /**
     * @return array{0: string, 1: int, 2: string, 3: int}
     */
    private function buildOrdersCsv(Shop $shop, string $tz): array
    {
        $orders = Order::query()
            ->where('shop_id', $shop->id)
            ->with(['location:id,name', 'contact', 'invoice', 'items'])
            ->orderBy('id')
            ->get();

        $orderHeaders = [
            'id_zamowienia',
            'id_publiczne',
            'numer_ean',
            'placowka',
            'status',
            'tryb_oferty',
            'metoda_realizacji',
            'platnosc',
            'suma_zl',
            'oplata_dowoz_zl',
            'prowizja_bps',
            'prowizja_zl',
            'wplacono_online_zl',
            'zwrocono_zl',
            'klient_nick',
            'klient_email',
            'klient_telefon',
            'adres_dostawy',
            'faktura_nip',
            'faktura_firma',
            'faktura_adres',
            'powod_odrzucenia',
            'powod_anulowania_na_stanie',
            'powod_korekty',
            'uwagi',
            'zlozono',
            'decyzja_sklepu',
            'oplacono',
            'zakonczono',
            'zanonimizowano',
        ];

        $itemHeaders = [
            'id_pozycji',
            'id_zamowienia',
            'numer_ean_zamowienia',
            'id_oferty',
            'obszar',
            'id_katalogu',
            'nazwa',
            'wariant',
            'cena_jednostkowa_zl',
            'cena_regularna_zl',
            'ilosc_zamowiona',
            'ilosc_potwierdzona',
            'ilosc_zwrocona',
            'wartosc_zamowiona_zl',
            'wartosc_potwierdzona_zl',
        ];

        $orderRows = [];
        $itemRows = [];

        foreach ($orders as $order) {
            $contactVisible = $order->contactVisible();
            $rejectionLabel = match (true) {
                $order->rejection_code === null => '',
                $order->rejection_code === 'inne' => $contactVisible ? ($order->note ?? 'Inne') : 'Inne',
                default => Order::REJECTION_CODES[$order->rejection_code] ?? $order->rejection_code,
            };

            $nick = $contactVisible ? ($order->contact->nick ?? '') : self::ANONYMIZED;
            $email = $contactVisible ? ($order->contact->email ?? '') : self::ANONYMIZED;
            $phone = $contactVisible ? ($order->contact->phone ?? '') : self::ANONYMIZED;
            $deliveryAddress = $order->isDelivery()
                ? ($contactVisible ? ($order->contact?->formattedDeliveryAddress() ?? '') : self::ANONYMIZED)
                : '';

            $invoiceNip = $contactVisible ? ($order->invoice->buyer_nip ?? '') : '';
            $invoiceCompany = $contactVisible ? ($order->invoice->company_name ?? '') : '';
            $invoiceAddress = $contactVisible ? ($order->invoice->address ?? '') : '';
            $note = $contactVisible ? ($order->note ?? '') : '';
            $adjustmentReason = $contactVisible ? ($order->adjustment_reason ?? '') : '';

            $orderRows[] = [
                (string) $order->id,
                self::text($order->public_id),
                self::text($order->ean13 ?? ''),
                self::text($order->location->name ?? ''),
                $order->state->label(),
                $order->fulfilment_mode->label(),
                $order->fulfilment_method->label(),
                $order->payment_mode->label(),
                CsvFormatter::zl($order->total_grosze),
                CsvFormatter::zl($order->delivery_fee_grosze),
                (string) $order->commission_bps,
                CsvFormatter::zl($order->commission_grosze),
                CsvFormatter::zl($order->paid_grosze),
                CsvFormatter::zl($order->refunded_grosze),
                self::text($nick),
                self::text($email),
                self::text($phone),
                self::text($deliveryAddress),
                self::text($invoiceNip),
                self::text($invoiceCompany),
                self::text($invoiceAddress),
                self::text($rejectionLabel),
                self::text($order->cancel_reason_code?->label() ?? ''),
                self::text($adjustmentReason),
                self::text($note),
                self::dt($order->created_at, $tz),
                self::dt($order->decided_at, $tz),
                self::dt($order->paid_at, $tz),
                self::dt($order->finished_at, $tz),
                $contactVisible ? 'nie' : 'tak',
            ];

            foreach ($order->items as $item) {
                $itemRows[] = [
                    (string) $item->id,
                    (string) $order->id,
                    self::text($order->ean13 ?? ''),
                    (string) $item->offer_id,
                    $item->area->label(),
                    self::text($item->legacy_id),
                    self::text($item->name),
                    self::text($item->variant),
                    CsvFormatter::zl($item->price_grosze),
                    $item->regular_price_grosze !== null ? CsvFormatter::zl($item->regular_price_grosze) : '',
                    (string) $item->qty,
                    $item->qty_confirmed !== null ? (string) $item->qty_confirmed : '',
                    (string) $item->refunded_qty,
                    CsvFormatter::zl($item->price_grosze * $item->qty),
                    $item->qty_confirmed !== null ? CsvFormatter::zl($item->price_grosze * $item->qty_confirmed) : '',
                ];
            }
        }

        return [
            CsvFormatter::document($orderHeaders, $orderRows, preserveSignedNumbers: true),
            count($orderRows),
            CsvFormatter::document($itemHeaders, $itemRows, preserveSignedNumbers: true),
            count($itemRows),
        ];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function buildOrderMessagesCsv(Shop $shop, string $tz): array
    {
        $messages = OrderMessage::query()
            ->where('shop_id', $shop->id)
            ->with(['order:id,ean13,pseudonymize_at,pseudonymized_at'])
            ->orderBy('id')
            ->get();

        $headers = [
            'id_wiadomosci',
            'id_zamowienia',
            'numer_ean_zamowienia',
            'autor',
            'tresc',
            'wyslano',
            'przeczytano',
            'zanonimizowano',
        ];

        $rows = [];
        foreach ($messages as $message) {
            $order = $message->order;
            $visible = $message->bodyVisible($order);
            $body = $visible ? (string) $message->body : self::ANONYMIZED;

            $rows[] = [
                (string) $message->id,
                (string) $message->order_id,
                self::text($order->ean13 ?? ''),
                $message->author_role->label(),
                self::text($body),
                self::dt($message->created_at, $tz),
                self::dt($message->read_at, $tz),
                $visible ? 'nie' : 'tak',
            ];
        }

        return [CsvFormatter::document($headers, $rows, preserveSignedNumbers: true), count($rows)];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function buildStockItemsCsv(Shop $shop): array
    {
        $items = StockItem::query()
            ->where('shop_id', $shop->id)
            ->with('location:id,name')
            ->orderBy('id')
            ->get();

        $headers = [
            'id_pozycji',
            'placowka',
            'kod_wewnetrzny_ean13',
            'kod_ean',
            'sku',
            'obszar',
            'id_katalogu',
            'nazwa',
            'wariant',
            'jednostka',
            'stawka_vat',
            'cena_detaliczna_brutto_zl',
            'ostatnia_cena_zakupu_netto_zl',
            'ostatnia_cena_zakupu_brutto_zl',
            'na_sprzedazy',
            'kwarantanna',
            'rezerwacje',
            'stan_minimalny',
            'sledzenie_partii',
            'aktywna',
        ];

        $rows = [];
        foreach ($items as $item) {
            $rows[] = [
                (string) $item->id,
                self::text($item->location->name),
                self::text($item->internal_ean13 ?? ''),
                self::text($item->ean ?? ''),
                self::text($item->sku ?? ''),
                $item->area !== null ? $item->area->label() : 'Prywatna',
                self::text($item->legacy_id ?? ''),
                self::text($item->name),
                self::text($item->variant),
                $item->unit->label(),
                $item->vat_rate->label(),
                CsvFormatter::zl($item->retail_price_grosze),
                $item->last_cost_net_grosze !== null ? CsvFormatter::zl($item->last_cost_net_grosze) : '',
                $item->last_cost_gross_grosze !== null ? CsvFormatter::zl($item->last_cost_gross_grosze) : '',
                (string) $item->sellable_qty,
                (string) $item->quarantine_qty,
                (string) $item->reserved_qty,
                (string) $item->min_qty,
                $item->tracks_batches ? 'tak' : 'nie',
                $item->active ? 'tak' : 'nie',
            ];
        }

        return [CsvFormatter::document($headers, $rows, preserveSignedNumbers: true), count($rows)];
    }

    /**
     * @return array{0: string, 1: int, 2: string, 3: int}
     */
    private function buildDeliveriesCsv(Shop $shop, string $tz): array
    {
        $deliveries = Delivery::query()
            ->where('shop_id', $shop->id)
            ->with(['location:id,name', 'supplier:id,name,nip', 'receiver:id,name', 'items.stockItem:id,name,variant,ean,unit'])
            ->orderBy('id')
            ->get();

        $deliveryHeaders = [
            'id_dostawy',
            'placowka',
            'dostawca',
            'dostawca_nip',
            'nr_dokumentu',
            'nr_ksef',
            'zrodlo',
            'data_wystawienia',
            'data_przyjecia',
            'termin_platnosci',
            'data_zaplaty',
            'wartosc_netto_zl',
            'wartosc_brutto_zl',
            'przyjal',
            'uwagi',
        ];

        $itemHeaders = [
            'id_pozycji_dostawy',
            'id_dostawy',
            'nr_dokumentu',
            'id_pozycji_magazynowej',
            'kod_ean',
            'nazwa',
            'wariant',
            'jednostka',
            'ilosc',
            'cena_zakupu_netto_zl',
            'cena_zakupu_brutto_zl',
            'stawka_vat',
            'wartosc_netto_zl',
            'wartosc_brutto_zl',
            'cena_detaliczna_brutto_zl',
            'data_waznosci',
            'kwarantanna',
            'nr_partii',
            'dokument_pochodzenia',
        ];

        $deliveryRows = [];
        $itemRows = [];

        foreach ($deliveries as $delivery) {
            $deliveryRows[] = [
                (string) $delivery->id,
                self::text($delivery->location->name),
                self::text($delivery->supplier->name ?? ''),
                self::text($delivery->supplier->nip ?? ''),
                self::text($delivery->doc_number),
                self::text($delivery->ksef_ref ?? ''),
                $delivery->source->label(),
                $delivery->issued_on->toDateString(),
                self::dt($delivery->received_at, $tz),
                $delivery->due_on?->toDateString() ?? '',
                self::dt($delivery->paid_at, $tz),
                CsvFormatter::zl($delivery->total_net_grosze),
                CsvFormatter::zl($delivery->total_gross_grosze),
                self::text($delivery->receiver->name ?? ''),
                self::text($delivery->note ?? ''),
            ];

            foreach ($delivery->items as $item) {
                $stockItem = $item->stockItem;
                $itemRows[] = [
                    (string) $item->id,
                    (string) $delivery->id,
                    self::text($delivery->doc_number),
                    (string) $item->stock_item_id,
                    self::text($stockItem->ean ?? ''),
                    self::text($stockItem->name),
                    self::text($stockItem->variant),
                    $stockItem->unit->label(),
                    (string) $item->qty,
                    CsvFormatter::zl($item->unit_cost_net_grosze),
                    CsvFormatter::zl($item->unit_cost_gross_grosze),
                    $item->vat_rate->label(),
                    CsvFormatter::zl($item->unit_cost_net_grosze * $item->qty),
                    CsvFormatter::zl($item->unit_cost_gross_grosze * $item->qty),
                    $item->retail_price_grosze !== null ? CsvFormatter::zl($item->retail_price_grosze) : '',
                    $item->expires_at?->toDateString() ?? '',
                    $item->to_quarantine ? 'tak' : 'nie',
                    self::text($item->batch_code ?? ''),
                    self::text($item->origin_doc_ref ?? ''),
                ];
            }
        }

        return [
            CsvFormatter::document($deliveryHeaders, $deliveryRows, preserveSignedNumbers: true),
            count($deliveryRows),
            CsvFormatter::document($itemHeaders, $itemRows, preserveSignedNumbers: true),
            count($itemRows),
        ];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function buildStockMovementsCsv(Shop $shop, string $tz): array
    {
        $movements = StockMovement::query()
            ->where('shop_id', $shop->id)
            ->with(['stockItem:id,name,variant,ean', 'offer:id,legacy_id,variant', 'actor:id,name'])
            ->orderBy('id')
            ->get();

        $headers = [
            'id_ruchu',
            'data_ruchu',
            'rodzaj',
            'id_pozycji_magazynowej',
            'nazwa_pozycji',
            'kod_ean',
            'id_oferty',
            'id_katalogu',
            'wariant',
            'zmiana_dostepne',
            'zmiana_zarezerwowane',
            'zmiana_kwarantanna',
            'dostepne_po',
            'zarezerwowane_po',
            'kwarantanna_po',
            'wykonal',
            'powod',
        ];

        $rows = [];
        foreach ($movements as $movement) {
            $rows[] = [
                (string) $movement->id,
                self::dt($movement->occurred_at, $tz),
                self::text($movement->kind),
                $movement->stock_item_id !== null ? (string) $movement->stock_item_id : '',
                self::text($movement->stockItem->name ?? ''),
                self::text($movement->stockItem->ean ?? ''),
                $movement->offer_id !== null ? (string) $movement->offer_id : '',
                self::text($movement->offer->legacy_id ?? ''),
                self::text($movement->stockItem->variant ?? $movement->offer->variant ?? ''),
                (string) $movement->delta_free,
                (string) $movement->delta_reserved,
                (string) $movement->delta_quarantine,
                (string) $movement->free_after,
                (string) $movement->reserved_after,
                $movement->quarantine_after !== null ? (string) $movement->quarantine_after : '',
                self::text($movement->actor->name ?? ''),
                self::text($movement->reason ?? ''),
            ];
        }

        return [CsvFormatter::document($headers, $rows, preserveSignedNumbers: true), count($rows)];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function buildStockBatchesCsv(Shop $shop, string $tz): array
    {
        $batches = StockBatch::query()
            ->where('shop_id', $shop->id)
            ->with(['stockItem:id,name,variant,ean,unit,location_id', 'stockItem.location:id,name', 'deliveryItem:id,delivery_id'])
            ->orderBy('id')
            ->get();

        $headers = [
            'id_partii',
            'placowka',
            'id_pozycji_magazynowej',
            'nazwa_pozycji',
            'wariant',
            'kod_ean',
            'jednostka',
            'id_dostawy',
            'nr_partii',
            'dokument_pochodzenia',
            'data_przyjecia',
            'data_waznosci',
            'ilosc_poczatkowa',
            'pozostalo_sprzedaz',
            'pozostalo_kwarantanna',
            'cena_zakupu_netto_zl',
            'cena_zakupu_brutto_zl',
        ];

        $rows = [];
        foreach ($batches as $batch) {
            $item = $batch->stockItem;
            $rows[] = [
                (string) $batch->id,
                self::text($item->location->name),
                (string) $batch->stock_item_id,
                self::text($item->name),
                self::text($item->variant),
                self::text($item->ean ?? ''),
                $item->unit->label(),
                $batch->deliveryItem !== null ? (string) $batch->deliveryItem->delivery_id : '',
                self::text($batch->batch_code ?? ''),
                self::text($batch->origin_doc_ref ?? ''),
                self::dt($batch->received_at, $tz),
                $batch->expires_at?->toDateString() ?? '',
                (string) $batch->initial_qty,
                (string) $batch->remaining_sellable_qty,
                (string) $batch->remaining_quarantine_qty,
                CsvFormatter::zl($batch->unit_cost_net_grosze),
                CsvFormatter::zl($batch->unit_cost_gross_grosze),
            ];
        }

        return [CsvFormatter::document($headers, $rows, preserveSignedNumbers: true), count($rows)];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function buildStockLossesCsv(Shop $shop, string $tz): array
    {
        $losses = StockLoss::query()
            ->where('shop_id', $shop->id)
            ->with(['location:id,name', 'stockItem:id,name,variant,ean,unit', 'batch:id,batch_code,origin_doc_ref', 'recorder:id,name'])
            ->orderBy('id')
            ->get();

        $headers = [
            'id_straty',
            'nr_protokolu',
            'data_protokolu',
            'data_zdarzenia',
            'placowka',
            'id_pozycji_magazynowej',
            'nazwa_pozycji',
            'wariant',
            'kod_ean',
            'pula',
            'ilosc',
            'jednostka',
            'powod',
            'nr_partii',
            'dokument_pochodzenia',
            'id_zamowienia',
            'cena_zakupu_netto_zl',
            'wartosc_netto_zl',
            'zapisal',
            'uwagi',
            'utylizacja',
        ];

        $rows = [];
        foreach ($losses as $loss) {
            $allocations = $loss->batch_allocations ?? [];
            $batchCode = $loss->batch->batch_code ?? ($allocations[0]['batch_code'] ?? '');
            $originDocRef = $loss->batch->origin_doc_ref ?? ($allocations[0]['origin_doc_ref'] ?? '');

            $rows[] = [
                (string) $loss->id,
                self::text($loss->protocol_no ?? ''),
                self::dt($loss->protocol_generated_at, $tz),
                self::dt($loss->occurred_at, $tz),
                self::text($loss->location->name),
                (string) $loss->stock_item_id,
                self::text($loss->stockItem->name),
                self::text($loss->stockItem->variant),
                self::text($loss->stockItem->ean ?? ''),
                $loss->source_pool->label(),
                (string) $loss->qty,
                $loss->stockItem->unit->label(),
                $loss->reason_code->label(),
                self::text((string) $batchCode),
                self::text((string) $originDocRef),
                $loss->order_id !== null ? (string) $loss->order_id : '',
                CsvFormatter::zl($loss->unit_cost_net_grosze),
                CsvFormatter::zl($loss->total_cost_net_grosze),
                self::text($loss->recorder->name ?? ''),
                self::text($loss->note ?? ''),
                self::text($loss->disposal_note ?? ''),
            ];
        }

        return [CsvFormatter::document($headers, $rows, preserveSignedNumbers: true), count($rows)];
    }

    /**
     * @return array{0: string, 1: int, 2: list<array{file_name: string, description: string, content: string, rows: int}>}
     */
    private function buildStocktakesCsv(Shop $shop, string $tz): array
    {
        $stocktakes = Stocktake::query()
            ->where('shop_id', $shop->id)
            ->with(['location:id,name', 'opener:id,name', 'closer:id,name', 'lines.stockItem.location:id,name'])
            ->orderBy('id')
            ->get();

        $headers = [
            'id_spisu',
            'nazwa',
            'data_spisu',
            'stan',
            'placowka',
            'zakres',
            'otworzyl',
            'otwarto',
            'zamknal',
            'zamknieto',
            'anulowano',
            'liczba_pozycji',
            'uwagi',
            'plik_arkusza',
        ];

        $rows = [];
        $sheets = [];

        foreach ($stocktakes as $stocktake) {
            $sheetFileName = sprintf('inwentaryzacje/spis-%d.csv', $stocktake->id);
            $lines = $stocktake->lines;
            $liveMovements = $stocktake->isClosed()
                ? []
                : $stocktake->movementsSinceSnapshot(
                    $lines->pluck('stock_item_id')->map(static fn (mixed $id): int => (int) $id)->values()->all(),
                );

            $sheetContent = CsvFormatter::UTF8_BOM.StocktakeCsvExporter::export($shop, $stocktake, $lines, $liveMovements);

            $sheets[] = [
                'file_name' => $sheetFileName,
                'description' => sprintf('Arkusz spisu z natury #%d (%s)', $stocktake->id, $stocktake->stocktake_date->toDateString()),
                'content' => $sheetContent,
                'rows' => $lines->count(),
            ];

            $rows[] = [
                (string) $stocktake->id,
                self::text($stocktake->name),
                $stocktake->stocktake_date->toDateString(),
                $stocktake->state->label(),
                self::text($stocktake->location->name ?? 'Cały sklep'),
                self::text($stocktake->scopeLabel()),
                self::text($stocktake->opener->name ?? ''),
                self::dt($stocktake->opened_at, $tz),
                self::text($stocktake->closer->name ?? ''),
                self::dt($stocktake->closed_at, $tz),
                self::dt($stocktake->cancelled_at, $tz),
                (string) $lines->count(),
                self::text($stocktake->note ?? ''),
                $sheetFileName,
            ];
        }

        return [
            CsvFormatter::document($headers, $rows, preserveSignedNumbers: true),
            count($rows),
            $sheets,
        ];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function buildCashflowCsv(Shop $shop, string $tz): array
    {
        $entries = CashflowEntry::query()
            ->where('shop_id', $shop->id)
            ->with('location:id,name')
            ->orderBy('occurred_on')
            ->orderBy('id')
            ->get();

        $today = now()->setTimezone($tz)->toDateString();
        $first = $entries->first();
        $last = $entries->last();
        $fromDate = $first !== null ? $first->occurred_on->toDateString() : $today;
        $toDate = $last !== null ? $last->occurred_on->toDateString() : $today;

        $counterCogsNet = (int) CounterSale::query()
            ->where('shop_id', $shop->id)
            ->whereNull('voided_at')
            ->sum('cost_net_grosze');

        $report = CashflowSummaryCalculator::summarize(
            shopId: $shop->id,
            fromDate: $fromDate,
            toDate: $toDate,
            entries: $entries,
            cogsNetGrosze: $counterCogsNet,
        );

        $csv = CsvFormatter::UTF8_BOM.CashflowCsvExporter::export($shop, $report, $entries);

        return [$csv, $entries->count()];
    }

    /**
     * @return array{0: string, 1: int, 2: string, 3: int}
     */
    private function buildCounterSalesCsv(Shop $shop, string $tz): array
    {
        $sales = CounterSale::query()
            ->where('shop_id', $shop->id)
            ->with(['location:id,name', 'seller:id,name', 'voider:id,name', 'items'])
            ->orderBy('id')
            ->get();

        $saleHeaders = [
            'id_sprzedazy',
            'nr_dokumentu',
            'placowka',
            'metoda_platnosci',
            'kwota_brutto_zl',
            'koszt_netto_zl',
            'koszt_brutto_zl',
            'sprzedal',
            'data_sprzedazy',
            'storno',
            'data_storna',
            'stornujacy',
            'powod_storna',
        ];

        $itemHeaders = [
            'id_pozycji',
            'id_sprzedazy',
            'nr_dokumentu',
            'id_pozycji_magazynowej',
            'nazwa',
            'wariant',
            'jednostka',
            'ilosc',
            'cena_jednostkowa_brutto_zl',
            'wartosc_brutto_zl',
            'stawka_vat',
            'koszt_netto_zl',
            'koszt_brutto_zl',
        ];

        $saleRows = [];
        $itemRows = [];

        foreach ($sales as $sale) {
            $saleRows[] = [
                (string) $sale->id,
                self::text($sale->sale_no),
                self::text($sale->location->name),
                $sale->payment_method->label(),
                CsvFormatter::zl($sale->total_gross_grosze),
                CsvFormatter::zl($sale->cost_net_grosze),
                CsvFormatter::zl($sale->cost_gross_grosze),
                self::text($sale->seller->name ?? ''),
                self::dt($sale->sold_at, $tz),
                $sale->isVoided() ? 'tak' : 'nie',
                self::dt($sale->voided_at, $tz),
                self::text($sale->voider->name ?? ''),
                self::text($sale->void_reason ?? ''),
            ];

            foreach ($sale->items as $item) {
                $itemRows[] = [
                    (string) $item->id,
                    (string) $sale->id,
                    self::text($sale->sale_no),
                    (string) $item->stock_item_id,
                    self::text($item->name_snapshot),
                    self::text($item->variant_snapshot),
                    $item->unit_snapshot->label(),
                    (string) $item->qty,
                    CsvFormatter::zl($item->unit_price_gross_grosze),
                    CsvFormatter::zl($item->line_total_gross_grosze),
                    $item->vat_rate->label(),
                    CsvFormatter::zl($item->cost_net_grosze),
                    CsvFormatter::zl($item->cost_gross_grosze),
                ];
            }
        }

        return [
            CsvFormatter::document($saleHeaders, $saleRows, preserveSignedNumbers: true),
            count($saleRows),
            CsvFormatter::document($itemHeaders, $itemRows, preserveSignedNumbers: true),
            count($itemRows),
        ];
    }

    /**
     * @param  list<array{name: string, description: string, rows: int}>  $manifest
     */
    private function buildReadme(Shop $shop, CarbonInterface $generatedAt, string $tz, array $manifest): string
    {
        $generatedLocal = Carbon::instance($generatedAt)->setTimezone($tz)->format('Y-m-d H:i:s');

        $lines = [
            'Aikwarium — pełny eksport danych sklepu (archiwum ZIP)',
            '=====================================================',
            '',
            "Sklep: {$shop->name}",
            "NIP: {$shop->nip}",
            "ID sklepu: {$shop->id}",
            "Data wygenerowania: {$generatedLocal} ({$tz})",
            '',
            self::DISCLAIMER,
            '',
            'Format plików:',
            '- Kodowanie: UTF-8 z BOM (gotowe do bezpośredniego otwarcia w programie Excel).',
            '- Separator kolumn: średnik (;).',
            '- Kwoty: w złotych z groszami (przecinek jako separator dziesiętny).',
            "- Daty i godziny: strefa czasowa {$tz}.",
            '- Ochrona danych (RODO): zamówienia zanonimizowane lub po upływie okresu przechowywania danych mają wyczyszczone dane kontaktowe i treść wiadomości.',
            '',
            'Lista plików w archiwum:',
            '- CZYTAJ-MNIE.txt — ten opis zawartości archiwum',
        ];

        foreach ($manifest as $item) {
            $lines[] = sprintf('- %s — %s (wierszy: %d)', $item['name'], $item['description'], $item['rows']);
        }

        return implode("\n", $lines)."\n";
    }

    private static function text(string $value): string
    {
        return CsvFormatter::guardFormula($value);
    }

    private static function dt(?CarbonInterface $value, string $tz): string
    {
        if ($value === null) {
            return '';
        }

        return Carbon::instance($value)->setTimezone($tz)->format('Y-m-d H:i:s');
    }

    private static function rawDt(mixed $value, string $tz): string
    {
        if (! is_string($value) || trim($value) === '') {
            return '';
        }

        return Carbon::parse($value, 'UTC')->setTimezone($tz)->format('Y-m-d H:i:s');
    }
}
