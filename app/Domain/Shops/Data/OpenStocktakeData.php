<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\StocktakeScope;
use DateTimeInterface;

/** Wejście akcji otwarcia spisu z natury (migawka ilości kartoteki sklepu). */
final readonly class OpenStocktakeData
{
    /**
     * @param  list<string>  $categories
     */
    public function __construct(
        public string $name,
        public DateTimeInterface $stocktakeDate,
        public StocktakeScope $scope = StocktakeScope::All,
        public array $categories = [],
        public ?int $locationId = null,
        public ?string $note = null,
        public ?string $idempotencyKey = null,
    ) {}
}
