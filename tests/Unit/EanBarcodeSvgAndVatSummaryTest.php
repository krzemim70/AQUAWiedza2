<?php

use App\Domain\Shops\Backoffice\EanBarcodeSvg;
use App\Domain\Shops\Backoffice\VatCalculator;
use App\Domain\Shops\EanNumber;
use App\Domain\Shops\Models\VatRate;

it('encodes and renders valid EAN-13 and EAN-8 barcodes as SVG and rejects invalid digits', function () {
    $internal = EanNumber::forStockItem(42);
    $bits13 = EanBarcodeSvg::encodeBits($internal);
    $svg13 = EanBarcodeSvg::render($internal);

    expect($bits13)->not->toBeNull()
        ->and(strlen((string) $bits13))->toBe(95)
        ->and(str_starts_with((string) $bits13, '101'))->toBeTrue()
        ->and(str_ends_with((string) $bits13, '101'))->toBeTrue()
        ->and($svg13)->toContain('<svg', $internal, 'aria-label="Kod kreskowy '.$internal.'"');

    $ean8 = '96385074';
    $bits8 = EanBarcodeSvg::encodeBits($ean8);
    $svg8 = EanBarcodeSvg::render($ean8);

    expect(EanBarcodeSvg::isValidEan8($ean8))->toBeTrue()
        ->and($bits8)->not->toBeNull()
        ->and(strlen((string) $bits8))->toBe(67)
        ->and($svg8)->toContain('<svg', $ean8);

    $badCheckDigit = substr($internal, 0, 12).(((int) $internal[12] + 1) % 10);
    expect(EanBarcodeSvg::encodeBits($badCheckDigit))->toBeNull()
        ->and(EanBarcodeSvg::render($badCheckDigit))->toBeNull()
        ->and(EanBarcodeSvg::render('abc'))->toBeNull();
});

it('summarizes multi-rate PTU totals accurately in integer grosze', function () {
    $summary = VatCalculator::summarizePtu([
        ['vat_rate' => VatRate::Rate8, 'gross_grosze' => 1080],
        ['vat_rate' => VatRate::Rate5, 'gross_grosze' => 1050],
        ['vat_rate' => VatRate::Rate23, 'gross_grosze' => 2460],
        ['vat_rate' => VatRate::Exempt, 'gross_grosze' => 500],
        ['vat_rate' => VatRate::Rate8, 'gross_grosze' => 540],
    ]);

    expect(array_map('strval', array_keys($summary)))->toBe(['23', '8', '5', 'zw'])
        ->and($summary['23'])->toBe([
            'rate' => '23',
            'label' => '23%',
            'gross_grosze' => 2460,
            'net_grosze' => 2000,
            'vat_grosze' => 460,
        ])
        ->and($summary['8'])->toBe([
            'rate' => '8',
            'label' => '8%',
            'gross_grosze' => 1620,
            'net_grosze' => 1500,
            'vat_grosze' => 120,
        ])
        ->and($summary['5'])->toBe([
            'rate' => '5',
            'label' => '5%',
            'gross_grosze' => 1050,
            'net_grosze' => 1000,
            'vat_grosze' => 50,
        ])
        ->and($summary['zw'])->toBe([
            'rate' => 'zw',
            'label' => 'zw',
            'gross_grosze' => 500,
            'net_grosze' => 500,
            'vat_grosze' => 0,
        ]);
});
