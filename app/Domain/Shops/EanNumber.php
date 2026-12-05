<?php

namespace App\Domain\Shops;

use App\Domain\Shops\Models\Location;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Bezkolizyjna numeracja EAN-13 w module sklepów:
 * - zamówienia: `2` + numer placówki (4 cyfry, 0001..8999) + sekwencja globalna (7 cyfr) + cyfra kontrolna (`20001..28999`),
 * - etykiety pozycji magazynowych i akwariów: `29` + identyfikator `stock_item_id` (10 cyfr) + cyfra kontrolna (`29...`).
 */
class EanNumber
{
    public const MAX_LOCATION = 8_999;

    public const MAX_STOCK_ITEM_ID = 9_999_999_999;

    public const STOCK_ITEM_PREFIX = '29';

    private const MAX_SEQUENCE = 9_999_999;

    public function next(Location $location): string
    {
        // licznik blokowany jako ostatni; pod tą blokadą bezpieczne jest też nadawanie numeru placówki
        $last = (int) DB::table('shop_ean_sequence')->where('id', 1)->lockForUpdate()->value('last');
        $sequence = $last + 1;
        $location = Location::lockForUpdate()->findOrFail($location->id);
        $locationNo = $location->ean_no ?? ((int) Location::max('ean_no') + 1);

        if ($sequence > self::MAX_SEQUENCE || $locationNo > self::MAX_LOCATION) {
            Log::critical('Wyczerpana numeracja EAN zamówień.', ['sequence' => $sequence, 'location_no' => $locationNo]);
            throw ValidationException::withMessages(['ean' => 'Nie można nadać numeru zamówienia (wyczerpana numeracja). Administrator został powiadomiony.']);
        }

        DB::table('shop_ean_sequence')->where('id', 1)->update(['last' => $sequence]);
        if ($location->ean_no === null) {
            $location->forceFill(['ean_no' => $locationNo])->save();
        }

        $digits = '2'.str_pad((string) $locationNo, 4, '0', STR_PAD_LEFT).str_pad((string) $sequence, 7, '0', STR_PAD_LEFT);

        return $digits.self::checkDigit($digits);
    }

    /** Wewnętrzny kod EAN-13 pozycji magazynowej: `29` + 10 cyfr id + cyfra kontrolna. */
    public static function forStockItem(int $stockItemId): string
    {
        if ($stockItemId < 1 || $stockItemId > self::MAX_STOCK_ITEM_ID) {
            throw new InvalidArgumentException('Identyfikator pozycji magazynowej wykracza poza zakres kodu EAN-13.');
        }

        $digits = self::STOCK_ITEM_PREFIX.str_pad((string) $stockItemId, 10, '0', STR_PAD_LEFT);

        return $digits.self::checkDigit($digits);
    }

    public static function normalizeBarcode(?string $code): ?string
    {
        if ($code === null) {
            return null;
        }

        $trimmed = trim($code);

        return $trimmed === '' ? null : $trimmed;
    }

    public static function isBarcodeCandidate(string $code): bool
    {
        return preg_match('/^(?:[0-9]{8}|[0-9]{12}|[0-9]{13})$/', trim($code)) === 1;
    }

    public static function isValidEan13(string $code): bool
    {
        if (preg_match('/^[0-9]{13}$/', $code) !== 1) {
            return false;
        }

        return (int) $code[12] === self::checkDigit(substr($code, 0, 12));
    }

    public static function isValidEan8(string $code): bool
    {
        if (preg_match('/^[0-9]{8}$/', $code) !== 1) {
            return false;
        }

        return (int) $code[7] === self::checkDigitFor(substr($code, 0, 7));
    }

    public static function isValidUpcA(string $code): bool
    {
        if (preg_match('/^[0-9]{12}$/', $code) !== 1) {
            return false;
        }

        return (int) $code[11] === self::checkDigitFor(substr($code, 0, 11));
    }

    public static function isValidBarcode(string $code): bool
    {
        return self::isValidEan13($code) || self::isValidEan8($code) || self::isValidUpcA($code);
    }

    public static function barcodeFormat(string $code): ?string
    {
        return match (true) {
            self::isValidEan13($code) => 'EAN-13',
            self::isValidEan8($code) => 'EAN-8',
            self::isValidUpcA($code) => 'UPC-A',
            default => null,
        };
    }

    public static function barcodeValidationMessage(): string
    {
        return 'Podaj poprawny kod kreskowy EAN-13 (13 cyfr), EAN-8 (8 cyfr) lub UPC-A (12 cyfr) z prawidłową cyfrą kontrolną.';
    }

    /** @return Closure(string, mixed, Closure(string): void): void */
    public static function validationRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === null || $value === '') {
                return;
            }

            if (! is_string($value) || ! self::isValidBarcode(trim($value))) {
                $fail(self::barcodeValidationMessage());
            }
        };
    }

    public static function isStockItemEan(string $code): bool
    {
        return self::isValidEan13($code) && str_starts_with($code, self::STOCK_ITEM_PREFIX);
    }

    public static function isOrderEan(string $code): bool
    {
        return self::isValidEan13($code) && str_starts_with($code, '2') && ! str_starts_with($code, self::STOCK_ITEM_PREFIX);
    }

    public static function parseStockItemId(string $code): ?int
    {
        if (! self::isStockItemEan($code)) {
            return null;
        }

        $id = (int) substr($code, 2, 10);

        return $id > 0 ? $id : null;
    }

    /** Cyfra kontrolna z 12 cyfr: wagi 1 i 3 od lewej. */
    public static function checkDigit(string $digits12): int
    {
        return self::checkDigitFor($digits12);
    }

    /** Cyfra kontrolna GS1 dla ciągu cyfr danych (EAN-13: 12, UPC-A: 11, EAN-8: 7): wagi 3 i 1 od prawej. */
    public static function checkDigitFor(string $dataDigits): int
    {
        $sum = 0;
        $length = strlen($dataDigits);
        for ($i = 0; $i < $length; $i++) {
            $digit = (int) $dataDigits[$length - 1 - $i];
            $sum += $digit * ($i % 2 === 0 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10;
    }
}
