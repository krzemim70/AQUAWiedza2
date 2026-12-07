<?php

namespace App\Filament\Shop\Resources\ServiceOffers\Pages;

use App\Filament\Shop\Resources\ServiceOffers\ServiceOfferResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateServiceOffer extends CreateRecord
{
    protected static string $resource = ServiceOfferResource::class;

    protected static bool $canCreateAnother = false;

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Zapisano szkic oferty usługi';
    }

    /** @param array<string, mixed> $data */
    protected function handleRecordCreation(array $data): Model
    {
        return ServiceOfferResource::saveFromForm($data);
    }
}
