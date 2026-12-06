<?php

namespace App\Filament\Resources\ServiceCategories\Pages;

use App\Domain\Shops\Services\Models\ServiceCategory;
use App\Filament\Resources\ServiceCategories\ServiceCategoryResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditServiceCategory extends EditRecord
{
    protected static string $resource = ServiceCategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return 'Zapisano zmiany w kategorii usług';
    }

    /** @param array<string, mixed> $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var ServiceCategory $record */
        $saved = ServiceCategoryResource::saveFromForm($data, $record);
        $record->refresh();

        return $saved;
    }
}
