<?php

namespace App\Filament\Resources\Photos\Pages;

use App\Domain\KnowledgeBase\Models\Photo;
use App\Filament\Resources\Photos\PhotoResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListPhotos extends ListRecords
{
    protected static string $resource = PhotoResource::class;

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $total = Photo::query()->count();
        $unverified = Photo::query()->where('verified', false)->count();
        $verified = Photo::query()->where('verified', true)->count();
        $fromShops = Photo::query()->whereNotNull('shop_id')->count();
        $reported = Photo::query()->has('reports')->count();

        return [
            'all' => Tab::make('Wszystkie')
                ->badge($total),
            'unverified' => Tab::make('Niezatwierdzone')
                ->badge($unverified)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('verified', false)),
            'verified' => Tab::make('Zatwierdzone')
                ->badge($verified)
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('verified', true)),
            'from_shops' => Tab::make('Od sklepów')
                ->badge($fromShops)
                ->badgeColor('info')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNotNull('shop_id')),
            'reported' => Tab::make('Ze zgłoszeniami')
                ->badge($reported)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query->has('reports')),
        ];
    }
}
