<?php

namespace App\Filament\Shop\Widgets;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Actions\EvaluateShop;
use App\Domain\Shops\Contracts\ShopRatings;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopState;
use App\Filament\Shop\Resources\Offers\OfferResource;
use App\Filament\Shop\Resources\Orders\OrderResource;
use App\Filament\Shop\Resources\Reviews\ReviewResource;
use App\Filament\Shop\Support;
use App\Filament\StatusBadges;
use Filament\Facades\Filament;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Pulpit sklepu: stan, aktywacja, limit ofert, zamówienia i ocena (z progiem minimalnej liczby opinii). */
class ActivationProgress extends StatsOverviewWidget
{
    protected static ?bool $isLazyLoaded = false;

    protected static ?int $sort = 1;

    public static function canView(): bool
    {
        return Filament::getTenant() instanceof Shop;
    }

    /** @return array<Stat> */
    protected function getStats(): array
    {
        $shop = Support::shop();
        $evaluate = app(EvaluateShop::class);
        $settings = app(Settings::class);
        $limit = (int) $settings->get(SettingKey::ShopActivation)['offer_limit'];
        $minReviews = (int) $settings->get(SettingKey::ShopReviews)['min_to_show'];
        $exception = $evaluate->hasException($shop);

        $liveOffersCount = Offer::query()
            ->where('shop_id', $shop->id)
            ->live()
            ->count();

        $newOrdersCount = Order::query()
            ->where('shop_id', $shop->id)
            ->where('state', OrderState::New->value)
            ->count();

        $inProgressCount = Order::query()
            ->where('shop_id', $shop->id)
            ->whereIn('state', [
                OrderState::AwaitingCustomer->value,
                OrderState::Confirmed->value,
                OrderState::Paid->value,
                OrderState::Preparing->value,
                OrderState::Ready->value,
            ])
            ->count();

        $last30Query = Order::query()
            ->where('shop_id', $shop->id)
            ->where('created_at', '>=', now()->subDays(30))
            ->whereNotIn('state', [OrderState::Rejected->value, OrderState::Closed->value]);

        $last30Count = (clone $last30Query)->count();
        $last30Total = (int) (clone $last30Query)->sum('total_grosze');

        $rating = app(ShopRatings::class)->forShops([$shop->id])[$shop->id] ?? null;
        $ratingStat = $rating !== null && $rating->average !== null
            ? Stat::make('Ocena sklepu', number_format($rating->average, 1, ',', ' ').' / 5')
                ->description('Widoczne opinie: '.$rating->count)
                ->icon(Heroicon::OutlinedStar)
                ->color('success')
            : Stat::make('Ocena sklepu', 'Poniżej progu')
                ->description("Średnia widoczna od {$minReviews} opinii")
                ->icon(Heroicon::OutlinedStar)
                ->color('gray');

        $activation = match (true) {
            $shop->state === ShopState::Preparation => Stat::make('Oferty do aktywacji', $evaluate->qualifying($shop).' / '.$evaluate->threshold())
                ->description($exception ? 'Odstępstwo administratora — sklep aktywuje się po dodaniu czynnej placówki' : 'Sklep aktywuje się po osiągnięciu progu i dodaniu czynnej placówki')
                ->icon(Heroicon::OutlinedCheckBadge)
                ->color('warning'),
            default => Stat::make('Oferty kwalifikujące się', (string) $evaluate->qualifying($shop))
                ->description('Próg aktywacji: '.$evaluate->threshold())
                ->icon(Heroicon::OutlinedCheckBadge)
                ->color('success'),
        };

        return [
            Stat::make('Status sklepu', $shop->state->label())
                ->description($shop->activated_at !== null
                    ? 'Aktywny od '.$shop->activated_at->timezone((string) config('app.display_timezone'))->format('d.m.Y')
                    : 'Bieżący status konta sklepu')
                ->icon(StatusBadges::icon($shop->state) ?? Heroicon::OutlinedBuildingStorefront)
                ->color(StatusBadges::color($shop->state)),

            $activation,

            Stat::make('Opublikowane oferty', $liveOffersCount.' / '.$limit)
                ->description('Limit ofert sklepu')
                ->icon(Heroicon::OutlinedTag)
                ->color($liveOffersCount >= $limit ? 'warning' : 'primary')
                ->url(OfferResource::getUrl('index')),

            Stat::make('Nowe zamówienia', (string) $newOrdersCount)
                ->description('W realizacji: '.$inProgressCount)
                ->icon(Heroicon::OutlinedShoppingBag)
                ->color($newOrdersCount > 0 ? 'warning' : 'success')
                ->url(OrderResource::getUrl('index')),

            Stat::make('Sprzedaż (30 dni)', Support::money($last30Total))
                ->description('Zamówienia w okresie: '.$last30Count)
                ->icon(Heroicon::OutlinedBanknotes)
                ->color('primary')
                ->url(OrderResource::getUrl('index')),

            $ratingStat->url(ReviewResource::getUrl('index')),
        ];
    }
}
