<?php

namespace App\Filament\Resources\ShopDpa\Pages;

use App\Domain\Settings\ChangeSetting;
use App\Domain\Settings\ChangeSettingData;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Settings\SettingVersion;
use App\Filament\Resources\ShopDpa\ShopDpaResource;
use App\Filament\Support;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

class ListShopDpa extends ListRecords
{
    protected static string $resource = ShopDpaResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('currentPreview')
                ->label('Podgląd aktualnej wersji')
                ->color('gray')
                ->icon(Heroicon::OutlinedEye)
                ->modalHeading(function (): string {
                    /** @var array{version: string, title: string} $dpa */
                    $dpa = app(Settings::class)->get(SettingKey::ShopDpaTerms);

                    return "Aktualna wersja {$dpa['version']} — {$dpa['title']}";
                })
                ->modalContent(function (): HtmlString {
                    /** @var array{summary: string, body: string} $dpa */
                    $dpa = app(Settings::class)->get(SettingKey::ShopDpaTerms);

                    return new HtmlString(
                        '<div class="space-y-4 text-sm">'
                        .'<p><strong>Podsumowanie:</strong> '.e($dpa['summary']).'</p>'
                        .'<hr>'
                        .'<div class="whitespace-pre-line">'.nl2br(e($dpa['body'])).'</div>'
                        .'</div>'
                    );
                })
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Zamknij'),

            Action::make('publish')
                ->label('Opublikuj nową wersję')
                ->authorize('manage-settings')
                ->schema(function (): array {
                    /** @var array{version: string, title: string, summary: string, body: string} $current */
                    $current = app(Settings::class)->get(SettingKey::ShopDpaTerms);

                    return [
                        TextInput::make('version')
                            ->label('Wersja')
                            ->required()
                            ->maxLength(16)
                            ->regex('/^[A-Za-z0-9._-]{1,16}$/')
                            ->helperText("Obecnie obowiązuje wersja {$current['version']}. Każda zmiana treści wymaga nowego numeru wersji."),
                        TextInput::make('title')
                            ->label('Tytuł')
                            ->required()
                            ->maxLength(255)
                            ->default($current['title']),
                        Textarea::make('summary')
                            ->label('Podsumowanie zmian')
                            ->required()
                            ->minLength(5)
                            ->maxLength(2000)
                            ->rows(3),
                        Textarea::make('body')
                            ->label('Treść umowy powierzenia (art. 28 RODO)')
                            ->required()
                            ->minLength(20)
                            ->rows(12)
                            ->default($current['body']),
                        DateTimePicker::make('effective_from')
                            ->label('Obowiązuje od')
                            ->required()
                            ->timezone((string) config('app.display_timezone'))
                            ->default(now()),
                        TextInput::make('reason')
                            ->label('Powód zmiany (audyt)')
                            ->required()
                            ->maxLength(255),
                    ];
                })
                ->action(function (array $data, Action $action): void {
                    /** @var array{version: string, title: string, summary: string, body: string, effective_from: string, reason: string} $data */
                    Support::run($action, function () use ($data): void {
                        $versionCode = trim($data['version']);
                        $exists = SettingVersion::query()
                            ->where('key', SettingKey::ShopDpaTerms->value)
                            ->get()
                            ->contains(fn (SettingVersion $row): bool => ShopDpaResource::payload($row)['version'] === $versionCode);

                        if ($exists) {
                            throw ValidationException::withMessages([
                                'version' => "Wersja umowy powierzenia „{$versionCode}” została już opublikowana.",
                            ]);
                        }

                        app(ChangeSetting::class)->handle(new ChangeSettingData(
                            actor: Support::user(),
                            key: SettingKey::ShopDpaTerms,
                            value: [
                                'version' => $versionCode,
                                'title' => trim($data['title']),
                                'summary' => trim($data['summary']),
                                'body' => trim($data['body']),
                            ],
                            reason: trim($data['reason']),
                            effectiveFrom: Carbon::parse($data['effective_from']),
                        ));
                    });
                })
                ->successNotificationTitle('Opublikowano nową wersję umowy powierzenia RODO'),
        ];
    }
}
