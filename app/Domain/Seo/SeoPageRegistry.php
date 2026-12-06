<?php

namespace App\Domain\Seo;

/** Słownik publicznych ścieżek stałych oraz ich domyślnych tytułów i opisów. */
final class SeoPageRegistry
{
    /** @return array<string, array{label: string, title: string, description: string}> */
    public static function all(): array
    {
        return [
            '/' => [
                'label' => 'Strona główna',
                'title' => 'Aikwarium | dobór ryb i roślin do akwarium',
                'description' => 'Doradca akwarystyczny: dobierz ryby i rośliny do wielkości zbiornika, temperatury i pH, sprawdź parametry i oferty sklepów zoologicznych.',
            ],
            '/dobor' => [
                'label' => 'Szybki dobór ryb',
                'title' => 'Szybki dobór ryb | Aikwarium',
                'description' => 'Szybki dobór ryb: wybierz wielkość akwarium, a pokażemy gatunek, który do niego pasuje.',
            ],
            '/doradca' => [
                'label' => 'Doradca akwarystyczny',
                'title' => 'Doradca akwarystyczny | Aikwarium',
                'description' => 'Doradca akwarystyczny Aikwarium: szybki dobór ryb, kreator zbiornika i ranking obsady dla Twojego akwarium.',
            ],
            '/kreator-akwarium' => [
                'label' => 'Kreator akwarium',
                'title' => 'Kreator akwarium | Aikwarium',
                'description' => 'Kreator akwarium: dobierz litraż, ryby i bezkręgowce, rośliny, sprzęt oraz pielęgnację z porównaniem zgodności na podstawie bazy wiedzy Aikwarium.',
            ],
            '/kalkulatory' => [
                'label' => 'Kalkulatory',
                'title' => 'Kalkulatory | Aikwarium',
                'description' => 'Kalkulatory akwarystyczne: oblicz litraż zbiornika z wymiarów, przelicz dawkowanie z etykiety, oszacuj CO₂ z KH i pH oraz obciążenie obsadą.',
            ],
            '/kalkulatory/litraz' => [
                'label' => 'Kalkulator: Litraż z wymiarów',
                'title' => 'Litraż z wymiarów | Aikwarium',
                'description' => 'Oblicz pojemność brutto i netto akwarium prostopadłościennego lub walcowatego z wymiarów w centymetrach.',
            ],
            '/kalkulatory/dawkowanie' => [
                'label' => 'Kalkulator: Dawkowanie z etykiety',
                'title' => 'Dawkowanie z etykiety | Aikwarium',
                'description' => 'Przelicz dawkę preparatu lub nawozu z etykiety producenta proporcjonalnie do litrażu Twojego akwarium lub podmienianej wody.',
            ],
            '/kalkulatory/co2' => [
                'label' => 'Kalkulator: CO₂ z KH i pH',
                'title' => 'CO₂ z KH i pH | Aikwarium',
                'description' => 'Oszacuj przybliżone stężenie CO₂ w wodzie słodkiej na podstawie zmierzonych wartości KH i pH.',
            ],
            '/kalkulatory/obsada' => [
                'label' => 'Kalkulator: Cm ryby na litr',
                'title' => 'Cm ryby na litr | Aikwarium',
                'description' => 'Policz orientacyjny wskaźnik centymetrów dorosłej ryby na litr wody na podstawie litrażu netto i wpisanych długości ryb.',
            ],
            '/regulamin' => [
                'label' => 'Regulamin',
                'title' => 'Regulamin | Aikwarium',
                'description' => 'Regulamin | Aikwarium. Ta strona jest w przygotowaniu.',
            ],
            '/prywatnosc' => [
                'label' => 'Polityka prywatności',
                'title' => 'Polityka prywatności | Aikwarium',
                'description' => 'Polityka prywatności | Aikwarium. Ta strona jest w przygotowaniu.',
            ],
            '/kontakt' => [
                'label' => 'Kontakt',
                'title' => 'Kontakt | Aikwarium',
                'description' => 'Kontakt | Aikwarium. Ta strona jest w przygotowaniu.',
            ],
            '/dla-sklepow' => [
                'label' => 'Dla sklepów',
                'title' => 'Dla sklepów | Aikwarium',
                'description' => 'Dla sklepów | Aikwarium. Ta strona jest w przygotowaniu.',
            ],
            '/promocje' => [
                'label' => 'Promocje',
                'title' => 'Promocje | Aikwarium',
                'description' => 'Aktualne promocje i obniżki cen na ryby, rośliny, sprzęt oraz preparaty akwarystyczne w lokalnych sklepach.',
            ],
            '/szukaj' => [
                'label' => 'Wyszukiwarka katalogu i kodów kreskowych',
                'title' => 'Szukaj produktu lub kodu kreskowego | Aikwarium',
                'description' => 'Wyszukaj ryby, rośliny, sprzęt lub preparaty po nazwie, ID rekordu albo kodzie kreskowym EAN-13, EAN-8 i UPC-A.',
            ],
        ];
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];
        foreach (self::all() as $path => $info) {
            $options[$path] = "{$info['label']} ({$path})";
        }

        return $options;
    }

    public static function has(string $path): bool
    {
        return array_key_exists($path, self::all());
    }

    /** @return array{label: string, title: string, description: string}|null */
    public static function get(string $path): ?array
    {
        return self::all()[$path] ?? null;
    }
}
