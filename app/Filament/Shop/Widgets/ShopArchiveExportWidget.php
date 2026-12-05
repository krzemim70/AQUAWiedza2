<?php

namespace App\Filament\Shop\Widgets;

use App\Domain\Shops\Actions\ExportShopArchive;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopArchiveExport;
use App\Domain\Shops\Policies\ShopArchivePolicy;
use App\Filament\Shop\Pages\ShopArchiveExportPage;
use App\Filament\Shop\Support;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/** Widżet pulpitu sklepu z przyciskiem „Pobierz wszystkie dane (ZIP)” i stanem ostatniej paczki. */
class ShopArchiveExportWidget extends Widget
{
    protected static ?bool $isLazyLoaded = false;

    protected static ?int $sort = 10;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.shop.widgets.shop-archive-export-widget';

    public ?string $errorMessage = null;

    public static function canView(): bool
    {
        $actor = Filament::auth()->user();
        $shop = Filament::getTenant();

        return $actor instanceof User
            && $shop instanceof Shop
            && app(ShopArchivePolicy::class)->view($actor, $shop)->allowed();
    }

    public function generateArchive(): void
    {
        $this->errorMessage = null;

        try {
            $archive = app(ExportShopArchive::class)->handle(Support::user(), Support::shop());
        } catch (ValidationException $e) {
            $this->errorMessage = collect($e->errors())->flatten()->implode(' ');
            Notification::make()->title($this->errorMessage)->warning()->send();

            return;
        } catch (AuthorizationException $e) {
            $this->errorMessage = $e->getMessage();
            Notification::make()->title($this->errorMessage)->danger()->send();

            return;
        }

        if ($archive->isReady()) {
            Notification::make()->title('Archiwum danych (ZIP) jest gotowe do pobrania.')->success()->send();
        } else {
            Notification::make()->title('Zlecono wygenerowanie archiwum danych (ZIP).')->info()->send();
        }
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $shop = Support::shop();
        $exporter = app(ExportShopArchive::class);
        $latest = ShopArchiveExport::query()
            ->where('shop_id', $shop->id)
            ->latest('id')
            ->first();

        return [
            'shop' => $shop,
            'latest' => $latest,
            'downloadUrl' => $latest !== null ? $exporter->signedDownloadUrl($latest) : null,
            'exportPageUrl' => ShopArchiveExportPage::getUrl(tenant: $shop),
            'nextAvailableAt' => $exporter->nextAvailableAt($shop),
        ];
    }
}
