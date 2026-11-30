<?php

namespace App\Filament;

use Filament\Facades\Filament;
use Filament\FontProviders\LocalFontProvider;
use Filament\Panel;
use Filament\Support\Colors\Color;
use Illuminate\Support\HtmlString;

/** Wspólna konfiguracja motywu marki Aikwarium, typografii, skrótów i dzwonka powiadomień dla paneli Filament. */
final class PanelTheme
{
    /**
     * Chłodna 11-stopniowa skala morska zsynchronizowana z tokenami z `resources/css/app.css`.
     *
     * @var array<int, string>
     */
    private const SEA_GRAY = [
        50 => '#fafbfa',
        100 => '#f3f8f6',
        200 => '#e3e9e7',
        300 => '#cfd8d5',
        400 => '#9fb0ac',
        500 => '#6f807c',
        600 => '#566360',
        700 => '#3f4d4a',
        800 => '#1f4a46',
        900 => '#14201f',
        950 => '#0b2523',
    ];

    public static function apply(Panel $panel): Panel
    {
        return $panel
            ->colors([
                'primary' => Color::hex('#176b68'),
                'danger' => Color::hex('#943432'),
                'gray' => self::SEA_GRAY,
                'success' => Color::Emerald,
                'warning' => Color::Amber,
                'info' => Color::Sky,
            ])
            ->font('Inter', provider: LocalFontProvider::class)
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->brandLogo(fn (): HtmlString => new HtmlString(
                '<span class="inline-flex min-w-0 items-center gap-2.5 text-base leading-5 font-bold tracking-tight sm:text-lg">'
                .'<img src="'.e(asset('icons/aikwarium-icon.svg')).'" alt="" class="h-7 w-7 shrink-0" aria-hidden="true" />'
                .'<span class="truncate">'.e((string) (Filament::getCurrentPanel()?->getBrandName() ?? $panel->getBrandName())).'</span>'
                .'</span>',
            ))
            ->brandLogoHeight('1.75rem')
            ->favicon(asset('icons/aikwarium-icon.svg'))
            ->sidebarCollapsibleOnDesktop()
            ->unsavedChangesAlerts()
            ->globalSearchKeyBindings(['command+k', 'ctrl+k'])
            ->databaseNotifications(isLazy: true)
            ->databaseNotificationsPollingInterval('60s');
    }
}
