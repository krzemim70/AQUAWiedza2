<?php

namespace App\Filament\Resources\ActivityLogs;

use App\Domain\IdentityAccess\Models\ShopApplication;
use App\Domain\KnowledgeBase\Models\Batch;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\KnowledgeBase\Models\RecordSpec;
use App\Domain\Settings\SettingVersion;
use App\Domain\Shops\Models\Review;
use App\Domain\Shops\Models\Shop;
use App\Filament\Resources\ActivityLogs\Pages\ListActivityLogs;
use App\Filament\Resources\ActivityLogs\Pages\ViewActivityLog;
use App\Models\User;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Spatie\Activitylog\Models\Activity;
use UnitEnum;

/** Dziennik audytu (`/admin/audyt`) wyłącznie do odczytu. */
class ActivityLogResource extends Resource
{
    protected static ?string $model = Activity::class;

    protected static ?string $slug = 'audyt';

    protected static ?string $modelLabel = 'wpis audytu';

    protected static ?string $pluralModelLabel = 'Dziennik audytu';

    protected static ?string $navigationLabel = 'Dziennik audytu';

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?int $navigationSort = 2;

    /** @var array<string, string> */
    public const LOG_NAMES = [
        'default' => 'System i katalog',
        'access' => 'Konta i okres próbny Pro',
        'shop_applications' => 'Zgłoszenia sklepów',
        'catalog_record_specs' => 'Redakcja specyfikacji',
        'shop_reviews' => 'Opinie o sklepach',
        'seo_entries' => 'Metadane SEO',
        'seo_redirects' => 'Przekierowania 301',
    ];

    /** @var array<string, string> */
    private const SUBJECT_TYPES = [
        ShopApplication::class => 'Zgłoszenie sklepu',
        SettingVersion::class => 'Wersja ustawienia',
        Batch::class => 'Partia katalogu',
        Record::class => 'Rekord katalogu',
        RecordSpec::class => 'Specyfikacja rekordu',
        Shop::class => 'Sklep',
        Review::class => 'Opinia o sklepie',
        User::class => 'Użytkownik',
    ];

    /** @var array<string, string> */
    private const LEGACY_DESCRIPTIONS = [
        'setting changed' => 'Zmieniono ustawienie systemowe.',
        'catalog batch stored' => 'Zapisano partię katalogu.',
        'catalog batch activated' => 'Aktywowano partię katalogu.',
        'catalog photo saved' => 'Zapisano metadane zdjęcia katalogu.',
        'catalog description edited' => 'Zaktualizowano opis rekordu katalogu.',
        'shop suspended' => 'Wstrzymano sklep.',
        'shop resumed' => 'Wznowiono działalność sklepu.',
        'activation exception granted' => 'Przyznano odstępstwo od progu aktywacji sklepu.',
    ];

    public static function canViewAny(): bool
    {
        return Gate::allows('manage-settings');
    }

    public static function canView(Model $record): bool
    {
        return Gate::allows('manage-settings');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    /** @return Builder<Activity> */
    public static function getEloquentQuery(): Builder
    {
        return Activity::query()->with(['causer', 'subject']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label('Kiedy')
                    ->dateTime()
                    ->timezone((string) config('app.display_timezone'))
                    ->sortable(),
                TextColumn::make('log_name')
                    ->label('Obszar')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => self::logNameLabel($state))
                    ->color(fn (?string $state): string => self::logNameColor($state)),
                TextColumn::make('description')
                    ->label('Zdarzenie')
                    ->searchable()
                    ->wrap()
                    ->formatStateUsing(fn (string $state): string => self::translateDescription($state)),
                TextColumn::make('causer')
                    ->label('Aktor')
                    ->state(fn (Activity $record): string => (string) ($record->causer?->getAttribute('name') ?? 'system')),
                TextColumn::make('subject')
                    ->label('Obiekt')
                    ->state(fn (Activity $record): string => self::subjectLabel($record))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('event')
                    ->label('Typ')
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('log_name')
                    ->label('Obszar')
                    ->options(self::LOG_NAMES),
                SelectFilter::make('subject_type')
                    ->label('Obiekt')
                    ->options(self::SUBJECT_TYPES),
                Filter::make('created_at')
                    ->label('Zakres dat')
                    ->schema([
                        DatePicker::make('from')->label('Od'),
                        DatePicker::make('until')->label('Do'),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when(
                            $data['from'] ?? null,
                            fn ($q, mixed $date) => $q->where('created_at', '>=', Carbon::parse((string) $date, (string) config('app.display_timezone'))->startOfDay()->utc()),
                        )
                        ->when(
                            $data['until'] ?? null,
                            fn ($q, mixed $date) => $q->where('created_at', '<=', Carbon::parse((string) $date, (string) config('app.display_timezone'))->endOfDay()->utc()),
                        )),
                TernaryFilter::make('operator_only')
                    ->label('Tylko działania operatorów')
                    ->placeholder('Wszystkie')
                    ->trueLabel('Tylko operatorzy')
                    ->falseLabel('System / brak aktora')
                    ->queries(
                        true: fn (Builder $q) => $q->whereNotNull('causer_id'),
                        false: fn (Builder $q) => $q->whereNull('causer_id'),
                        blank: fn (Builder $q) => $q,
                    ),
            ])
            ->recordActions([
                ViewAction::make()
                    ->label('Szczegóły')
                    ->authorize('manage-settings'),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 3])
                ->columnSpanFull()
                ->schema([
                    Section::make('Zdarzenie i szczegóły')
                        ->columnSpan(['default' => 1, 'lg' => 2])
                        ->schema([
                            TextEntry::make('description')
                                ->label('Opis zdarzenia')
                                ->formatStateUsing(fn (string $state): string => self::translateDescription($state)),
                            TextEntry::make('properties_pretty')
                                ->label('Dane operacji')
                                ->state(fn (Activity $record): HtmlString => self::formatProperties($record))
                                ->html(),
                        ]),
                    Section::make('Metadane wpisu')
                        ->columnSpan(['default' => 1, 'lg' => 1])
                        ->schema([
                            TextEntry::make('log_name')
                                ->label('Obszar')
                                ->badge()
                                ->formatStateUsing(fn (?string $state): string => self::logNameLabel($state))
                                ->color(fn (?string $state): string => self::logNameColor($state)),
                            TextEntry::make('event')
                                ->label('Typ zdarzenia')
                                ->placeholder('brak danych'),
                            TextEntry::make('created_at')
                                ->label('Data i godzina')
                                ->dateTime()
                                ->timezone((string) config('app.display_timezone')),
                            TextEntry::make('causer')
                                ->label('Aktor')
                                ->state(fn (Activity $record): string => (string) ($record->causer?->getAttribute('name') ?? 'system')),
                            TextEntry::make('subject')
                                ->label('Obiekt')
                                ->state(fn (Activity $record): string => self::subjectLabel($record)),
                        ]),
                ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListActivityLogs::route('/'),
            'view' => ViewActivityLog::route('/{record}'),
        ];
    }

    private static function logNameLabel(?string $logName): string
    {
        return self::LOG_NAMES[$logName ?? 'default'] ?? ($logName ?? 'System');
    }

    private static function logNameColor(?string $logName): string
    {
        return match ($logName) {
            'shop_applications' => 'warning',
            'catalog_record_specs', 'seo_entries', 'seo_redirects' => 'info',
            'shop_reviews' => 'primary',
            default => 'gray',
        };
    }

    private static function translateDescription(string $description): string
    {
        return self::LEGACY_DESCRIPTIONS[$description] ?? $description;
    }

    private static function subjectLabel(Activity $record): string
    {
        if ($record->subject_type === null) {
            return 'brak danych';
        }

        $label = self::SUBJECT_TYPES[$record->subject_type] ?? class_basename($record->subject_type);

        return $record->subject_id !== null ? "{$label} #{$record->subject_id}" : $label;
    }

    private static function formatProperties(Activity $record): HtmlString
    {
        $raw = $record->properties?->toArray() ?? [];
        $filtered = self::redactProperties($raw);

        if ($filtered === []) {
            return new HtmlString('<p class="text-sm text-gray-500">Brak dodatkowych danych.</p>');
        }

        $json = json_encode($filtered, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return new HtmlString(
            '<div class="overflow-x-auto"><pre class="rounded-lg bg-gray-100 p-3 text-xs whitespace-pre-wrap dark:bg-gray-900">'
            .e($json === false ? '{}' : $json)
            .'</pre></div>',
        );
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private static function redactProperties(array $data): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $lower = strtolower($key);
                if (str_contains($lower, 'password') || str_contains($lower, 'token') || str_contains($lower, 'secret')) {
                    continue;
                }
            }

            $result[$key] = is_array($value) ? self::redactProperties($value) : $value;
        }

        return $result;
    }
}
