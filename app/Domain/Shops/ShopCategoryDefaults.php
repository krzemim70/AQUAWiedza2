<?php

namespace App\Domain\Shops;

use App\Domain\KnowledgeBase\Models\Area;
use Illuminate\Support\Facades\DB;

/**
 * Domyślna struktura kategorii sklepu (5 działów z Area oraz podkategorie mapowane na kolumny bazy wiedzy).
 * Pielęgnacja dzielona jest według rodzaju produktu na podstawie kolumn `obszar` i `rodzaj_zadania`.
 */
final class ShopCategoryDefaults
{
    /**
     * @return list<array{
     *     slug: string,
     *     name: string,
     *     area: string,
     *     intro: string,
     *     sort_order: int,
     *     children: list<array{slug: string, name: string, filter_column: string, filter_value: string, sort_order: int}>,
     * }>
     */
    public static function definitions(): array
    {
        return [
            [
                'slug' => 'ryby',
                'name' => 'Ryby i bezkręgowce',
                'area' => Area::Fauna->value,
                'intro' => 'Oferty ryb akwariowych, krewetek i ślimaków z lokalnych sklepów powiązane z bazą wiedzy Aikwarium.',
                'sort_order' => 10,
                'children' => [
                    ['slug' => 'ryby-akwariowe', 'name' => 'Ryby akwariowe', 'filter_column' => 'Typ', 'filter_value' => 'Ryba', 'sort_order' => 10],
                    ['slug' => 'krewetki-i-skorupiaki', 'name' => 'Krewetki i skorupiaki', 'filter_column' => 'Typ', 'filter_value' => 'Skorupiak', 'sort_order' => 20],
                    ['slug' => 'slimaki', 'name' => 'Ślimaki', 'filter_column' => 'Typ', 'filter_value' => 'Ślimak', 'sort_order' => 30],
                ],
            ],
            [
                'slug' => 'rosliny',
                'name' => 'Rośliny',
                'area' => Area::Flora->value,
                'intro' => 'Rośliny akwariowe na przód, środek, tło, dekoracje i na powierzchnię wody z ofert lokalnych sklepów.',
                'sort_order' => 20,
                'children' => [
                    ['slug' => 'przod', 'name' => 'Na przód', 'filter_column' => 'Strefa', 'filter_value' => 'Przód', 'sort_order' => 10],
                    ['slug' => 'srodek', 'name' => 'Na środek', 'filter_column' => 'Strefa', 'filter_value' => 'Środek', 'sort_order' => 20],
                    ['slug' => 'tlo', 'name' => 'Na tło', 'filter_column' => 'Strefa', 'filter_value' => 'Tło', 'sort_order' => 30],
                    ['slug' => 'na-dekoracje', 'name' => 'Na dekoracje', 'filter_column' => 'Strefa', 'filter_value' => 'Na dekoracje', 'sort_order' => 40],
                    ['slug' => 'plywajace', 'name' => 'Pływające', 'filter_column' => 'Strefa', 'filter_value' => 'Pływające', 'sort_order' => 50],
                ],
            ],
            [
                'slug' => 'sprzet',
                'name' => 'Sprzęt',
                'area' => Area::Equipment->value,
                'intro' => 'Filtry, oświetlenie LED, grzałki i zestawy CO2 dostępne w lokalnych sklepach akwarystycznych.',
                'sort_order' => 30,
                'children' => [
                    ['slug' => 'filtracja', 'name' => 'Filtracja', 'filter_column' => 'kategoria_glowna', 'filter_value' => 'Filtracja', 'sort_order' => 10],
                    ['slug' => 'oswietlenie-led', 'name' => 'Oświetlenie LED', 'filter_column' => 'kategoria_glowna', 'filter_value' => 'Oświetlenie LED', 'sort_order' => 20],
                    ['slug' => 'ogrzewanie', 'name' => 'Ogrzewanie', 'filter_column' => 'kategoria_glowna', 'filter_value' => 'Ogrzewanie', 'sort_order' => 30],
                    ['slug' => 'dozowanie-co2', 'name' => 'Dozowanie CO2', 'filter_column' => 'kategoria_glowna', 'filter_value' => 'Dozowanie CO2', 'sort_order' => 40],
                ],
            ],
            [
                'slug' => 'pielegnacja',
                'name' => 'Pielęgnacja',
                'area' => Area::Care->value,
                'intro' => 'Pokarmy, nawozy, uzdatniacze, testy wody oraz pozostałe preparaty pielęgnacyjne do akwarium.',
                'sort_order' => 40,
                'children' => [
                    ['slug' => 'pokarmy', 'name' => 'Pokarmy', 'filter_column' => 'obszar', 'filter_value' => 'Pokarmy dla ryb;Pokarmy dla krewetek', 'sort_order' => 10],
                    ['slug' => 'nawozy', 'name' => 'Nawozy', 'filter_column' => 'obszar', 'filter_value' => 'Nawozy;Preparaty wzbogacające', 'sort_order' => 20],
                    ['slug' => 'uzdatniacze', 'name' => 'Uzdatniacze', 'filter_column' => 'obszar', 'filter_value' => 'Uzdatniacze wody;Biostartery', 'sort_order' => 30],
                    ['slug' => 'testy', 'name' => 'Testy wody', 'filter_column' => 'rodzaj_zadania', 'filter_value' => 'Testowanie wody', 'sort_order' => 40],
                    ['slug' => 'leki-i-witaminy', 'name' => 'Leki i witaminy', 'filter_column' => 'rodzaj_zadania', 'filter_value' => 'Leczenie fauny', 'sort_order' => 50],
                    ['slug' => 'antyglony-i-suplementy', 'name' => 'Antyglony i suplementy', 'filter_column' => 'rodzaj_zadania', 'filter_value' => 'Przeciwdziałanie glonom i niedoborom', 'sort_order' => 60],
                    ['slug' => 'media-i-podloza', 'name' => 'Media i podłoża', 'filter_column' => 'obszar', 'filter_value' => 'Media filtracyjne;Podłoża;Kamienie i skały', 'sort_order' => 70],
                    ['slug' => 'narzedzia-i-karmniki', 'name' => 'Narzędzia i karmniki', 'filter_column' => 'obszar', 'filter_value' => 'Czyszczenie szyb;Narzędzia do cięcia;Karmniki', 'sort_order' => 80],
                ],
            ],
            [
                'slug' => 'dekoracje',
                'name' => 'Dekoracje',
                'area' => Area::Decorations->value,
                'intro' => 'Skały, korzenie, podłoża i ozdoby akwariowe z ofert sklepów.',
                'sort_order' => 50,
                'children' => [
                    ['slug' => 'skaly', 'name' => 'Skały', 'filter_column' => 'rodzaj', 'filter_value' => 'Skały', 'sort_order' => 10],
                    ['slug' => 'korzenie', 'name' => 'Korzenie', 'filter_column' => 'rodzaj', 'filter_value' => 'Korzenie', 'sort_order' => 20],
                    ['slug' => 'podloza', 'name' => 'Podłoża', 'filter_column' => 'rodzaj', 'filter_value' => 'Podłoża', 'sort_order' => 30],
                    ['slug' => 'ozdoby', 'name' => 'Ozdoby', 'filter_column' => 'rodzaj', 'filter_value' => 'Ozdoby', 'sort_order' => 40],
                ],
            ],
        ];
    }

    /** Idempotentnie dopisuje brakujące kategorie startowe według sluga (istniejących nie nadpisuje). */
    public static function seed(): void
    {
        $now = now();

        foreach (self::definitions() as $department) {
            $parentId = DB::table('shop_categories')->where('slug', $department['slug'])->value('id');
            if ($parentId === null) {
                $parentId = DB::table('shop_categories')->insertGetId([
                    'parent_id' => null,
                    'slug' => $department['slug'],
                    'name' => $department['name'],
                    'area' => $department['area'],
                    'filter_column' => null,
                    'filter_value' => null,
                    'intro' => $department['intro'],
                    'description' => null,
                    'seo_title' => null,
                    'seo_description' => null,
                    'sort_order' => $department['sort_order'],
                    'active' => true,
                    'updated_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            foreach ($department['children'] as $child) {
                $exists = DB::table('shop_categories')->where('slug', $child['slug'])->exists();
                if ($exists) {
                    continue;
                }

                DB::table('shop_categories')->insert([
                    'parent_id' => $parentId,
                    'slug' => $child['slug'],
                    'name' => $child['name'],
                    'area' => $department['area'],
                    'filter_column' => $child['filter_column'],
                    'filter_value' => $child['filter_value'],
                    'intro' => null,
                    'description' => null,
                    'seo_title' => null,
                    'seo_description' => null,
                    'sort_order' => $child['sort_order'],
                    'active' => true,
                    'updated_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }
}
