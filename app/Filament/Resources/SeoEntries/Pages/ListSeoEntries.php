<?php

namespace App\Filament\Resources\SeoEntries\Pages;

use App\Domain\Settings\ChangeSetting;
use App\Domain\Settings\ChangeSettingData;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Filament\Resources\SeoEntries\SeoEntryResource;
use App\Filament\Support;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Gate;

class ListSeoEntries extends ListRecords
{
    protected static string $resource = SeoEntryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('sitemapSections')
                ->label('Sekcje mapy strony')
                ->color('gray')
                ->authorize(fn (): bool => Gate::allows('manage-settings'))
                ->modalHeading('Sekcje mapy strony (/sitemap.xml)')
                ->modalDescription('Włącz lub wyłącz sekcje publikowane w pliku sitemap.xml. Zmiana zapisuje nową wersję ustawienia.')
                ->fillForm(function (): array {
                    /** @var array<string, bool> $current */
                    $current = (array) app(Settings::class)->get(SettingKey::SeoSitemapSections);

                    return [
                        'static' => (bool) ($current['static'] ?? true),
                        'pages' => (bool) ($current['pages'] ?? true),
                        'categories' => (bool) ($current['categories'] ?? true),
                        'promotions' => (bool) ($current['promotions'] ?? true),
                        'shops' => (bool) ($current['shops'] ?? true),
                        'offers' => (bool) ($current['offers'] ?? true),
                        'fauna' => (bool) ($current['fauna'] ?? true),
                        'flora' => (bool) ($current['flora'] ?? true),
                        'equipment' => (bool) ($current['equipment'] ?? true),
                        'care' => (bool) ($current['care'] ?? true),
                        'decorations' => (bool) ($current['decorations'] ?? true),
                        'services' => (bool) ($current['services'] ?? true),
                        'reason' => '',
                    ];
                })
                ->schema([
                    Toggle::make('static')->label('Strony główne i narzędzia'),
                    Toggle::make('pages')->label('Strony informacyjne'),
                    Toggle::make('categories')->label('Kategorie sklepu'),
                    Toggle::make('promotions')->label('Promocje i kampanie'),
                    Toggle::make('shops')->label('Sklepy i opinie'),
                    Toggle::make('offers')->label('Oferty sklepów'),
                    Toggle::make('fauna')->label('Fauna'),
                    Toggle::make('flora')->label('Flora'),
                    Toggle::make('equipment')->label('Sprzęt'),
                    Toggle::make('care')->label('Pielęgnacja'),
                    Toggle::make('decorations')->label('Dekoracje'),
                    Toggle::make('services')->label('Usługi'),
                    TextInput::make('reason')->label('Powód zmiany')->required()->maxLength(255),
                ])
                ->action(fn (array $data, Action $action) => Support::run($action, function () use ($data): void {
                    $sections = [
                        'static' => (bool) ($data['static'] ?? false),
                        'pages' => (bool) ($data['pages'] ?? false),
                        'categories' => (bool) ($data['categories'] ?? false),
                        'promotions' => (bool) ($data['promotions'] ?? false),
                        'shops' => (bool) ($data['shops'] ?? false),
                        'offers' => (bool) ($data['offers'] ?? false),
                        'fauna' => (bool) ($data['fauna'] ?? false),
                        'flora' => (bool) ($data['flora'] ?? false),
                        'equipment' => (bool) ($data['equipment'] ?? false),
                        'care' => (bool) ($data['care'] ?? false),
                        'decorations' => (bool) ($data['decorations'] ?? false),
                        'services' => (bool) ($data['services'] ?? false),
                    ];

                    app(ChangeSetting::class)->handle(new ChangeSettingData(
                        Support::user(),
                        SettingKey::SeoSitemapSections,
                        $sections,
                        (string) ($data['reason'] ?? ''),
                    ));
                }))
                ->successNotificationTitle('Zapisano sekcje mapy strony'),
            CreateAction::make()->label('Dodaj nadpisanie SEO'),
        ];
    }
}
