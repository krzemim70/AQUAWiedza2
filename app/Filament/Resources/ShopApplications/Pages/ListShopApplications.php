<?php

namespace App\Filament\Resources\ShopApplications\Pages;

use App\Domain\IdentityAccess\Models\ShopApplication;
use App\Filament\Resources\ShopApplications\ShopApplicationResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListShopApplications extends ListRecords
{
    protected static string $resource = ShopApplicationResource::class;

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $counts = ShopApplication::query()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->all();

        $total = (int) array_sum($counts);

        return [
            'all' => Tab::make('Wszystkie')
                ->badge($total),
            'pending' => Tab::make('Oczekujące')
                ->badge((int) ($counts[ShopApplication::PENDING] ?? 0))
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', ShopApplication::PENDING)),
            'approved' => Tab::make('Zatwierdzone')
                ->badge((int) ($counts[ShopApplication::APPROVED] ?? 0))
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', ShopApplication::APPROVED)),
            'rejected' => Tab::make('Odrzucone')
                ->badge((int) ($counts[ShopApplication::REJECTED] ?? 0))
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', ShopApplication::REJECTED)),
        ];
    }
}
