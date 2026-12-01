<?php

namespace App\Filament\Resources\Shops;

use App\Domain\Shops\Actions\GrantActivationException;
use App\Domain\Shops\Actions\ResumeShop;
use App\Domain\Shops\Actions\SuspendShop;
use App\Domain\Shops\Models\MemberRole;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopState;
use App\Filament\Resources\Shops\Pages\ListShops;
use App\Filament\Resources\Shops\Pages\ViewShop;
use App\Filament\Resources\Shops\RelationManagers\ActivationExceptionsRelationManager;
use App\Filament\Resources\Shops\RelationManagers\LocationsRelationManager;
use App\Filament\StatusBadges;
use App\Filament\Support;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/** Sklepy w pilocie: stan, odstępstwo od progu aktywacji, wstrzymanie i wznowienie. Weryfikacja firmy to „Zgłoszenia sklepów”. */
class ShopResource extends Resource
{
    protected static ?string $model = Shop::class;

    protected static ?string $slug = 'sklepy';

    protected static ?string $modelLabel = 'sklep';

    protected static ?string $pluralModelLabel = 'Sklepy';

    protected static string|UnitEnum|null $navigationGroup = 'Konta i sklepy';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'name';

    public static function canViewAny(): bool
    {
        return Gate::allows('manage-users');
    }

    public static function canView(Model $record): bool
    {
        return Gate::allows('manage-users');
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

    /** @return array<string> */
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'nip'];
    }

    /** @return array<string, string> */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        if (! $record instanceof Shop) {
            return [];
        }

        return [
            'NIP' => $record->nip,
            'Status' => $record->state->label(),
        ];
    }

    /** @return Builder<Shop> */
    public static function getEloquentQuery(): Builder
    {
        return Shop::query()
            ->with(['members' => fn ($q) => $q->where('role', MemberRole::Owner->value)->with('user')])
            ->withCount(['offers as live_offers_count' => fn ($q) => $q->live()]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('name')->label('Firma')->searchable()->sortable(),
                TextColumn::make('nip')->label('NIP')->searchable(),
                TextColumn::make('owner')->label('Właściciel')
                    ->getStateUsing(fn (Shop $r) => $r->members->first()?->user->email)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('state')->label('Status')->badge()
                    ->formatStateUsing(fn (ShopState $state): string => $state->label())
                    ->color(fn (ShopState $state): string => StatusBadges::color($state))
                    ->icon(fn (ShopState $state): ?Heroicon => StatusBadges::icon($state)),
                TextColumn::make('live_offers_count')->label('Opublikowane oferty'),
                TextColumn::make('activated_at')->label('Aktywowano')
                    ->dateTime()
                    ->timezone((string) config('app.display_timezone'))
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('state')->label('Status')->options(collect(ShopState::cases())->mapWithKeys(fn (ShopState $s) => [$s->value => $s->label()])),
            ])
            ->recordActions([
                ViewAction::make()->label('Szczegóły')->authorize('manage-users'),
                ActionGroup::make(self::shopActions())->label('Akcje'),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 3])
                ->columnSpanFull()
                ->schema([
                    Section::make('Dane sklepu')
                        ->columnSpan(['default' => 1, 'lg' => 2])
                        ->columns(['default' => 1, 'sm' => 2])
                        ->schema([
                            TextEntry::make('name')->label('Firma'),
                            TextEntry::make('nip')->label('NIP'),
                            TextEntry::make('slug')->label('Slug'),
                            TextEntry::make('owner')->label('Właściciel')
                                ->state(fn (Shop $r): string => $r->members->first()?->user->email ?? '—'),
                            TextEntry::make('address')->label('Adres')->placeholder('—'),
                            TextEntry::make('contact_email')->label('E-mail kontaktowy')->placeholder('—'),
                            TextEntry::make('contact_phone')->label('Telefon kontaktowy')->placeholder('—'),
                            TextEntry::make('live_offers_count')->label('Opublikowane oferty')
                                ->state(fn (Shop $r): int => (int) ($r->getAttribute('live_offers_count') ?? $r->offers()->live()->count())),
                        ]),
                    Section::make('Status i zgodność')
                        ->columnSpan(['default' => 1, 'lg' => 1])
                        ->schema([
                            TextEntry::make('state')->label('Status')->badge()
                                ->formatStateUsing(fn (ShopState $state): string => $state->label())
                                ->color(fn (ShopState $state): string => StatusBadges::color($state))
                                ->icon(fn (ShopState $state): ?Heroicon => StatusBadges::icon($state)),
                            TextEntry::make('activated_at')->label('Aktywowano')
                                ->dateTime()
                                ->timezone((string) config('app.display_timezone'))
                                ->placeholder('—'),
                            TextEntry::make('shop_terms_version')->label('Wersja regulaminu')->placeholder('—'),
                            TextEntry::make('shop_terms_accepted_at')->label('Akceptacja regulaminu')
                                ->dateTime()
                                ->timezone((string) config('app.display_timezone'))
                                ->placeholder('—'),
                            TextEntry::make('prohibited_species_declared_at')->label('Oświadczenie NIP/IGO')
                                ->dateTime('d.m.Y H:i')
                                ->timezone((string) config('app.display_timezone'))
                                ->placeholder('Brak'),
                            TextEntry::make('created_at')->label('Utworzono')
                                ->dateTime()
                                ->timezone((string) config('app.display_timezone')),
                        ]),
                ]),
        ]);
    }

    /** @return list<Action> */
    public static function shopActions(): array
    {
        return [
            self::decide('exception', 'Odstępstwo od progu', fn (Shop $r) => in_array($r->state, [ShopState::Preparation, ShopState::Active, ShopState::Suspended], true), [
                DateTimePicker::make('from')->label('Od')->required()->default(now())->timezone((string) config('app.display_timezone')),
                DateTimePicker::make('to')->label('Do')->required()->after('from')->timezone((string) config('app.display_timezone')),
            ], fn (Shop $r, array $d) => app(GrantActivationException::class)->handle(Support::user(), $r, Carbon::parse($d['from']), Carbon::parse($d['to']), $d['reason']))
                ->icon(Heroicon::OutlinedShieldCheck),
            self::decide('suspend', 'Wstrzymaj', fn (Shop $r) => in_array($r->state, [ShopState::Preparation, ShopState::Active], true), [],
                fn (Shop $r, array $d) => app(SuspendShop::class)->handle(Support::user(), $r, $d['reason']))
                ->color('danger')
                ->icon(Heroicon::OutlinedPauseCircle),
            self::decide('resume', 'Wznów', fn (Shop $r) => $r->state === ShopState::Suspended, [],
                fn (Shop $r, array $d) => app(ResumeShop::class)->handle(Support::user(), $r, $d['reason']))
                ->color('success')
                ->icon(Heroicon::OutlinedPlayCircle),
        ];
    }

    /** @param list<mixed> $fields */
    private static function decide(string $name, string $label, Closure $visible, array $fields, Closure $call): Action
    {
        return Action::make($name)->label($label)->authorize('manage-users')->visible($visible)->requiresConfirmation()
            ->schema([...$fields, TextInput::make('reason')->label('Powód')->required()->maxLength(255)])
            ->action(fn (Shop $record, array $data, Action $action) => Support::run($action, fn () => $call($record, $data)))
            ->successNotificationTitle('Zapisano');
    }

    public static function getRelations(): array
    {
        return [
            LocationsRelationManager::class,
            ActivationExceptionsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListShops::route('/'),
            'view' => ViewShop::route('/{record}'),
        ];
    }
}
