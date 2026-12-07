<?php

namespace App\Filament\Shop\Widgets;

use App\Domain\Shops\Access;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopTermsVersion;
use App\Filament\Shop\Pages\CompanyProfile;
use App\Filament\Shop\Support;
use Filament\Widgets\Widget;

/** Ostrzeżenie na pulpicie sklepu, gdy brakuje pełnych danych firmy, oświadczenia IGO lub akceptacji regulaminu. */
class MissingCompanyCompliance extends Widget
{
    protected static ?int $sort = -11;

    protected string $view = 'filament.shop.widgets.missing-company-compliance';

    protected int|string|array $columnSpan = 'full';

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $tenant = Support::shop();
        $shop = Shop::find($tenant->id) ?? $tenant;
        $currentTerms = ShopTermsVersion::currentAt();

        $missing = [];
        if (blank($shop->address)) {
            $missing[] = 'adres siedziby';
        }
        if (blank($shop->contact_phone)) {
            $missing[] = 'telefon kontaktowy';
        }
        if ($shop->supportsProducts() && $shop->prohibited_species_declared_at === null) {
            $missing[] = 'oświadczenie o niesprzedawaniu gatunków zakazanych';
        }
        if ($currentTerms !== null && ($shop->shop_terms_version !== $currentTerms->version || $shop->shop_terms_accepted_at === null)) {
            $missing[] = 'akceptacja Regulaminu dla Sklepów (wersja '.$currentTerms->version.')';
        }

        return [
            'missing' => $missing,
            'url' => app(Access::class)->isOwner(Support::user(), $shop->id) ? CompanyProfile::getUrl() : null,
        ];
    }
}
