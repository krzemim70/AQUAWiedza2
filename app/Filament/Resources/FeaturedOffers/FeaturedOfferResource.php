<?php

namespace App\Filament\Resources\FeaturedOffers;

use App\Domain\Shops\Actions\EndFeaturedOffer;
use App\Domain\Shops\Actions\SaveFeaturedOffer;
use App\Domain\Shops\Data\SaveFeaturedOfferData;
use App\Domain\Shops\Models\FeaturedOffer;
use App\Domain\Shops\Models\FeaturedOfferState;
use App\Domain\Shops\Models\FeaturedPlacement;
use App\Domain\Shops\Models\FeaturedSource;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\OfferState;
use App\Domain\Shops\Models\ShopState;
use App\Filament\Resources\FeaturedOffers\Pages\CreateFeaturedOffer;
use App\Filament\Resources\FeaturedOffers\Pages\EditFeaturedOffer;
use App\Filament\Resources\FeaturedOffers\Pages\ListFeaturedOffers;
use App\Filament\StatusBadges;
use App\Filament\Support;
use App\Models\User;
use BackedEnum;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/** Zarządzanie wyróżnieniami ofert („Promowane”) w `/admin/oferty-promowane`. */
class FeaturedOfferResource extends Resource
{
    protected static ?string $model = FeaturedOffer::class;

    protected static ?string $slug = 'oferty-promowane';

    protected static ?string $modelLabel = 'oferta promowana';

    protected static ?string $pluralModelLabel = 'Oferty promowane';

    protected static ?string $navigationLabel = 'Oferty promowane';

    protected static string|UnitEnum|null $navigationGroup = 'Konta i sklepy';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedStar;

    protected static ?int $navigationSort = 9;

    public static function canViewAny(): bool
    {
        $user = self::actor();

        return $user !== null && Gate::forUser($user)->allows('viewAny', FeaturedOffer::class);
    }

    public static function canCreate(): bool
    {
        $user = self::actor();

        return $user !== null && Gate::forUser($user)->allows('create', FeaturedOffer::class);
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

    /** @return Builder<FeaturedOffer> */
    public static function getEloquentQuery(): Builder
    {
        return FeaturedOffer::query()->with(['offer.location', 'shop', 'creator']);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 3])
                ->columnSpanFull()
                ->schema([
                    Section::make('Zakres i okres promowania')
                        ->columnSpan(['default' => 1, 'lg' => 2])
                        ->columns(['default' => 1, 'sm' => 2])
                        ->schema([
                            Select::make('offer_id')
                                ->label('Oferta sklepu')
                                ->options(fn (?FeaturedOffer $record): array => self::offerOptions($record))
                                ->searchable()
                                ->required()
                                ->disabled(fn (?FeaturedOffer $record): bool => $record !== null)
                                ->dehydrated()
                                ->columnSpanFull()
                                ->helperText('Wyłącznie opublikowane oferty aktywnych sklepów w czynnych placówkach.'),

                            Select::make('placement')
                                ->label('Miejsce wyświetlania')
                                ->options(FeaturedPlacement::options())
                                ->default(FeaturedPlacement::All->value)
                                ->required(),

                            Select::make('state')
                                ->label('Stan wyróżnienia')
                                ->options(FeaturedOfferState::options())
                                ->default(FeaturedOfferState::Active->value)
                                ->required(),

                            DateTimePicker::make('starts_at')
                                ->label('Początek promowania')
                                ->required()
                                ->timezone((string) config('app.display_timezone')),

                            DateTimePicker::make('ends_at')
                                ->label('Koniec promowania')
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
                                ->helperText('Wyższa liczba ma pierwszeństwo. Przy remisie wygrywa nowsze wyróżnienie.'),

                            Textarea::make('reason')
                                ->label('Powód (audyt)')
                                ->required()
                                ->minLength(3)
                                ->maxLength(500)
                                ->rows(3)
                                ->columnSpanFull()
                                ->helperText('Zapisywany w dzienniku audytu przy utworzeniu, zmianie lub zakończeniu wyróżnienia.'),
                        ]),

                    Section::make('Metadane')
                        ->columnSpan(['default' => 1, 'lg' => 1])
                        ->schema([
                            TextEntry::make('source_display')
                                ->label('Źródło')
                                ->badge()
                                ->state(fn (?FeaturedOffer $record): string => ($record->source ?? FeaturedSource::Admin)->label())
                                ->color(fn (?FeaturedOffer $record): string => StatusBadges::color($record->source ?? FeaturedSource::Admin))
                                ->icon(fn (?FeaturedOffer $record): ?Heroicon => StatusBadges::icon($record->source ?? FeaturedSource::Admin)),

                            TextEntry::make('shop_name')
                                ->label('Sklep')
                                ->state(fn (?FeaturedOffer $record): string => $record->shop->name ?? 'Powstanie po zapisaniu'),

                            TextEntry::make('creator_name')
                                ->label('Dodał')
                                ->state(fn (?FeaturedOffer $record): string => $record->creator->name ?? 'brak danych')
                                ->visible(fn (?FeaturedOffer $record): bool => $record !== null),

                            TextEntry::make('created_at_display')
                                ->label('Utworzono')
                                ->state(fn (?FeaturedOffer $record): string => $record !== null
                                    ? $record->created_at->timezone((string) config('app.display_timezone'))->format('d.m.Y H:i')
                                    : 'Powstanie po zapisaniu'),
                        ]),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('priority', 'desc')
            ->columns([
                TextColumn::make('offer_summary')
                    ->label('Oferta')
                    ->state(fn (FeaturedOffer $record): string => self::formatOfferLabel($record->offer))
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->whereHas('offer', fn (Builder $oq) => $oq
                            ->where('legacy_id', 'like', "%{$search}%")
                            ->orWhere('variant', 'like', "%{$search}%"));
                    })
                    ->wrap(),
                TextColumn::make('shop.name')
                    ->label('Sklep')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('placement')
                    ->label('Zakres')
                    ->badge()
                    ->formatStateUsing(fn (FeaturedPlacement $state): string => $state->label())
                    ->color(fn (FeaturedPlacement $state): string => StatusBadges::color($state))
                    ->icon(fn (FeaturedPlacement $state): ?Heroicon => StatusBadges::icon($state)),
                TextColumn::make('window')
                    ->label('Okres')
                    ->state(fn (FeaturedOffer $record): string => self::formatWindow($record)),
                TextColumn::make('priority')
                    ->label('Priorytet')
                    ->sortable(),
                TextColumn::make('state')
                    ->label('Stan')
                    ->badge()
                    ->formatStateUsing(fn (FeaturedOfferState $state): string => $state->label())
                    ->color(fn (FeaturedOfferState $state): string => StatusBadges::color($state))
                    ->icon(fn (FeaturedOfferState $state): ?Heroicon => StatusBadges::icon($state)),
                TextColumn::make('source')
                    ->label('Źródło')
                    ->formatStateUsing(fn (FeaturedSource $state): string => $state->label())
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('reason')
                    ->label('Powód')
                    ->limit(60)
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('placement')
                    ->label('Zakres')
                    ->options(FeaturedPlacement::options()),
                SelectFilter::make('state')
                    ->label('Stan')
                    ->options(FeaturedOfferState::options()),
                SelectFilter::make('source')
                    ->label('Źródło')
                    ->options(FeaturedSource::options()),
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make()->label('Edytuj'),
                    self::endAction(),
                ])->label('Akcje'),
            ]);
    }

    public static function endAction(bool $redirectToIndex = false): Action
    {
        $action = Action::make('endFeatured')
            ->label('Zakończ')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->authorize(fn (FeaturedOffer $record): bool => Gate::allows('update', $record))
            ->visible(fn (FeaturedOffer $record): bool => $record->state === FeaturedOfferState::Active)
            ->schema([
                Textarea::make('reason')
                    ->label('Powód zakończenia')
                    ->required()
                    ->minLength(3)
                    ->maxLength(500)
                    ->rows(3),
            ])
            ->modalHeading('Zakończ promowanie oferty')
            ->modalSubmitActionLabel('Zakończ promowanie')
            ->action(
                /** @param array<string, mixed> $data */
                function (FeaturedOffer $record, array $data, Action $action): void {
                    $reason = is_string($data['reason'] ?? null) ? $data['reason'] : '';
                    Support::run($action, fn () => app(EndFeaturedOffer::class)->handle(Support::user(), $record, $reason));
                },
            )
            ->successNotificationTitle('Zakończono promowanie oferty');

        if ($redirectToIndex) {
            $action->successRedirectUrl(self::getUrl('index'));
        }

        return $action;
    }

    /** @param array<string, mixed> $data */
    public static function saveFromForm(array $data, ?FeaturedOffer $existing = null): FeaturedOffer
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

        $rawPlacement = $data['placement'] ?? FeaturedPlacement::All->value;
        $placement = $rawPlacement instanceof FeaturedPlacement
            ? $rawPlacement
            : (FeaturedPlacement::tryFrom((string) $rawPlacement) ?? FeaturedPlacement::All);

        $rawState = $data['state'] ?? FeaturedOfferState::Active->value;
        $state = $rawState instanceof FeaturedOfferState
            ? $rawState
            : (FeaturedOfferState::tryFrom((string) $rawState) ?? FeaturedOfferState::Active);

        $offerId = is_numeric($data['offer_id'] ?? null)
            ? (int) $data['offer_id']
            : ($existing->offer_id ?? 0);

        try {
            return app(SaveFeaturedOffer::class)->handle(
                $actor,
                new SaveFeaturedOfferData(
                    offerId: $offerId,
                    placement: $placement,
                    startsAt: $startsAt,
                    endsAt: $endsAt,
                    priority: is_numeric($data['priority'] ?? null) ? (int) $data['priority'] : 0,
                    state: $state,
                    reason: is_string($data['reason'] ?? null) ? $data['reason'] : '',
                    source: $existing->source ?? FeaturedSource::Admin,
                ),
                $existing,
            );
        } catch (ValidationException $e) {
            Notification::make()
                ->danger()
                ->title('Nie udało się zapisać oferty promowanej')
                ->body(collect($e->errors())->flatten()->unique()->implode(' '))
                ->send();

            $prefixed = [];
            foreach ($e->errors() as $key => $messages) {
                $prefixed['data.'.$key] = $messages;
            }

            throw ValidationException::withMessages($prefixed);
        }
    }

    public static function formatWindow(FeaturedOffer $featured): string
    {
        $tz = (string) config('app.display_timezone');

        return $featured->starts_at->timezone($tz)->format('d.m.Y H:i')
            .' do '
            .$featured->ends_at->timezone($tz)->format('d.m.Y H:i');
    }

    public static function actor(): ?User
    {
        $user = Filament::auth()->user() ?? auth()->user();

        return $user instanceof User ? $user : null;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFeaturedOffers::route('/'),
            'create' => CreateFeaturedOffer::route('/create'),
            'edit' => EditFeaturedOffer::route('/{record}/edit'),
        ];
    }

    /** @return array<int, string> */
    private static function offerOptions(?FeaturedOffer $current): array
    {
        $offers = Offer::query()
            ->with(['shop', 'location'])
            ->where(function (Builder $query) use ($current): void {
                $query->where('state', OfferState::Published->value)
                    ->whereHas('shop', fn (Builder $sq) => $sq->where('state', ShopState::Active->value))
                    ->whereHas('location', fn (Builder $lq) => $lq->where('active', true));

                if ($current !== null) {
                    $query->orWhereKey($current->offer_id);
                }
            })
            ->orderByDesc('id')
            ->limit(250)
            ->get();

        $options = [];
        foreach ($offers as $offer) {
            $options[$offer->id] = self::formatOfferLabel($offer);
        }

        return $options;
    }

    private static function formatOfferLabel(Offer $offer): string
    {
        $variant = trim($offer->variant) !== '' ? ' ('.$offer->variant.')' : '';
        $city = trim($offer->location->city) !== '' ? ', '.$offer->location->city : '';
        $price = number_format($offer->price_grosze / 100, 2, ',', ' ').' zł';

        return "#{$offer->id} | {$offer->area->label()}: {$offer->legacy_id}{$variant} | {$offer->shop->name}{$city} | {$price}";
    }
}
