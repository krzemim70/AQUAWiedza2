<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Resources\Orders\OrderResource;
use Filament\Resources\Pages\ViewRecord;

/** Podgląd pojedynczego zamówienia dla wsparcia (`/admin/zamowienia/{record}`), bez danych kontaktowych klienta. */
class ViewOrder extends ViewRecord
{
    protected static string $resource = OrderResource::class;
}
