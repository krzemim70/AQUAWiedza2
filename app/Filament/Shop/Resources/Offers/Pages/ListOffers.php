<?php

namespace App\Filament\Shop\Resources\Offers\Pages;

use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\OfferState;
use App\Filament\Shop\Resources\Offers\OfferResource;
use App\Filament\Shop\Support;
use App\Filament\Shop\Widgets\IncompletePickupLocationsAlert;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListOffers extends ListRecords
{
    protected static string $resource = OfferResource::class;

    protected function getHeaderWidgets(): array
    {
        return [
            IncompletePickupLocationsAlert::class,
        ];
    }

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $shopId = Support::shop()->id;

        $total = Offer::query()->where('shop_id', $shopId)->count();
        $published = Offer::query()->where('shop_id', $shopId)->where('state', OfferState::Published->value)->count();
        $inPromo = Offer::query()
            ->where('shop_id', $shopId)
            ->whereNotNull('promo_price_grosze')
            ->where('promo_to', '>', now())
            ->count();
        $outOfStock = Offer::query()->where('shop_id', $shopId)->where('free_qty', '<=', 0)->count();
        $draftsWithdrawn = Offer::query()
            ->where('shop_id', $shopId)
            ->whereIn('state', [OfferState::Draft->value, OfferState::Withdrawn->value])
            ->count();

        return [
            'all' => Tab::make('Wszystkie')
                ->badge($total),
            'published' => Tab::make('Opublikowane')
                ->badge($published)
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('state', OfferState::Published->value)),
            'in_promo' => Tab::make('W promocji')
                ->badge($inPromo)
                ->badgeColor('primary')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNotNull('promo_price_grosze')->where('promo_to', '>', now())),
            'out_of_stock' => Tab::make('Brak ilości')
                ->badge($outOfStock)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('free_qty', '<=', 0)),
            'drafts_withdrawn' => Tab::make('Szkice i wycofane')
                ->badge($draftsWithdrawn)
                ->badgeColor('gray')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('state', [OfferState::Draft->value, OfferState::Withdrawn->value])),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')->label('Nowa oferta')
                ->schema(OfferResource::createForm())
                ->action(fn (array $data, Action $action) => Support::run($action, fn () => app(SaveOffer::class)->handle(
                    Support::user(), Support::shop(), OfferResource::data($data),
                )))
                ->successNotificationTitle('Zapisano szkic oferty'),
        ];
    }
}
