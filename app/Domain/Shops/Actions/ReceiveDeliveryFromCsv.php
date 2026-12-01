<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Data\CatalogEntry;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\Backoffice\DeliveryCsv;
use App\Domain\Shops\Backoffice\VatCalculator;
use App\Domain\Shops\Data\DeliveryCsvImportData;
use App\Domain\Shops\Data\DeliveryData;
use App\Domain\Shops\Data\DeliveryLineData;
use App\Domain\Shops\Data\ParsedDeliveryCsvRow;
use App\Domain\Shops\EanNumber;
use App\Domain\Shops\Models\Delivery;
use App\Domain\Shops\Models\DeliverySource;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockMovement;
use App\Domain\Shops\Models\StockUnit;
use App\Domain\Shops\Models\VatRate;
use App\Domain\Shops\OfferImport\ImportRow;
use App\Models\User;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Przyjmuje dostawę PZ z pliku CSV hurtowni (UTF-8 / Windows-1250).
 * Dopasowuje pozycje po kodzie EAN (`29...` lub fabrycznym), rekordzie katalogu lub nazwie,
 * opcjonalnie zakłada brakujące pozycje kartoteki i atomowo tworzy dokument oraz partie FEFO.
 */
class ReceiveDeliveryFromCsv
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
        private Settings $settings,
        private Catalog $catalog,
        private DeliveryCsv $csv,
        private ReceiveDelivery $receiveDelivery,
    ) {}

    public function handle(User $actor, Shop $shop, DeliveryCsvImportData $data): Delivery
    {
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do zapisu w module magazynu.');
        $this->access->authorizeBackofficeWrite($actor, $shop);

        /** @var array<string, mixed> $csvLimits */
        $csvLimits = $this->settings->get(SettingKey::ShopCsvImport) + SettingKey::ShopCsvImport->default();
        /** @var array<string, mixed> $bounds */
        $bounds = $this->settings->get(SettingKey::ShopOfferBounds);

        try {
            $parsed = $this->csv->parse(
                bytes: $data->csvBytes,
                maxBytes: (int) $csvLimits['max_bytes'],
                maxRows: (int) $csvLimits['max_rows'],
                maxQty: (int) $bounds['max_qty'],
                maxPriceGrosze: (int) $bounds['max_price_grosze'],
            );
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        if ($parsed['errors'] !== []) {
            $messages = [];
            foreach ($parsed['errors'] as $line => $lineErrors) {
                $messages["rows.{$line}"] = array_map(
                    static fn (string $error): string => "Wiersz {$line}: {$error}",
                    $lineErrors,
                );
            }

            throw ValidationException::withMessages($messages);
        }

        $idempotencyKey = $data->idempotencyKey === null ? null : trim($data->idempotencyKey);
        $idempotencyKey = $idempotencyKey === '' ? null : $idempotencyKey;

        return DB::transaction(function () use ($actor, $shop, $data, $parsed, $idempotencyKey): Delivery {
            $lockedShop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->access->authorizeBackofficeWrite($actor, $lockedShop);

            if ($idempotencyKey !== null) {
                $existing = Delivery::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->with(['items.batch', 'supplier'])
                    ->first();

                if ($existing !== null) {
                    return $existing;
                }
            }

            if (! Location::where('shop_id', $lockedShop->id)->whereKey($data->locationId)->where('active', true)->exists()) {
                throw ValidationException::withMessages(['location_id' => 'Wybierz czynną placówkę swojego sklepu.']);
            }

            $needsCatalog = false;
            foreach ($parsed['rows'] as $row) {
                if ($row->catalogId !== null) {
                    $needsCatalog = true;
                    break;
                }
            }

            [$catalogIds, $catalogNames] = $needsCatalog ? $this->catalogIndex() : [[], []];

            $resolveErrors = [];
            $lines = [];
            /** @var array<string, StockItem> $createdInBatch */
            $createdInBatch = [];

            foreach ($parsed['rows'] as $row) {
                $resolved = $this->resolveStockItem(
                    actor: $actor,
                    shop: $lockedShop,
                    locationId: $data->locationId,
                    row: $row,
                    autoCreate: $data->autoCreateStockItems,
                    catalogIds: $catalogIds,
                    catalogNames: $catalogNames,
                    createdInBatch: $createdInBatch,
                );

                if ($resolved['item'] === null) {
                    $resolveErrors["rows.{$row->line}"][] = "Wiersz {$row->line}: ".($resolved['error'] ?? 'Nie można dopasować pozycji kartoteki.');

                    continue;
                }

                $item = $resolved['item'];
                $expiresAt = $row->expiresAt !== null
                    ? DateTimeImmutable::createFromFormat('!Y-m-d', $row->expiresAt) ?: null
                    : null;

                $lines[] = new DeliveryLineData(
                    stockItemId: $item->id,
                    qty: $row->qty,
                    unitCostNetGrosze: $row->unitCostNetGrosze,
                    unitCostGrossGrosze: $row->unitCostGrossGrosze,
                    vatRate: $row->vatRate,
                    expiresAt: $expiresAt,
                    toQuarantine: $row->toQuarantine,
                    batchCode: $row->batchCode,
                    originDocRef: $row->originDocRef,
                    retailPriceGrosze: $row->retailPriceGrosze,
                    updateOfferPrice: $data->updateOfferPrices,
                );
            }

            if ($resolveErrors !== []) {
                throw ValidationException::withMessages($resolveErrors);
            }

            return $this->receiveDelivery->receiveLocked(
                actor: $actor,
                shop: $lockedShop,
                data: new DeliveryData(
                    locationId: $data->locationId,
                    docNumber: $data->docNumber,
                    issuedOn: $data->issuedOn,
                    lines: $lines,
                    supplierId: $data->supplierId,
                    dueOn: $data->dueOn,
                    receivedAt: $data->receivedAt,
                    ksefRef: null,
                    note: $data->note,
                    source: DeliverySource::Csv,
                    idempotencyKey: $idempotencyKey,
                ),
            );
        });
    }

    /**
     * @param  array<string, CatalogEntry>  $catalogIds
     * @param  array<string, array<string, CatalogEntry>>  $catalogNames
     * @param  array<string, StockItem>  $createdInBatch
     * @return array{item: StockItem|null, error: string|null}
     */
    private function resolveStockItem(
        User $actor,
        Shop $shop,
        int $locationId,
        ParsedDeliveryCsvRow $row,
        bool $autoCreate,
        array $catalogIds,
        array $catalogNames,
        array &$createdInBatch,
    ): array {
        $variantKey = ImportRow::variantKey($row->variant);

        if ($row->ean !== null) {
            $parsedInternalId = EanNumber::parseStockItemId($row->ean);
            if ($parsedInternalId !== null) {
                $internal = StockItem::query()
                    ->where('shop_id', $shop->id)
                    ->where('location_id', $locationId)
                    ->whereKey($parsedInternalId)
                    ->where('internal_ean13', $row->ean)
                    ->first();

                if ($internal === null) {
                    return [
                        'item' => null,
                        'error' => "Nie znaleziono pozycji magazynowej dla kodu wewnętrznego {$row->ean} w tej placówce.",
                    ];
                }

                return ['item' => $internal, 'error' => null];
            }

            $eanCacheKey = 'ean:'.$row->ean;
            if (isset($createdInBatch[$eanCacheKey])) {
                return ['item' => $createdInBatch[$eanCacheKey], 'error' => null];
            }

            $byEan = StockItem::query()
                ->where('shop_id', $shop->id)
                ->where('location_id', $locationId)
                ->where('ean', $row->ean)
                ->limit(2)
                ->get();

            if ($byEan->count() === 1) {
                return ['item' => $byEan->first(), 'error' => null];
            }
            if ($byEan->count() > 1) {
                return [
                    'item' => null,
                    'error' => "Kod EAN {$row->ean} pasuje do kilku pozycji w placówce — użyj kodu wewnętrznego 29… albo identyfikatora katalogu.",
                ];
            }
        }

        $catalogEntry = null;
        if ($row->catalogId !== null) {
            $found = $this->findCatalogEntry($row->catalogId, $catalogIds, $catalogNames);
            if ($found['entry'] === null) {
                return ['item' => null, 'error' => $found['error']];
            }
            $catalogEntry = $found['entry'];

            $catCacheKey = "cat:{$catalogEntry->area->value}:{$catalogEntry->id}:{$variantKey}";
            if (isset($createdInBatch[$catCacheKey])) {
                return ['item' => $createdInBatch[$catCacheKey], 'error' => null];
            }

            $byCatalog = StockItem::query()
                ->where('shop_id', $shop->id)
                ->where('location_id', $locationId)
                ->where('area', $catalogEntry->area->value)
                ->where('legacy_id', $catalogEntry->id)
                ->where('variant_key', $variantKey)
                ->first();

            if ($byCatalog !== null) {
                return ['item' => $byCatalog, 'error' => null];
            }
        }

        if ($row->name !== null) {
            $nameCacheKey = 'name:'.ImportRow::variantKey($row->name).':'.$variantKey;
            if (isset($createdInBatch[$nameCacheKey])) {
                return ['item' => $createdInBatch[$nameCacheKey], 'error' => null];
            }

            $byName = StockItem::query()
                ->where('shop_id', $shop->id)
                ->where('location_id', $locationId)
                ->where('name', $row->name)
                ->where('variant_key', $variantKey)
                ->limit(2)
                ->get();

            if ($byName->count() === 1) {
                return ['item' => $byName->first(), 'error' => null];
            }
            if ($byName->count() > 1) {
                return [
                    'item' => null,
                    'error' => "Nazwa „{$row->name}” pasuje do kilku pozycji w placówce — doprecyzuj kod EAN lub wariant.",
                ];
            }
        }

        if (! $autoCreate) {
            return [
                'item' => null,
                'error' => 'Nie znaleziono pasującej pozycji w kartotece magazynowej tej placówki.',
            ];
        }

        $itemName = $row->name ?? $catalogEntry?->name;
        if ($itemName === null || trim($itemName) === '') {
            return [
                'item' => null,
                'error' => 'Podaj nazwę pozycji albo prawidłowe id_katalogu, aby utworzyć nową pozycję w kartotece.',
            ];
        }

        $vatRate = $row->vatRate ?? VatRate::Rate23;
        $unitGross = $row->unitCostGrossGrosze ?? VatCalculator::grossFromNet($row->unitCostNetGrosze, $vatRate);
        $now = now();

        $created = StockItem::create([
            'shop_id' => $shop->id,
            'location_id' => $locationId,
            'area' => $catalogEntry?->area,
            'legacy_id' => $catalogEntry?->id,
            'variant' => $row->variant,
            'variant_key' => $variantKey,
            'name' => $itemName,
            'sku' => null,
            'ean' => $row->ean,
            'unit' => StockUnit::Pcs,
            'vat_rate' => $vatRate,
            'retail_price_grosze' => $row->retailPriceGrosze ?? $unitGross,
            'last_cost_net_grosze' => $row->unitCostNetGrosze,
            'last_cost_gross_grosze' => $unitGross,
            'sellable_qty' => 0,
            'quarantine_qty' => 0,
            'reserved_qty' => 0,
            'min_qty' => 0,
            'tracks_batches' => $row->expiresAt !== null || $row->toQuarantine || $row->batchCode !== null || $row->originDocRef !== null,
            'version' => 1,
            'active' => true,
        ]);

        $created->forceFill(['internal_ean13' => EanNumber::forStockItem($created->id)])->save();

        StockMovement::create([
            'shop_id' => $shop->id,
            'offer_id' => null,
            'stock_item_id' => $created->id,
            'kind' => 'opening',
            'delta_free' => 0,
            'delta_reserved' => 0,
            'delta_quarantine' => 0,
            'free_after' => 0,
            'reserved_after' => 0,
            'quarantine_after' => 0,
            'actor_id' => $actor->id,
            'reason' => 'Założenie pozycji z importu dostawy CSV',
            'idempotency_key' => null,
            'occurred_at' => $now,
        ]);

        if ($row->ean !== null) {
            $createdInBatch['ean:'.$row->ean] = $created;
        }
        if ($catalogEntry !== null) {
            $createdInBatch["cat:{$catalogEntry->area->value}:{$catalogEntry->id}:{$variantKey}"] = $created;
        }
        $createdInBatch['name:'.ImportRow::variantKey($itemName).':'.$variantKey] = $created;

        return ['item' => $created, 'error' => null];
    }

    /**
     * @return array{0: array<string, CatalogEntry>, 1: array<string, array<string, CatalogEntry>>}
     */
    private function catalogIndex(): array
    {
        $ids = [];
        $names = [];
        $batch = $this->catalog->activeBatchId();
        if ($batch === null) {
            return [$ids, $names];
        }

        foreach (Area::cases() as $area) {
            foreach ($this->catalog->snapshot($area, $batch) as $entry) {
                $id = Str::lower($entry->id);
                $ids[$id] = $entry;
                foreach ([$entry->name, $entry->nameLatin] as $name) {
                    if ($name !== null && $name !== '') {
                        $names[ImportRow::variantKey($name)][$area->value.':'.$id] = $entry;
                    }
                }
            }
        }

        return [$ids, $names];
    }

    /**
     * @param  array<string, CatalogEntry>  $ids
     * @param  array<string, array<string, CatalogEntry>>  $names
     * @return array{entry: CatalogEntry|null, error: string|null}
     */
    private function findCatalogEntry(string $value, array $ids, array $names): array
    {
        $key = ImportRow::variantKey($value);
        if (isset($ids[$key])) {
            return ['entry' => $ids[$key], 'error' => null];
        }

        $matches = $names[$key] ?? [];
        if (count($matches) === 1) {
            return ['entry' => reset($matches), 'error' => null];
        }

        return [
            'entry' => null,
            'error' => $matches === []
                ? "Brak pozycji „{$value}” w aktywnym katalogu."
                : "Nazwa „{$value}” pasuje do kilku rekordów katalogu — użyj identyfikatora rekordu.",
        ];
    }
}
