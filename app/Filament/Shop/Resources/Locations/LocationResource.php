<?php

namespace App\Filament\Shop\Resources\Locations;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\Actions\SaveLocation;
use App\Domain\Shops\Data\LocationData;
use App\Domain\Shops\Data\ShippingMethodData;
use App\Domain\Shops\LocationAddress;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\ShippingMethod;
use App\Domain\Shops\Models\Shop;
use App\Filament\Shop\Resources\Locations\Pages\ListLocations;
use App\Filament\Shop\Support;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class LocationResource extends Resource
{
    protected static ?string $model = Location::class;

    protected static ?string $slug = 'placowki';

    protected static ?string $modelLabel = 'placówka';

    protected static ?string $pluralModelLabel = 'Placówki';

    protected static string|UnitEnum|null $navigationGroup = 'Sklep';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected static ?int $navigationSort = 1;

    protected static string|Htmlable|null $navigationBadgeTooltip = 'Placówki wymagające uzupełnienia adresu lub współrzędnych';

    public static function canViewAny(): bool
    {
        $user = Filament::auth()->user();
        $shop = Filament::getTenant();

        return $user instanceof User
            && $shop instanceof Shop
            && app(Access::class)->isOwner($user, $shop->id);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        $user = Filament::auth()->user();
        $shop = Filament::getTenant();
        if (! $user instanceof User || ! $shop instanceof Shop || ! app(Access::class)->isOwner($user, $shop->id)) {
            return null;
        }

        $missingCityIds = Location::query()
            ->where('shop_id', $shop->id)
            ->where(fn (Builder $q) => $q->whereNull('city')->orWhereRaw("TRIM(city) = ''"))
            ->pluck('id');

        $incompletePickupIds = Offer::query()
            ->where('shop_id', $shop->id)
            ->live()
            ->whereNot(static fn ($q) => $q->eligibleForPublicListing())
            ->pluck('location_id');

        $count = $missingCityIds->merge($incompletePickupIds)->unique()->count();

        return $count > 0 ? (string) $count : null;
    }

    /** @return string|array<string>|null */
    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'danger';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('shippingMethods'))
            ->columns([
                TextColumn::make('name')
                    ->label('Nazwa')
                    ->searchable(),
                TextColumn::make('city')
                    ->label('Miasto')
                    ->placeholder('Brak')
                    ->searchable(),
                IconColumn::make('active')
                    ->label('Czynna')
                    ->boolean(),
                TextColumn::make('delivery_summary')
                    ->label('Dowóz')
                    ->getStateUsing(fn (Location $r): string => $r->offersDelivery()
                        ? "do {$r->delivery_radius_km} km"
                        : 'Brak'),
                TextColumn::make('shipping_summary')
                    ->label('Wysyłka')
                    ->getStateUsing(function (Location $r): string {
                        $active = $r->shippingMethods
                            ->filter(static fn (ShippingMethod $m): bool => $m->active)
                            ->pluck('name')
                            ->all();

                        return $active !== [] ? implode(', ', $active) : 'Brak';
                    })
                    ->wrap()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('delivery_fee_grosze')
                    ->label('Opłata za dowóz')
                    ->getStateUsing(fn (Location $r): ?string => $r->offersDelivery()
                        ? ($r->delivery_fee_grosze > 0 ? Support::money($r->delivery_fee_grosze) : 'Darmowy')
                        : null)
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('address')
                    ->label('Adres')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('postal_code')
                    ->label('Kod pocztowy')
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('phone')
                    ->label('Telefon')
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('opening_hours')
                    ->label('Godziny otwarcia')
                    ->placeholder('brak danych')
                    ->wrap()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('edit')
                        ->label('Edytuj')
                        ->icon(Heroicon::OutlinedPencilSquare)
                        ->fillForm(fn (Location $r): array => [
                            ...$r->only([
                                'name',
                                'address',
                                'postal_code',
                                'hide_street_address',
                                'city',
                                'phone',
                                'opening_hours',
                                'active',
                                'delivery_enabled',
                                'delivery_radius_km',
                            ]),
                            'coordinates' => LocationAddress::formatCoordinates($r->latitude, $r->longitude),
                            'delivery_fee' => $r->delivery_fee_grosze / 100,
                            'delivery_free_from' => $r->delivery_free_from_grosze !== null ? $r->delivery_free_from_grosze / 100 : null,
                            'shipping_methods' => $r->shippingMethods->map(static fn (ShippingMethod $m): array => [
                                'id' => $m->id,
                                'name' => $m->name,
                                'fee' => $m->fee_grosze / 100,
                                'free_from' => $m->free_from_grosze !== null ? $m->free_from_grosze / 100 : null,
                                'active' => $m->active,
                                'sort_order' => $m->sort_order,
                            ])->values()->all(),
                        ])
                        ->schema(self::fields())
                        ->action(fn (Location $record, array $data, Action $action) => Support::run($action, fn () => app(SaveLocation::class)->handle(
                            Support::user(),
                            Support::shop(),
                            self::data($data),
                            $record,
                        )))
                        ->successNotificationTitle('Zapisano placówkę'),
                ])->label('Akcje'),
            ]);
    }

    /** @return list<mixed> */
    public static function fields(): array
    {
        return [
            TextInput::make('name')->label('Nazwa')->required()->maxLength(255),
            TextInput::make('address')
                ->label('Adres odbioru (ulica i numer)')
                ->placeholder('np. ul. Floriańska 5')
                ->helperText('Dla ofert tylko do odbioru osobistego wymagany jest adres z numerem budynku.')
                ->required()
                ->maxLength(255),
            Grid::make(2)
                ->schema([
                    TextInput::make('postal_code')
                        ->label('Kod pocztowy')
                        ->placeholder('np. 31-019')
                        ->maxLength(10)
                        ->helperText('Format NN-NNN. Wymagany dla ofert tylko do odbioru osobistego.'),
                    TextInput::make('city')->label('Miasto')->required()->maxLength(120),
                ]),
            TextInput::make('coordinates')
                ->label('Współrzędne')
                ->placeholder('np. 50.0614, 19.9366')
                ->helperText('Otwórz Mapy Google, kliknij prawym przyciskiem na punkt placówki, skopiuj pierwszą pozycję ze współrzędnymi i wklej tutaj (separator: przecinek lub spacja). Wymagane dla ofert tylko do odbioru osobistego oraz dowozu lokalnego.')
                ->required(fn (Get $get): bool => (bool) $get('delivery_enabled')),
            Toggle::make('hide_street_address')
                ->label('Ukryj dokładny adres ulicy (dla firm mobilnych)')
                ->helperText('Ukrywa ulicę publicznie; pełny adres i współrzędne nadal muszą być zapisane dla odbioru osobistego.')
                ->default(false),
            TextInput::make('phone')->label('Telefon')->maxLength(32),
            Textarea::make('opening_hours')->label('Godziny otwarcia'),
            Toggle::make('active')->label('Czynna')->default(true),
            Section::make('Dowóz lokalny z placówki')
                ->description('Dowóz działa tylko wtedy, gdy podasz współrzędne powyżej, włączysz dowóz i ustalisz promień.')
                ->schema([
                    Toggle::make('delivery_enabled')
                        ->label('Placówka oferuje dowóz lokalny')
                        ->default(false)
                        ->live(),
                    Grid::make(3)
                        ->schema([
                            TextInput::make('delivery_radius_km')
                                ->label('Promień dowozu (km)')
                                ->numeric()
                                ->integer()
                                ->minValue(1)
                                ->maxValue(fn (): int => (int) (app(Settings::class)->get(SettingKey::ShopLocalDelivery)['max_radius_km'] ?? 100))
                                ->placeholder('np. 15')
                                ->helperText('Maksymalna odległość w linii prostej.')
                                ->required(fn (Get $get): bool => (bool) $get('delivery_enabled')),
                            TextInput::make('delivery_fee')
                                ->label('Opłata za dowóz (zł)')
                                ->numeric()
                                ->minValue(0)
                                ->step(0.01)
                                ->default(0)
                                ->helperText('0 zł oznacza zawsze darmowy dowóz.'),
                            TextInput::make('delivery_free_from')
                                ->label('Darmowy dowóz od (zł)')
                                ->numeric()
                                ->minValue(0.01)
                                ->step(0.01)
                                ->placeholder('np. 150.00')
                                ->helperText('Opcjonalny próg kwoty zamówienia.'),
                        ]),
                ]),
            Section::make('Wysyłka kurierska')
                ->description('Zdefiniuj metody wysyłki dla tej placówki (np. Kurier, Paczkomat). Wysyłka wymaga płatności online i jest dostępna tylko dla ofert oznaczonych jako wysyłalne.')
                ->schema([
                    Repeater::make('shipping_methods')
                        ->label('Metody wysyłki')
                        ->addActionLabel('Dodaj metodę wysyłki')
                        ->defaultItems(0)
                        ->maxItems(fn (): int => (int) (app(Settings::class)->get(SettingKey::ShopShipping)['max_methods_per_location'] ?? 10))
                        ->columns(2)
                        ->schema([
                            Hidden::make('id'),
                            TextInput::make('name')
                                ->label('Nazwa metody')
                                ->placeholder('np. Kurier, Paczkomat')
                                ->required()
                                ->maxLength(120),
                            TextInput::make('sort_order')
                                ->label('Kolejność')
                                ->numeric()
                                ->integer()
                                ->minValue(0)
                                ->maxValue(65535)
                                ->default(0)
                                ->required(),
                            TextInput::make('fee')
                                ->label('Cena wysyłki (zł)')
                                ->numeric()
                                ->minValue(0)
                                ->step(0.01)
                                ->default(0)
                                ->required()
                                ->helperText('0 zł oznacza darmową wysyłkę.'),
                            TextInput::make('free_from')
                                ->label('Darmowa wysyłka od (zł)')
                                ->numeric()
                                ->minValue(0.01)
                                ->step(0.01)
                                ->placeholder('np. 150.00')
                                ->helperText('Opcjonalny próg wartości koszyka w sklepie.'),
                            Toggle::make('active')
                                ->label('Aktywna')
                                ->default(true)
                                ->columnSpanFull(),
                        ]),
                ]),
        ];
    }

    /** @param array<string, mixed> $data */
    public static function data(array $data): LocationData
    {
        $shippingMethods = null;
        if (array_key_exists('shipping_methods', $data) && is_array($data['shipping_methods'])) {
            $shippingMethods = [];
            foreach (array_values($data['shipping_methods']) as $index => $row) {
                if (! is_array($row)) {
                    continue;
                }
                $shippingMethods[] = new ShippingMethodData(
                    name: (string) ($row['name'] ?? ''),
                    feeGrosze: self::moneyToGrosze($row['fee'] ?? null) ?? 0,
                    freeFromGrosze: self::moneyToGrosze($row['free_from'] ?? null),
                    active: (bool) ($row['active'] ?? false),
                    sortOrder: filled($row['sort_order'] ?? null) ? (int) $row['sort_order'] : $index,
                    id: filled($row['id'] ?? null) ? (int) $row['id'] : null,
                );
            }
        }

        $latitude = self::nullableFloat($data['latitude'] ?? null);
        $longitude = self::nullableFloat($data['longitude'] ?? null);
        if (array_key_exists('coordinates', $data)) {
            $parsed = LocationAddress::parseCoordinates(is_string($data['coordinates']) ? $data['coordinates'] : null);
            $latitude = $parsed['latitude'] ?? null;
            $longitude = $parsed['longitude'] ?? null;
        }

        return new LocationData(
            name: (string) $data['name'],
            address: (string) $data['address'],
            city: (string) $data['city'],
            phone: filled($data['phone'] ?? null) ? (string) $data['phone'] : null,
            openingHours: filled($data['opening_hours'] ?? null) ? (string) $data['opening_hours'] : null,
            active: (bool) ($data['active'] ?? false),
            latitude: $latitude,
            longitude: $longitude,
            deliveryEnabled: (bool) ($data['delivery_enabled'] ?? false),
            deliveryRadiusKm: filled($data['delivery_radius_km'] ?? null) ? (int) $data['delivery_radius_km'] : null,
            deliveryFeeGrosze: self::moneyToGrosze($data['delivery_fee'] ?? null) ?? 0,
            deliveryFreeFromGrosze: self::moneyToGrosze($data['delivery_free_from'] ?? null),
            shippingMethods: $shippingMethods,
            hideStreetAddress: (bool) ($data['hide_street_address'] ?? false),
            postalCode: filled($data['postal_code'] ?? null) ? (string) $data['postal_code'] : null,
        );
    }

    private static function nullableFloat(mixed $value): ?float
    {
        if (! filled($value)) {
            return null;
        }

        return (float) str_replace(',', '.', (string) $value);
    }

    private static function moneyToGrosze(mixed $value): ?int
    {
        if (! filled($value)) {
            return null;
        }

        return (int) round((float) str_replace(',', '.', (string) $value) * 100);
    }

    public static function getPages(): array
    {
        return ['index' => ListLocations::route('/')];
    }
}
