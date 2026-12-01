<?php

namespace App\Domain\Shops\Data;

use Carbon\CarbonImmutable;

/**
 * Wygenerowany Protokół strat (RW) placówki sklepu z wyceną netto po cenach zakupu partii.
 * Zestawienie operacyjne — nie stanowi księgi podatkowej.
 */
final readonly class LossProtocol
{
    public const OPERATIONAL_DISCLAIMER = 'Zestawienie operacyjne — nie stanowi księgi podatkowej.';

    /**
     * @param  list<LossProtocolLine>  $lines
     */
    public function __construct(
        public string $protocolNo,
        public int $shopId,
        public string $shopName,
        public string $shopNip,
        public int $locationId,
        public string $locationName,
        public CarbonImmutable $generatedAt,
        public int $totalQty,
        public int $totalCostNetGrosze,
        public array $lines,
        public string $disclaimer = self::OPERATIONAL_DISCLAIMER,
    ) {}

    /** Eksport protokołu RW do prostego CSV z rozbiciem na pozycje (UTF-8, separator średnik). */
    public function toCsv(): string
    {
        $rows = [
            implode(';', [
                'nr_protokolu',
                'data_zdarzenia',
                'pozycja',
                'wariant',
                'pula',
                'ilosc',
                'jednostka',
                'powod',
                'nr_partii',
                'dokument_pochodzenia',
                'id_zamowienia',
                'cena_netto_grosze',
                'wartosc_netto_grosze',
                'uwagi',
                'utylizacja',
            ]),
        ];

        foreach ($this->lines as $line) {
            $fields = [
                $this->protocolNo,
                $line->occurredAt->format('Y-m-d H:i:s'),
                $line->itemName,
                $line->variant,
                $line->sourcePool->label(),
                (string) $line->qty,
                $line->unit->label(),
                $line->reason->label(),
                $line->batchCode ?? '',
                $line->originDocRef ?? '',
                $line->orderId !== null ? (string) $line->orderId : '',
                (string) $line->unitCostNetGrosze,
                (string) $line->totalCostNetGrosze,
                $line->note ?? '',
                $line->disposalNote ?? '',
            ];

            $rows[] = implode(';', array_map(static function (string $value): string {
                if (str_contains($value, ';') || str_contains($value, '"') || str_contains($value, "\n")) {
                    return '"'.str_replace('"', '""', $value).'"';
                }

                return $value;
            }, $fields));
        }

        return implode("\n", $rows)."\n";
    }
}
