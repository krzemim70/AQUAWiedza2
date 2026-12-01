<?php

namespace App\Domain\Shops\Data;

use DateTimeInterface;

/** Wejście akcji wygenerowania Protokołu strat (RW) dla wybranych wpisów albo okresu placówki. */
final readonly class GenerateLossProtocolData
{
    /**
     * @param  list<int>  $lossIds
     */
    public function __construct(
        public int $locationId,
        public array $lossIds = [],
        public ?DateTimeInterface $from = null,
        public ?DateTimeInterface $to = null,
        public ?string $disposalNote = null,
    ) {}
}
