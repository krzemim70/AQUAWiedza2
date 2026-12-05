<?php

namespace App\Filament\Shop\Pages;

use App\Domain\Shops\Access;
use App\Domain\Shops\Actions\ExportShopArchive;
use App\Domain\Shops\Backoffice\ShopArchiveBuilder;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopArchiveExport;
use App\Domain\Shops\Policies\ShopArchivePolicy;
use App\Filament\Shop\Support;
use App\Models\User;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use UnitEnum;

/** Strona pełnego eksportu danych sklepu do paczki ZIP (dostępna także w trybie „Tylko odczyt i eksport”). */
class ShopArchiveExportPage extends Page
{
    protected static ?string $title = 'Eksport danych (ZIP)';

    protected static ?string $slug = 'eksport-danych';

    protected static string|UnitEnum|null $navigationGroup = 'Sklep';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBoxArrowDown;

    protected static ?int $navigationSort = 20;

    protected static string|array $routeMiddleware = 'access:shop_panel';

    protected ?string $subheading = 'Pełna paczka CSV (UTF-8 z BOM dla Excela) ze wszystkimi danymi sklepu.';

    protected string $view = 'filament.shop.pages.shop-archive-export';

    #[Locked]
    public bool $waiting = false;

    public ?string $errorMessage = null;

    public static function canAccess(): bool
    {
        $actor = Filament::auth()->user();
        $shop = Filament::getTenant();

        return $actor instanceof User
            && $shop instanceof Shop
            && app(ShopArchivePolicy::class)->view($actor, $shop)->allowed();
    }

    public function mount(): void
    {
        $latest = $this->latestArchive();
        $this->waiting = $latest !== null && $latest->isQueued();
    }

    public function generateArchive(): void
    {
        $this->errorMessage = null;
        $actor = Support::user();
        $shop = Support::shop();

        try {
            $archive = app(ExportShopArchive::class)->handle($actor, $shop);
        } catch (ValidationException $e) {
            $this->errorMessage = collect($e->errors())->flatten()->implode(' ');
            Notification::make()->title($this->errorMessage)->warning()->send();

            return;
        } catch (AuthorizationException $e) {
            $this->errorMessage = $e->getMessage();
            Notification::make()->title($this->errorMessage)->danger()->send();

            return;
        }

        $this->waiting = $archive->isQueued();
        if ($archive->isReady()) {
            Notification::make()->title('Archiwum danych (ZIP) jest gotowe do pobrania.')->success()->send();
        } else {
            Notification::make()->title('Zlecono wygenerowanie archiwum danych (ZIP).')->info()->send();
        }
    }

    public function refreshStatus(): void
    {
        $latest = $this->latestArchive();
        if ($this->waiting && ($latest === null || ! $latest->isQueued())) {
            $this->waiting = false;
            if ($latest !== null && $latest->isReady()) {
                Notification::make()->title('Archiwum danych (ZIP) jest gotowe do pobrania.')->success()->send();
            } elseif ($latest !== null && $latest->isFailed()) {
                Notification::make()->title($latest->error_message ?? 'Nie udało się wygenerować archiwum danych.')->danger()->send();
            }
        }
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $actor = Support::user();
        $shop = Support::shop();
        $exporter = app(ExportShopArchive::class);
        $access = app(Access::class);

        $archives = ShopArchiveExport::query()
            ->where('shop_id', $shop->id)
            ->with('requester:id,name')
            ->latest('id')
            ->limit(10)
            ->get();

        $latest = $archives->first();
        $downloadUrls = [];
        foreach ($archives as $archive) {
            $downloadUrls[$archive->id] = $exporter->signedDownloadUrl($archive);
        }

        $readDecision = $access->evaluateBackoffice($shop, false, $actor);

        return [
            'shop' => $shop,
            'latest' => $latest,
            'latestDownloadUrl' => $latest !== null ? ($downloadUrls[$latest->id] ?? null) : null,
            'archives' => $archives,
            'downloadUrls' => $downloadUrls,
            'retentionHours' => $exporter->retentionHours(),
            'cooldownMinutes' => $exporter->cooldownMinutes(),
            'nextAvailableAt' => $exporter->nextAvailableAt($shop),
            'isExportOnly' => in_array($readDecision->reason, ['backoffice_export_only', 'backoffice_expired'], true),
            'disclaimer' => ShopArchiveBuilder::DISCLAIMER,
        ];
    }

    private function latestArchive(): ?ShopArchiveExport
    {
        $shop = Support::shop();

        return ShopArchiveExport::query()
            ->where('shop_id', $shop->id)
            ->latest('id')
            ->first();
    }
}
