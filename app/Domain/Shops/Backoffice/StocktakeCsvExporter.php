<?php

namespace App\Domain\Shops\Backoffice;

use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\Stocktake;
use App\Domain\Shops\Models\StocktakeLine;
use App\Domain\Shops\Models\StocktakeScope;

/**
 * Eksporter CSV i kalkulator podsumowania arkusza spisu z natury dla biura rachunkowego.
 * Kwoty zapisywane są w złotych z przecinkiem (np. 123,45), z sumami i klauzulą operacyjną.
 */
final class StocktakeCsvExporter
{
    /**
     * Wylicza wiersze arkusza spisu oraz sumy zbiorcze (dla otwartego spisu z uwzględnieniem bieżących ruchów).
     *
     * @param  iterable<StocktakeLine>  $lines
     * @param  array<int, int>  $liveMovementsByItem
     * @return array{
     *     rows: list<array{
     *         lp: int,
     *         line: StocktakeLine,
     *         expected_qty: int,
     *         movements_qty: int,
     *         expected_after_movements: int,
     *         counted_qty: int|null,
     *         diff_qty: int|null,
     *         unit_cost_net_grosze: int,
     *         valuation_net_grosze: int,
     *         diff_value_net_grosze: int,
     *     }>,
     *     totals: array{
     *         items_count: int,
     *         counted_items_count: int,
     *         uncounted_items_count: int,
     *         diff_items_count: int,
     *         expected_qty: int,
     *         movements_qty: int,
     *         expected_after_movements: int,
     *         counted_qty: int,
     *         diff_qty: int,
     *         valuation_net_grosze: int,
     *         diff_value_net_grosze: int,
     *     },
     * }
     */
    public static function buildSheet(Stocktake $stocktake, iterable $lines, array $liveMovementsByItem = []): array
    {
        $rows = [];
        $totals = [
            'items_count' => 0,
            'counted_items_count' => 0,
            'uncounted_items_count' => 0,
            'diff_items_count' => 0,
            'expected_qty' => 0,
            'movements_qty' => 0,
            'expected_after_movements' => 0,
            'counted_qty' => 0,
            'diff_qty' => 0,
            'valuation_net_grosze' => 0,
            'diff_value_net_grosze' => 0,
        ];

        $lp = 0;
        $isClosed = $stocktake->isClosed();

        foreach ($lines as $line) {
            $lp++;
            $expected = $line->expected_qty;
            $movements = $isClosed
                ? $line->movements_qty
                : ($liveMovementsByItem[$line->stock_item_id] ?? 0);
            $expectedAfter = $expected + $movements;
            $counted = $line->counted_qty;
            $diff = $counted !== null
                ? ($isClosed ? $line->diff_qty : $counted - $expectedAfter)
                : null;
            $unitCost = $line->unit_cost_net_grosze;
            $valuation = $counted !== null ? $counted * $unitCost : 0;
            $diffValue = $diff !== null ? $diff * $unitCost : 0;

            $rows[] = [
                'lp' => $lp,
                'line' => $line,
                'expected_qty' => $expected,
                'movements_qty' => $movements,
                'expected_after_movements' => $expectedAfter,
                'counted_qty' => $counted,
                'diff_qty' => $diff,
                'unit_cost_net_grosze' => $unitCost,
                'valuation_net_grosze' => $valuation,
                'diff_value_net_grosze' => $diffValue,
            ];

            $totals['items_count']++;
            $totals['expected_qty'] += $expected;
            $totals['movements_qty'] += $movements;
            $totals['expected_after_movements'] += $expectedAfter;

            if ($counted !== null) {
                $totals['counted_items_count']++;
                $totals['counted_qty'] += $counted;
                $totals['valuation_net_grosze'] += $valuation;
            } else {
                $totals['uncounted_items_count']++;
            }

            if ($diff !== null) {
                $totals['diff_qty'] += $diff;
                $totals['diff_value_net_grosze'] += $diffValue;
                if ($diff !== 0) {
                    $totals['diff_items_count']++;
                }
            }
        }

        return [
            'rows' => $rows,
            'totals' => $totals,
        ];
    }

    /**
     * @param  iterable<StocktakeLine>  $lines
     * @param  array<int, int>  $liveMovementsByItem
     */
    public static function export(Shop $shop, Stocktake $stocktake, iterable $lines, array $liveMovementsByItem = []): string
    {
        $tz = (string) config('app.display_timezone', 'Europe/Warsaw');
        $sheet = self::buildSheet($stocktake, $lines, $liveMovementsByItem);
        $totals = $sheet['totals'];

        $openedBy = $stocktake->opener->name ?? '—';
        $openedAt = $stocktake->opened_at->copy()->setTimezone($tz)->format('Y-m-d H:i');
        $closedBy = $stocktake->closer->name ?? '—';
        $closedAt = $stocktake->closed_at !== null
            ? $stocktake->closed_at->copy()->setTimezone($tz)->format('Y-m-d H:i')
            : '—';

        $csvRows = [
            self::line([
                '# '.Stocktake::OPERATIONAL_DISCLAIMER,
                "Sklep: {$shop->name} (NIP: {$shop->nip})",
                'Placówka: '.($stocktake->location->name ?? 'Cały sklep'),
            ]),
            self::line([
                "Spis: {$stocktake->name}",
                'Data spisu: '.$stocktake->stocktake_date->toDateString(),
                'Stan: '.$stocktake->state->label(),
                'Zakres: '.$stocktake->scopeLabel(),
                "Otworzył: {$openedBy} ({$openedAt})",
                "Zamknął: {$closedBy} ({$closedAt})",
            ]),
            self::line([
                'lp',
                'kod_wewnetrzny',
                'kod_ean',
                'sku',
                'nazwa',
                'wariant',
                'kategoria',
                'placowka',
                'jednostka',
                'ilosc_ksiegowa_otwarcie',
                'ruchy_w_trakcie',
                'ilosc_ksiegowa_koncowa',
                'ilosc_policzona',
                'roznica',
                'cena_zakupu_netto_zl',
                'wartosc_netto_zl',
                'wartosc_roznicy_netto_zl',
                'uwaga',
            ]),
        ];

        foreach ($sheet['rows'] as $row) {
            $line = $row['line'];
            $item = $line->stockItem;
            $categoryLabel = $item->area !== null
                ? $item->area->label()
                : StocktakeScope::categoryLabel(StocktakeScope::CATEGORY_PRIVATE);

            $csvRows[] = self::line([
                (string) $row['lp'],
                $item->internal_ean13 ?? '',
                $item->ean ?? '',
                $item->sku ?? '',
                $item->name,
                $item->variant,
                $categoryLabel,
                $item->location->name,
                $item->unit->label(),
                (string) $row['expected_qty'],
                (string) $row['movements_qty'],
                (string) $row['expected_after_movements'],
                $row['counted_qty'] !== null ? (string) $row['counted_qty'] : '',
                $row['diff_qty'] !== null ? (string) $row['diff_qty'] : '',
                self::zl($row['unit_cost_net_grosze']),
                self::zl($row['valuation_net_grosze']),
                self::zl($row['diff_value_net_grosze']),
                $line->note ?? '',
            ]);
        }

        $csvRows[] = self::line([
            'RAZEM',
            '',
            '',
            '',
            "Pozycji: {$totals['items_count']} (policzonych: {$totals['counted_items_count']}, niepoliczonych: {$totals['uncounted_items_count']})",
            '',
            '',
            '',
            '',
            (string) $totals['expected_qty'],
            (string) $totals['movements_qty'],
            (string) $totals['expected_after_movements'],
            (string) $totals['counted_qty'],
            (string) $totals['diff_qty'],
            '',
            self::zl($totals['valuation_net_grosze']),
            self::zl($totals['diff_value_net_grosze']),
            '',
        ]);

        return implode("\n", $csvRows)."\n";
    }

    public static function zl(int $grosze): string
    {
        return number_format($grosze / 100, 2, ',', '');
    }

    /**
     * @param  list<string>  $fields
     */
    private static function line(array $fields): string
    {
        return implode(';', array_map(static function (string $value): string {
            if (str_contains($value, ';') || str_contains($value, '"') || str_contains($value, "\n") || str_contains($value, "\r")) {
                return '"'.str_replace('"', '""', $value).'"';
            }

            return $value;
        }, $fields));
    }
}
