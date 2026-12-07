<?php

namespace App\Filament\Resources\FeaturedOffers\Pages;

use App\Filament\Resources\FeaturedOffers\FeaturedOfferResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateFeaturedOffer extends CreateRecord
{
    protected static string $resource = FeaturedOfferResource::class;

    protected static bool $canCreateAnother = false;

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Dodano ofertę promowaną';
    }

    /** @param array<string, mixed> $data */
    protected function handleRecordCreation(array $data): Model
    {
        return FeaturedOfferResource::saveFromForm($data);
    }
}
