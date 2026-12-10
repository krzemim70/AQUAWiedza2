<?php

namespace App\Filament\Pages;

use App\Domain\Analytics\Actions\BuildFunnelReport;
use App\Domain\Analytics\Data\FunnelReport;
use App\Domain\Analytics\Models\AnalyticsChannel;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Filament\Support;
use App\Models\User;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Url;
use UnitEnum;

class FunnelPage extends Page
{
    protected static ?string $title = 'Lejek';

    protected static ?string $navigationLabel = 'Lejek';

    protected static ?string $slug = 'lejek';

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFunnel;

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.pages.funnel';

    #[Url]
    public int $days = 30;

    #[Url]
    public string $channel = 'all';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user() ?? auth()->user();

        return $user instanceof User
            && app(ResolveAccess::class)->handle($user, Feature::AdminPanel)->allowed;
    }

    public function setDays(int $days): void
    {
        $this->days = in_array($days, BuildFunnelReport::ALLOWED_DAYS, true) ? $days : 30;
    }

    public function setChannel(string $channel): void
    {
        $this->channel = in_array($channel, ['all', ...AnalyticsChannel::values()], true) ? $channel : 'all';
    }

    public function report(): FunnelReport
    {
        $days = in_array($this->days, BuildFunnelReport::ALLOWED_DAYS, true) ? $this->days : 30;
        $channel = AnalyticsChannel::tryFrom($this->channel);

        return app(BuildFunnelReport::class)->handle(Support::user(), $days, $channel);
    }

    public function formatPercent(?float $value): string
    {
        if ($value === null) {
            return 'brak danych';
        }

        return number_format($value, 1, ',', "\u{00A0}")."\u{00A0}%";
    }
}
