<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\PaymentRefund;
use App\Domain\Shops\Models\StockLoss;

/** Wynik anulowania opłaconego zamówienia „Na stanie”: zamknięte zamówienie, zwrot, wpisane straty RW i wskaźnik sklepu. */
final readonly class CancelInStockOrderResult
{
    /**
     * @param  list<StockLoss>  $losses
     */
    public function __construct(
        public Order $order,
        public ?PaymentRefund $refund,
        public array $losses,
        public InStockStandingData $standing,
    ) {}
}
