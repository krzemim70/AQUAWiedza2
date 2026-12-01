<?php

namespace App\Filament\Resources\Shops\Pages;

use App\Filament\Resources\Shops\ShopResource;
use Filament\Resources\Pages\ViewRecord;

/** Karta szczegółów sklepu (`/admin/sklepy/{record}`) z relacjami placówek i odstępstw. */
class ViewShop extends ViewRecord
{
    protected static string $resource = ShopResource::class;

    protected function getHeaderActions(): array
    {
        return ShopResource::shopActions();
    }
}
