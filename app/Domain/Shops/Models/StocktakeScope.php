<?php

namespace App\Domain\Shops\Models;

use App\Domain\KnowledgeBase\Models\Area;

/** Zakres pozycji obejmowanych spisem z natury (cała kartoteka albo wybrane kategorie). */
enum StocktakeScope: string
{
    case All = 'all';
    case Categories = 'categories';

    public const CATEGORY_PRIVATE = 'private';

    public function label(): string
    {
        return match ($this) {
            self::All => 'Cała kartoteka',
            self::Categories => 'Wybrane kategorie',
        };
    }

    /** @return array<string, string> */
    public static function categoryOptions(): array
    {
        $options = [];
        foreach (Area::cases() as $area) {
            $options[$area->value] = $area->label();
        }
        $options[self::CATEGORY_PRIVATE] = 'Pozycje prywatne (spoza katalogu)';

        return $options;
    }

    /** @return list<string> */
    public static function allowedCategoryKeys(): array
    {
        return array_keys(self::categoryOptions());
    }

    public static function categoryLabel(string $key): string
    {
        return self::categoryOptions()[$key] ?? $key;
    }
}
