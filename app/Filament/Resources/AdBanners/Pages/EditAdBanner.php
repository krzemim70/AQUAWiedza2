<?php

namespace App\Filament\Resources\AdBanners\Pages;

use App\Domain\Campaigns\Models\AdBanner;
use App\Filament\Resources\AdBanners\AdBannerResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditAdBanner extends EditRecord
{
    protected static string $resource = AdBannerResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return 'Zapisano zmiany w banerze reklamowym';
    }

    /** @param array<string, mixed> $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var AdBanner $record */
        $saved = AdBannerResource::saveFromForm($data, $record);
        $record->refresh();

        return $saved;
    }
}
