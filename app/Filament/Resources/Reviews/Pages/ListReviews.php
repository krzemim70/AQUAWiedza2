<?php

namespace App\Filament\Resources\Reviews\Pages;

use App\Domain\Shops\Models\Review;
use App\Filament\Resources\Reviews\ReviewResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListReviews extends ListRecords
{
    protected static string $resource = ReviewResource::class;

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $total = Review::query()->count();
        $visible = Review::query()->whereNull('hidden_reason')->count();
        $hidden = Review::query()->whereNotNull('hidden_reason')->count();
        $low = Review::query()->where('rating', '<=', 2)->count();

        return [
            'all' => Tab::make('Wszystkie')
                ->badge($total),
            'visible' => Tab::make('Widoczne')
                ->badge($visible)
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNull('hidden_reason')),
            'hidden' => Tab::make('Ukryte')
                ->badge($hidden)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNotNull('hidden_reason')),
            'low_rating' => Tab::make('Niskie oceny (1-2)')
                ->badge($low)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('rating', '<=', 2)),
        ];
    }
}
