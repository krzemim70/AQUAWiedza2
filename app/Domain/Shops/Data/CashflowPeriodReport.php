<?php

namespace App\Domain\Shops\Data;

/**
 * Zestawienie operacyjne przychodów, rozchodów, VAT oraz szacunkowej marży sklepu za wskazany okres.
 * Nie stanowi księgi podatkowej ani KPiR.
 */
final readonly class CashflowPeriodReport
{
    public const OPERATIONAL_DISCLAIMER = 'Zestawienie operacyjne — nie stanowi księgi podatkowej ani KPiR.';

    /**
     * @param  array<array-key, array{rate: string, label: string, gross_grosze: int, net_grosze: int, vat_grosze: int}>  $salesVatByRate
     * @param  array<array-key, array{rate: string, label: string, gross_grosze: int, net_grosze: int, vat_grosze: int}>  $expenseVatByRate
     * @param  array<string, array{category: string, label: string, direction: string, gross_grosze: int, net_grosze: int|null, count: int}>  $byCategory
     */
    public function __construct(
        public int $shopId,
        public ?int $locationId,
        public string $fromDate,
        public string $toDate,
        public int $entriesCount,
        public int $totalIncomeGrossGrosze,
        public int $totalExpenseGrossGrosze,
        public int $cashflowBalanceGrosze,
        public int $paidIncomeGrossGrosze,
        public int $paidExpenseGrossGrosze,
        public int $unpaidExpenseGrossGrosze,
        public int $salesGrossGrosze,
        public int $salesAdjustmentsGrossGrosze,
        public int $netSalesGrossGrosze,
        public ?int $netSalesNetGrosze,
        public int $salesVatTotalGrosze,
        public int $salesUnassignedVatGrossGrosze,
        public int $stockPurchaseGrossGrosze,
        public int $stockPurchaseNetGrosze,
        public int $stockPurchasePaidGrossGrosze,
        public int $stockPurchaseUnpaidGrossGrosze,
        public int $platformCommissionGrossGrosze,
        public int $stockLossesNetGrosze,
        public int $fixedCostsGrossGrosze,
        public int $fixedCostsEffectiveGrosze,
        public int $cogsNetGrosze,
        public bool $cogsEstimated,
        public int $cogsMissingItemsCount,
        public int $grossMarginGrosze,
        public ?float $grossMarginPercent,
        public int $operatingResultGrosze,
        public bool $operatingUsesGrossSalesFallback,
        public array $salesVatByRate,
        public array $expenseVatByRate,
        public int $expenseUnassignedVatGrossGrosze,
        public array $byCategory,
        public string $disclaimer = self::OPERATIONAL_DISCLAIMER,
    ) {}
}
