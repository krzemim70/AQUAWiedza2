<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\CounterSalePaymentMethod;
use Carbon\CarbonImmutable;

/** Typowane podsumowanie dokumentu sprzedaży z lady wraz z rozbiciem PTU dla innych modułów. */
final readonly class CounterSaleSummary
{
    /**
     * @param  array<string, array{rate: string, label: string, gross_grosze: int, net_grosze: int, vat_grosze: int}>  $vatSummary
     * @param  list<CounterSaleItemSummary>  $items
     */
    public function __construct(
        public int $id,
        public int $shopId,
        public int $locationId,
        public string $saleNo,
        public CounterSalePaymentMethod $paymentMethod,
        public int $totalGrossGrosze,
        public array $vatSummary,
        public int $costNetGrosze,
        public int $costGrossGrosze,
        public CarbonImmutable $soldAt,
        public ?CarbonImmutable $voidedAt,
        public ?string $voidReason,
        public array $items = [],
    ) {}

    public function isVoided(): bool
    {
        return $this->voidedAt !== null;
    }
}
