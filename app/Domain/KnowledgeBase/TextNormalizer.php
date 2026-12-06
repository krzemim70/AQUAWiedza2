<?php

namespace App\Domain\KnowledgeBase;

/**
 * Normalizuje długie pauzy (U+2013, U+2014) w tekstach bazy wiedzy zgodnie z zasadami interpunkcji UI.
 */
final class TextNormalizer
{
    /** Wersja reguł normalizacji uwzględniana w skrócie paczki importu. */
    public const VERSION = 'text-norm:1';

    public static function normalize(string $text): string
    {
        if (preg_match('/[\x{2013}\x{2014}]/u', $text) !== 1) {
            return $text;
        }

        // 1. Zakres między cyframi (także z jednostką zakresu przy pierwszej liczbie) na łącznik bez spacji.
        $text = (string) preg_replace(
            '/(\d(?:\h*(?:°\h*[CF]|°\h*d[GK]?H|°|mg\/l|cm|mm|ml|kg|m|l|g|W|%))?)\h*[\x{2013}\x{2014}]\h*(?=\d)/ui',
            '$1-',
            $text,
        );

        // 2a. Pauza lub półpauza na końcu zdania lub przed kropką (z ewentualnym przecinkiem przed nią).
        $text = (string) preg_replace(
            '/(?:\h*,\h*|\h*)[\x{2013}\x{2014}]+\h*(?=[.!?]|\R|$)/u',
            '',
            $text,
        );

        // 2b. Pauza lub półpauza otoczona spacjami na przecinek ze spacją bez dublowania przecinków.
        $text = (string) preg_replace(
            '/(?:\h*,\h*|\h+)[\x{2013}\x{2014}]+(?:\h*,\h*|\h+)/u',
            ', ',
            $text,
        );

        // 3. Pozostałe wystąpienia na łącznik.
        return (string) preg_replace('/[\x{2013}\x{2014}]/u', '-', $text);
    }
}
