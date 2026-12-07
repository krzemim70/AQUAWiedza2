<?php

namespace App\Filament\Resources\FeaturedOffers\Pages;

use App\Filament\Resources\FeaturedOffers\FeaturedOfferResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListFeaturedOffers extends ListRecords
{
    protected static string $resource = FeaturedOfferResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Dodaj promowanie'),
        ];
    }
}
