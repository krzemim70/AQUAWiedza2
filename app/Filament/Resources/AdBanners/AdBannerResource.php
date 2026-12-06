<?php

namespace App\Filament\Resources\AdBanners;

use App\Domain\Campaigns\Actions\SaveAdBanner;
use App\Domain\Campaigns\Data\AdBannerData;
use App\Domain\Campaigns\Models\AdBanner;
use App\Domain\Campaigns\Models\AdSlot;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Filament\Resources\AdBanners\Pages\CreateAdBanner;
use App\Filament\Resources\AdBanners\Pages\EditAdBanner;
use App\Filament\Resources\AdBanners\Pages\ListAdBanners;
use App\Models\User;
use BackedEnum;
use DateTimeInterface;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/** Zarządzanie banerami reklamowymi (`/admin/banery-reklamowe`). */
class AdBannerResource extends Resource
{
    protected static ?string $model = AdBanner::class;

    protected static ?string $slug = 'banery-reklamowe';

    protected static ?string $modelLabel = 'baner reklamowy';

    protected static ?string $pluralModelLabel = 'Banery reklamowe';

    protected static ?string $navigationLabel = 'Banery reklamowe';

    protected static string|UnitEnum|null $navigationGroup = 'Konta i sklepy';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPhoto;

    protected static ?int $navigationSort = 8;

    protected static ?string $recordTitleAttribute = 'title';

    public static function canViewAny(): bool
    {
        $user = self::actor();

        return $user !== null && Gate::forUser($user)->allows('viewAny', AdBanner::class);
    }

    public static function canCreate(): bool
    {
        $user = self::actor();

        return $user !== null && Gate::forUser($user)->allows('create', AdBanner::class);
    }

    public static function canEdit(Model $record): bool
    {
        $user = self::actor();

        return $user !== null && Gate::forUser($user)->allows('update', $record);
    }

    public static function canDelete(Model $record): bool
    {
        $user = self::actor();

        return $user !== null && Gate::forUser($user)->allows('delete', $record);
    }

    /** @return Builder<AdBanner> */
    public static function getEloquentQuery(): Builder
    {
        return AdBanner::query()->with(['slot', 'creator']);
    }

    public static function form(Schema $schema): Schema
    {
        $maxMb = self::maxUploadMb();

        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 3])
                ->columnSpanFull()
                ->schema([
                    Section::make('Treść i emisja banera')
                        ->columnSpan(['default' => 1, 'lg' => 2])
                        ->columns(2)
                        ->schema([
                            Select::make('slot_id')
                                ->label('Slot reklamowy')
                                ->options(fn (): array => AdSlot::query()->orderBy('name')->pluck('name', 'id')->all())
                                ->required(),

                            TextInput::make('title')
                                ->label('Tytuł (wewnętrzny)')
                                ->required()
                                ->maxLength(160),

                            FileUpload::make('image_path')
                                ->label('Obraz banera')
                                ->disk('public')
                                ->directory('ads/banners')
                                ->visibility('public')
                                ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                                ->maxSize($maxMb * 1024)
                                ->required()
                                ->helperText("JPG, PNG lub WebP, maks. {$maxMb} MB. Wymiary zostaną odczytane automatycznie z wgranego pliku, jeśli pola poniżej pozostaną puste.")
                                ->columnSpanFull(),

                            TextInput::make('image_width')
                                ->label('Szerokość obrazu (px)')
                                ->numeric()
                                ->integer()
                                ->minValue(1)
                                ->maxValue(10000)
                                ->helperText('Opcjonalnie: odczytywana automatycznie z pliku.'),

                            TextInput::make('image_height')
                                ->label('Wysokość obrazu (px)')
                                ->numeric()
                                ->integer()
                                ->minValue(1)
                                ->maxValue(10000)
                                ->helperText('Opcjonalnie: odczytywana automatycznie z pliku.'),

                            TextInput::make('alt_text')
                                ->label('Tekst alternatywny (alt)')
                                ->required()
                                ->maxLength(255)
                                ->helperText('Wymagany dla dostępności. Opisz zwięźle treść banera.')
                                ->columnSpanFull(),

                            TextInput::make('target_url')
                                ->label('Adres docelowy (URL)')
                                ->required()
                                ->maxLength(512)
                                ->placeholder('https://... lub /promocje')
                                ->columnSpanFull(),

                            DateTimePicker::make('starts_at')
                                ->label('Początek emisji')
                                ->required()
                                ->timezone((string) config('app.display_timezone')),

                            DateTimePicker::make('ends_at')
                                ->label('Koniec emisji')
                                ->required()
                                ->after('starts_at')
                                ->timezone((string) config('app.display_timezone')),

                            TextInput::make('priority')
                                ->label('Priorytet')
                                ->numeric()
                                ->integer()
                                ->default(0)
                                ->minValue(-1000)
                                ->maxValue(10000)
                                ->required()
                                ->helperText('Wyższa liczba ma pierwszeństwo. Przy remisie wygrywa nowszy baner.'),

                            Select::make('area_filter')
                                ->label('Obszar katalogu (opcjonalnie)')
                                ->placeholder('Wszystkie obszary')
                                ->options(self::areaOptions())
                                ->nullable(),

                            TextInput::make('city_key')
                                ->label('Miasto (opcjonalnie)')
                                ->maxLength(120)
                                ->placeholder('Wszystkie miasta')
                                ->helperText('Puste pole oznacza wszystkie miasta. Polskie znaki i wielkość liter są normalizowane automatycznie.'),

                            Toggle::make('active')
                                ->label('Baner aktywny')
                                ->default(true),
                        ]),

                    Section::make('Metadane')
                        ->columnSpan(['default' => 1, 'lg' => 1])
                        ->schema([
                            TextEntry::make('creator_name')
                                ->label('Utworzył')
                                ->state(fn (?AdBanner $record): string => $record->creator->name ?? 'brak danych')
                                ->visible(fn (?AdBanner $record): bool => $record !== null),

                            TextEntry::make('created_at_display')
                                ->label('Utworzono')
                                ->state(fn (?AdBanner $record): string => $record !== null
                                    ? $record->created_at->timezone((string) config('app.display_timezone'))->format('d.m.Y H:i')
                                    : 'Powstanie po zapisaniu'),

                            TextEntry::make('updated_at_display')
                                ->label('Ostatnia zmiana')
                                ->state(fn (?AdBanner $record): string => $record !== null
                                    ? $record->updated_at->timezone((string) config('app.display_timezone'))->format('d.m.Y H:i')
                                    : 'brak danych')
                                ->visible(fn (?AdBanner $record): bool => $record !== null),
                        ]),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('priority', 'desc')
            ->columns([
                ImageColumn::make('image_path')
                    ->label('Podgląd')
                    ->disk('public')
                    ->imageSize(64)
                    ->extraImgAttributes(['loading' => 'lazy']),
                TextColumn::make('title')
                    ->label('Tytuł')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('slot.name')
                    ->label('Slot')
                    ->sortable(),
                TextColumn::make('priority')
                    ->label('Priorytet')
                    ->sortable(),
                TextColumn::make('window')
                    ->label('Okres emisji')
                    ->state(fn (AdBanner $record): string => self::formatWindow($record)),
                TextColumn::make('area_filter')
                    ->label('Obszar')
                    ->formatStateUsing(fn (?string $state): ?string => $state !== null ? (Area::tryFrom($state)?->label() ?? $state) : null)
                    ->placeholder('Wszystkie')
                    ->toggleable(),
                TextColumn::make('city_key')
                    ->label('Miasto')
                    ->placeholder('Wszystkie')
                    ->toggleable(),
                TextColumn::make('active')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Aktywny' : 'Wyłączony')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
            ])
            ->filters([
                SelectFilter::make('slot_id')
                    ->label('Slot')
                    ->options(fn (): array => AdSlot::query()->orderBy('name')->pluck('name', 'id')->all()),
                SelectFilter::make('area_filter')
                    ->label('Obszar')
                    ->options(self::areaOptions()),
                TernaryFilter::make('active')
                    ->label('Status')
                    ->placeholder('Wszystkie')
                    ->trueLabel('Aktywne')
                    ->falseLabel('Wyłączone'),
            ])
            ->recordActions([
                EditAction::make()->label('Edytuj'),
            ]);
    }

    /** @param array<string, mixed> $data */
    public static function saveFromForm(array $data, ?AdBanner $existing = null): AdBanner
    {
        $actor = self::actor();
        if ($actor === null) {
            throw new AuthorizationException('Brak uprawnień administratora.');
        }

        $tz = (string) config('app.timezone');
        $startsAt = $data['starts_at'] instanceof DateTimeInterface
            ? Carbon::instance($data['starts_at'])->setTimezone($tz)
            : Carbon::parse((string) ($data['starts_at'] ?? ''), $tz);
        $endsAt = $data['ends_at'] instanceof DateTimeInterface
            ? Carbon::instance($data['ends_at'])->setTimezone($tz)
            : Carbon::parse((string) ($data['ends_at'] ?? ''), $tz);

        $rawImagePath = $data['image_path'] ?? null;
        if (is_array($rawImagePath)) {
            $firstPath = reset($rawImagePath);
            $imagePath = is_string($firstPath) ? $firstPath : '';
        } else {
            $imagePath = is_string($rawImagePath) ? $rawImagePath : '';
        }

        $rawWidth = $data['image_width'] ?? null;
        $imageWidth = ($rawWidth !== null && $rawWidth !== '') ? (int) $rawWidth : null;
        $rawHeight = $data['image_height'] ?? null;
        $imageHeight = ($rawHeight !== null && $rawHeight !== '') ? (int) $rawHeight : null;

        try {
            return app(SaveAdBanner::class)->handle(
                $actor,
                new AdBannerData(
                    slotId: (int) ($data['slot_id'] ?? 0),
                    title: is_string($data['title'] ?? null) ? $data['title'] : '',
                    imagePath: $imagePath,
                    imageWidth: $imageWidth,
                    imageHeight: $imageHeight,
                    altText: is_string($data['alt_text'] ?? null) ? $data['alt_text'] : '',
                    targetUrl: is_string($data['target_url'] ?? null) ? $data['target_url'] : '',
                    startsAt: $startsAt,
                    endsAt: $endsAt,
                    priority: (int) ($data['priority'] ?? 0),
                    areaFilter: is_string($data['area_filter'] ?? null) ? $data['area_filter'] : null,
                    city: is_string($data['city_key'] ?? null) ? $data['city_key'] : null,
                    active: (bool) ($data['active'] ?? true),
                ),
                $existing,
            );
        } catch (ValidationException $e) {
            Notification::make()
                ->danger()
                ->title('Nie udało się zapisać banera reklamowego')
                ->body(collect($e->errors())->flatten()->unique()->implode(' '))
                ->send();

            $prefixed = [];
            foreach ($e->errors() as $key => $messages) {
                $prefixed['data.'.$key] = $messages;
            }

            throw ValidationException::withMessages($prefixed);
        }
    }

    public static function formatWindow(AdBanner $banner): string
    {
        $tz = (string) config('app.display_timezone');

        return $banner->starts_at->timezone($tz)->format('d.m.Y H:i')
            .' do '
            .$banner->ends_at->timezone($tz)->format('d.m.Y H:i');
    }

    /** @return array<string, string> */
    public static function areaOptions(): array
    {
        $options = [];
        foreach (Area::cases() as $area) {
            $options[$area->value] = $area->label();
        }

        return $options;
    }

    public static function actor(): ?User
    {
        $user = Filament::auth()->user() ?? auth()->user();

        return $user instanceof User ? $user : null;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAdBanners::route('/'),
            'create' => CreateAdBanner::route('/create'),
            'edit' => EditAdBanner::route('/{record}/edit'),
        ];
    }

    private static function maxUploadMb(): int
    {
        $raw = app(Settings::class)->get(SettingKey::SpeciesPhotoMaxMb);

        return is_numeric($raw) ? max(1, (int) $raw) : 12;
    }
}
