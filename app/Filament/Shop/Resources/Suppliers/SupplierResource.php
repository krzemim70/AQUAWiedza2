<?php

namespace App\Filament\Shop\Resources\Suppliers;

use App\Domain\Shops\Actions\SaveSupplier;
use App\Domain\Shops\Data\SupplierData;
use App\Domain\Shops\Models\Supplier;
use App\Filament\Shop\Resources\Suppliers\Pages\ListSuppliers;
use App\Filament\Shop\Support;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/** Kartoteka dostawców (hurtowni i hodowców) w module Sklep i Magazyn. */
class SupplierResource extends Resource
{
    protected static ?string $model = Supplier::class;

    protected static ?string $slug = 'dostawcy';

    protected static ?string $modelLabel = 'dostawca';

    protected static ?string $pluralModelLabel = 'Dostawcy';

    protected static string|UnitEnum|null $navigationGroup = 'Magazyn';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static ?int $navigationSort = 4;

    protected static ?string $recordTitleAttribute = 'name';

    public static function canViewAny(): bool
    {
        return Support::canReadBackoffice();
    }

    public static function canView(Model $record): bool
    {
        return $record instanceof Supplier
            && $record->shop_id === Filament::getTenant()?->getKey()
            && Support::canReadBackoffice();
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

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->modifyQueryUsing(fn ($query) => $query->withCount('deliveries'))
            ->columns([
                TextColumn::make('name')
                    ->label('Nazwa')
                    ->searchable()
                    ->sortable()
                    ->wrap(),
                TextColumn::make('nip')
                    ->label('NIP')
                    ->placeholder('brak danych')
                    ->searchable(),
                TextColumn::make('default_payment_days')
                    ->label('Termin (dni)')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('active')
                    ->label('Aktywny')
                    ->boolean(),
                TextColumn::make('email')
                    ->label('E-mail')
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('phone')
                    ->label('Telefon')
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('deliveries_count')
                    ->label('Dostawy PZ')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('edit')
                        ->label('Edytuj')
                        ->icon(Heroicon::OutlinedPencilSquare)
                        ->visible(fn (): bool => Support::canWriteBackoffice())
                        ->fillForm(fn (Supplier $r): array => [
                            'name' => $r->name,
                            'nip' => $r->nip,
                            'email' => $r->email,
                            'phone' => $r->phone,
                            'default_payment_days' => $r->default_payment_days,
                            'active' => $r->active,
                        ])
                        ->schema(self::fields())
                        ->action(fn (Supplier $record, array $data, Action $action) => Support::run(
                            $action,
                            fn () => app(SaveSupplier::class)->handle(
                                Support::user(),
                                Support::shop(),
                                self::data($data),
                                $record,
                            ),
                        ))
                        ->successNotificationTitle('Zapisano dane dostawcy'),
                ])->label('Akcje'),
            ]);
    }

    /** @return list<mixed> */
    public static function fields(): array
    {
        return [
            TextInput::make('name')
                ->label('Nazwa dostawcy / hodowcy')
                ->required()
                ->maxLength(255),
            TextInput::make('nip')
                ->label('NIP (10 cyfr, opcjonalnie)')
                ->maxLength(16),
            TextInput::make('email')
                ->label('E-mail')
                ->email()
                ->maxLength(255),
            TextInput::make('phone')
                ->label('Telefon')
                ->maxLength(40),
            TextInput::make('default_payment_days')
                ->label('Domyślny termin płatności (dni)')
                ->numeric()
                ->integer()
                ->minValue(0)
                ->maxValue(365)
                ->default(14)
                ->required(),
            Toggle::make('active')
                ->label('Aktywny')
                ->default(true),
        ];
    }

    /** @param array<string, mixed> $data */
    public static function data(array $data): SupplierData
    {
        return new SupplierData(
            name: (string) $data['name'],
            nip: isset($data['nip']) && $data['nip'] !== '' ? (string) $data['nip'] : null,
            email: isset($data['email']) && $data['email'] !== '' ? (string) $data['email'] : null,
            phone: isset($data['phone']) && $data['phone'] !== '' ? (string) $data['phone'] : null,
            defaultPaymentDays: (int) ($data['default_payment_days'] ?? 14),
            active: (bool) ($data['active'] ?? true),
        );
    }

    public static function getPages(): array
    {
        return ['index' => ListSuppliers::route('/')];
    }
}
