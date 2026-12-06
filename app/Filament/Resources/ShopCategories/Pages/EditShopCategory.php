<?php

namespace App\Filament\Resources\ShopCategories\Pages;

use App\Domain\Shops\Models\ShopCategory;
use App\Filament\Resources\ShopCategories\ShopCategoryResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditShopCategory extends EditRecord
{
    protected static string $resource = ShopCategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ShopCategoryResource::deleteRecordAction(redirectToIndex: true),
        ];
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return 'Zapisano zmiany w kategorii sklepu';
    }

    /** @param array<string, mixed> $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var ShopCategory $record */
        $saved = ShopCategoryResource::saveFromForm($data, $record);
        $record->refresh();

        return $saved;
    }
}
