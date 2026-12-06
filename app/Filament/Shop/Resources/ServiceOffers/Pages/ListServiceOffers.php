<?php

namespace App\Filament\Shop\Resources\ServiceOffers\Pages;

use App\Domain\Shops\Services\Models\ServiceOffer;
use App\Domain\Shops\Services\Models\ServiceOfferState;
use App\Filament\Shop\Resources\ServiceOffers\ServiceOfferResource;
use App\Filament\Shop\Support;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListServiceOffers extends ListRecords
{
    protected static string $resource = ServiceOfferResource::class;

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $shopId = Support::shop()->id;

        $counts = ServiceOffer::query()
            ->where('shop_id', $shopId)
            ->selectRaw('state, COUNT(*) as aggregate')
            ->groupBy('state')
            ->pluck('aggregate', 'state')
            ->all();

        $total = (int) array_sum($counts);
        $published = (int) ($counts[ServiceOfferState::Published->value] ?? 0);
        $pending = (int) ($counts[ServiceOfferState::PendingModeration->value] ?? 0);
        $draftsWithdrawn = (int) ($counts[ServiceOfferState::Draft->value] ?? 0)
            + (int) ($counts[ServiceOfferState::Withdrawn->value] ?? 0);
        $rejected = (int) ($counts[ServiceOfferState::Rejected->value] ?? 0);

        return [
            'all' => Tab::make('Wszystkie')
                ->badge($total),
            'published' => Tab::make('Opublikowane')
                ->badge($published)
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('state', ServiceOfferState::Published->value)),
            'pending' => Tab::make('W moderacji')
                ->badge($pending)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('state', ServiceOfferState::PendingModeration->value)),
            'drafts_withdrawn' => Tab::make('Szkice i wycofane')
                ->badge($draftsWithdrawn)
                ->badgeColor('gray')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('state', [
                    ServiceOfferState::Draft->value,
                    ServiceOfferState::Withdrawn->value,
                ])),
            'rejected' => Tab::make('Odrzucone')
                ->badge($rejected)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('state', ServiceOfferState::Rejected->value)),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Nowa oferta usługi'),
        ];
    }
}
