<?php

use App\Domain\Shops\EanNumber;
use App\Domain\Shops\InStockEligibility;

it('generates valid internal EAN-13 codes with prefix 29 and parses stock item identifiers', function () {
    expect(EanNumber::MAX_LOCATION)->toBe(8_999);

    foreach ([1, 42, 9_876_543, EanNumber::MAX_STOCK_ITEM_ID] as $id) {
        $code = EanNumber::forStockItem($id);

        expect($code)->toHaveLength(13)
            ->and(str_starts_with($code, '29'))->toBeTrue()
            ->and(EanNumber::isValidEan13($code))->toBeTrue()
            ->and(EanNumber::isStockItemEan($code))->toBeTrue()
            ->and(EanNumber::isOrderEan($code))->toBeFalse()
            ->and(EanNumber::parseStockItemId($code))->toBe($id);

        $corrupted = substr($code, 0, 12).(((int) $code[12] + 1) % 10);
        expect(EanNumber::isValidEan13($corrupted))->toBeFalse()
            ->and(EanNumber::isStockItemEan($corrupted))->toBeFalse()
            ->and(EanNumber::parseStockItemId($corrupted))->toBeNull();
    }

    expect(fn () => EanNumber::forStockItem(0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => EanNumber::forStockItem(-5))->toThrow(InvalidArgumentException::class)
        ->and(fn () => EanNumber::forStockItem(EanNumber::MAX_STOCK_ITEM_ID + 1))->toThrow(InvalidArgumentException::class);
});

it('distinguishes order EAN-13 prefixes 20..28 from stock item prefix 29 and manufacturer EANs', function () {
    $orderDigits = '289990000001';
    $orderEan = $orderDigits.EanNumber::checkDigit($orderDigits);

    $manufacturerDigits = '590123412345';
    $manufacturerEan = $manufacturerDigits.EanNumber::checkDigit($manufacturerDigits);

    expect(EanNumber::isValidEan13($orderEan))->toBeTrue()
        ->and(EanNumber::isOrderEan($orderEan))->toBeTrue()
        ->and(EanNumber::isStockItemEan($orderEan))->toBeFalse()
        ->and(EanNumber::isValidEan13($manufacturerEan))->toBeTrue()
        ->and(EanNumber::isOrderEan($manufacturerEan))->toBeFalse()
        ->and(EanNumber::isStockItemEan($manufacturerEan))->toBeFalse();
});

it('evaluates cancellation rate thresholds using exact integer basis-point arithmetic', function () {
    expect(InStockEligibility::exceedsCancellationThreshold(1, 9, 500, 10))->toBeFalse()
        ->and(InStockEligibility::exceedsCancellationThreshold(1, 20, 500, 10))->toBeFalse()
        ->and(InStockEligibility::exceedsCancellationThreshold(1, 19, 500, 10))->toBeTrue()
        ->and(InStockEligibility::exceedsCancellationThreshold(2, 14, 500, 10))->toBeTrue()
        ->and(InStockEligibility::exceedsCancellationThreshold(0, 10, 0, 10))->toBeFalse()
        ->and(InStockEligibility::exceedsCancellationThreshold(1, 10, 0, 10))->toBeTrue();
});
