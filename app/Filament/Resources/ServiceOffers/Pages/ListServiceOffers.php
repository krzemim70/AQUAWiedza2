<?php

namespace App\Filament\Resources\ServiceOffers\Pages;

use App\Domain\Shops\Services\Models\ServiceOffer;
use App\Domain\Shops\Services\Models\ServiceOfferState;
use App\Domain\Shops\Services\Models\ServicePhotoVerificationState;
use App\Filament\Resources\ServiceOffers\ServiceOfferResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListServiceOffers extends ListRecords
{
    protected static string $resource = ServiceOfferResource::class;

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $counts = ServiceOffer::query()
            ->selectRaw('state, COUNT(*) as aggregate')
            ->groupBy('state')
            ->pluck('aggregate', 'state')
            ->all();

        $total = (int) array_sum($counts);
        $pending = (int) ($counts[ServiceOfferState::PendingModeration->value] ?? 0);
        $published = (int) ($counts[ServiceOfferState::Published->value] ?? 0);
        $rejected = (int) ($counts[ServiceOfferState::Rejected->value] ?? 0);
        $pendingPhotos = ServiceOffer::query()
            ->whereHas('photos', static fn ($q) => $q->where('verification_state', ServicePhotoVerificationState::Pending->value))
            ->count();

        return [
            'all' => Tab::make('Wszystkie')
                ->badge($total),
            'pending' => Tab::make('Do moderacji')
                ->badge($pending)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('state', ServiceOfferState::PendingModeration->value)),
            'published' => Tab::make('Opublikowane')
                ->badge($published)
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('state', ServiceOfferState::Published->value)),
            'rejected' => Tab::make('Odrzucone')
                ->badge($rejected)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('state', ServiceOfferState::Rejected->value)),
            'pending_photos' => Tab::make('Zdjęcia do zatwierdzenia')
                ->badge($pendingPhotos)
                ->badgeColor('info')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereHas(
                    'photos',
                    static fn ($q) => $q->where('verification_state', ServicePhotoVerificationState::Pending->value),
                )),
        ];
    }
}
