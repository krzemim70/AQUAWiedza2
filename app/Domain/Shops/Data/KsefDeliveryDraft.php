<?php

namespace App\Domain\Shops\Data;

/** Szkic dostawy PZ przygotowany z pliku XML faktury KSeF (FA(3)) do zatwierdzenia przez sklep. */
final readonly class KsefDeliveryDraft
{
    /**
     * @param  list<KsefDraftLine>  $lines
     */
    public function __construct(
        public ParsedKsefInvoice $invoice,
        public ?int $matchedSupplierId,
        public ?string $matchedSupplierName,
        public bool $supplierWillBeCreated,
        public array $lines,
    ) {}

    /**
     * Oblicza różnicę ceny zakupu netto (w groszach i procentach) względem poprzedniej dostawy.
     *
     * @return array{diff_grosze: int|null, diff_percent: float|null}
     */
    public static function costDiff(?int $previousNetGrosze, int $newNetGrosze): array
    {
        if ($previousNetGrosze === null) {
            return ['diff_grosze' => null, 'diff_percent' => null];
        }

        $diff = $newNetGrosze - $previousNetGrosze;
        $percent = $previousNetGrosze > 0
            ? round(($diff / $previousNetGrosze) * 100, 1)
            : null;

        return [
            'diff_grosze' => $diff,
            'diff_percent' => $percent,
        ];
    }
}
