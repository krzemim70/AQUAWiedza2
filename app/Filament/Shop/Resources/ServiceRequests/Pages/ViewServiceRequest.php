<?php

namespace App\Filament\Shop\Resources\ServiceRequests\Pages;

use App\Filament\Shop\Resources\ServiceRequests\ServiceRequestResource;
use Filament\Resources\Pages\ViewRecord;

class ViewServiceRequest extends ViewRecord
{
    protected static string $resource = ServiceRequestResource::class;

    protected function getHeaderActions(): array
    {
        return ServiceRequestResource::actions();
    }
}
