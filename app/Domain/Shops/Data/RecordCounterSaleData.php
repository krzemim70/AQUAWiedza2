<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\CounterSalePaymentMethod;
use DateTimeInterface;

/** Wejście akcji rejestracji sprzedaży stacjonarnej z lady (`RecordCounterSale`). */
final readonly class RecordCounterSaleData
{
    /**
     * @param  list<CounterSaleLineData>  $lines
     */
    public function __construct(
        public int $locationId,
        public array $lines,
        public CounterSalePaymentMethod $paymentMethod = CounterSalePaymentMethod::Cash,
        public ?DateTimeInterface $soldAt = null,
        public ?string $idempotencyKey = null,
    ) {}
}
