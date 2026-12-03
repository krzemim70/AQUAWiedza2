<?php

use App\Domain\Shops\Backoffice\CashflowCsvExporter;
use App\Domain\Shops\Data\CashflowPeriodReport;
use App\Domain\Shops\Models\CashflowCategory;
use App\Domain\Shops\Models\CashflowDirection;

it('formats grosze amounts into Polish zloty CSV strings and classifies cashflow categories cleanly', function () {
    expect(CashflowCsvExporter::zl(0))->toBe('0,00')
        ->and(CashflowCsvExporter::zl(105))->toBe('1,05')
        ->and(CashflowCsvExporter::zl(123456))->toBe('1234,56')
        ->and(CashflowCsvExporter::zl(-500))->toBe('-5,00')
        ->and(CashflowDirection::Income->label())->toBe('Przychód')
        ->and(CashflowDirection::Expense->label())->toBe('Rozchód / koszt')
        ->and(CashflowCategory::CounterSale->isAutomaticOnly())->toBeTrue()
        ->and(CashflowCategory::Electricity->isAutomaticOnly())->toBeFalse()
        ->and(CashflowCategory::Electricity->isFixedOperatingCost())->toBeTrue()
        ->and(array_key_exists('counter_sale', CashflowCategory::manualExpenseOptions()))->toBeFalse()
        ->and(CashflowPeriodReport::OPERATIONAL_DISCLAIMER)->toContain('nie stanowi księgi podatkowej');
});
