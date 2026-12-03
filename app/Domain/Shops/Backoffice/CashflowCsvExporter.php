<?php

namespace App\Domain\Shops\Backoffice;

use App\Domain\Shops\Data\CashflowPeriodReport;
use App\Domain\Shops\Models\CashflowEntry;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\VatRate;

/**
 * Eksporter CSV zestawienia operacyjnego przychodów i rozchodów dla biura rachunkowego.
 * Wszystkie kwoty wyrażone są w złotych z przecinkiem (np. 123,45), z rozbiciem VAT wg stawek i wyraźną klauzulą nieksięgową.
 */
final class CashflowCsvExporter
{
    /**
     * @param  iterable<CashflowEntry>  $entries
     */
    public static function export(Shop $shop, CashflowPeriodReport $report, iterable $entries): string
    {
        $tz = (string) config('app.display_timezone', 'Europe/Warsaw');

        $rows = [
            self::line([
                '# '.$report->disclaimer,
                "Sklep: {$shop->name} (NIP: {$shop->nip})",
                "Okres: {$report->fromDate} - {$report->toDate}",
            ]),
            self::line([
                'data_operacji',
                'kierunek',
                'kategoria',
                'placowka',
                'opis',
                'termin_platnosci',
                'status_platnosci',
                'data_zaplaty',
                'brutto_zl',
                'netto_zl',
                'vat_zl',
                'stawka_vat',
                'brutto_23_zl',
                'netto_23_zl',
                'vat_23_zl',
                'brutto_8_zl',
                'netto_8_zl',
                'vat_8_zl',
                'brutto_5_zl',
                'netto_5_zl',
                'vat_5_zl',
                'brutto_zw_zl',
                'zrodlo',
            ]),
        ];

        foreach ($entries as $entry) {
            $vatMap = self::resolveVatBuckets($entry);
            $netGrosze = $entry->amount_net_grosze;
            $vatGrosze = $entry->vatAmountGrosze();
            $firstBucket = $vatMap === [] ? false : reset($vatMap);
            $rateLabel = match (true) {
                $entry->vat_rate !== null => $entry->vat_rate->label(),
                count($vatMap) > 1 => 'mieszane',
                is_array($firstBucket) => $firstBucket['label'],
                default => 'brak',
            };

            $rows[] = self::line([
                $entry->occurred_on->toDateString(),
                $entry->direction->label(),
                $entry->category->label(),
                $entry->location->name ?? 'Cały sklep',
                $entry->description,
                $entry->due_on?->toDateString() ?? '',
                $entry->paid_at !== null ? 'Opłacone' : 'Nieopłacone',
                $entry->paid_at !== null ? $entry->paid_at->copy()->setTimezone($tz)->format('Y-m-d') : '',
                self::zl($entry->amount_gross_grosze),
                $netGrosze !== null ? self::zl($netGrosze) : '',
                $vatGrosze !== null ? self::zl($vatGrosze) : '',
                $rateLabel,
                self::bucketZl($vatMap, VatRate::Rate23->value, 'gross_grosze'),
                self::bucketZl($vatMap, VatRate::Rate23->value, 'net_grosze'),
                self::bucketZl($vatMap, VatRate::Rate23->value, 'vat_grosze'),
                self::bucketZl($vatMap, VatRate::Rate8->value, 'gross_grosze'),
                self::bucketZl($vatMap, VatRate::Rate8->value, 'net_grosze'),
                self::bucketZl($vatMap, VatRate::Rate8->value, 'vat_grosze'),
                self::bucketZl($vatMap, VatRate::Rate5->value, 'gross_grosze'),
                self::bucketZl($vatMap, VatRate::Rate5->value, 'net_grosze'),
                self::bucketZl($vatMap, VatRate::Rate5->value, 'vat_grosze'),
                self::bucketZl($vatMap, VatRate::Exempt->value, 'gross_grosze'),
                $entry->source_type !== null ? "{$entry->source_type}:{$entry->source_id}" : 'reczny',
            ]);
        }

        $rows[] = self::line(['# PODSUMOWANIE OKRESU (Zestawienie operacyjne — nie stanowi KPiR)']);
        $rows[] = self::line(['Utarg skorygowany (sprzedaż - storna - zwroty) brutto (zł)', self::zl($report->netSalesGrossGrosze)]);
        if ($report->netSalesNetGrosze !== null) {
            $rows[] = self::line(['Sprzedaż netto ze znanych stawek VAT (zł)', self::zl($report->netSalesNetGrosze)]);
        }
        $rows[] = self::line(['Koszt własny sprzedanych towarów (COGS netto, zł)', self::zl($report->cogsNetGrosze)]);
        $rows[] = self::line(['Marża handlowa szacunkowa (zł)', self::zl($report->grossMarginGrosze)]);
        $rows[] = self::line(['Straty magazynowe RW netto (zł)', self::zl($report->stockLossesNetGrosze)]);
        $rows[] = self::line(['Prowizja platformy (zł)', self::zl($report->platformCommissionGrossGrosze)]);
        $rows[] = self::line(['Koszty stałe i operacyjne (zł)', self::zl($report->fixedCostsGrossGrosze)]);
        $rows[] = self::line(['Zakupy towaru PZ brutto / netto (zł)', self::zl($report->stockPurchaseGrossGrosze), self::zl($report->stockPurchaseNetGrosze)]);
        $rows[] = self::line(['Szacunkowy wynik operacyjny (zł)', self::zl($report->operatingResultGrosze)]);
        $rows[] = self::line(['Saldo przepływów (wpływy - rozchody brutto, zł)', self::zl($report->cashflowBalanceGrosze)]);

        foreach ([VatRate::Rate23, VatRate::Rate8, VatRate::Rate5, VatRate::Exempt] as $rate) {
            if (isset($report->salesVatByRate[$rate->value])) {
                $b = $report->salesVatByRate[$rate->value];
                $rows[] = self::line([
                    "VAT sprzedaż {$rate->label()} (netto / VAT / brutto zł)",
                    self::zl($b['net_grosze']),
                    self::zl($b['vat_grosze']),
                    self::zl($b['gross_grosze']),
                ]);
            }
            if (isset($report->expenseVatByRate[$rate->value])) {
                $b = $report->expenseVatByRate[$rate->value];
                $rows[] = self::line([
                    "VAT zakupy i koszty {$rate->label()} (netto / VAT / brutto zł)",
                    self::zl($b['net_grosze']),
                    self::zl($b['vat_grosze']),
                    self::zl($b['gross_grosze']),
                ]);
            }
        }

        return implode("\n", $rows)."\n";
    }

    public static function zl(int $grosze): string
    {
        return number_format($grosze / 100, 2, ',', '');
    }

    /**
     * @return array<array-key, array{rate: string, label: string, gross_grosze: int, net_grosze: int, vat_grosze: int}>
     */
    private static function resolveVatBuckets(CashflowEntry $entry): array
    {
        if ($entry->vat_summary !== null && $entry->vat_summary !== []) {
            return $entry->vat_summary;
        }

        if ($entry->vat_rate === null) {
            return [];
        }

        $gross = $entry->amount_gross_grosze;
        $net = $entry->amount_net_grosze ?? VatCalculator::netFromGross($gross, $entry->vat_rate);

        return [
            $entry->vat_rate->value => [
                'rate' => $entry->vat_rate->value,
                'label' => $entry->vat_rate->label(),
                'gross_grosze' => $gross,
                'net_grosze' => $net,
                'vat_grosze' => $gross - $net,
            ],
        ];
    }

    /**
     * @param  array<array-key, array{rate: string, label: string, gross_grosze: int, net_grosze: int, vat_grosze: int}>  $vatMap
     * @param  'gross_grosze'|'net_grosze'|'vat_grosze'  $field
     */
    private static function bucketZl(array $vatMap, string $rate, string $field): string
    {
        if (! isset($vatMap[$rate])) {
            return '';
        }

        return self::zl($vatMap[$rate][$field]);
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
