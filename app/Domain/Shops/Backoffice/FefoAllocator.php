<?php

namespace App\Domain\Shops\Backoffice;

use App\Domain\Shops\Data\FefoBatch;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Czysty kalkulator porządku i alokacji FEFO (First Expired, First Out) dla partii magazynowych.
 * Partie blokujemy w SQL rosnąco po `id`, a kolejność rozchodu wyznaczamy tutaj w pamięci (bez zakleszczeń).
 */
final class FefoAllocator
{
    /**
     * Partia z datą ważności jest przeterminowana od dnia następnego po `expiresAt` we wskazanej strefie czasowej.
     */
    public static function isDateExpired(
        ?DateTimeInterface $expiresAt,
        ?DateTimeInterface $at = null,
        string $timezone = 'Europe/Warsaw',
    ): bool {
        if ($expiresAt === null) {
            return false;
        }

        $reference = $at !== null
            ? DateTimeImmutable::createFromInterface($at)
            : new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $today = $reference->setTimezone(new DateTimeZone($timezone))->format('Y-m-d');

        return $expiresAt->format('Y-m-d') < $today;
    }

    /**
     * Sortuje partie w porządku FEFO: najpierw z najwcześniejszą datą ważności, potem bez daty ważności (wg przyjęcia i id).
     *
     * @param  iterable<FefoBatch>  $batches
     * @return list<FefoBatch>
     */
    public static function sort(iterable $batches): array
    {
        $list = [];
        foreach ($batches as $batch) {
            $list[] = $batch;
        }

        $utc = new DateTimeZone('UTC');

        usort($list, static function (FefoBatch $a, FefoBatch $b) use ($utc): int {
            $aExpires = $a->expiresAt;
            $bExpires = $b->expiresAt;

            if (($aExpires !== null) !== ($bExpires !== null)) {
                return $aExpires !== null ? -1 : 1;
            }

            if ($aExpires !== null && $bExpires !== null) {
                $dateCmp = $aExpires->format('Y-m-d') <=> $bExpires->format('Y-m-d');
                if ($dateCmp !== 0) {
                    return $dateCmp;
                }
            }

            $aReceived = DateTimeImmutable::createFromInterface($a->receivedAt)->setTimezone($utc)->format('Y-m-d H:i:s.u');
            $bReceived = DateTimeImmutable::createFromInterface($b->receivedAt)->setTimezone($utc)->format('Y-m-d H:i:s.u');
            $receivedCmp = $aReceived <=> $bReceived;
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
     * @param  iterable<FefoBatch>  $batches
     * @return array{
     *     allocations: list<array{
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
        string $timezone = 'Europe/Warsaw',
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

            if (! $includeExpired && self::isDateExpired($batch->expiresAt, $at, $timezone)) {
                continue;
            }

            $available = $pool === 'quarantine'
                ? $batch->remainingQuarantineQty
                : $batch->remainingSellableQty;

            if ($available <= 0) {
                continue;
            }

            $take = min($remaining, $available);
            $lineNet = $take * $batch->unitCostNetGrosze;
            $lineGross = $take * $batch->unitCostGrossGrosze;

            $allocations[] = [
                'batch_id' => $batch->id,
                'batch_code' => $batch->batchCode,
                'origin_doc_ref' => $batch->originDocRef,
                'qty' => $take,
                'unit_cost_net_grosze' => $batch->unitCostNetGrosze,
                'unit_cost_gross_grosze' => $batch->unitCostGrossGrosze,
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
