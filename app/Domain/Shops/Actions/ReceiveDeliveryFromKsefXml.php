<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\IdentityAccess\Nip;
use App\Domain\Shops\Access;
use App\Domain\Shops\Backoffice\VatCalculator;
use App\Domain\Shops\Data\ConfirmKsefDeliveryData;
use App\Domain\Shops\Data\ConfirmKsefDeliveryLineData;
use App\Domain\Shops\Data\DeliveryData;
use App\Domain\Shops\Data\DeliveryLineData;
use App\Domain\Shops\EanNumber;
use App\Domain\Shops\Models\Delivery;
use App\Domain\Shops\Models\DeliverySource;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockMovement;
use App\Domain\Shops\Models\Supplier;
use App\Domain\Shops\Models\SupplierItemMapping;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Zatwierdza szkic dostawy PZ z faktury XML KSeF (FA(3)): dopasowuje lub tworzy dostawcę po NIP,
 * odrzuca duplikat tej samej faktury, opcjonalnie tworzy pozycje prywatne, zapamiętuje powiązania nazw
 * pozycji dostawcy z kartoteką i deleguje przyjęcie do `ReceiveDelivery` ze źródłem `DeliverySource::KsefXml`.
 * Globalny porządek blokad: `Shop` → `StockItem` (rosnąco po id) → `Offer` (rosnąco po id).
 */
class ReceiveDeliveryFromKsefXml
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
        private ReceiveDelivery $receiveDelivery,
    ) {}

    public function handle(User $actor, Shop $shop, ConfirmKsefDeliveryData $data): Delivery
    {
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do zapisu w module magazynu.');
        $this->access->authorizeBackofficeWrite($actor, $shop);

        $docNumber = trim($data->docNumber);
        $sellerName = trim($data->sellerName);
        $sellerNip = Nip::normalize($data->sellerNip);
        $ksefRef = self::nullableTrim($data->ksefRef);
        $note = self::nullableTrim($data->note);
        $idempotencyKey = self::nullableTrim($data->idempotencyKey);

        $this->validateInput($docNumber, $sellerNip, $sellerName, $ksefRef, $note, $idempotencyKey, $data->lines);

        return DB::transaction(function () use (
            $actor,
            $shop,
            $data,
            $docNumber,
            $sellerNip,
            $sellerName,
            $ksefRef,
            $note,
            $idempotencyKey,
        ): Delivery {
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

            $supplier = $this->findOrCreateSupplier($lockedShop, $sellerNip, $sellerName, $data);

            if (
                $ksefRef !== null
                && Delivery::query()->where('shop_id', $lockedShop->id)->where('ksef_ref', $ksefRef)->exists()
            ) {
                throw ValidationException::withMessages([
                    'ksef_ref' => "Faktura o numerze KSeF {$ksefRef} została już wcześniej przyjęta.",
                ]);
            }

            if (
                Delivery::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('supplier_id', $supplier->id)
                    ->where('doc_number', $docNumber)
                    ->exists()
            ) {
                throw ValidationException::withMessages([
                    'doc_number' => "Faktura nr {$docNumber} od dostawcy „{$supplier->name}” została już wcześniej przyjęta.",
                ]);
            }

            /** @var array<string, StockItem> $createdPrivateInBatch */
            $createdPrivateInBatch = [];
            $deliveryLines = [];

            foreach ($data->lines as $index => $line) {
                $item = $this->resolveOrCreateStockItem(
                    actor: $actor,
                    shop: $lockedShop,
                    locationId: $data->locationId,
                    line: $line,
                    index: $index,
                    createdPrivateInBatch: $createdPrivateInBatch,
                );

                if ($line->saveMapping) {
                    $supplierItemName = trim($line->supplierItemName);
                    $nameKey = SupplierItemMapping::nameKey($supplierItemName);
                    if ($supplierItemName !== '' && $nameKey !== '') {
                        SupplierItemMapping::updateOrCreate(
                            [
                                'shop_id' => $lockedShop->id,
                                'supplier_id' => $supplier->id,
                                'location_id' => $data->locationId,
                                'supplier_item_name_key' => $nameKey,
                            ],
                            [
                                'supplier_item_name' => mb_substr($supplierItemName, 0, 255),
                                'stock_item_id' => $item->id,
                            ],
                        );
                    }
                }

                $deliveryLines[] = new DeliveryLineData(
                    stockItemId: $item->id,
                    qty: $line->qty,
                    unitCostNetGrosze: $line->unitCostNetGrosze,
                    unitCostGrossGrosze: $line->unitCostGrossGrosze,
                    vatRate: $line->vatRate,
                    expiresAt: $line->expiresAt,
                    toQuarantine: $line->toQuarantine,
                    batchCode: $line->batchCode,
                    originDocRef: $line->originDocRef,
                    retailPriceGrosze: $line->retailPriceGrosze,
                    updateOfferPrice: $data->updateOfferPrices,
                );
            }

            return $this->receiveDelivery->receiveLocked(
                actor: $actor,
                shop: $lockedShop,
                data: new DeliveryData(
                    locationId: $data->locationId,
                    docNumber: $docNumber,
                    issuedOn: $data->issuedOn,
                    lines: $deliveryLines,
                    supplierId: $supplier->id,
                    dueOn: $data->dueOn,
                    ksefRef: $ksefRef,
                    note: $note,
                    source: DeliverySource::KsefXml,
                    idempotencyKey: $idempotencyKey,
                ),
            );
        });
    }

    /**
     * @param  list<ConfirmKsefDeliveryLineData>  $lines
     */
    private function validateInput(
        string $docNumber,
        string $sellerNip,
        string $sellerName,
        ?string $ksefRef,
        ?string $note,
        ?string $idempotencyKey,
        array $lines,
    ): void {
        Validator::make([
            'doc_number' => $docNumber,
            'seller_name' => $sellerName,
            'ksef_ref' => $ksefRef,
            'note' => $note,
            'idempotency_key' => $idempotencyKey,
            'lines' => $lines,
        ], [
            'doc_number' => ['required', 'string', 'max:80'],
            'seller_name' => ['required', 'string', 'max:255'],
            'ksef_ref' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'min:8', 'max:64'],
            'lines' => ['required', 'array', 'min:1'],
        ], [], [
            'doc_number' => 'numer faktury',
            'seller_name' => 'nazwa sprzedawcy',
            'lines' => 'pozycje faktury',
        ])->validate();

        if (! Nip::isValid($sellerNip)) {
            throw ValidationException::withMessages([
                'seller_nip' => 'Podaj poprawny 10-cyfrowy numer NIP sprzedawcy.',
            ]);
        }

        $lineErrors = [];
        foreach ($lines as $index => $line) {
            if ($line->stockItemId === null && ! $line->createPrivateItem) {
                $lineErrors["lines.{$index}"] = "Dopasuj pozycję „{$line->supplierItemName}” do kartoteki albo wybierz utworzenie pozycji prywatnej.";

                continue;
            }

            if ($line->createPrivateItem) {
                $newName = trim($line->newItemName ?? $line->supplierItemName);
                if ($newName === '' || mb_strlen($newName) > 255) {
                    $lineErrors["lines.{$index}.new_item_name"] = 'Nazwa nowej pozycji prywatnej musi mieć od 1 do 255 znaków.';
                }

                $newEan = self::nullableTrim($line->newItemEan);
                if ($newEan !== null && preg_match('/^[0-9]{8,14}$/', $newEan) !== 1) {
                    $lineErrors["lines.{$index}.new_item_ean"] = 'Kod EAN nowej pozycji musi składać się z 8 do 14 cyfr.';
                }

                $newSku = self::nullableTrim($line->newItemSku);
                if ($newSku !== null && mb_strlen($newSku) > 64) {
                    $lineErrors["lines.{$index}.new_item_sku"] = 'SKU nowej pozycji może mieć najwyżej 64 znaki.';
                }
            }
        }

        if ($lineErrors !== []) {
            throw ValidationException::withMessages($lineErrors);
        }
    }

    private function findOrCreateSupplier(
        Shop $shop,
        string $sellerNip,
        string $sellerName,
        ConfirmKsefDeliveryData $data,
    ): Supplier {
        $existing = Supplier::query()
            ->where('shop_id', $shop->id)
            ->where('nip', $sellerNip)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $paymentDays = 14;
        if ($data->dueOn !== null) {
            $diffDays = (int) Carbon::instance($data->issuedOn)->startOfDay()->diffInDays(
                Carbon::instance($data->dueOn)->startOfDay(),
                false,
            );
            if ($diffDays >= 0 && $diffDays <= 365) {
                $paymentDays = $diffDays;
            }
        }

        $email = self::nullableTrim($data->sellerEmail);
        if ($email !== null && (mb_strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            $email = null;
        }

        $phone = self::nullableTrim($data->sellerPhone);
        if ($phone !== null && mb_strlen($phone) > 40) {
            $phone = mb_substr($phone, 0, 40);
        }

        return Supplier::create([
            'shop_id' => $shop->id,
            'name' => mb_substr($sellerName, 0, 255),
            'nip' => $sellerNip,
            'email' => $email,
            'phone' => $phone,
            'default_payment_days' => $paymentDays,
            'active' => true,
        ]);
    }

    /**
     * @param  array<string, StockItem>  $createdPrivateInBatch
     */
    private function resolveOrCreateStockItem(
        User $actor,
        Shop $shop,
        int $locationId,
        ConfirmKsefDeliveryLineData $line,
        int $index,
        array &$createdPrivateInBatch,
    ): StockItem {
        if ($line->stockItemId !== null) {
            $item = StockItem::query()
                ->where('shop_id', $shop->id)
                ->where('location_id', $locationId)
                ->where('active', true)
                ->find($line->stockItemId);

            if ($item === null) {
                throw ValidationException::withMessages([
                    "lines.{$index}.stock_item_id" => "Wybrana pozycja kartoteki dla „{$line->supplierItemName}” nie istnieje lub nie jest aktywna w tej placówce.",
                ]);
            }

            return $item;
        }

        $name = mb_substr(trim($line->newItemName ?? $line->supplierItemName), 0, 255);
        $ean = self::nullableTrim($line->newItemEan);
        $sku = self::nullableTrim($line->newItemSku);
        $cacheKey = $ean !== null ? 'ean:'.$ean : 'name:'.SupplierItemMapping::nameKey($name);

        if (isset($createdPrivateInBatch[$cacheKey])) {
            return $createdPrivateInBatch[$cacheKey];
        }

        $unitGross = $line->unitCostGrossGrosze ?? VatCalculator::grossFromNet($line->unitCostNetGrosze, $line->vatRate);
        $now = now();

        $created = StockItem::create([
            'shop_id' => $shop->id,
            'location_id' => $locationId,
            'area' => null,
            'legacy_id' => null,
            'variant' => '',
            'variant_key' => '',
            'name' => $name,
            'sku' => $sku,
            'ean' => $ean,
            'unit' => $line->newItemUnit,
            'vat_rate' => $line->vatRate,
            'retail_price_grosze' => $line->retailPriceGrosze ?? $unitGross,
            'last_cost_net_grosze' => $line->unitCostNetGrosze,
            'last_cost_gross_grosze' => $unitGross,
            'sellable_qty' => 0,
            'quarantine_qty' => 0,
            'reserved_qty' => 0,
            'min_qty' => 0,
            'tracks_batches' => $line->expiresAt !== null || $line->toQuarantine || self::nullableTrim($line->batchCode) !== null || self::nullableTrim($line->originDocRef) !== null,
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
            'reason' => 'Założenie pozycji prywatnej z faktury XML KSeF',
            'idempotency_key' => null,
            'occurred_at' => $now,
        ]);

        $createdPrivateInBatch[$cacheKey] = $created;

        return $created;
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
