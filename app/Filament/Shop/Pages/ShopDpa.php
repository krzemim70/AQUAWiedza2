<?php

namespace App\Filament\Shop\Pages;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopDpaAcceptance;
use App\Filament\Shop\Support;
use App\Models\User;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class ShopDpa extends Page
{
    protected static ?string $title = 'Umowa powierzenia RODO';

    protected static ?string $slug = 'umowa-powierzenia';

    protected static string|UnitEnum|null $navigationGroup = 'Sklep';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static string|array $routeMiddleware = 'access:shop_panel';

    protected ?string $subheading = 'Warunek korzystania z modułu „Sklep i Magazyn” (art. 28 RODO).';

    protected string $view = 'filament.shop.pages.shop-dpa';

    public static function canAccess(): bool
    {
        $actor = Filament::auth()->user();
        $shop = Filament::getTenant();

        return $actor instanceof User
            && $shop instanceof Shop
            && app(Access::class)->isMember($actor, $shop->id)
            && app(Access::class)->supportsProducts($shop);
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $actor = Support::user();
        $shop = Support::shop();
        $access = app(Access::class);

        /** @var array{version: string, title: string, summary: string, body: string} $dpa */
        $dpa = app(Settings::class)->get(SettingKey::ShopDpaTerms);
        $currentVersion = (string) $dpa['version'];

        $acceptance = ShopDpaAcceptance::query()
            ->where('shop_id', $shop->id)
            ->where('version', $currentVersion)
            ->with('acceptedBy')
            ->first();

        $history = ShopDpaAcceptance::query()
            ->where('shop_id', $shop->id)
            ->with('acceptedBy')
            ->latest('accepted_at')
            ->get();

        return [
            'shop' => $shop,
            'dpa' => $dpa,
            'acceptance' => $acceptance,
            'history' => $history,
            'isOwner' => $access->isOwner($actor, $shop->id),
            'writeDecision' => $access->evaluateBackoffice($shop, true, $actor),
            'readDecision' => $access->evaluateBackoffice($shop, false, $actor),
        ];
    }
}
