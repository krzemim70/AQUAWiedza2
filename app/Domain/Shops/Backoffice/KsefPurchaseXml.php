<?php

namespace App\Domain\Shops\Backoffice;

use App\Domain\IdentityAccess\Nip;
use App\Domain\Shops\Data\ParsedKsefInvoice;
use App\Domain\Shops\Data\ParsedKsefInvoiceLine;
use App\Domain\Shops\Models\StockUnit;
use App\Domain\Shops\Models\VatRate;
use DateTimeImmutable;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Bezpieczny parser faktur zakupowych XML KSeF w schemacie FA(3) oparty na wbudowanym rozszerzeniu DOM/libxml.
 * Blokuje deklaracje DTD/ENTITY (XXE), weryfikuje przestrzeń nazw FA(3) oraz odrzuca faktury korygujące.
 */
final class KsefPurchaseXml
{
    public const FA3_NAMESPACE_PREFIX = 'http://crd.gov.pl/wzor/';

    public function parse(
        string $xmlBytes,
        int $maxBytes,
        int $maxRows,
        int $maxQty,
        int $maxPriceGrosze,
    ): ParsedKsefInvoice {
        if (strlen($xmlBytes) > $maxBytes) {
            throw new InvalidArgumentException("Plik XML może mieć najwyżej {$maxBytes} bajtów.");
        }

        if (str_starts_with($xmlBytes, "\xEF\xBB\xBF")) {
            $xmlBytes = substr($xmlBytes, 3);
        }

        if (trim($xmlBytes) === '') {
            throw new InvalidArgumentException('Plik XML jest pusty.');
        }

        if (str_contains($xmlBytes, "\0")) {
            throw new InvalidArgumentException('Plik XML zawiera niedozwolone znaki binarne.');
        }

        if (preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i', $xmlBytes) === 1) {
            throw new InvalidArgumentException('Plik XML zawiera niedozwolone deklaracje DTD lub encje zewnętrzne.');
        }

        $dom = $this->loadDom($xmlBytes);
        $root = $dom->documentElement;
        if (! $root instanceof DOMElement || $root->localName !== 'Faktura') {
            throw new InvalidArgumentException('Plik XML nie jest fakturą ustrukturyzowaną KSeF (oczekiwano elementu głównego Faktura).');
        }

        $xpath = new DOMXPath($dom);
        $namespace = $root->namespaceURI;
        $prefix = '';
        if ($namespace !== null && $namespace !== '') {
            if (! str_starts_with($namespace, self::FA3_NAMESPACE_PREFIX)) {
                throw new InvalidArgumentException('Nieobsługiwana przestrzeń nazw pliku XML. Wymagany jest format faktury KSeF FA(3).');
            }
            $xpath->registerNamespace('fa', $namespace);
            $prefix = 'fa:';
        }

        $this->assertFa3Header($xpath, $root, $prefix);

        $faElement = $this->firstElement($xpath, "{$prefix}Fa", $root);
        if ($faElement === null) {
            throw new InvalidArgumentException('Brak sekcji Fa w pliku XML faktury.');
        }

        $invoiceType = strtoupper($this->text($xpath, "{$prefix}RodzajFaktury", $faElement) ?? '');
        if (
            in_array($invoiceType, ['KOR', 'KOR_ZAL', 'KOR_ROZ'], true)
            || str_starts_with($invoiceType, 'KOR')
            || $this->firstElement($xpath, "{$prefix}PrzyczynaKorekty", $faElement) !== null
            || $this->firstElement($xpath, "{$prefix}DaneFaKorygowanej", $faElement) !== null
        ) {
            throw new InvalidArgumentException('Faktury korygujące nie są obsługiwane.');
        }

        if ($invoiceType === '') {
            $invoiceType = 'VAT';
        } elseif (! in_array($invoiceType, ['VAT', 'UPR', 'ROZ', 'ZAL'], true)) {
            throw new InvalidArgumentException("Nieobsługiwany rodzaj faktury: {$invoiceType}.");
        }

        $currency = strtoupper($this->text($xpath, "{$prefix}KodWaluty", $faElement) ?? 'PLN');
        if ($currency !== 'PLN') {
            throw new InvalidArgumentException("Obsługiwane są wyłącznie faktury w walucie PLN (wykryto: {$currency}).");
        }

        $docNumber = $this->text($xpath, "{$prefix}P_2", $faElement);
        if ($docNumber === null || $docNumber === '') {
            throw new InvalidArgumentException('Brak numeru faktury (P_2) w pliku XML.');
        }
        if (mb_strlen($docNumber) > 80) {
            throw new InvalidArgumentException('Numer faktury (P_2) może mieć najwyżej 80 znaków.');
        }

        $issuedOn = $this->parseDate($this->text($xpath, "{$prefix}P_1", $faElement), 'data wystawienia (P_1)', required: true);
        $dueOn = $this->parseDate(
            $this->text($xpath, "{$prefix}Platnosc/{$prefix}TerminPlatnosci/{$prefix}Termin", $faElement),
            'termin płatności',
            required: false,
        );

        $ksefRef = $this->extractKsefRef($xpath, $root, $faElement, $prefix);
        if ($ksefRef !== null && mb_strlen($ksefRef) > 80) {
            throw new InvalidArgumentException('Numer KSeF może mieć najwyżej 80 znaków.');
        }

        [$sellerNip, $sellerName, $sellerEmail, $sellerPhone] = $this->extractSeller($xpath, $root, $prefix);

        $lines = $this->extractLines($xpath, $faElement, $prefix, $maxRows, $maxQty, $maxPriceGrosze);

        return new ParsedKsefInvoice(
            docNumber: $docNumber,
            issuedOn: (string) $issuedOn,
            dueOn: $dueOn,
            ksefRef: $ksefRef,
            sellerNip: $sellerNip,
            sellerName: $sellerName,
            sellerEmail: $sellerEmail,
            sellerPhone: $sellerPhone,
            currency: $currency,
            invoiceType: $invoiceType,
            lines: $lines,
        );
    }

    private function loadDom(string $xmlBytes): DOMDocument
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $dom = new DOMDocument('1.0', 'UTF-8');
            $dom->resolveExternals = false;
            $dom->substituteEntities = false;

            $loaded = $dom->loadXML($xmlBytes, LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOCDATA);
            if (! $loaded) {
                throw new InvalidArgumentException('Nie udało się odczytać pliku XML — sprawdź poprawność składni pliku.');
            }

            if ($dom->doctype !== null) {
                throw new InvalidArgumentException('Plik XML zawiera niedozwolone deklaracje DTD lub encje zewnętrzne.');
            }

            return $dom;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function assertFa3Header(DOMXPath $xpath, DOMElement $root, string $prefix): void
    {
        $codeElement = $this->firstElement($xpath, "{$prefix}Naglowek/{$prefix}KodFormularza", $root);
        $variant = $this->text($xpath, "{$prefix}Naglowek/{$prefix}WariantFormularza", $root);

        $codeText = $codeElement !== null ? strtoupper(trim($codeElement->textContent)) : '';
        $systemCode = $codeElement !== null ? trim($codeElement->getAttribute('kodSystemowy')) : '';

        $validSystemCode = $systemCode === '' || preg_match('/^FA\s*\(3\)/i', $systemCode) === 1;
        if ($codeText !== 'FA' || $variant !== '3' || ! $validSystemCode) {
            throw new InvalidArgumentException('Obsługiwane są wyłącznie faktury ustrukturyzowane KSeF w formacie FA(3).');
        }
    }

    /**
     * @return array{0: string, 1: string, 2: string|null, 3: string|null}
     */
    private function extractSeller(DOMXPath $xpath, DOMElement $root, string $prefix): array
    {
        $seller = $this->firstElement($xpath, "{$prefix}Podmiot1", $root);
        if ($seller === null) {
            throw new InvalidArgumentException('Brak danych sprzedawcy (Podmiot1) w pliku XML.');
        }

        $nipRaw = $this->text($xpath, "{$prefix}DaneIdentyfikacyjne/{$prefix}NIP", $seller);
        $nip = $nipRaw !== null ? Nip::normalize($nipRaw) : '';
        if (! Nip::isValid($nip)) {
            throw new InvalidArgumentException('Brak poprawnego 10-cyfrowego numeru NIP sprzedawcy w pliku XML.');
        }

        $name = $this->text($xpath, "{$prefix}DaneIdentyfikacyjne/{$prefix}Nazwa", $seller);
        if ($name === null || $name === '') {
            throw new InvalidArgumentException('Brak nazwy sprzedawcy (Podmiot1) w pliku XML.');
        }
        if (mb_strlen($name) > 255) {
            $name = mb_substr($name, 0, 255);
        }

        $email = $this->text($xpath, "{$prefix}DaneKontaktowe/{$prefix}Email", $seller);
        if ($email !== null && (mb_strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            $email = null;
        }

        $phone = $this->text($xpath, "{$prefix}DaneKontaktowe/{$prefix}Telefon", $seller);
        if ($phone !== null && mb_strlen($phone) > 40) {
            $phone = mb_substr($phone, 0, 40);
        }

        return [$nip, $name, $email, $phone];
    }

    /**
     * @return list<ParsedKsefInvoiceLine>
     */
    private function extractLines(
        DOMXPath $xpath,
        DOMElement $faElement,
        string $prefix,
        int $maxRows,
        int $maxQty,
        int $maxPriceGrosze,
    ): array {
        $nodes = $xpath->query("{$prefix}FaWiersz", $faElement);
        if ($nodes === false || $nodes->length === 0) {
            throw new InvalidArgumentException('Faktura XML nie zawiera żadnych pozycji towarowych (FaWiersz).');
        }

        if ($nodes->length > $maxRows) {
            throw new InvalidArgumentException("Faktura XML może zawierać najwyżej {$maxRows} pozycji.");
        }

        $lines = [];
        for ($i = 0; $i < $nodes->length; $i++) {
            $node = $nodes->item($i);
            if (! $node instanceof DOMElement) {
                continue;
            }

            $nrRaw = $this->text($xpath, "{$prefix}NrWierszaFa", $node);
            $lineNumber = ($nrRaw !== null && ctype_digit($nrRaw) && (int) $nrRaw > 0)
                ? (int) $nrRaw
                : ($i + 1);

            $name = $this->text($xpath, "{$prefix}P_7", $node);
            if ($name === null || $name === '') {
                throw new InvalidArgumentException("Pozycja {$lineNumber}: brak nazwy towaru (P_7).");
            }
            if (mb_strlen($name) > 255) {
                throw new InvalidArgumentException("Pozycja {$lineNumber}: nazwa towaru może mieć najwyżej 255 znaków.");
            }

            $ean = $this->extractEan($xpath, $node, $prefix);

            $sku = $this->text($xpath, "{$prefix}Indeks", $node);
            if ($sku !== null && mb_strlen($sku) > 64) {
                $sku = mb_substr($sku, 0, 64);
            }

            $rawUnit = $this->text($xpath, "{$prefix}P_8A", $node) ?? 'szt.';
            $unit = self::parseUnit($rawUnit);

            $qtyRaw = $this->text($xpath, "{$prefix}P_8B", $node);
            $qty = self::parseWholeQty($qtyRaw);
            if ($qty === null || $qty < 1 || $qty > $maxQty) {
                throw new InvalidArgumentException("Pozycja {$lineNumber} („{$name}”): ilość (P_8B) musi być liczbą całkowitą w zakresie 1–{$maxQty}.");
            }

            $rawVatRate = $this->text($xpath, "{$prefix}P_12", $node) ?? '23';
            $vatRate = self::parseVatRate($rawVatRate);
            if ($vatRate === null) {
                throw new InvalidArgumentException("Pozycja {$lineNumber} („{$name}”): nieobsługiwana stawka VAT „{$rawVatRate}”.");
            }

            [$unitNetGrosze, $unitGrossGrosze, $discountGrosze] = $this->extractLinePrices(
                xpath: $xpath,
                node: $node,
                prefix: $prefix,
                lineNumber: $lineNumber,
                name: $name,
                qty: $qty,
                vatRate: $vatRate,
                maxPriceGrosze: $maxPriceGrosze,
            );

            $lines[] = new ParsedKsefInvoiceLine(
                lineNumber: $lineNumber,
                name: $name,
                ean: $ean,
                sku: $sku,
                unit: $unit,
                rawUnit: $rawUnit,
                qty: $qty,
                unitCostNetGrosze: $unitNetGrosze,
                unitCostGrossGrosze: $unitGrossGrosze,
                discountGrosze: $discountGrosze,
                vatRate: $vatRate,
                rawVatRate: $rawVatRate,
            );
        }

        if ($lines === []) {
            throw new InvalidArgumentException('Faktura XML nie zawiera żadnych pozycji towarowych (FaWiersz).');
        }

        return $lines;
    }

    /**
     * Wylicza efektywną cenę jednostkową netto i brutto w groszach (z uwzględnieniem rabatu `P_10` oraz wartości `P_11`/`P_11A`).
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private function extractLinePrices(
        DOMXPath $xpath,
        DOMElement $node,
        string $prefix,
        int $lineNumber,
        string $name,
        int $qty,
        VatRate $vatRate,
        int $maxPriceGrosze,
    ): array {
        $p9a = self::parseNonNegativeDecimal($this->text($xpath, "{$prefix}P_9A", $node));
        $p9b = self::parseNonNegativeDecimal($this->text($xpath, "{$prefix}P_9B", $node));
        $p10 = self::parseNonNegativeDecimal($this->text($xpath, "{$prefix}P_10", $node));
        $p11 = self::parseNonNegativeDecimal($this->text($xpath, "{$prefix}P_11", $node));
        $p11a = self::parseNonNegativeDecimal($this->text($xpath, "{$prefix}P_11A", $node));

        if ($p9a === false || $p9b === false || $p10 === false || $p11 === false || $p11a === false) {
            throw new InvalidArgumentException("Pozycja {$lineNumber} („{$name}”): nieprawidłowa lub ujemna kwota ceny/rabatu.");
        }

        $p10Grosze = $p10 !== null ? (int) round($p10 * 100) : 0;
        $p11Grosze = $p11 !== null ? (int) round($p11 * 100) : null;
        $p11aGrosze = $p11a !== null ? (int) round($p11a * 100) : null;

        $discountGrosze = $p10Grosze;
        if ($p9a !== null && $p11Grosze !== null) {
            $expectedBeforeDiscount = (int) round($p9a * 100 * $qty);
            if ($discountGrosze === 0 && $p11Grosze < $expectedBeforeDiscount - 1) {
                $discountGrosze = $expectedBeforeDiscount - $p11Grosze;
            }
        } elseif ($p9b !== null && $p11aGrosze !== null) {
            $expectedGrossBeforeDiscount = (int) round($p9b * 100 * $qty);
            if ($discountGrosze === 0 && $p11aGrosze < $expectedGrossBeforeDiscount - 1) {
                $discountGrosze = $expectedGrossBeforeDiscount - $p11aGrosze;
            }
        }

        if ($p11Grosze !== null) {
            if ($p9a !== null && $discountGrosze === 0 && abs($p11Grosze - (int) round($p9a * 100 * $qty)) <= max(1, $qty)) {
                $unitNetGrosze = (int) round($p9a * 100);
            } else {
                $unitNetGrosze = (int) round($p11Grosze / $qty);
            }
        } elseif ($p9a !== null) {
            if ($p10Grosze > 0) {
                $lineNet = max(0, (int) round($p9a * 100 * $qty) - $p10Grosze);
                $unitNetGrosze = (int) round($lineNet / $qty);
            } else {
                $unitNetGrosze = (int) round($p9a * 100);
            }
        } elseif ($p11aGrosze !== null) {
            $unitGrossFromTotal = (int) round($p11aGrosze / $qty);
            $unitNetGrosze = VatCalculator::netFromGross($unitGrossFromTotal, $vatRate);
        } elseif ($p9b !== null) {
            $unitGrossFromUnit = $p10Grosze > 0
                ? (int) round(max(0, (int) round($p9b * 100 * $qty) - $p10Grosze) / $qty)
                : (int) round($p9b * 100);
            $unitNetGrosze = VatCalculator::netFromGross($unitGrossFromUnit, $vatRate);
        } else {
            throw new InvalidArgumentException("Pozycja {$lineNumber} („{$name}”): brak ceny jednostkowej lub wartości netto/brutto.");
        }

        if ($p11aGrosze !== null) {
            $unitGrossGrosze = (int) round($p11aGrosze / $qty);
        } elseif ($p9b !== null && $discountGrosze === 0) {
            $unitGrossGrosze = (int) round($p9b * 100);
        } else {
            $unitGrossGrosze = VatCalculator::grossFromNet($unitNetGrosze, $vatRate);
        }

        $unitGrossGrosze = max($unitGrossGrosze, $unitNetGrosze);

        if ($unitNetGrosze < 0 || $unitNetGrosze > $maxPriceGrosze || $unitGrossGrosze > $maxPriceGrosze) {
            throw new InvalidArgumentException(sprintf(
                'Pozycja %d („%s”): cena jednostkowa musi mieścić się w zakresie 0,00–%.2f zł.',
                $lineNumber,
                $name,
                $maxPriceGrosze / 100,
            ));
        }

        return [$unitNetGrosze, $unitGrossGrosze, $discountGrosze];
    }

    private function extractEan(DOMXPath $xpath, DOMElement $rowNode, string $prefix): ?string
    {
        foreach (["{$prefix}GTIN", "{$prefix}EAN"] as $query) {
            $raw = $this->text($xpath, $query, $rowNode);
            if ($raw === null) {
                continue;
            }
            $normalized = preg_replace('/[\s-]+/', '', $raw) ?? '';
            if (preg_match('/^[0-9]{8,14}$/', $normalized) === 1) {
                return $normalized;
            }
        }

        return null;
    }

    private function extractKsefRef(DOMXPath $xpath, DOMElement $root, DOMElement $faElement, string $prefix): ?string
    {
        foreach (['numerKSeF', 'nrKSeF'] as $attribute) {
            $value = trim($root->getAttribute($attribute));
            if ($value !== '') {
                return $value;
            }
        }

        foreach ([
            "{$prefix}Naglowek/{$prefix}NumerKSeF",
            "{$prefix}Naglowek/{$prefix}NrKSeF",
            "{$prefix}NumerKSeF",
            "{$prefix}NrKSeF",
        ] as $query) {
            $value = $this->text($xpath, $query, $root);
            if ($value !== null && $value !== '') {
                return $value;
            }
        }

        $extraNodes = $xpath->query("{$prefix}DodatkowyOpis", $faElement);
        if ($extraNodes !== false) {
            for ($i = 0; $i < $extraNodes->length; $i++) {
                $item = $extraNodes->item($i);
                if (! $item instanceof DOMElement) {
                    continue;
                }
                $key = Str::lower(Str::squish($this->text($xpath, "{$prefix}Klucz", $item) ?? ''));
                if (in_array($key, ['nrksef', 'numerksef', 'numer ksef', 'nr ksef', 'ksef', 'ksef_ref'], true)) {
                    $val = $this->text($xpath, "{$prefix}Wartosc", $item);
                    if ($val !== null && $val !== '') {
                        return $val;
                    }
                }
            }
        }

        return null;
    }

    private function parseDate(?string $raw, string $fieldLabel, bool $required): ?string
    {
        if ($raw === null || $raw === '') {
            if ($required) {
                throw new InvalidArgumentException("Brak pola {$fieldLabel} w pliku XML.");
            }

            return null;
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
        if ($parsed === false || $parsed->format('Y-m-d') !== $raw || $raw < '2000-01-01' || $raw > '2100-12-31') {
            throw new InvalidArgumentException("Nieprawidłowy format daty dla pola {$fieldLabel} (oczekiwano RRRR-MM-DD).");
        }

        return $raw;
    }

    private static function parseUnit(string $raw): StockUnit
    {
        $normalized = Str::lower(trim($raw));

        return match ($normalized) {
            'op', 'op.', 'opak', 'opak.', 'opakowanie', 'pack', 'pk', 'pkt', 'kpl', 'kpl.', 'zest', 'zest.', 'komplet' => StockUnit::Pack,
            'kg', 'kg.', 'kilogram', 'kgm' => StockUnit::Kg,
            'l', 'l.', 'litr', 'litry', 'ltr' => StockUnit::Liter,
            default => StockUnit::Pcs,
        };
    }

    private static function parseVatRate(string $raw): ?VatRate
    {
        $normalized = Str::lower(Str::squish(str_replace('%', '', $raw)));

        return match ($normalized) {
            '23' => VatRate::Rate23,
            '8' => VatRate::Rate8,
            '5' => VatRate::Rate5,
            'zw', '0', '0 kr', '0 wdt', '0 ex', 'oo', 'np', 'np i', 'np ii' => VatRate::Exempt,
            default => null,
        };
    }

    private static function parseWholeQty(?string $raw): ?int
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = trim($raw);
        if (preg_match('/^([0-9]+)(?:[.,](0+))?$/', $trimmed, $matches) !== 1) {
            return null;
        }

        $whole = ltrim($matches[1], '0');
        if ($whole === '' || strlen($whole) > 7) {
            return null;
        }

        return (int) $whole;
    }

    /**
     * Zwraca `null` dla pustego wejścia, `false` dla błędu formatu lub liczby ujemnej, `float` dla poprawnej kwoty.
     */
    private static function parseNonNegativeDecimal(?string $raw): float|false|null
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        $normalized = str_replace([' ', ','], ['', '.'], trim($raw));
        if (preg_match('/^[0-9]{1,10}(?:\.[0-9]{1,8})?$/', $normalized) !== 1) {
            return false;
        }

        return (float) $normalized;
    }

    private function firstElement(DOMXPath $xpath, string $query, DOMNode $context): ?DOMElement
    {
        $nodes = $xpath->query($query, $context);
        if ($nodes === false || $nodes->length === 0) {
            return null;
        }

        $node = $nodes->item(0);

        return $node instanceof DOMElement ? $node : null;
    }

    private function text(DOMXPath $xpath, string $query, DOMNode $context): ?string
    {
        $element = $this->firstElement($xpath, $query, $context);
        if ($element === null) {
            return null;
        }

        $trimmed = trim($element->textContent);

        return $trimmed !== '' ? $trimmed : null;
    }
}
