<?php

namespace App\Domain\Shops\Models;

/** Źródło przyjęcia dostawy PZ do magazynu sklepu. */
enum DeliverySource: string
{
    case Manual = 'manual';
    case Csv = 'csv';
    case KsefXml = 'ksef_xml';

    public function label(): string
    {
        return match ($this) {
            self::Manual => 'Ręczne',
            self::Csv => 'Import CSV',
            self::KsefXml => 'Faktura XML KSeF',
        };
    }
}
