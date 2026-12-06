<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Campaigns\Contracts\Campaigns;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\Backoffice\VatCalculator;
use App\Domain\Shops\CashflowRecorder;
use App\Domain\Shops\Data\DeliveryCsvImportData;
use App\Domain\Shops\Data\DeliveryData;
use App\Domain\Shops\Data\DeliveryLineData;
use App\Domain\Shops\Models\Delivery;
use App\Domain\Shops\Models\DeliveryItem;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\OfferState;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\StockBatch;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockMovement;
use App\Domain\Shops\Models\StockSource;
use App\Domain\Shops\Models\Supplier;
use App\Domain\Shops\PriceHistory;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Przyjmuje dostawę PZ (ręcznie lub z pliku CSV): tworzy dokument, pozycje i partie `StockBatch`,
 * aktualizuje stany (`sellable_qty` albo `quarantine_qty`), opcjonalnie aktualizuje cenę regularną `Offer`
 * z zachowaniem 30-dniowej historii Omnibus (`PriceHistory`) i synchronizuje status „Na stanie”.
 * Globalny porządek blokad: `Shop` → `StockItem` (rosnąco po id) → `Offer` (rosnąco po id).
 */
class ReceiveDelivery
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
        private Settings $settings,
        private PriceHistory $priceHistory,
        private NotifyRecordWatchers $notifyWatchers,
        private ?Campaigns $campaigns = null,
        private ?CashflowRecorder $cashflow = null,
    ) {}

    public function handle(User $actor, Shop $shop, DeliveryData $data): Delivery
    {
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do zapisu w module magazynu.');
        $this->access->authorizeBackofficeWrite($actor, $shop);

        $this->validateHeaderAndLines($data);

        return DB::transaction(function () use ($actor, $shop, $data): Delivery {
            $lockedShop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->access->authorizeBackofficeWrite($actor, $lockedShop);

            return $this->receiveLocked($actor, $lockedShop, $data);
        });
    }

    /** Przyjęcie dostawy PZ z pliku CSV hurtowni (deleguje do `ReceiveDeliveryFromCsv`). */
    public function handleCsv(User $actor, Shop $shop, DeliveryCsvImportData $data): Delivery
    {
        return app(ReceiveDeliveryFromCsv::class)->handle($actor, $shop, $data);
    }

    /**
     * Realizuje zapis dostawy wewnątrz już otwartej transakcji z zablokowanym `Shop`.
     * Porządek blokad: `StockItem` (rosnąco po id) → `Offer` (rosnąco po id).
     */
    public function receiveLocked(User $actor, Shop $shop, DeliveryData $data): Delivery
    {
        $this->validateHeaderAndLines($data);

        $idempotencyKey = self::nullableTrim($data->idempotencyKey);
        if ($idempotencyKey !== null) {
            $existing = Delivery::query()
                ->where('shop_id', $shop->id)
                ->where('idempotency_key', $idempotencyKey)
                ->with(['items.batch', 'supplier'])
                ->first();

            if ($existing !== null) {
                return $existing;
            }
        }

        if (! Location::where('shop_id', $shop->id)->whereKey($data->locationId)->where('active', true)->exists()) {
            throw ValidationException::withMessages(['location_id' => 'Wybierz czynną placówkę swojego sklepu.']);
        }

        $supplier = null;
        if ($data->supplierId !== null) {
            $supplier = Supplier::where('shop_id', $shop->id)->find($data->supplierId);
            if ($supplier === null) {
                throw ValidationException::withMessages(['supplier_id' => 'Wybrany dostawca nie należy do tego sklepu.']);
            }
        }

        /** @var array<string, mixed> $bounds */
        $bounds = $this->settings->get(SettingKey::ShopOfferBounds);
        $maxPrice = (int) $bounds['max_price_grosze'];
        $maxQty = (int) $bounds['max_qty'];
        $minPrice = max(1, (int) $this->settings->get(SettingKey::ShopMinPrice));

        $stockItemIds = array_values(array_unique(array_map(
            static fn (DeliveryLineData $line): int => $line->stockItemId,
            $data->lines,
        )));
        sort($stockItemIds);

        /** @var array<int, StockItem> $stockItems */
        $stockItems = StockItem::query()
            ->where('shop_id', $shop->id)
            ->whereIn('id', $stockItemIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id')
            ->all();

        /** @var array<int, Offer> $offersByStockItem */
        $offersByStockItem = [];
        foreach (Offer::query()
            ->where('shop_id', $shop->id)
            ->whereIn('stock_item_id', $stockItemIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get() as $offer) {
            if ($offer->stock_item_id !== null) {
                $offersByStockItem[$offer->stock_item_id] = $offer;
            }
        }

        $now = now();
        $receivedAt = $data->receivedAt !== null ? Carbon::instance($data->receivedAt) : $now;
        $issuedOn = Carbon::instance($data->issuedOn)->startOfDay();
        $dueOn = $data->dueOn !== null
            ? Carbon::instance($data->dueOn)->startOfDay()
            : ($supplier !== null ? $issuedOn->copy()->addDays($supplier->default_payment_days) : null);

        $addedSellableByItem = [];
        $addedQuarantineByItem = [];
        $resolvedLines = [];
        $totalNet = 0;
        $totalGross = 0;

        foreach ($data->lines as $index => $line) {
            $item = $stockItems[$line->stockItemId] ?? null;
            if ($item === null) {
                throw ValidationException::withMessages([
                    "lines.{$index}.stock_item_id" => 'Wybrana pozycja kartoteki magazynowej nie istnieje w tym sklepie.',
                ]);
            }
            if ($item->location_id !== $data->locationId) {
                throw ValidationException::withMessages([
                    "lines.{$index}.stock_item_id" => "Pozycja „{$item->name}” należy do innej placówki niż dokument dostawy.",
                ]);
            }
            if (! $item->active) {
                throw ValidationException::withMessages([
                    "lines.{$index}.stock_item_id" => "Nieaktywna pozycja „{$item->name}” nie może przyjąć dostawy.",
                ]);
            }

            $vatRate = $line->vatRate ?? $item->vat_rate;
            $unitGross = $line->unitCostGrossGrosze ?? VatCalculator::grossFromNet($line->unitCostNetGrosze, $vatRate);
            if ($unitGross < $line->unitCostNetGrosze || $unitGross > $maxPrice) {
                throw ValidationException::withMessages([
                    "lines.{$index}.unit_cost_gross_grosze" => 'Cena zakupu brutto musi być nie mniejsza od netto i mieścić się w dopuszczalnym zakresie.',
                ]);
            }

            if ($line->toQuarantine) {
                $addedQuarantineByItem[$item->id] = ($addedQuarantineByItem[$item->id] ?? 0) + $line->qty;
            } else {
                $addedSellableByItem[$item->id] = ($addedSellableByItem[$item->id] ?? 0) + $line->qty;
            }

            $newSellable = $item->sellable_qty + ($addedSellableByItem[$item->id] ?? 0);
            $newQuarantine = $item->quarantine_qty + ($addedQuarantineByItem[$item->id] ?? 0);

            if ($newSellable + $item->reserved_qty > $maxQty) {
                throw ValidationException::withMessages([
                    "lines.{$index}.qty" => "Po przyjęciu dostawy ilość na sprzedaży i zarezerwowana dla „{$item->name}” przekroczyłaby limit {$maxQty}.",
                ]);
            }
            if ($newQuarantine > $maxQty) {
                throw ValidationException::withMessages([
                    "lines.{$index}.qty" => "Po przyjęciu dostawy ilość w kwarantannie dla „{$item->name}” przekroczyłaby limit {$maxQty}.",
                ]);
            }

            $offer = $offersByStockItem[$item->id] ?? null;
            if ($line->retailPriceGrosze !== null) {
                if ($offer !== null && $line->updateOfferPrice) {
                    $this->validateOfferPriceUpdate($offer, $line->retailPriceGrosze, $minPrice, $maxPrice, $now, $index);
                } elseif ($line->retailPriceGrosze < 0 || $line->retailPriceGrosze > $maxPrice) {
                    throw ValidationException::withMessages([
                        "lines.{$index}.retail_price_grosze" => "Cena detaliczna musi mieścić się w zakresie 0-{$maxPrice} gr.",
                    ]);
                }
            }

            $totalNet += $line->qty * $line->unitCostNetGrosze;
            $totalGross += $line->qty * $unitGross;

            $resolvedLines[] = [
                'line' => $line,
                'item' => $item,
                'offer' => $offer,
                'vat_rate' => $vatRate,
                'unit_gross' => $unitGross,
            ];
        }

        $delivery = Delivery::create([
            'shop_id' => $shop->id,
            'location_id' => $data->locationId,
            'supplier_id' => $supplier?->id,
            'doc_number' => trim($data->docNumber),
            'ksef_ref' => self::nullableTrim($data->ksefRef),
            'issued_on' => $issuedOn->toDateString(),
            'received_at' => $receivedAt,
            'due_on' => $dueOn?->toDateString(),
            'paid_at' => null,
            'total_net_grosze' => $totalNet,
            'total_gross_grosze' => $totalGross,
            'source' => $data->source,
            'note' => self::nullableTrim($data->note),
            'received_by' => $actor->id,
            'idempotency_key' => $idempotencyKey,
        ]);

        $shouldNotifyWatchers = false;

        foreach ($resolvedLines as $entry) {
            /** @var DeliveryLineData $line */
            $line = $entry['line'];
            /** @var StockItem $item */
            $item = $entry['item'];
            /** @var Offer|null $offer */
            $offer = $entry['offer'];
            $vatRate = $entry['vat_rate'];
            $unitGross = $entry['unit_gross'];

            $expiresAt = $line->expiresAt !== null ? Carbon::instance($line->expiresAt)->toDateString() : null;
            $batchCode = self::nullableTrim($line->batchCode);
            $originDocRef = self::nullableTrim($line->originDocRef);

            $deliveryItem = DeliveryItem::create([
                'shop_id' => $shop->id,
                'delivery_id' => $delivery->id,
                'stock_item_id' => $item->id,
                'qty' => $line->qty,
                'unit_cost_net_grosze' => $line->unitCostNetGrosze,
                'unit_cost_gross_grosze' => $unitGross,
                'vat_rate' => $vatRate,
                'expires_at' => $expiresAt,
                'to_quarantine' => $line->toQuarantine,
                'batch_code' => $batchCode,
                'origin_doc_ref' => $originDocRef,
                'retail_price_grosze' => $line->retailPriceGrosze,
            ]);

            StockBatch::create([
                'shop_id' => $shop->id,
                'stock_item_id' => $item->id,
                'delivery_item_id' => $deliveryItem->id,
                'batch_code' => $batchCode,
                'origin_doc_ref' => $originDocRef,
                'received_at' => $receivedAt,
                'expires_at' => $expiresAt,
                'initial_qty' => $line->qty,
                'remaining_sellable_qty' => $line->toQuarantine ? 0 : $line->qty,
                'remaining_quarantine_qty' => $line->toQuarantine ? $line->qty : 0,
                'unit_cost_net_grosze' => $line->unitCostNetGrosze,
                'unit_cost_gross_grosze' => $unitGross,
            ]);

            $tracksBatches = $item->tracks_batches
                || $expiresAt !== null
                || $line->toQuarantine
                || $batchCode !== null
                || $originDocRef !== null;

            $item->forceFill([
                'sellable_qty' => $item->sellable_qty + ($line->toQuarantine ? 0 : $line->qty),
                'quarantine_qty' => $item->quarantine_qty + ($line->toQuarantine ? $line->qty : 0),
                'last_cost_net_grosze' => $line->unitCostNetGrosze,
                'last_cost_gross_grosze' => $unitGross,
                'retail_price_grosze' => $line->retailPriceGrosze ?? $item->retail_price_grosze,
                'tracks_batches' => $tracksBatches,
                'version' => $item->version + 1,
            ])->save();

            if ($offer !== null) {
                $offerUpdates = [];
                $priceChanged = false;

                if (! $line->toQuarantine) {
                    $wasOutOfStock = $offer->free_qty <= 0;
                    $offerUpdates['free_qty'] = $item->sellable_qty;
                    $offerUpdates['stock_source'] = StockSource::Backoffice;
                    $offerUpdates['stock_synced_at'] = $now;
                    if ($wasOutOfStock && $item->sellable_qty > 0 && $offer->state === OfferState::Published) {
                        $shouldNotifyWatchers = true;
                    }
                }

                if ($line->retailPriceGrosze !== null && $line->updateOfferPrice && $offer->price_grosze !== $line->retailPriceGrosze) {
                    $offerUpdates['price_grosze'] = $line->retailPriceGrosze;
                    $offerUpdates['terms_version'] = $offer->terms_version + 1;
                    $priceChanged = true;
                }

                if ($offerUpdates !== []) {
                    $offerUpdates['version'] = $offer->version + 1;
                    $offer->forceFill($offerUpdates)->save();

                    if ($priceChanged && $offer->state === OfferState::Published) {
                        $this->priceHistory->changeRegular($offer);
                    }
                }
            }

            StockMovement::create([
                'shop_id' => $shop->id,
                'offer_id' => $offer?->id,
                'stock_item_id' => $item->id,
                'kind' => 'delivery',
                'delta_free' => $line->toQuarantine ? 0 : $line->qty,
                'delta_reserved' => 0,
                'delta_quarantine' => $line->toQuarantine ? $line->qty : 0,
                'free_after' => $item->sellable_qty,
                'reserved_after' => $item->reserved_qty,
                'quarantine_after' => $item->quarantine_qty,
                'actor_id' => $actor->id,
                'reason' => "Dostawa PZ {$delivery->doc_number}",
                'idempotency_key' => null,
                'occurred_at' => $now,
            ]);
        }

        ($this->cashflow ?? app(CashflowRecorder::class))->recordDelivery($delivery, $supplier, $actor->id);

        activity()
            ->causedBy($actor)
            ->performedOn($delivery)
            ->withProperties([
                'shop_id' => $shop->id,
                'location_id' => $delivery->location_id,
                'doc_number' => $delivery->doc_number,
                'source' => $delivery->source->value,
                'items_count' => count($resolvedLines),
                'total_net_grosze' => $totalNet,
                'total_gross_grosze' => $totalGross,
            ])
            ->log('Przyjęto dostawę PZ do magazynu sklepu.');

        if ($shouldNotifyWatchers) {
            $this->notifyWatchers->handle();
        }

        return $delivery->refresh()->load(['items.batch', 'supplier']);
    }

    private function validateHeaderAndLines(DeliveryData $data): void
    {
        /** @var array<string, mixed> $bounds */
        $bounds = $this->settings->get(SettingKey::ShopOfferBounds);
        $maxPrice = (int) $bounds['max_price_grosze'];
        $maxQty = (int) $bounds['max_qty'];

        $linesPayload = [];
        foreach ($data->lines as $line) {
            $linesPayload[] = [
                'stock_item_id' => $line->stockItemId,
                'qty' => $line->qty,
                'unit_cost_net_grosze' => $line->unitCostNetGrosze,
                'unit_cost_gross_grosze' => $line->unitCostGrossGrosze,
                'batch_code' => self::nullableTrim($line->batchCode),
                'origin_doc_ref' => self::nullableTrim($line->originDocRef),
                'retail_price_grosze' => $line->retailPriceGrosze,
            ];
        }

        Validator::make([
            'doc_number' => trim($data->docNumber),
            'ksef_ref' => self::nullableTrim($data->ksefRef),
            'note' => self::nullableTrim($data->note),
            'idempotency_key' => self::nullableTrim($data->idempotencyKey),
            'lines' => $linesPayload,
        ], [
            'doc_number' => ['required', 'string', 'max:80'],
            'ksef_ref' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'min:8', 'max:64'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.stock_item_id' => ['required', 'integer', 'min:1'],
            'lines.*.qty' => ['required', 'integer', 'min:1', 'max:'.$maxQty],
            'lines.*.unit_cost_net_grosze' => ['required', 'integer', 'min:0', 'max:'.$maxPrice],
            'lines.*.unit_cost_gross_grosze' => ['nullable', 'integer', 'min:0', 'max:'.$maxPrice],
            'lines.*.batch_code' => ['nullable', 'string', 'max:64'],
            'lines.*.origin_doc_ref' => ['nullable', 'string', 'max:120'],
            'lines.*.retail_price_grosze' => ['nullable', 'integer', 'min:0', 'max:'.$maxPrice],
        ], [], [
            'doc_number' => 'numer dokumentu dostawy',
            'lines' => 'pozycje dostawy',
        ])->validate();
    }

    private function validateOfferPriceUpdate(
        Offer $offer,
        int $newPriceGrosze,
        int $minPrice,
        int $maxPrice,
        Carbon $now,
        int $lineIndex,
    ): void {
        if ($newPriceGrosze < $minPrice || $newPriceGrosze > $maxPrice) {
            throw ValidationException::withMessages([
                "lines.{$lineIndex}.retail_price_grosze" => sprintf(
                    'Cena regularna oferty musi mieścić się w zakresie %.2f-%.2f zł.',
                    $minPrice / 100,
                    $maxPrice / 100,
                ),
            ]);
        }

        if ($offer->promo_price_grosze !== null && $offer->promo_to !== null && $offer->promo_to->gt($now)) {
            if ($newPriceGrosze <= $offer->promo_price_grosze) {
                throw ValidationException::withMessages([
                    "lines.{$lineIndex}.retail_price_grosze" => 'Cena regularna musi być wyższa od ceny promocyjnej. Najpierw zakończ promocję.',
                ]);
            }

            if ($offer->campaign_id !== null) {
                $campaign = ($this->campaigns ?? app(Campaigns::class))->findForShop($offer->campaign_id);
                if (
                    $campaign !== null
                    && $campaign->minDiscountPercent !== null
                    && ($newPriceGrosze - $offer->promo_price_grosze) * 100 < $campaign->minDiscountPercent * $newPriceGrosze
                ) {
                    throw ValidationException::withMessages([
                        "lines.{$lineIndex}.retail_price_grosze" => "Nowa cena regularna nie spełnia minimalnej obniżki wymaganej przez kampanię ({$campaign->minDiscountPercent}%). Najpierw zakończ promocję.",
                    ]);
                }
            }
        }
    }

    private static function nullableTrim(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
