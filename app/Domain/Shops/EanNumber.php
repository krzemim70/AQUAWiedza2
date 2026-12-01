<?php

namespace App\Domain\Shops;

use App\Domain\Shops\Models\Location;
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

    public static function isValidEan13(string $code): bool
    {
        if (preg_match('/^[0-9]{13}$/', $code) !== 1) {
            return false;
        }

        return (int) $code[12] === self::checkDigit(substr($code, 0, 12));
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
        $sum = 0;
        foreach (str_split($digits12) as $i => $digit) {
            $sum += (int) $digit * ($i % 2 === 0 ? 1 : 3);
        }

        return (10 - $sum % 10) % 10;
    }
}
