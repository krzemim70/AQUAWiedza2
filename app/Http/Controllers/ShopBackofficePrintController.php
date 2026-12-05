<?php

namespace App\Http\Controllers;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\Shops\Access;
use App\Domain\Shops\Actions\BuildCashflowReport;
use App\Domain\Shops\Backoffice\CashflowCsvExporter;
use App\Domain\Shops\Backoffice\DeliveryCsv;
use App\Domain\Shops\Backoffice\EanBarcodeSvg;
use App\Domain\Shops\Backoffice\StocktakeCsvExporter;
use App\Domain\Shops\Data\LossProtocol;
use App\Domain\Shops\EanNumber;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockLoss;
use App\Domain\Shops\Models\Stocktake;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/** Wydruki HTML/PDF oraz eksporty CSV zaplecza magazynowego sklepu (etykiety EAN, protokół strat RW, wzór PZ). */
class ShopBackofficePrintController
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
        private Catalog $catalog,
    ) {}

    public function labels(Request $request, Shop $shop): View
    {
        $actor = $this->authorizeRead($request, $shop);

        $rawIds = [];
        if ($request->filled('item')) {
            $rawIds[] = (string) $request->query('item');
        }
        if ($request->filled('ids')) {
            $idsParam = $request->query('ids');
            if (is_array($idsParam)) {
                foreach ($idsParam as $id) {
                    $rawIds[] = (string) $id;
                }
            } elseif (is_string($idsParam)) {
                foreach (explode(',', $idsParam) as $part) {
                    $rawIds[] = $part;
                }
            }
        }

        $ids = [];
        foreach ($rawIds as $candidate) {
            $trimmed = trim($candidate);
            if ($trimmed !== '' && ctype_digit($trimmed) && (int) $trimmed > 0) {
                $ids[] = (int) $trimmed;
            }
        }
        $ids = array_values(array_unique($ids));
        abort_if($ids === [], 404, 'Wskaż co najmniej jedną pozycję magazynową do wydruku etykiet.');

        $items = StockItem::query()
            ->with('location')
            ->where('shop_id', $shop->id)
            ->whereIn('id', $ids)
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        abort_if($items->count() !== count($ids), 404, 'Część wskazanych pozycji nie należy do tego sklepu.');

        $copies = max(1, min((int) $request->query('copies', 1), 50));
        $codeType = in_array($request->query('code_type'), ['auto', 'internal', 'manufacturer'], true)
            ? (string) $request->query('code_type')
            : 'auto';

        $labels = [];
        foreach ($items as $item) {
            $internalCode = $item->internal_ean13 ?: EanNumber::forStockItem($item->id);
            $barcodeValue = match ($codeType) {
                'internal' => $internalCode,
                'manufacturer' => $item->ean ?: $internalCode,
                default => $internalCode,
            };

            $svg = EanBarcodeSvg::render($barcodeValue);
            $catalogMeta = $this->catalogLabelMeta($item);

            for ($i = 0; $i < $copies; $i++) {
                $labels[] = [
                    'item' => $item,
                    'barcode' => $barcodeValue,
                    'barcode_svg' => $svg,
                    'is_internal' => $barcodeValue === $internalCode,
                    'catalog_meta' => $catalogMeta,
                ];
            }
        }

        return view('shops.stock-labels-print', [
            'shop' => $shop,
            'actor' => $actor,
            'labels' => $labels,
            'copies' => $copies,
            'codeType' => $codeType,
            'ids' => $ids,
        ]);
    }

    public function lossProtocol(Request $request, Shop $shop): View|Response
    {
        $this->authorizeRead($request, $shop);

        $protocolNo = trim((string) $request->query('protocol', ''));
        abort_if($protocolNo === '', 404, 'Podaj numer protokołu strat RW.');

        $losses = StockLoss::query()
            ->with(['stockItem', 'batch', 'location', 'recorder'])
            ->where('shop_id', $shop->id)
            ->where('protocol_no', $protocolNo)
            ->orderBy('id')
            ->get();

        abort_if($losses->isEmpty(), 404, 'Nie znaleziono protokołu strat o podanym numerze.');

        if ($request->query('format') === 'csv') {
            $csv = $this->buildLossProtocolCsv($protocolNo, $losses->all());

            return response("\xEF\xBB\xBF".$csv, 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="protokol-rw-'.preg_replace('/[^A-Za-z0-9_-]+/', '-', $protocolNo).'.csv"',
            ]);
        }

        $first = $losses->first();

        return view('shops.loss-protocol-print', [
            'shop' => $shop,
            'protocolNo' => $protocolNo,
            'location' => $first->location,
            'generatedAt' => $first->protocol_generated_at ?? $first->occurred_at,
            'losses' => $losses,
            'totalQty' => (int) $losses->sum('qty'),
            'totalNetGrosze' => (int) $losses->sum('total_cost_net_grosze'),
            'disclaimer' => LossProtocol::OPERATIONAL_DISCLAIMER,
        ]);
    }

    public function deliveryCsvTemplate(Request $request, Shop $shop): Response
    {
        $this->authorizeRead($request, $shop);

        return response("\xEF\xBB\xBF".DeliveryCsv::template(), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="wzor-dostawy-pz.csv"',
        ]);
    }

    public function stockCsv(Request $request, Shop $shop): Response
    {
        $this->authorizeRead($request, $shop);

        $items = StockItem::query()
            ->with('location:id,name')
            ->where('shop_id', $shop->id)
            ->orderBy('location_id')
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        $rows = [
            implode(';', [
                'kod_wewnetrzny',
                'kod_ean',
                'sku',
                'id_katalogu',
                'nazwa',
                'wariant',
                'placowka',
                'jednostka',
                'vat',
                'cena_detaliczna_zl',
                'na_sprzedazy',
                'kwarantanna',
                'rezerwacje',
                'stan_minimalny',
                'aktywna',
            ]),
        ];

        foreach ($items as $item) {
            $fields = [
                $item->internal_ean13 ?? '',
                $item->ean ?? '',
                $item->sku ?? '',
                $item->legacy_id ?? '',
                $item->name,
                $item->variant,
                $item->location->name ?? '',
                $item->unit->label(),
                $item->vat_rate->value,
                number_format($item->retail_price_grosze / 100, 2, ',', ''),
                (string) $item->sellable_qty,
                (string) $item->quarantine_qty,
                (string) $item->reserved_qty,
                (string) $item->min_qty,
                $item->active ? 'tak' : 'nie',
            ];

            $rows[] = implode(';', array_map(static function (string $value): string {
                if (str_contains($value, ';') || str_contains($value, '"') || str_contains($value, "\n")) {
                    return '"'.str_replace('"', '""', $value).'"';
                }

                return $value;
            }, $fields));
        }

        return response("\xEF\xBB\xBF".implode("\n", $rows)."\n", 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="kartoteka-magazynowa-'.$shop->id.'.csv"',
        ]);
    }

    public function cashflowCsv(Request $request, Shop $shop): Response
    {
        $actor = $this->authorizeRead($request, $shop);
        [$from, $to, $locationId] = $this->resolveCashflowPeriod($request, $shop);

        $builder = app(BuildCashflowReport::class);
        $report = $builder->handle($actor, $shop, $from, $to, $locationId);
        $entries = $builder->entriesForPeriod($shop->id, $report->fromDate, $report->toDate, $locationId);
        $csv = CashflowCsvExporter::export($shop, $report, $entries);

        return response("\xEF\xBB\xBF".$csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="przeplywy-'.$shop->id.'-'.$report->fromDate.'-'.$report->toDate.'.csv"',
        ]);
    }

    public function cashflowPrint(Request $request, Shop $shop): View
    {
        $actor = $this->authorizeRead($request, $shop);
        [$from, $to, $locationId] = $this->resolveCashflowPeriod($request, $shop);

        $builder = app(BuildCashflowReport::class);
        $report = $builder->handle($actor, $shop, $from, $to, $locationId);
        $entries = $builder->entriesForPeriod($shop->id, $report->fromDate, $report->toDate, $locationId);
        $location = $locationId !== null ? Location::where('shop_id', $shop->id)->find($locationId) : null;

        return view('shops.cashflow-report-print', [
            'shop' => $shop,
            'location' => $location,
            'report' => $report,
            'entries' => $entries,
        ]);
    }

    public function stocktakePrint(Request $request, Shop $shop, Stocktake $stocktake): View
    {
        $this->authorizeRead($request, $shop);
        abort_if($stocktake->shop_id !== $shop->id, 404, 'Spis z natury nie należy do tego sklepu.');

        $stocktake->load(['location', 'opener', 'closer', 'lines.stockItem.location']);
        $lines = $stocktake->lines;
        $liveMovements = $stocktake->isClosed()
            ? []
            : $stocktake->movementsSinceSnapshot(
                $lines->pluck('stock_item_id')->map(static fn (mixed $id): int => (int) $id)->values()->all(),
            );

        $sheet = StocktakeCsvExporter::buildSheet($stocktake, $lines, $liveMovements);

        return view('shops.stocktake-print', [
            'shop' => $shop,
            'stocktake' => $stocktake,
            'rows' => $sheet['rows'],
            'totals' => $sheet['totals'],
            'disclaimer' => Stocktake::OPERATIONAL_DISCLAIMER,
        ]);
    }

    public function stocktakeCsv(Request $request, Shop $shop, Stocktake $stocktake): Response
    {
        $this->authorizeRead($request, $shop);
        abort_if($stocktake->shop_id !== $shop->id, 404, 'Spis z natury nie należy do tego sklepu.');

        $stocktake->load(['location', 'opener', 'closer', 'lines.stockItem.location']);
        $lines = $stocktake->lines;
        $liveMovements = $stocktake->isClosed()
            ? []
            : $stocktake->movementsSinceSnapshot(
                $lines->pluck('stock_item_id')->map(static fn (mixed $id): int => (int) $id)->values()->all(),
            );

        $csv = StocktakeCsvExporter::export($shop, $stocktake, $lines, $liveMovements);
        $dateSlug = $stocktake->stocktake_date->toDateString();

        return response("\xEF\xBB\xBF".$csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"spis-z-natury-{$stocktake->id}-{$dateSlug}.csv\"",
        ]);
    }

    /**
     * @return array{0: Carbon, 1: Carbon, 2: int|null}
     */
    private function resolveCashflowPeriod(Request $request, Shop $shop): array
    {
        $tz = (string) config('app.display_timezone', 'Europe/Warsaw');
        $nowLocal = now()->setTimezone($tz);

        $rawFrom = trim((string) $request->query('from', ''));
        $rawTo = trim((string) $request->query('to', ''));

        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawFrom) === 1
            ? Carbon::parse($rawFrom, $tz)->startOfDay()
            : $nowLocal->copy()->startOfMonth();
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawTo) === 1
            ? Carbon::parse($rawTo, $tz)->startOfDay()
            : $nowLocal->copy()->endOfMonth()->startOfDay();

        $rawLocation = $request->query('location_id');
        $locationId = null;
        if (is_numeric($rawLocation) && (int) $rawLocation > 0) {
            $candidate = (int) $rawLocation;
            abort_unless(
                Location::where('shop_id', $shop->id)->whereKey($candidate)->exists(),
                404,
                'Wskazana placówka nie należy do tego sklepu.',
            );
            $locationId = $candidate;
        }

        return [$from, $to, $locationId];
    }

    private function authorizeRead(Request $request, Shop $shop): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeRead, ['shop_id' => $shop->id]);
        abort_unless($decision->allowed, 403, $decision->message ?? 'Brak dostępu do odczytu modułu magazynu.');

        if (! $actor->is_admin) {
            $this->access->authorizeBackofficeRead($actor, $shop);
        }

        return $actor;
    }

    /**
     * @return array{latin: string|null, params: list<string>}
     */
    private function catalogLabelMeta(StockItem $item): array
    {
        if ($item->area === null || $item->legacy_id === null) {
            return ['latin' => null, 'params' => []];
        }

        $entry = $this->catalog->find($item->area, $item->legacy_id);
        if ($entry === null) {
            return ['latin' => null, 'params' => []];
        }

        $params = [];
        foreach (['Temperatura' => '°C', 'pH' => '', 'Wielkość akwarium' => '', 'Rozmiar' => ''] as $key => $suffix) {
            $raw = trim((string) ($entry->fields[$key] ?? ''));
            if ($raw !== '' && $raw !== '-') {
                $params[] = $key.': '.$raw.($suffix !== '' && ! str_contains($raw, '°') ? $suffix : '');
            }
        }

        return [
            'latin' => $entry->nameLatin,
            'params' => array_slice($params, 0, 3),
        ];
    }

    /**
     * @param  list<StockLoss>  $losses
     */
    private function buildLossProtocolCsv(string $protocolNo, array $losses): string
    {
        $rows = [
            implode(';', [
                'nr_protokolu',
                'data_zdarzenia',
                'pozycja',
                'wariant',
                'pula',
                'ilosc',
                'jednostka',
                'powod',
                'nr_partii',
                'dokument_pochodzenia',
                'id_zamowienia',
                'cena_netto_grosze',
                'wartosc_netto_grosze',
                'uwagi',
                'utylizacja',
            ]),
        ];

        foreach ($losses as $loss) {
            $allocations = $loss->batch_allocations ?? [];
            $fields = [
                $protocolNo,
                $loss->occurred_at->format('Y-m-d H:i:s'),
                $loss->stockItem->name,
                $loss->stockItem->variant,
                $loss->source_pool->label(),
                (string) $loss->qty,
                $loss->stockItem->unit->label(),
                $loss->reason_code->label(),
                $loss->batch->batch_code ?? ($allocations[0]['batch_code'] ?? ''),
                $loss->batch->origin_doc_ref ?? ($allocations[0]['origin_doc_ref'] ?? ''),
                $loss->order_id !== null ? (string) $loss->order_id : '',
                (string) $loss->unit_cost_net_grosze,
                (string) $loss->total_cost_net_grosze,
                $loss->note ?? '',
                $loss->disposal_note ?? '',
            ];

            $rows[] = implode(';', array_map(static function (string $value): string {
                if (str_contains($value, ';') || str_contains($value, '"') || str_contains($value, "\n")) {
                    return '"'.str_replace('"', '""', $value).'"';
                }

                return $value;
            }, $fields));
        }

        return implode("\n", $rows)."\n";
    }
}
