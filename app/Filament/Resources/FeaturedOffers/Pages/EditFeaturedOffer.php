<?php

namespace App\Filament\Resources\FeaturedOffers\Pages;

use App\Domain\Shops\Models\FeaturedOffer;
use App\Filament\Resources\FeaturedOffers\FeaturedOfferResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditFeaturedOffer extends EditRecord
{
    protected static string $resource = FeaturedOfferResource::class;

    protected function getHeaderActions(): array
    {
        return [
            FeaturedOfferResource::endAction(redirectToIndex: true),
        ];
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return 'Zapisano zmiany w ofercie promowanej';
    }

    /** @param array<string, mixed> $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var FeaturedOffer $record */
        $saved = FeaturedOfferResource::saveFromForm($data, $record);
        $record->refresh();

        return $saved;
    }
}
