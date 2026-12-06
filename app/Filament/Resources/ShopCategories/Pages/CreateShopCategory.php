<?php

namespace App\Filament\Resources\ShopCategories\Pages;

use App\Filament\Resources\ShopCategories\ShopCategoryResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateShopCategory extends CreateRecord
{
    protected static string $resource = ShopCategoryResource::class;

    protected static bool $canCreateAnother = false;

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Utworzono kategorię sklepu';
    }

    /** @param array<string, mixed> $data */
    protected function handleRecordCreation(array $data): Model
    {
        return ShopCategoryResource::saveFromForm($data);
    }
}
