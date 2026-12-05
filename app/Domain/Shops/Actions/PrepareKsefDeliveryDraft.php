<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\Backoffice\KsefPurchaseXml;
use App\Domain\Shops\Data\KsefDeliveryDraft;
use App\Domain\Shops\Data\KsefDraftLine;
use App\Domain\Shops\Data\ParsedKsefInvoiceLine;
use App\Domain\Shops\EanNumber;
use App\Domain\Shops\Models\Delivery;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\Supplier;
use App\Domain\Shops\Models\SupplierItemMapping;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Parsuje fakturę zakupową XML KSeF (FA(3)), weryfikuje brak duplikatu i przygotowuje szkic dostawy PZ
 * z automatycznym dopasowaniem pozycji (EAN → zapamiętane powiązanie nazwy dostawcy) oraz porównaniem ceny zakupu.
 */
class PrepareKsefDeliveryDraft
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
        private Settings $settings,
        private KsefPurchaseXml $parser,
    ) {}

    public function handle(User $actor, Shop $shop, int $locationId, string $xmlBytes): KsefDeliveryDraft
    {
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do zapisu w module magazynu.');
        $this->access->authorizeBackofficeWrite($actor, $shop);

        if (! Location::where('shop_id', $shop->id)->whereKey($locationId)->where('active', true)->exists()) {
            throw ValidationException::withMessages(['location_id' => 'Wybierz czynną placówkę swojego sklepu.']);
        }

        /** @var array<string, mixed> $importLimits */
        $importLimits = $this->settings->get(SettingKey::ShopCsvImport) + SettingKey::ShopCsvImport->default();
        /** @var array<string, mixed> $bounds */
        $bounds = $this->settings->get(SettingKey::ShopOfferBounds);

        try {
            $invoice = $this->parser->parse(
                xmlBytes: $xmlBytes,
                maxBytes: (int) $importLimits['max_bytes'],
                maxRows: (int) $importLimits['max_rows'],
                maxQty: (int) $bounds['max_qty'],
                maxPriceGrosze: (int) $bounds['max_price_grosze'],
            );
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['xml_file' => $e->getMessage()]);
        }

        $supplier = Supplier::query()
            ->where('shop_id', $shop->id)
            ->where('nip', $invoice->sellerNip)
            ->first();

        if (
            $invoice->ksefRef !== null
            && Delivery::query()->where('shop_id', $shop->id)->where('ksef_ref', $invoice->ksefRef)->exists()
        ) {
            throw ValidationException::withMessages([
                'xml_file' => "Faktura o numerze KSeF {$invoice->ksefRef} została już wcześniej przyjęta.",
            ]);
        }

        if (
            $supplier !== null
            && Delivery::query()
                ->where('shop_id', $shop->id)
                ->where('supplier_id', $supplier->id)
                ->where('doc_number', $invoice->docNumber)
                ->exists()
        ) {
            throw ValidationException::withMessages([
                'xml_file' => "Faktura nr {$invoice->docNumber} od dostawcy „{$supplier->name}” została już wcześniej przyjęta.",
            ]);
        }

        /** @var array<string, StockItem> $mappingsByKey */
        $mappingsByKey = [];
        if ($supplier !== null) {
            $mappings = SupplierItemMapping::query()
                ->where('shop_id', $shop->id)
                ->where('supplier_id', $supplier->id)
                ->where('location_id', $locationId)
                ->with('stockItem')
                ->get();

            foreach ($mappings as $mapping) {
                $item = $mapping->stockItem;
                if ($item->active && $item->location_id === $locationId) {
                    $mappingsByKey[$mapping->supplier_item_name_key] = $item;
                }
            }
        }

        $draftLines = [];
        foreach ($invoice->lines as $line) {
            [$matchedItem, $matchSource] = $this->matchLine($shop->id, $locationId, $line, $mappingsByKey);
            $diff = KsefDeliveryDraft::costDiff($matchedItem?->last_cost_net_grosze, $line->unitCostNetGrosze);

            $draftLines[] = new KsefDraftLine(
                source: $line,
                matchedStockItemId: $matchedItem?->id,
                matchedStockItemName: $matchedItem !== null
                    ? $matchedItem->name.($matchedItem->variant !== '' ? " ({$matchedItem->variant})" : '')
                    : null,
                matchSource: $matchSource,
                previousCostNetGrosze: $matchedItem?->last_cost_net_grosze,
                previousCostGrossGrosze: $matchedItem?->last_cost_gross_grosze,
                currentRetailPriceGrosze: $matchedItem?->retail_price_grosze,
                costDiffNetGrosze: $diff['diff_grosze'],
                costDiffPercent: $diff['diff_percent'],
            );
        }

        return new KsefDeliveryDraft(
            invoice: $invoice,
            matchedSupplierId: $supplier?->id,
            matchedSupplierName: $supplier?->name,
            supplierWillBeCreated: $supplier === null,
            lines: $draftLines,
        );
    }

    /**
     * @param  array<string, StockItem>  $mappingsByKey
     * @return array{0: StockItem|null, 1: string}
     */
    private function matchLine(int $shopId, int $locationId, ParsedKsefInvoiceLine $line, array $mappingsByKey): array
    {
        if ($line->ean !== null) {
            $internalId = EanNumber::parseStockItemId($line->ean);
            if ($internalId !== null) {
                $internal = StockItem::query()
                    ->where('shop_id', $shopId)
                    ->where('location_id', $locationId)
                    ->where('active', true)
                    ->whereKey($internalId)
                    ->where('internal_ean13', $line->ean)
                    ->first();

                if ($internal !== null) {
                    return [$internal, 'ean'];
                }
            }

            $byEan = StockItem::query()
                ->where('shop_id', $shopId)
                ->where('location_id', $locationId)
                ->where('active', true)
                ->where('ean', $line->ean)
                ->limit(2)
                ->get();

            if ($byEan->count() === 1) {
                return [$byEan->first(), 'ean'];
            }
        }

        $nameKey = SupplierItemMapping::nameKey($line->name);
        if (isset($mappingsByKey[$nameKey])) {
            return [$mappingsByKey[$nameKey], 'mapping'];
        }

        return [null, 'unmatched'];
    }
}
