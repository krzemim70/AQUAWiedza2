<?php

namespace App\Filament\Shop\Resources\ServiceOffers;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Services\Actions\PublishServiceOffer;
use App\Domain\Shops\Services\Actions\SaveServiceOffer;
use App\Domain\Shops\Services\Actions\WithdrawServiceOffer;
use App\Domain\Shops\Services\Data\ServiceOfferData;
use App\Domain\Shops\Services\Data\ServiceOfferPhotoData;
use App\Domain\Shops\Services\Models\ServiceCategory;
use App\Domain\Shops\Services\Models\ServiceMode;
use App\Domain\Shops\Services\Models\ServiceOffer;
use App\Domain\Shops\Services\Models\ServiceOfferState;
use App\Domain\Shops\Services\Models\ServicePriceUnit;
use App\Filament\Shop\Resources\ServiceOffers\Pages\CreateServiceOffer;
use App\Filament\Shop\Resources\ServiceOffers\Pages\EditServiceOffer;
use App\Filament\Shop\Resources\ServiceOffers\Pages\ListServiceOffers;
use App\Filament\Shop\Support;
use App\Filament\StatusBadges;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/** Zarządzanie ofertami usług firmy w panelu sklepu (`/panel-sklepu/{shop}/oferty-uslug`). */
class ServiceOfferResource extends Resource
{
    protected static ?string $model = ServiceOffer::class;

    protected static ?string $slug = 'oferty-uslug';

    protected static ?string $modelLabel = 'oferta usługi';

    protected static ?string $pluralModelLabel = 'Oferty usług';

    protected static ?string $navigationLabel = 'Oferty usług';

    protected static string|UnitEnum|null $navigationGroup = 'Sprzedaż';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWrenchScrewdriver;

    protected static ?int $navigationSort = 4;

    protected static ?string $recordTitleAttribute = 'title';

    protected static string|Htmlable|null $navigationBadgeTooltip = 'Opublikowane oferty usług';

    public static function getViewAnyAuthorizationResponse(): Response
    {
        $user = Filament::auth()->user();
        $shop = Filament::getTenant();
        if (! $user instanceof User || ! $shop instanceof Shop) {
            return Response::deny('Brak dostępu do ofert usług.');
        }

        return Gate::forUser($user)->inspect('viewAny', [ServiceOffer::class, $shop]);
    }

    public static function getCreateAuthorizationResponse(): Response
    {
        $user = Filament::auth()->user();
        $shop = Filament::getTenant();
        if (! $user instanceof User || ! $shop instanceof Shop) {
            return Response::deny('Brak dostępu do tworzenia ofert usług.');
        }

        return Gate::forUser($user)->inspect('create', [ServiceOffer::class, $shop]);
    }

    public static function getEditAuthorizationResponse(Model $record): Response
    {
        $user = Filament::auth()->user();
        $shop = Filament::getTenant();
        if (! $user instanceof User || ! $shop instanceof Shop || ! $record instanceof ServiceOffer || $record->shop_id !== $shop->id) {
            return Response::deny('Brak dostępu do tej oferty usługi.');
        }

        return Gate::forUser($user)->inspect('update', $record);
    }

    public static function canViewAny(): bool
    {
        return static::getViewAnyAuthorizationResponse()->allowed();
    }

    public static function canCreate(): bool
    {
        return static::getCreateAuthorizationResponse()->allowed();
    }

    public static function canEdit(Model $record): bool
    {
        return static::getEditAuthorizationResponse($record)->allowed();
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        if (! Support::supportsServices()) {
            return null;
        }

        $shop = Filament::getTenant();
        if (! $shop instanceof Shop) {
            return null;
        }

        $count = ServiceOffer::query()
            ->where('shop_id', $shop->id)
            ->where('state', ServiceOfferState::Published->value)
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    /** @return string|array<string>|null */
    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'gray';
    }

    public static function form(Schema $schema): Schema
    {
        /** @var array<string, mixed> $config */
        $config = app(Settings::class)->get(SettingKey::ServiceOffers);
        $minPrice = max(1, (int) ($config['min_price_grosze'] ?? 100));
        $maxPrice = max($minPrice, (int) ($config['max_price_grosze'] ?? 10000000));
        $maxRadiusKm = max(1, (int) ($config['max_radius_km'] ?? 150));
        $maxPhotos = max(1, (int) ($config['max_photos'] ?? 6));
        $photoMaxMb = max(1, (int) ($config['photo_max_mb'] ?? 5));

        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 3])
                ->columnSpanFull()
                ->schema([
                    Grid::make(1)
                        ->columnSpan(['default' => 1, 'lg' => 2])
                        ->schema([
                            Section::make('Podstawowe informacje')
                                ->columns(2)
                                ->schema([
                                    TextInput::make('title')
                                        ->label('Tytuł usługi')
                                        ->required()
                                        ->minLength(3)
                                        ->maxLength(160)
                                        ->columnSpanFull(),

                                    Select::make('category_id')
                                        ->label('Kategoria usługi')
                                        ->options(fn (?ServiceOffer $record): array => self::categoryOptions($record))
                                        ->searchable()
                                        ->required(),

                                    Select::make('location_id')
                                        ->label('Lokalizacja / baza')
                                        ->options(fn (): array => Support::shop()->locations()->where('active', true)->orderBy('name')->pluck('name', 'id')->all())
                                        ->required(),

                                    TextInput::make('lead_time_label')
                                        ->label('Czas realizacji (opcjonalnie)')
                                        ->maxLength(80)
                                        ->placeholder('np. 2-5 dni roboczych')
                                        ->columnSpanFull(),

                                    Textarea::make('description')
                                        ->label('Opis usługi')
                                        ->rows(6)
                                        ->required()
                                        ->minLength(10)
                                        ->maxLength(10000)
                                        ->helperText('Opisz zakres prac, wymagania wstępne i sposób realizacji.')
                                        ->columnSpanFull(),
                                ]),

                            Section::make('Cennik')
                                ->columns(3)
                                ->schema([
                                    TextInput::make('price_from')
                                        ->label('Cena od (zł)')
                                        ->numeric()
                                        ->minValue($minPrice / 100)
                                        ->maxValue($maxPrice / 100)
                                        ->step(0.01)
                                        ->required(),

                                    TextInput::make('price_to')
                                        ->label('Cena do (zł, opcjonalnie)')
                                        ->numeric()
                                        ->minValue($minPrice / 100)
                                        ->maxValue($maxPrice / 100)
                                        ->step(0.01)
                                        ->helperText('Pozostaw puste dla ceny „od”.'),

                                    Select::make('price_unit')
                                        ->label('Jednostka')
                                        ->options(ServicePriceUnit::options())
                                        ->default(ServicePriceUnit::Service->value)
                                        ->required(),
                                ]),

                            Section::make('Tryb realizacji i dojazd')
                                ->columns(3)
                                ->schema([
                                    Select::make('service_mode')
                                        ->label('Tryb realizacji')
                                        ->options(ServiceMode::options())
                                        ->default(ServiceMode::Stationary->value)
                                        ->required()
                                        ->live(),

                                    TextInput::make('service_radius_km')
                                        ->label('Promień dojazdu (km)')
                                        ->numeric()
                                        ->integer()
                                        ->minValue(1)
                                        ->maxValue($maxRadiusKm)
                                        ->placeholder('np. 30')
                                        ->helperText("Maksymalnie {$maxRadiusKm} km od bazy.")
                                        ->visible(fn (Get $get): bool => self::modeIncludesOnsite($get('service_mode')))
                                        ->required(fn (Get $get): bool => self::modeIncludesOnsite($get('service_mode'))),

                                    TextInput::make('travel_fee')
                                        ->label('Opłata za dojazd (zł)')
                                        ->numeric()
                                        ->minValue(0)
                                        ->step(0.01)
                                        ->placeholder('Wycena indywidualna')
                                        ->helperText('0 zł oznacza dojazd w cenie; puste pole to wycena indywidualna.')
                                        ->visible(fn (Get $get): bool => self::modeIncludesOnsite($get('service_mode'))),
                                ]),

                            Section::make('Zdjęcia realizacji')
                                ->description("Maksymalnie {$maxPhotos} zdjęć (JPG, PNG lub WebP, do {$photoMaxMb} MB każde). Zdjęcia podlegają ustawieniu weryfikacji zdjęć firmowych.")
                                ->schema([
                                    Repeater::make('photos')
                                        ->hiddenLabel()
                                        ->maxItems($maxPhotos)
                                        ->reorderable()
                                        ->defaultItems(0)
                                        ->addActionLabel('Dodaj zdjęcie')
                                        ->schema([
                                            Hidden::make('id'),
                                            FileUpload::make('path')
                                                ->label('Plik zdjęcia')
                                                ->disk('public')
                                                ->directory('photos/services')
                                                ->visibility('public')
                                                ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                                                ->maxSize($photoMaxMb * 1024)
                                                ->required(),
                                            TextInput::make('alt_text')
                                                ->label('Tekst alternatywny (alt)')
                                                ->maxLength(255)
                                                ->placeholder('Krótki opis zdjęcia dla dostępności'),
                                        ])
                                        ->columns(2),
                                ]),
                        ]),

                    Section::make('Status i moderacja')
                        ->columnSpan(['default' => 1, 'lg' => 1])
                        ->schema([
                            TextEntry::make('state_badge')
                                ->label('Status')
                                ->badge()
                                ->state(fn (?ServiceOffer $record): string => $record !== null ? $record->state->label() : 'Nowy szkic')
                                ->color(fn (?ServiceOffer $record): string => $record !== null ? StatusBadges::color($record->state) : 'gray')
                                ->icon(fn (?ServiceOffer $record): ?Heroicon => $record !== null ? StatusBadges::icon($record->state) : Heroicon::OutlinedPencilSquare),

                            TextEntry::make('moderation_reason')
                                ->label('Powód odrzucenia')
                                ->placeholder('brak danych')
                                ->visible(fn (?ServiceOffer $record): bool => $record !== null && filled($record->moderation_reason)),

                            TextEntry::make('published_at_display')
                                ->label('Opublikowano')
                                ->state(fn (?ServiceOffer $record): string => $record?->published_at !== null
                                    ? $record->published_at->timezone((string) config('app.display_timezone'))->format('d.m.Y H:i')
                                    : 'brak danych'),

                            TextEntry::make('version_display')
                                ->label('Wersja')
                                ->state(fn (?ServiceOffer $record): string => $record !== null ? (string) $record->version : '1'),
                        ]),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['category.parent', 'location'])->withCount('photos'))
            ->columns([
                TextColumn::make('title')
                    ->label('Usługa')
                    ->searchable()
                    ->wrap()
                    ->description(fn (ServiceOffer $r): ?string => $r->state === ServiceOfferState::Rejected && filled($r->moderation_reason)
                        ? 'Odrzucona: '.$r->moderation_reason
                        : null),
                TextColumn::make('category_label')
                    ->label('Kategoria')
                    ->getStateUsing(fn (ServiceOffer $r): string => $r->category->displayName())
                    ->wrap(),
                TextColumn::make('price_from_grosze')
                    ->label('Cena')
                    ->getStateUsing(fn (ServiceOffer $r): string => self::formatPrice($r))
                    ->sortable(),
                TextColumn::make('service_mode')
                    ->label('Tryb i zasięg')
                    ->getStateUsing(fn (ServiceOffer $r): string => self::formatMode($r)),
                TextColumn::make('state')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (ServiceOfferState $state): string => $state->label())
                    ->color(fn (ServiceOfferState $state): string => StatusBadges::color($state))
                    ->icon(fn (ServiceOfferState $state): ?Heroicon => StatusBadges::icon($state)),
                TextColumn::make('location.name')
                    ->label('Lokalizacja')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('lead_time_label')
                    ->label('Czas realizacji')
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('photos_count')
                    ->label('Zdjęcia')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('state')
                    ->label('Status')
                    ->options(ServiceOfferState::options()),
                SelectFilter::make('category_id')
                    ->label('Kategoria')
                    ->options(fn (): array => self::categoryOptions(null)),
                SelectFilter::make('service_mode')
                    ->label('Tryb realizacji')
                    ->options(ServiceMode::options()),
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make()->label('Edytuj'),
                    Action::make('publish')
                        ->label('Opublikuj')
                        ->icon(Heroicon::OutlinedCheckCircle)
                        ->color('success')
                        ->visible(fn (ServiceOffer $r): bool => ! in_array($r->state, [ServiceOfferState::Published, ServiceOfferState::PendingModeration], true))
                        ->requiresConfirmation()
                        ->action(fn (ServiceOffer $record, Action $action) => Support::run(
                            $action,
                            fn () => app(PublishServiceOffer::class)->handle(Support::user(), $record),
                        ))
                        ->successNotificationTitle('Zaktualizowano status publikacji oferty usługi'),
                    Action::make('withdraw')
                        ->label('Wycofaj')
                        ->icon(Heroicon::OutlinedNoSymbol)
                        ->color('danger')
                        ->visible(fn (ServiceOffer $r): bool => in_array($r->state, [ServiceOfferState::Published, ServiceOfferState::PendingModeration], true))
                        ->requiresConfirmation()
                        ->action(fn (ServiceOffer $record, Action $action) => Support::run(
                            $action,
                            fn () => app(WithdrawServiceOffer::class)->handle(Support::user(), $record),
                        ))
                        ->successNotificationTitle('Wycofano ofertę usługi'),
                ])->label('Akcje'),
            ]);
    }

    /** @param array<string, mixed> $data */
    public static function saveFromForm(array $data, ?ServiceOffer $existing = null): ServiceOffer
    {
        $rawUnit = $data['price_unit'] ?? null;
        $priceUnit = $rawUnit instanceof ServicePriceUnit
            ? $rawUnit
            : (is_string($rawUnit) ? (ServicePriceUnit::tryFrom($rawUnit) ?? ServicePriceUnit::Service) : ServicePriceUnit::Service);

        $rawMode = $data['service_mode'] ?? null;
        $serviceMode = $rawMode instanceof ServiceMode
            ? $rawMode
            : (is_string($rawMode) ? (ServiceMode::tryFrom($rawMode) ?? ServiceMode::Stationary) : ServiceMode::Stationary);

        $photos = [];
        $rawPhotos = is_array($data['photos'] ?? null) ? $data['photos'] : [];
        foreach (array_values($rawPhotos) as $index => $item) {
            if (! is_array($item)) {
                continue;
            }
            $rawPath = $item['path'] ?? null;
            if (is_array($rawPath)) {
                $first = reset($rawPath);
                $path = is_string($first) ? $first : '';
            } else {
                $path = is_string($rawPath) ? $rawPath : '';
            }
            if (trim($path) === '') {
                continue;
            }
            $photos[] = new ServiceOfferPhotoData(
                path: $path,
                altText: is_string($item['alt_text'] ?? null) ? $item['alt_text'] : null,
                sortOrder: $index,
                id: filled($item['id'] ?? null) ? (int) $item['id'] : null,
            );
        }

        try {
            return app(SaveServiceOffer::class)->handle(
                Support::user(),
                Support::shop(),
                new ServiceOfferData(
                    locationId: (int) ($data['location_id'] ?? 0),
                    categoryId: (int) ($data['category_id'] ?? 0),
                    title: is_string($data['title'] ?? null) ? $data['title'] : '',
                    description: is_string($data['description'] ?? null) ? $data['description'] : '',
                    priceFromGrosze: self::moneyToGrosze($data['price_from'] ?? null) ?? 0,
                    priceToGrosze: self::moneyToGrosze($data['price_to'] ?? null),
                    priceUnit: $priceUnit,
                    serviceMode: $serviceMode,
                    serviceRadiusKm: filled($data['service_radius_km'] ?? null) ? (int) $data['service_radius_km'] : null,
                    travelFeeGrosze: self::moneyToGrosze($data['travel_fee'] ?? null),
                    leadTimeLabel: is_string($data['lead_time_label'] ?? null) ? $data['lead_time_label'] : null,
                    photos: $photos,
                ),
                $existing,
            );
        } catch (ValidationException $e) {
            Notification::make()
                ->danger()
                ->title('Nie udało się zapisać oferty usługi')
                ->body(collect($e->errors())->flatten()->unique()->implode(' '))
                ->send();

            $prefixed = [];
            foreach ($e->errors() as $key => $messages) {
                $mappedKey = match ($key) {
                    'price_from_grosze' => 'price_from',
                    'price_to_grosze' => 'price_to',
                    'travel_fee_grosze' => 'travel_fee',
                    default => $key,
                };
                $prefixed['data.'.$mappedKey] = $messages;
            }

            throw ValidationException::withMessages($prefixed);
        }
    }

    public static function formatPrice(ServiceOffer $offer): string
    {
        $from = Support::money($offer->price_from_grosze);
        $unit = $offer->price_unit->unitSuffix();
        if ($offer->price_to_grosze !== null && $offer->price_to_grosze > $offer->price_from_grosze) {
            return $from.' do '.Support::money($offer->price_to_grosze).' / '.$unit;
        }

        return 'od '.$from.' / '.$unit;
    }

    public static function formatMode(ServiceOffer $offer): string
    {
        if (! $offer->service_mode->includesOnsite()) {
            return $offer->service_mode->label();
        }

        $radius = $offer->service_radius_km !== null ? "do {$offer->service_radius_km} km" : 'brak danych';
        $fee = match (true) {
            $offer->travel_fee_grosze === null => 'dojazd: wycena indywidualna',
            $offer->travel_fee_grosze === 0 => 'dojazd w cenie',
            default => 'dojazd: '.Support::money($offer->travel_fee_grosze),
        };

        return $offer->service_mode->label()." ({$radius}, {$fee})";
    }

    /** @return array<int, string> */
    private static function categoryOptions(?ServiceOffer $record): array
    {
        $query = ServiceCategory::query()
            ->with('parent')
            ->where(function (Builder $q) use ($record): void {
                $q->where('active', true);
                if ($record !== null) {
                    $q->orWhereKey($record->category_id);
                }
            })
            ->orderBy('sort_order')
            ->orderBy('name');

        return $query->get()
            ->mapWithKeys(fn (ServiceCategory $category): array => [$category->id => $category->displayName()])
            ->all();
    }

    private static function modeIncludesOnsite(mixed $rawMode): bool
    {
        $mode = $rawMode instanceof ServiceMode
            ? $rawMode
            : (is_string($rawMode) ? ServiceMode::tryFrom($rawMode) : null);

        return $mode?->includesOnsite() ?? false;
    }

    private static function moneyToGrosze(mixed $value): ?int
    {
        if (! filled($value) && $value !== 0 && $value !== '0') {
            return null;
        }

        return (int) round((float) str_replace(',', '.', (string) $value) * 100);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListServiceOffers::route('/'),
            'create' => CreateServiceOffer::route('/create'),
            'edit' => EditServiceOffer::route('/{record}/edit'),
        ];
    }
}
