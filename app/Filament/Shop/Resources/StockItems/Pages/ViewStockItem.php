<?php

namespace App\Filament\Shop\Resources\StockItems\Pages;

use App\Filament\Shop\Resources\StockItems\StockItemResource;
use Filament\Resources\Pages\ViewRecord;

class ViewStockItem extends ViewRecord
{
    protected static string $resource = StockItemResource::class;

    protected function getHeaderActions(): array
    {
        return StockItemResource::itemActions();
    }
}
