<?php

namespace App\Filament\Shop\Resources\Deliveries\Pages;

use App\Filament\Shop\Resources\Deliveries\DeliveryResource;
use Filament\Resources\Pages\ViewRecord;

class ViewDelivery extends ViewRecord
{
    protected static string $resource = DeliveryResource::class;

    protected function getHeaderActions(): array
    {
        return DeliveryResource::deliveryActions();
    }
}
