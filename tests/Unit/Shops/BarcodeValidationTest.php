<?php

use App\Domain\Shops\EanNumber;

it('validates EAN-13, EAN-8 and UPC-A barcodes with GS1 check digits', function (): void {
    expect(EanNumber::isValidEan13('5901234567893'))->toBeTrue()
        ->and(EanNumber::isValidEan13('4004218733619'))->toBeTrue()
        ->and(EanNumber::isValidEan13(EanNumber::forStockItem(42)))->toBeTrue()
        ->and(EanNumber::isValidEan8('96385074'))->toBeTrue()
        ->and(EanNumber::isValidUpcA('036000291452'))->toBeTrue()
        ->and(EanNumber::isValidBarcode('5901234567893'))->toBeTrue()
        ->and(EanNumber::isValidBarcode('96385074'))->toBeTrue()
        ->and(EanNumber::isValidBarcode('036000291452'))->toBeTrue()
        ->and(EanNumber::barcodeFormat('5901234567893'))->toBe('EAN-13')
        ->and(EanNumber::barcodeFormat('96385074'))->toBe('EAN-8')
        ->and(EanNumber::barcodeFormat('036000291452'))->toBe('UPC-A');
});

it('rejects barcodes with invalid check digits, lengths or non-digit characters', function (string $invalid): void {
    expect(EanNumber::isValidBarcode($invalid))->toBeFalse()
        ->and(EanNumber::barcodeFormat($invalid))->toBeNull();

    $failed = null;
    $rule = EanNumber::validationRule();
    $rule('ean', $invalid, function (string $message) use (&$failed): void {
        $failed = $message;
    });

    expect($failed)->toBe(EanNumber::barcodeValidationMessage());
})->with([
    'zła cyfra kontrolna EAN-13' => ['5901234567890'],
    'zła cyfra kontrolna EAN-8' => ['96385075'],
    'zła cyfra kontrolna UPC-A' => ['036000291453'],
    'za krótki kod (7 cyfr)' => ['9638507'],
    'nieobsługiwana długość (10 cyfr)' => ['1234567890'],
    'za długi kod (14 cyfr)' => ['05901234567893'],
    'litery w kodzie' => ['590123456789A'],
    'spacje w środku' => ['5901 2345 67893'],
]);

it('normalizes blank barcodes to null and allows empty values in validation rule', function (): void {
    expect(EanNumber::normalizeBarcode(null))->toBeNull()
        ->and(EanNumber::normalizeBarcode('   '))->toBeNull()
        ->and(EanNumber::normalizeBarcode('  5901234567893  '))->toBe('5901234567893')
        ->and(EanNumber::isBarcodeCandidate('5901234567890'))->toBeTrue()
        ->and(EanNumber::isBarcodeCandidate('Neon'))->toBeFalse();

    $failed = false;
    $rule = EanNumber::validationRule();
    $rule('ean', null, function () use (&$failed): void {
        $failed = true;
    });
    $rule('ean', '', function () use (&$failed): void {
        $failed = true;
    });

    expect($failed)->toBeFalse();
});
