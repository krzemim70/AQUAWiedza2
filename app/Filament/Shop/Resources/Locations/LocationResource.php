<?php

namespace App\Filament\Shop\Resources\Locations;

use App\Domain\Shops\Access;
use App\Domain\Shops\Actions\SaveLocation;
use App\Domain\Shops\Data\LocationData;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Shop;
use App\Filament\Shop\Resources\Locations\Pages\ListLocations;
use App\Filament\Shop\Support;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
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

    protected static string|Htmlable|null $navigationBadgeTooltip = 'Placówki bez podanego miasta';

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

        $count = Location::query()
            ->where('shop_id', $shop->id)
            ->where(fn (Builder $q) => $q->whereNull('city')->orWhereRaw("TRIM(city) = ''"))
            ->count();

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
                TextColumn::make('address')
                    ->label('Adres')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('phone')
                    ->label('Telefon')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('opening_hours')
                    ->label('Godziny otwarcia')
                    ->placeholder('—')
                    ->wrap()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('edit')
                        ->label('Edytuj')
                        ->icon(Heroicon::OutlinedPencilSquare)
                        ->fillForm(fn (Location $r): array => $r->only(['name', 'address', 'city', 'phone', 'opening_hours', 'active']))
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
            TextInput::make('address')->label('Adres odbioru')->required()->maxLength(255),
            TextInput::make('city')->label('Miasto')->required()->maxLength(120),
            TextInput::make('phone')->label('Telefon')->maxLength(32),
            Textarea::make('opening_hours')->label('Godziny otwarcia'),
            Toggle::make('active')->label('Czynna')->default(true),
        ];
    }

    /** @param array<string, mixed> $data */
    public static function data(array $data): LocationData
    {
        return new LocationData($data['name'], $data['address'], $data['city'], $data['phone'] ?? null, $data['opening_hours'] ?? null, (bool) ($data['active'] ?? false));
    }

    public static function getPages(): array
    {
        return ['index' => ListLocations::route('/')];
    }
}
