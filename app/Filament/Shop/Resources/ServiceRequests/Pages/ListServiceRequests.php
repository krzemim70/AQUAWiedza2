<?php

namespace App\Filament\Shop\Resources\ServiceRequests\Pages;

use App\Domain\Shops\Services\Models\ServiceRequest;
use App\Domain\Shops\Services\Models\ServiceRequestState;
use App\Filament\Shop\Resources\ServiceRequests\ServiceRequestResource;
use App\Filament\Shop\Support;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListServiceRequests extends ListRecords
{
    protected static string $resource = ServiceRequestResource::class;

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $counts = ServiceRequest::query()
            ->where('shop_id', Support::shop()->id)
            ->toBase()
            ->selectRaw('state, COUNT(*) as aggregate')
            ->groupBy('state')
            ->pluck('aggregate', 'state')
            ->all();

        $total = (int) array_sum($counts);
        $closedStates = [
            ServiceRequestState::Rejected->value,
            ServiceRequestState::Cancelled->value,
        ];
        $closed = (int) ($counts[ServiceRequestState::Rejected->value] ?? 0)
            + (int) ($counts[ServiceRequestState::Cancelled->value] ?? 0);

        return [
            'all' => Tab::make('Wszystkie')
                ->badge($total),
            'new' => Tab::make('Nowe')
                ->badge((int) ($counts[ServiceRequestState::New->value] ?? 0))
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('state', ServiceRequestState::New->value)),
            'accepted' => Tab::make('Przyjęte')
                ->badge((int) ($counts[ServiceRequestState::Accepted->value] ?? 0))
                ->badgeColor('info')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('state', ServiceRequestState::Accepted->value)),
            'completed' => Tab::make('Zrealizowane')
                ->badge((int) ($counts[ServiceRequestState::Completed->value] ?? 0))
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('state', ServiceRequestState::Completed->value)),
            'closed' => Tab::make('Odrzucone i anulowane')
                ->badge($closed)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('state', $closedStates)),
        ];
    }
}
