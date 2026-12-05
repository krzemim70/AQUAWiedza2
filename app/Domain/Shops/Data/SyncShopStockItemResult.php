<?php

namespace App\Domain\Shops\Data;

/** Wynik przetwarzania pojedynczej pozycji wsadu synchronizacji stanów i cen. */
final readonly class SyncShopStockItemResult
{
    public function __construct(
        public int $index,
        public ?int $offerId,
        public ?string $externalSku,
        public string $status,
        public ?int $freeQty = null,
        public ?int $reservedQty = null,
        public ?int $priceGrosze = null,
        public ?bool $inStock = null,
        public ?string $errorCode = null,
        public ?string $message = null,
        public ?string $ean = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        if ($this->status === 'failed') {
            return [
                'index' => $this->index,
                'offer_id' => $this->offerId,
                'external_sku' => $this->externalSku,
                'status' => 'failed',
                'error_code' => $this->errorCode,
                'message' => $this->message,
            ];
        }

        return [
            'index' => $this->index,
            'offer_id' => $this->offerId,
            'external_sku' => $this->externalSku,
            'ean' => $this->ean,
            'status' => $this->status,
            'free_qty' => $this->freeQty,
            'reserved_qty' => $this->reservedQty,
            'price_grosze' => $this->priceGrosze,
            'in_stock' => $this->inStock,
        ];
    }
}
