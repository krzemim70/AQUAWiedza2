<?php

namespace App\Filament\Resources\AdBanners\Pages;

use App\Filament\Resources\AdBanners\AdBannerResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateAdBanner extends CreateRecord
{
    protected static string $resource = AdBannerResource::class;

    protected static bool $canCreateAnother = false;

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Zapisano baner reklamowy';
    }

    /** @param array<string, mixed> $data */
    protected function handleRecordCreation(array $data): Model
    {
        return AdBannerResource::saveFromForm($data);
    }
}
