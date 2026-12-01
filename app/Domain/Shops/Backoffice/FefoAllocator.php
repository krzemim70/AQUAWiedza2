<?php

namespace App\Domain\Shops\Backoffice;

use App\Domain\Shops\Models\StockBatch;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Czysty kalkulator porządku i alokacji FEFO (First Expired, First Out) dla partii magazynowych.
 * Partie blokujemy w SQL rosnąco po `id`, a kolejność rozchodu wyznaczamy tutaj w pamięci (bez zakleszczeń).
 */
final class FefoAllocator
{
    /**
     * Sortuje partie w porządku FEFO: najpierw z najwcześniejszą datą ważności, potem bez daty ważności (wg przyjęcia i id).
     *
     * @param  iterable<StockBatch>  $batches
     * @return list<StockBatch>
     */
    public static function sort(iterable $batches): array
    {
        $list = [];
        foreach ($batches as $batch) {
            $list[] = $batch;
        }

        usort($list, static function (StockBatch $a, StockBatch $b): int {
            $aExpires = $a->expires_at;
            $bExpires = $b->expires_at;

            if (($aExpires !== null) !== ($bExpires !== null)) {
                return $aExpires !== null ? -1 : 1;
            }

            if ($aExpires !== null && $bExpires !== null) {
                $dateCmp = $aExpires->toDateString() <=> $bExpires->toDateString();
                if ($dateCmp !== 0) {
                    return $dateCmp;
                }
            }

            $receivedCmp = $a->received_at->format('Y-m-d H:i:s.u') <=> $b->received_at->format('Y-m-d H:i:s.u');
            if ($receivedCmp !== 0) {
                return $receivedCmp;
            }

            return $a->id <=> $b->id;
        });

        return $list;
    }

    /**
     * Wylicza rozchód `$qty` sztuk z podanych partii w kolejności FEFO bez modyfikacji bazy.
     *
     * @param  iterable<StockBatch>  $batches
     * @return array{
     *     allocations: list<array{
     *         batch: StockBatch|null,
     *         batch_id: int|null,
     *         batch_code: string|null,
     *         origin_doc_ref: string|null,
     *         qty: int,
     *         unit_cost_net_grosze: int,
     *         unit_cost_gross_grosze: int,
     *         total_cost_net_grosze: int,
     *         total_cost_gross_grosze: int,
     *     }>,
     *     allocated_from_batches: int,
     *     unallocated: int,
     *     total_cost_net_grosze: int,
     *     total_cost_gross_grosze: int,
     * }
     */
    public static function allocate(
        iterable $batches,
        int $qty,
        string $pool = 'sellable',
        bool $includeExpired = true,
        ?DateTimeInterface $at = null,
        ?int $fallbackUnitCostNetGrosze = null,
        ?int $fallbackUnitCostGrossGrosze = null,
    ): array {
        if ($qty < 0) {
            throw new InvalidArgumentException('Ilość do rozchodu nie może być ujemna.');
        }

        if (! in_array($pool, ['sellable', 'quarantine'], true)) {
            throw new InvalidArgumentException("Nieznana pula partii: {$pool}.");
        }

        $remaining = $qty;
        $allocations = [];
        $allocatedFromBatches = 0;
        $totalNet = 0;
        $totalGross = 0;

        foreach (self::sort($batches) as $batch) {
            if ($remaining <= 0) {
                break;
            }

            if (! $includeExpired && $batch->isExpired($at)) {
                continue;
            }

            $available = $pool === 'quarantine'
                ? $batch->remaining_quarantine_qty
                : $batch->remaining_sellable_qty;

            if ($available <= 0) {
                continue;
            }

            $take = min($remaining, $available);
            $lineNet = $take * $batch->unit_cost_net_grosze;
            $lineGross = $take * $batch->unit_cost_gross_grosze;

            $allocations[] = [
                'batch' => $batch,
                'batch_id' => $batch->id,
                'batch_code' => $batch->batch_code,
                'origin_doc_ref' => $batch->origin_doc_ref,
                'qty' => $take,
                'unit_cost_net_grosze' => $batch->unit_cost_net_grosze,
                'unit_cost_gross_grosze' => $batch->unit_cost_gross_grosze,
                'total_cost_net_grosze' => $lineNet,
                'total_cost_gross_grosze' => $lineGross,
            ];

            $remaining -= $take;
            $allocatedFromBatches += $take;
            $totalNet += $lineNet;
            $totalGross += $lineGross;
        }

        $unallocated = $remaining;

        if ($remaining > 0 && $fallbackUnitCostNetGrosze !== null) {
            $grossUnit = $fallbackUnitCostGrossGrosze ?? $fallbackUnitCostNetGrosze;
            $lineNet = $remaining * $fallbackUnitCostNetGrosze;
            $lineGross = $remaining * $grossUnit;

            $allocations[] = [
                'batch' => null,
                'batch_id' => null,
                'batch_code' => null,
                'origin_doc_ref' => null,
                'qty' => $remaining,
                'unit_cost_net_grosze' => $fallbackUnitCostNetGrosze,
                'unit_cost_gross_grosze' => $grossUnit,
                'total_cost_net_grosze' => $lineNet,
                'total_cost_gross_grosze' => $lineGross,
            ];

            $totalNet += $lineNet;
            $totalGross += $lineGross;
        }

        return [
            'allocations' => $allocations,
            'allocated_from_batches' => $allocatedFromBatches,
            'unallocated' => $unallocated,
            'total_cost_net_grosze' => $totalNet,
            'total_cost_gross_grosze' => $totalGross,
        ];
    }
}
