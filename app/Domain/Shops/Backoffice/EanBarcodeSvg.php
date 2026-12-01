<?php

namespace App\Domain\Shops\Backoffice;

use App\Domain\Shops\EanNumber;

/**
 * Czysty generator wektorowych kodów kreskowych SVG dla standardów EAN-13 i EAN-8 (bez zewnętrznych bibliotek).
 */
final class EanBarcodeSvg
{
    /** @var array<int, string> */
    private const PARITY = [
        0 => 'LLLLLL',
        1 => 'LLGLGG',
        2 => 'LLGGLG',
        3 => 'LLGGGL',
        4 => 'LGLLGG',
        5 => 'LGGLLG',
        6 => 'LGGGLL',
        7 => 'LGLGLG',
        8 => 'LGLGGL',
        9 => 'LGGLGL',
    ];

    /** @var array<int, string> */
    private const L_CODES = [
        0 => '0001101',
        1 => '0011001',
        2 => '0010011',
        3 => '0111101',
        4 => '0100011',
        5 => '0110001',
        6 => '0101111',
        7 => '0111011',
        8 => '0110111',
        9 => '0001011',
    ];

    /** @var array<int, string> */
    private const G_CODES = [
        0 => '0100111',
        1 => '0110011',
        2 => '0011011',
        3 => '0100001',
        4 => '0011101',
        5 => '0111001',
        6 => '0000101',
        7 => '0010001',
        8 => '0001001',
        9 => '0010111',
    ];

    /** @var array<int, string> */
    private const R_CODES = [
        0 => '1110010',
        1 => '1100110',
        2 => '1101100',
        3 => '1000010',
        4 => '1011100',
        5 => '1001110',
        6 => '1010000',
        7 => '1000100',
        8 => '1001000',
        9 => '1110100',
    ];

    public static function isValidEan8(string $code): bool
    {
        if (preg_match('/^[0-9]{8}$/', $code) !== 1) {
            return false;
        }

        $sum = 0;
        for ($i = 0; $i < 7; $i++) {
            $sum += (int) $code[$i] * ($i % 2 === 0 ? 3 : 1);
        }

        return (int) $code[7] === (10 - $sum % 10) % 10;
    }

    /**
     * Zwraca kod wzorca bitowego (`1` = czarny pasek, `0` = biały odstęp) dla EAN-13 lub EAN-8.
     */
    public static function encodeBits(string $code): ?string
    {
        $trimmed = trim($code);

        if (EanNumber::isValidEan13($trimmed)) {
            $first = (int) $trimmed[0];
            $pattern = self::PARITY[$first];
            $bits = '101';

            for ($i = 1; $i <= 6; $i++) {
                $digit = (int) $trimmed[$i];
                $bits .= $pattern[$i - 1] === 'L' ? self::L_CODES[$digit] : self::G_CODES[$digit];
            }

            $bits .= '01010';

            for ($i = 7; $i <= 12; $i++) {
                $bits .= self::R_CODES[(int) $trimmed[$i]];
            }

            return $bits.'101';
        }

        if (self::isValidEan8($trimmed)) {
            $bits = '101';

            for ($i = 0; $i < 4; $i++) {
                $bits .= self::L_CODES[(int) $trimmed[$i]];
            }

            $bits .= '01010';

            for ($i = 4; $i < 8; $i++) {
                $bits .= self::R_CODES[(int) $trimmed[$i]];
            }

            return $bits.'101';
        }

        return null;
    }

    public static function render(string $code, int $barHeight = 46, int $moduleWidth = 2): ?string
    {
        $bits = self::encodeBits($code);
        if ($bits === null) {
            return null;
        }

        $trimmed = trim($code);
        $quietModules = 7;
        $totalModules = strlen($bits) + 2 * $quietModules;
        $width = $totalModules * $moduleWidth;
        $height = $barHeight + 16;

        $rects = [];
        $len = strlen($bits);
        $i = 0;
        while ($i < $len) {
            if ($bits[$i] !== '1') {
                $i++;

                continue;
            }

            $run = 1;
            while ($i + $run < $len && $bits[$i + $run] === '1') {
                $run++;
            }

            $x = ($quietModules + $i) * $moduleWidth;
            $w = $run * $moduleWidth;
            $rects[] = sprintf('<rect x="%d" y="0" width="%d" height="%d" fill="#14201f"/>', $x, $w, $barHeight);
            $i += $run;
        }

        $textX = (int) round($width / 2);
        $textY = $barHeight + 13;

        return sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %d %d" width="%d" height="%d" role="img" aria-label="Kod kreskowy %s" shape-rendering="crispEdges">'
            .'<rect width="%d" height="%d" fill="#ffffff"/>'
            .'%s'
            .'<text x="%d" y="%d" text-anchor="middle" font-family="monospace" font-size="11" fill="#14201f" letter-spacing="1">%s</text>'
            .'</svg>',
            $width,
            $height,
            $width,
            $height,
            htmlspecialchars($trimmed, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            $width,
            $height,
            implode('', $rects),
            $textX,
            $textY,
            htmlspecialchars($trimmed, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        );
    }
}
