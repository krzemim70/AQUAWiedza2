<?php

namespace App\Filament\Resources\ShopTerms\Pages;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Actions\PublishShopTermsVersion;
use App\Domain\Shops\Data\PublishShopTermsData;
use App\Domain\Shops\Models\ShopTermsVersion;
use App\Filament\Resources\ShopTerms\ShopTermsResource;
use App\Filament\Support;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Carbon;

class ListShopTerms extends ListRecords
{
    protected static string $resource = ShopTermsResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('publish')
                ->label('Opublikuj nową wersję')
                ->authorize('manage-settings')
                ->schema([
                    TextInput::make('version')
                        ->label('Wersja')
                        ->required()
                        ->maxLength(16)
                        ->regex('/^[A-Za-z0-9._-]{1,16}$/'),
                    TextInput::make('title')
                        ->label('Tytuł')
                        ->required()
                        ->maxLength(255)
                        ->default('Regulamin dla Sklepów'),
                    Textarea::make('summary')
                        ->label('Podsumowanie zmian (P2B)')
                        ->required()
                        ->minLength(5)
                        ->maxLength(2000)
                        ->rows(3),
                    Textarea::make('body')
                        ->label('Treść regulaminu')
                        ->required()
                        ->minLength(20)
                        ->rows(12),
                    DateTimePicker::make('effective_from')
                        ->label('Obowiązuje od')
                        ->required()
                        ->timezone((string) config('app.display_timezone'))
                        ->default(function (): Carbon {
                            if (ShopTermsVersion::query()->exists()) {
                                $minDays = (int) app(Settings::class)->get(SettingKey::ShopTermsNoticeDays);

                                return now()->addDays($minDays)->addHour();
                            }

                            return now();
                        }),
                ])
                ->action(function (array $data, Action $action): void {
                    /** @var array{version: string, title: string, summary: string, body: string, effective_from: string} $data */
                    Support::run($action, fn () => app(PublishShopTermsVersion::class)->handle(
                        Support::user(),
                        new PublishShopTermsData(
                            version: $data['version'],
                            title: $data['title'],
                            summary: $data['summary'],
                            body: $data['body'],
                            effectiveFrom: Carbon::parse($data['effective_from']),
                        ),
                    ));
                })
                ->successNotificationTitle('Opublikowano nową wersję regulaminu'),
        ];
    }
}
