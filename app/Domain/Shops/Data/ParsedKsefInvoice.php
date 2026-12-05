<?php

namespace App\Domain\Shops\Data;

/** Sparsowana faktura zakupowa XML KSeF (FA(3)). */
final readonly class ParsedKsefInvoice
{
    /**
     * @param  list<ParsedKsefInvoiceLine>  $lines
     */
    public function __construct(
        public string $docNumber,
        public string $issuedOn,
        public ?string $dueOn,
        public ?string $ksefRef,
        public string $sellerNip,
        public string $sellerName,
        public ?string $sellerEmail,
        public ?string $sellerPhone,
        public string $currency,
        public string $invoiceType,
        public array $lines,
    ) {}
}
