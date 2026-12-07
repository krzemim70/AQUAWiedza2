<?php

namespace App\Domain\Shops;

use App\Domain\Shops\Models\Shop;
use Illuminate\Support\Str;

/** Normalizacja, walidacja formatu i generowanie unikalnego sluga sklepu z nazwy. */
final class ShopSlug
{
    public const MAX_LENGTH = 120;

    public const FORMAT_REGEX = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    public const NON_NUMERIC_REGEX = '/^\d+$/';

    public static function normalize(string $value): string
    {
        return Str::lower(trim($value));
    }

    public static function baseFromName(string $name): string
    {
        $slug = trim(Str::limit(Str::slug($name), self::MAX_LENGTH - 12, ''), '-');
        if ($slug === '') {
            return 'sklep';
        }

        if (ctype_digit($slug)) {
            return 'sklep-'.$slug;
        }

        return $slug;
    }

    public static function uniqueForName(string $name, ?int $ignoreShopId = null): string
    {
        $base = self::baseFromName($name);
        $candidate = $base;
        $suffix = 2;

        while (self::exists($candidate, $ignoreShopId)) {
            $tail = '-'.$suffix;
            $prefix = trim(Str::limit($base, self::MAX_LENGTH - strlen($tail), ''), '-');
            $candidate = ($prefix !== '' ? $prefix : 'sklep').$tail;
            $suffix++;
        }

        return $candidate;
    }

    public static function isValidFormat(string $slug): bool
    {
        return strlen($slug) >= 2
            && strlen($slug) <= self::MAX_LENGTH
            && preg_match(self::FORMAT_REGEX, $slug) === 1
            && preg_match(self::NON_NUMERIC_REGEX, $slug) !== 1;
    }

    private static function exists(string $slug, ?int $ignoreShopId = null): bool
    {
        $query = Shop::query()->where('slug', $slug);
        if ($ignoreShopId !== null) {
            $query->whereKeyNot($ignoreShopId);
        }

        return $query->exists();
    }
}
