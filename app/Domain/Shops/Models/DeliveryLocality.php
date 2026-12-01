<?php

namespace App\Domain\Shops\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Miejscowość dostawy ze współrzędnymi geograficznymi do wyliczania odległości dowozu lokalnego.
 *
 * @property int $id
 * @property string $name
 * @property string|null $commune
 * @property string $voivodeship
 * @property float $latitude
 * @property float $longitude
 */
#[Table('shop_delivery_localities')]
#[Fillable(['name', 'commune', 'voivodeship', 'latitude', 'longitude'])]
class DeliveryLocality extends Model
{
    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
        ];
    }

    public function displayLabel(): string
    {
        $commune = $this->commune !== null ? trim($this->commune) : '';
        if ($commune !== '' && mb_strtolower($commune) !== mb_strtolower(trim($this->name))) {
            return "{$this->name} (gm. {$commune}, woj. {$this->voivodeship})";
        }

        return "{$this->name} (woj. {$this->voivodeship})";
    }
}
