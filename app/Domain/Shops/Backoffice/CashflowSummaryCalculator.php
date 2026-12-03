<?php

namespace App\Domain\Shops\Backoffice;

use App\Domain\Shops\Data\CashflowPeriodReport;
use App\Domain\Shops\Models\CashflowCategory;
use App\Domain\Shops\Models\CashflowDirection;
use App\Domain\Shops\Models\CashflowEntry;
use App\Domain\Shops\Models\VatRate;

/**
 * Czysty kalkulator zestawienia przychodów, rozchodów, VAT wg stawek oraz szacunkowej marży operacyjnej w okresie.
 */
final class CashflowSummaryCalculator
{
    /**
     * @param  iterable<CashflowEntry>  $entries
     */
    public static function summarize(
        int $shopId,
        string $fromDate,
        string $toDate,
        iterable $entries,
        int $cogsNetGrosze = 0,
        bool $cogsEstimated = false,
        int $cogsMissingItemsCount = 0,
        ?int $locationId = null,
    ): CashflowPeriodReport {
        $entriesCount = 0;
        $totalIncomeGross = 0;
        $totalExpenseGross = 0;
        $paidIncomeGross = 0;
        $paidExpenseGross = 0;
        $unpaidExpenseGross = 0;

        $salesGross = 0;
        $salesAdjustmentsGross = 0;

        $stockPurchaseGross = 0;
        $stockPurchaseNet = 0;
        $stockPurchasePaidGross = 0;
        $stockPurchaseUnpaidGross = 0;
        $platformCommissionGross = 0;
        $stockLossesNet = 0;
        $fixedCostsGross = 0;
        $fixedCostsEffective = 0;

        /** @var array{vat: array<array-key, array{gross_grosze: int, net_grosze: int, vat_grosze: int}>, unassigned: int} $salesVatState */
        $salesVatState = ['vat' => [], 'unassigned' => 0];
        /** @var array{vat: array<array-key, array{gross_grosze: int, net_grosze: int, vat_grosze: int}>, unassigned: int} $expenseVatState */
        $expenseVatState = ['vat' => [], 'unassigned' => 0];
        /** @var array<string, array{category: string, label: string, direction: string, gross_grosze: int, net_grosze: int|null, count: int}> $byCategory */
        $byCategory = [];

        foreach ($entries as $entry) {
            $entriesCount++;
            $gross = $entry->amount_gross_grosze;
            $net = $entry->amount_net_grosze;
            $isPaid = $entry->paid_at !== null;
            $isIncome = $entry->direction === CashflowDirection::Income;

            if ($isIncome) {
                $totalIncomeGross += $gross;
                if ($isPaid) {
                    $paidIncomeGross += $gross;
                }
            } else {
                $totalExpenseGross += $gross;
                if ($isPaid) {
                    $paidExpenseGross += $gross;
                } else {
                    $unpaidExpenseGross += $gross;
                }
            }

            $catKey = $entry->direction->value.':'.$entry->category->value;
            if (! isset($byCategory[$catKey])) {
                $byCategory[$catKey] = [
                    'category' => $entry->category->value,
                    'label' => $entry->category->label(),
                    'direction' => $entry->direction->value,
                    'gross_grosze' => 0,
                    'net_grosze' => 0,
                    'count' => 0,
                ];
            }
            $byCategory[$catKey]['gross_grosze'] += $gross;
            $byCategory[$catKey]['count']++;
            if ($byCategory[$catKey]['net_grosze'] !== null && $net !== null) {
                $byCategory[$catKey]['net_grosze'] += $net;
            } else {
                $byCategory[$catKey]['net_grosze'] = null;
            }

            if ($isIncome && in_array($entry->category, [
                CashflowCategory::CounterSale,
                CashflowCategory::OnlineOrder,
                CashflowCategory::PickupOrder,
            ], true)) {
                $salesGross += $gross;
                $salesVatState = self::accumulateVat($salesVatState, $entry, 1);

                continue;
            }

            if (! $isIncome && in_array($entry->category, [
                CashflowCategory::CounterSaleVoid,
                CashflowCategory::Refund,
            ], true)) {
                $salesAdjustmentsGross += $gross;
                $salesVatState = self::accumulateVat($salesVatState, $entry, -1);

                continue;
            }

            if ($entry->category === CashflowCategory::PlatformCommission) {
                if ($isIncome) {
                    $platformCommissionGross -= $gross;
                } else {
                    $platformCommissionGross += $gross;
                    $expenseVatState = self::accumulateVat($expenseVatState, $entry, 1);
                }

                continue;
            }

            if (! $isIncome && $entry->category === CashflowCategory::StockPurchase) {
                $stockPurchaseGross += $gross;
                $stockPurchaseNet += ($net ?? $gross);
                if ($isPaid) {
                    $stockPurchasePaidGross += $gross;
                } else {
                    $stockPurchaseUnpaidGross += $gross;
                }
                $expenseVatState = self::accumulateVat($expenseVatState, $entry, 1);

                continue;
            }

            if (! $isIncome && $entry->category === CashflowCategory::StockLoss) {
                $stockLossesNet += ($net ?? $gross);

                continue;
            }

            if (! $isIncome && $entry->category->isFixedOperatingCost()) {
                $fixedCostsGross += $gross;
                $fixedCostsEffective += ($net ?? $gross);
                $expenseVatState = self::accumulateVat($expenseVatState, $entry, 1);

                continue;
            }

            if (! $isIncome) {
                $expenseVatState = self::accumulateVat($expenseVatState, $entry, 1);
            }
        }

        $salesVatByRate = self::formatVatBuckets($salesVatState['vat']);
        $salesUnassignedVatGross = $salesVatState['unassigned'];
        $expenseVatByRate = self::formatVatBuckets($expenseVatState['vat']);
        $expenseUnassignedVatGross = $expenseVatState['unassigned'];

        $netSalesGross = $salesGross - $salesAdjustmentsGross;
        $salesVatTotal = 0;
        $salesNetKnown = 0;
        foreach ($salesVatByRate as $bucket) {
            $salesVatTotal += $bucket['vat_grosze'];
            $salesNetKnown += $bucket['net_grosze'];
        }

        $hasFullSalesVat = $salesUnassignedVatGross === 0;
        $netSalesNet = $hasFullSalesVat ? $salesNetKnown : null;
        $salesMarginBase = $netSalesNet ?? $netSalesGross;
        $operatingUsesGrossFallback = $netSalesNet === null;

        $grossMargin = $salesMarginBase - $cogsNetGrosze;
        $grossMarginPercent = $salesMarginBase > 0
            ? round(($grossMargin / $salesMarginBase) * 100, 1)
            : null;

        $operatingResult = $grossMargin - $stockLossesNet - $platformCommissionGross - $fixedCostsEffective;

        return new CashflowPeriodReport(
            shopId: $shopId,
            locationId: $locationId,
            fromDate: $fromDate,
            toDate: $toDate,
            entriesCount: $entriesCount,
            totalIncomeGrossGrosze: $totalIncomeGross,
            totalExpenseGrossGrosze: $totalExpenseGross,
            cashflowBalanceGrosze: $totalIncomeGross - $totalExpenseGross,
            paidIncomeGrossGrosze: $paidIncomeGross,
            paidExpenseGrossGrosze: $paidExpenseGross,
            unpaidExpenseGrossGrosze: $unpaidExpenseGross,
            salesGrossGrosze: $salesGross,
            salesAdjustmentsGrossGrosze: $salesAdjustmentsGross,
            netSalesGrossGrosze: $netSalesGross,
            netSalesNetGrosze: $netSalesNet,
            salesVatTotalGrosze: $salesVatTotal,
            salesUnassignedVatGrossGrosze: $salesUnassignedVatGross,
            stockPurchaseGrossGrosze: $stockPurchaseGross,
            stockPurchaseNetGrosze: $stockPurchaseNet,
            stockPurchasePaidGrossGrosze: $stockPurchasePaidGross,
            stockPurchaseUnpaidGrossGrosze: $stockPurchaseUnpaidGross,
            platformCommissionGrossGrosze: $platformCommissionGross,
            stockLossesNetGrosze: $stockLossesNet,
            fixedCostsGrossGrosze: $fixedCostsGross,
            fixedCostsEffectiveGrosze: $fixedCostsEffective,
            cogsNetGrosze: $cogsNetGrosze,
            cogsEstimated: $cogsEstimated,
            cogsMissingItemsCount: $cogsMissingItemsCount,
            grossMarginGrosze: $grossMargin,
            grossMarginPercent: $grossMarginPercent,
            operatingResultGrosze: $operatingResult,
            operatingUsesGrossSalesFallback: $operatingUsesGrossFallback,
            salesVatByRate: $salesVatByRate,
            expenseVatByRate: $expenseVatByRate,
            expenseUnassignedVatGrossGrosze: $expenseUnassignedVatGross,
            byCategory: $byCategory,
        );
    }

    /**
     * @param  array{vat: array<array-key, array{gross_grosze: int, net_grosze: int, vat_grosze: int}>, unassigned: int}  $state
     * @return array{vat: array<array-key, array{gross_grosze: int, net_grosze: int, vat_grosze: int}>, unassigned: int}
     */
    private static function accumulateVat(array $state, CashflowEntry $entry, int $sign): array
    {
        $summary = $entry->vat_summary;
        if ($summary !== null && $summary !== []) {
            $coveredGross = 0;
            foreach ($summary as $rate => $row) {
                $rateKey = strval($rate);
                if (! isset($state['vat'][$rateKey])) {
                    $state['vat'][$rateKey] = ['gross_grosze' => 0, 'net_grosze' => 0, 'vat_grosze' => 0];
                }
                $rowGross = $row['gross_grosze'];
                $rowNet = $row['net_grosze'];
                $rowVat = $row['vat_grosze'];

                $state['vat'][$rateKey]['gross_grosze'] += $sign * $rowGross;
                $state['vat'][$rateKey]['net_grosze'] += $sign * $rowNet;
                $state['vat'][$rateKey]['vat_grosze'] += $sign * $rowVat;
                $coveredGross += $rowGross;
            }

            $remainder = $entry->amount_gross_grosze - $coveredGross;
            if ($remainder > 0) {
                $state['unassigned'] += $sign * $remainder;
            }

            return $state;
        }

        if ($entry->vat_rate !== null) {
            $rateKey = $entry->vat_rate->value;
            if (! isset($state['vat'][$rateKey])) {
                $state['vat'][$rateKey] = ['gross_grosze' => 0, 'net_grosze' => 0, 'vat_grosze' => 0];
            }
            $gross = $entry->amount_gross_grosze;
            $net = $entry->amount_net_grosze ?? VatCalculator::netFromGross($gross, $entry->vat_rate);
            $vat = $gross - $net;

            $state['vat'][$rateKey]['gross_grosze'] += $sign * $gross;
            $state['vat'][$rateKey]['net_grosze'] += $sign * $net;
            $state['vat'][$rateKey]['vat_grosze'] += $sign * $vat;

            return $state;
        }

        $state['unassigned'] += $sign * $entry->amount_gross_grosze;

        return $state;
    }

    /**
     * @param  array<array-key, array{gross_grosze: int, net_grosze: int, vat_grosze: int}>  $acc
     * @return array<array-key, array{rate: string, label: string, gross_grosze: int, net_grosze: int, vat_grosze: int}>
     */
    private static function formatVatBuckets(array $acc): array
    {
        $out = [];
        foreach ([VatRate::Rate23, VatRate::Rate8, VatRate::Rate5, VatRate::Exempt] as $rate) {
            if (! isset($acc[$rate->value])) {
                continue;
            }

            $row = $acc[$rate->value];
            if ($row['gross_grosze'] === 0 && $row['net_grosze'] === 0 && $row['vat_grosze'] === 0) {
                continue;
            }

            $out[$rate->value] = [
                'rate' => $rate->value,
                'label' => $rate->label(),
                'gross_grosze' => $row['gross_grosze'],
                'net_grosze' => $row['net_grosze'],
                'vat_grosze' => $row['vat_grosze'],
            ];
        }

        return $out;
    }
}
