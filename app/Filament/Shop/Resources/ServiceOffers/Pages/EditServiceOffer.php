<?php

namespace App\Filament\Shop\Resources\ServiceOffers\Pages;

use App\Domain\Shops\Services\Models\ServiceOffer;
use App\Domain\Shops\Services\Models\ServiceOfferPhoto;
use App\Filament\Shop\Resources\ServiceOffers\ServiceOfferResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditServiceOffer extends EditRecord
{
    protected static string $resource = ServiceOfferResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return 'Zapisano zmiany w ofercie usługi';
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();
        if (! $record instanceof ServiceOffer) {
            return $data;
        }

        $data['price_from'] = $record->price_from_grosze / 100;
        $data['price_to'] = $record->price_to_grosze !== null ? $record->price_to_grosze / 100 : null;
        $data['price_unit'] = $record->price_unit->value;
        $data['service_mode'] = $record->service_mode->value;
        $data['travel_fee'] = $record->travel_fee_grosze !== null ? $record->travel_fee_grosze / 100 : null;
        $data['photos'] = $record->photos()
            ->get()
            ->map(static fn (ServiceOfferPhoto $photo): array => [
                'id' => $photo->id,
                'path' => $photo->path,
                'alt_text' => $photo->alt_text,
            ])
            ->all();

        return $data;
    }

    /** @param array<string, mixed> $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var ServiceOffer $record */
        $saved = ServiceOfferResource::saveFromForm($data, $record);
        $record->refresh();

        return $saved;
    }
}
