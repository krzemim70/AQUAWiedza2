<?php

namespace App\Filament\Resources\SeoEntries\Pages;

use App\Filament\Resources\SeoEntries\SeoEntryResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateSeoEntry extends CreateRecord
{
    protected static string $resource = SeoEntryResource::class;

    protected static bool $canCreateAnother = false;

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Zapisano metadane SEO';
    }

    /** @param array<string, mixed> $data */
    protected function handleRecordCreation(array $data): Model
    {
        return SeoEntryResource::saveFromForm($data);
    }
}
