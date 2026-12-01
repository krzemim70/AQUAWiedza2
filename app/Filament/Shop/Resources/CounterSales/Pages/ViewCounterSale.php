<?php

namespace App\Filament\Shop\Resources\CounterSales\Pages;

use App\Filament\Shop\Resources\CounterSales\CounterSaleResource;
use Filament\Resources\Pages\ViewRecord;

class ViewCounterSale extends ViewRecord
{
    protected static string $resource = CounterSaleResource::class;

    protected function getHeaderActions(): array
    {
        return CounterSaleResource::saleActions();
    }
}
