<?php

namespace App\Filament\Shop\Resources\Offers;

use App\Domain\Campaigns\Contracts\Campaigns;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Actions\EndOfferPromotion;
use App\Domain\Shops\Actions\PublishOffer;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Actions\SetAvailableQuantity;
use App\Domain\Shops\Actions\SetOfferPromotion;
use App\Domain\Shops\Actions\WithdrawOffer;
use App\Domain\Shops\Data\OfferData;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\OfferState;
use App\Domain\Shops\Models\Shop;
use App\Filament\Shop\Resources\Offers\Pages\ListOffers;
use App\Filament\Shop\Support;
use App\Filament\StatusBadges;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class OfferResource extends Resource
{
    protected static ?string $model = Offer::class;

    protected static ?string $slug = 'oferty';

    protected static ?string $modelLabel = 'oferta';

    protected static ?string $pluralModelLabel = 'Oferty';

    protected static string|UnitEnum|null $navigationGroup = 'Sprzedaż';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'legacy_id';

    protected static string|Htmlable|null $navigationBadgeTooltip = 'Opublikowane, niewygasłe oferty';

    public static function canViewAny(): bool
    {
        return Support::supportsProducts();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        if (! Support::supportsProducts()) {
            return null;
        }

        $shop = Filament::getTenant();
        if (! $shop instanceof Shop) {
            return null;
        }

        $count = Offer::query()
            ->where('shop_id', $shop->id)
            ->live()
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    /** @return string|array<string>|null */
    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'gray';
    }

    /** @return array<string> */
    public static function getGloballySearchableAttributes(): array
    {
        return ['legacy_id', 'variant', 'ean'];
    }

    /** @return Builder<Offer> */
    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return Offer::query()->with('location');
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        if (! $record instanceof Offer) {
            return '';
        }

        $name = self::name($record);

        return $record->variant !== '' ? "{$name} ({$record->variant})" : $name;
    }

    /** @return array<string, string> */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        if (! $record instanceof Offer) {
            return [];
        }

        return [
            'ID' => $record->legacy_id,
            'Placówka' => $record->location->name ?? 'brak danych',
            'Cena' => Support::money($record->price_grosze),
            'Status' => $record->state->label(),
        ];
    }

    public static function getGlobalSearchResultUrl(Model $record): ?string
    {
        if (! $record instanceof Offer) {
            return null;
        }

        return static::getUrl('index', ['search' => $record->legacy_id]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('location')->withSum('recentViews', 'views'))
            ->columns([
                TextColumn::make('name')
                    ->label('Pozycja')
                    ->getStateUsing(fn (Offer $r): string => self::name($r))
                    ->wrap(),
                TextColumn::make('price_grosze')
                    ->label('Cena')
                    ->formatStateUsing(fn (int $state): string => Support::money($state))
                    ->sortable(),
                TextColumn::make('state')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (OfferState $state): string => $state->label())
                    ->color(fn (OfferState $state): string => StatusBadges::color($state))
                    ->icon(fn (OfferState $state): ?Heroicon => StatusBadges::icon($state)),
                TextColumn::make('free_qty')
                    ->label('Dostępna ilość')
                    ->summarize(Sum::make('free_qty_sum')->label('Razem')),
                TextColumn::make('recent_views_sum_views')
                    ->label('Wyświetlenia (30 dni)')
                    ->getStateUsing(fn (Offer $r): int => (int) ($r->getAttribute('recent_views_sum_views') ?? 0))
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('legacy_id')
                    ->label('ID')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('external_sku')
                    ->label('SKU zewnętrzne')
                    ->placeholder('brak danych')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('ean')
                    ->label('Kod EAN')
                    ->placeholder('brak danych')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('variant')
                    ->label('Wariant')
                    ->placeholder('brak danych')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('location.name')
                    ->label('Placówka')
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('shippable')
                    ->label('Wysyłka')
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('promo_price_grosze')
                    ->label('Promocja')
                    ->getStateUsing(fn (Offer $r): ?string => $r->promo_to?->isFuture()
                        ? Support::money((int) $r->promo_price_grosze).' do '.$r->promo_to->timezone((string) config('app.display_timezone'))->format('d.m.Y H:i')
                        : null)
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('valid_to')
                    ->label('Ważna do')
                    ->dateTime()
                    ->timezone((string) config('app.display_timezone'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('reserved_qty')
                    ->label('Zarezerwowana ilość')
                    ->summarize(Sum::make('reserved_qty_sum')->label('Razem'))
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('state')
                    ->label('Status')
                    ->options(collect(OfferState::cases())->mapWithKeys(fn (OfferState $s): array => [$s->value => $s->label()])->all()),
                SelectFilter::make('area')
                    ->label('Obszar')
                    ->options(collect(Area::cases())->mapWithKeys(fn (Area $a): array => [$a->value => $a->label()])->all()),
                SelectFilter::make('location_id')
                    ->label('Placówka')
                    ->options(fn (): array => Support::shop()->locations()->orderBy('name')->pluck('name', 'id')->all()),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('edit')
                        ->label('Edytuj warunki')
                        ->icon(Heroicon::OutlinedPencilSquare)
                        ->fillForm(fn (Offer $r): array => [
                            'variant' => $r->variant,
                            'external_sku' => $r->external_sku,
                            'ean' => $r->ean,
                            'price' => $r->price_grosze / 100,
                            'valid_from' => $r->valid_from,
                            'valid_to' => $r->valid_to,
                            'shippable' => $r->shippable,
                        ])
                        ->schema(fn (Offer $record): array => self::terms($record))
                        ->action(fn (Offer $record, array $data, Action $action) => Support::run($action, fn () => app(SaveOffer::class)->handle(
                            Support::user(),
                            Support::shop(),
                            self::data($data, $record),
                            $record,
                        )))
                        ->successNotificationTitle('Zapisano warunki oferty'),
                    Action::make('promo')
                        ->label('Promocja')
                        ->icon(Heroicon::OutlinedSparkles)
                        ->fillForm(fn (Offer $r): array => $r->promo_to?->isFuture() ? [
                            'campaign_id' => $r->campaign_id,
                            'promo_price' => $r->promo_price_grosze / 100,
                            'promo_from' => $r->promo_from,
                            'promo_to' => $r->promo_to,
                        ] : [])
                        ->schema(fn (Offer $r): array => [Section::make('Promocja')
                            ->description('Klient zobaczy cenę promocyjną, datę końca i najniższą cenę z '.app(Settings::class)->get(SettingKey::ShopPromo)['lookback_days'].' dni przed obniżką. Trwającą promocję można tylko zakończyć.')
                            ->schema([
                                Select::make('campaign_id')
                                    ->label('Kampania promocyjna (opcjonalnie)')
                                    ->placeholder('Bez kampanii (zwykła promocja sklepu)')
                                    ->options(fn (): array => self::campaignOptions())
                                    ->helperText('Wybierz aktywną lub zaplanowaną kampanię, aby oferta pojawiła się na stronie kampanii z jej plakietką.'),
                                TextInput::make('promo_price')->label('Cena promocyjna (zł)')->numeric()->minValue(0.01)->step(0.01)->required()
                                    ->helperText('Cena regularna: '.Support::money($r->price_grosze).'. Cena promocyjna musi być niższa.'),
                                DateTimePicker::make('promo_from')->label('Od')->required()->timezone((string) config('app.display_timezone')),
                                DateTimePicker::make('promo_to')->label('Do (godzina końca, od tej chwili cena regularna)')->required()->after('promo_from')->timezone((string) config('app.display_timezone')),
                            ])])
                        ->action(fn (Offer $record, array $data, Action $action) => Support::run($action, fn () => app(SetOfferPromotion::class)->handle(
                            Support::user(),
                            $record,
                            (int) round((float) $data['promo_price'] * 100),
                            Carbon::parse($data['promo_from']),
                            Carbon::parse($data['promo_to']),
                            filled($data['campaign_id'] ?? null) ? (int) $data['campaign_id'] : null,
                        )))
                        ->successNotificationTitle('Zapisano promocję'),
                    Action::make('endPromo')
                        ->label('Zakończ promocję')
                        ->icon(Heroicon::OutlinedXCircle)
                        ->color('danger')
                        ->visible(fn (Offer $r): bool => $r->promo_to?->isFuture() ?? false)
                        ->requiresConfirmation()
                        ->modalDescription('Promocja skończy się od razu. Zamówienia już złożone zachowują swoją cenę.')
                        ->action(fn (Offer $record, Action $action) => Support::run($action, fn () => app(EndOfferPromotion::class)->handle(Support::user(), $record)))
                        ->successNotificationTitle('Promocja zakończona'),
                    Action::make('publish')
                        ->label('Opublikuj')
                        ->icon(Heroicon::OutlinedCheckCircle)
                        ->color('success')
                        ->visible(fn (Offer $r): bool => $r->state !== OfferState::Published)
                        ->requiresConfirmation()
                        ->action(fn (Offer $record, Action $action) => Support::run($action, fn () => app(PublishOffer::class)->handle(Support::user(), $record)))
                        ->successNotificationTitle('Oferta opublikowana'),
                    Action::make('withdraw')
                        ->label('Wycofaj')
                        ->icon(Heroicon::OutlinedNoSymbol)
                        ->color('danger')
                        ->visible(fn (Offer $r): bool => $r->state === OfferState::Published)
                        ->requiresConfirmation()
                        ->action(fn (Offer $record, Action $action) => Support::run($action, fn () => app(WithdrawOffer::class)->handle(Support::user(), $record)))
                        ->successNotificationTitle('Oferta wycofana'),
                    Action::make('quantity')
                        ->label('Zmień dostępną ilość')
                        ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
                        ->fillForm(fn (Offer $r): array => ['qty' => $r->free_qty, 'version' => $r->version])
                        ->schema([
                            Hidden::make('version'),
                            TextInput::make('qty')->label('Nowa dostępna ilość')->numeric()->integer()->minValue(0)->required()
                                ->helperText('Podaj ilość całkowitą, nie przyrost. Ilość zarezerwowana pozostaje bez zmian.'),
                            Checkbox::make('confirmed')->label('Potwierdzam, że ta ilość zgadza się ze stanem fizycznym')->accepted(),
                            Textarea::make('reason')->label('Powód zmiany')->maxLength(255),
                        ])
                        ->action(fn (Offer $record, array $data, Action $action) => Support::run($action, fn () => app(SetAvailableQuantity::class)->handle(
                            Support::user(),
                            $record,
                            (int) $data['version'],
                            (int) $data['qty'],
                            (bool) $data['confirmed'],
                            $data['reason'] ?? null,
                        )))
                        ->successNotificationTitle('Zapisano dostępną ilość'),
                    Action::make('history')
                        ->label('Historia ilości')
                        ->icon(Heroicon::OutlinedClock)
                        ->modalContent(fn (Offer $r) => view('shops.offer-history', ['movements' => $r->movements()->with('actor')->get()]))
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel('Zamknij'),
                ])->label('Akcje'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('publishSelected')
                        ->label('Opublikuj zaznaczone')
                        ->icon(Heroicon::OutlinedCheckCircle)
                        ->color('success')
                        ->requiresConfirmation()
                        ->modalHeading('Opublikuj zaznaczone oferty')
                        ->modalDescription('Zaznaczone oferty niebędące opublikowanymi zostaną opublikowane po sprawdzeniu warunków i limitu.')
                        ->modalSubmitActionLabel('Opublikuj')
                        ->action(function (Collection $records): void {
                            $actor = Support::user();
                            $published = 0;
                            $errors = [];

                            foreach ($records as $record) {
                                if (! $record instanceof Offer || $record->state === OfferState::Published) {
                                    continue;
                                }

                                try {
                                    app(PublishOffer::class)->handle($actor, $record);
                                    $published++;
                                } catch (ValidationException $e) {
                                    $firstError = (string) collect($e->errors())->flatten()->first();
                                    $errors[] = $record->legacy_id.': '.$firstError;
                                } catch (AuthorizationException $e) {
                                    $errors[] = $record->legacy_id.': '.$e->getMessage();
                                }
                            }

                            if ($published > 0) {
                                Notification::make()
                                    ->success()
                                    ->title("Opublikowano ofert: {$published}")
                                    ->send();
                            }

                            if ($errors !== []) {
                                Notification::make()
                                    ->warning()
                                    ->title('Część ofert nie została opublikowana')
                                    ->body(implode(' ', array_slice($errors, 0, 5)))
                                    ->send();
                            }
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('withdrawSelected')
                        ->label('Wycofaj zaznaczone')
                        ->icon(Heroicon::OutlinedNoSymbol)
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalHeading('Wycofaj zaznaczone oferty')
                        ->modalDescription('Zaznaczone opublikowane oferty zostaną wycofane. Istniejące rezerwacje pozostaną bez zmian.')
                        ->modalSubmitActionLabel('Wycofaj')
                        ->action(function (Collection $records): void {
                            $actor = Support::user();
                            $withdrawn = 0;
                            $errors = [];

                            foreach ($records as $record) {
                                if (! $record instanceof Offer || $record->state !== OfferState::Published) {
                                    continue;
                                }

                                try {
                                    app(WithdrawOffer::class)->handle($actor, $record);
                                    $withdrawn++;
                                } catch (ValidationException $e) {
                                    $firstError = (string) collect($e->errors())->flatten()->first();
                                    $errors[] = $record->legacy_id.': '.$firstError;
                                } catch (AuthorizationException $e) {
                                    $errors[] = $record->legacy_id.': '.$e->getMessage();
                                }
                            }

                            if ($withdrawn > 0) {
                                Notification::make()
                                    ->success()
                                    ->title("Wycofano ofert: {$withdrawn}")
                                    ->send();
                            }

                            if ($errors !== []) {
                                Notification::make()
                                    ->warning()
                                    ->title('Część ofert nie została wycofana')
                                    ->body(implode(' ', array_slice($errors, 0, 5)))
                                    ->send();
                            }
                        })
                        ->deselectRecordsAfterCompletion(),
                ]),
            ]);
    }

    /**
     * Formularz nowej oferty: wybór pozycji z wyszukiwarki katalogu.
     *
     * @return list<mixed>
     */
    public static function createForm(): array
    {
        $catalog = app(Catalog::class);

        return [
            Select::make('record')->label('Pozycja z katalogu')->required()->searchable()->live()
                ->afterStateUpdated(function (?string $state, Set $set): void {
                    if ($state === null || ! str_contains($state, ':')) {
                        return;
                    }
                    $area = Area::tryFrom(explode(':', $state, 2)[0]);
                    if ($area !== null) {
                        $set('shippable', Offer::defaultShippableFor($area));
                    }
                })
                ->getSearchResultsUsing(fn (string $search) => collect($catalog->search($search))
                    ->mapWithKeys(fn ($e) => [$e->area->value.':'.$e->id => $e->area->label().': '.$e->name])->all())
                ->getOptionLabelUsing(function (string $value) use ($catalog) {
                    [$area, $id] = explode(':', $value, 2);

                    return $catalog->labels(Area::from($area), [$id])[$id] ?? $value;
                }),
            Select::make('location_id')->label('Placówka odbioru')->required()
                ->options(fn () => Support::shop()->locations()->where('active', true)->pluck('name', 'id')),
            ...self::terms(),
            TextInput::make('free_qty')->label('Dostępna ilość')->numeric()->integer()->minValue(0)->default(0)->required(),
        ];
    }

    /** @return list<mixed> */
    public static function terms(?Offer $offer = null): array
    {
        return [
            TextInput::make('variant')->label('Wariant')->maxLength(120)->helperText('Np. rozmiar lub opakowanie. Może być puste.'),
            TextInput::make('external_sku')->label('SKU zewnętrzne (API)')->maxLength(64)->helperText('Opcjonalny symbol towaru z programu sklepu do synchronizacji przez API.'),
            TextInput::make('ean')->label('Kod kreskowy (EAN-13 / EAN-8 / UPC-A)')->maxLength(13)->helperText('Opcjonalny kod z opakowania (8, 12 lub 13 cyfr z cyfrą kontrolną). Przy powiązaniu z kartoteką przejmowany automatycznie.'),
            TextInput::make('price')->label('Cena (zł)')->numeric()->minValue(0.01)->step(0.01)->required(),
            DateTimePicker::make('valid_from')->label('Ważna od')->required()->default(now())->timezone((string) config('app.display_timezone')),
            DateTimePicker::make('valid_to')->label('Ważna do')->required()->after('valid_from')->timezone((string) config('app.display_timezone')),
            Toggle::make('shippable')
                ->label('Możliwa wysyłka kurierska')
                ->default($offer !== null ? $offer->shippable : false)
                ->disabled(function (Get $get) use ($offer): bool {
                    if ($offer !== null) {
                        return ! Offer::allowsShippingForArea($offer->area);
                    }
                    $record = $get('record');
                    if (is_string($record) && str_contains($record, ':')) {
                        $area = Area::tryFrom(explode(':', $record, 2)[0]);

                        return $area !== null && ! Offer::allowsShippingForArea($area);
                    }

                    return false;
                })
                ->dehydrated()
                ->helperText('Domyślnie włączona dla sprzętu, pielęgnacji i dekoracji, wyłączona dla fauny i flory. Wyłącz np. dla dużych akwariów. Żywe zwierzęta nie podlegają wysyłce.'),
        ];
    }

    /** @param array<string, mixed> $data */
    public static function data(array $data, ?Offer $offer = null): OfferData
    {
        [$area, $id] = $offer ? [$offer->area, $offer->legacy_id] : [Area::from(explode(':', $data['record'], 2)[0]), explode(':', $data['record'], 2)[1]];
        $hasShippable = array_key_exists('shippable', $data);
        $shippable = $hasShippable
            ? (Offer::allowsShippingForArea($area) ? (bool) $data['shippable'] : false)
            : null;

        return new OfferData(
            (int) ($offer->location_id ?? $data['location_id']),
            $area,
            $id,
            (string) ($data['variant'] ?? ''),
            (int) round((float) $data['price'] * 100),
            Carbon::parse($data['valid_from']),
            Carbon::parse($data['valid_to']),
            (int) ($data['free_qty'] ?? 0),
            externalSku: array_key_exists('external_sku', $data) && $data['external_sku'] !== null ? (string) $data['external_sku'] : null,
            updateExternalSku: array_key_exists('external_sku', $data),
            ean: array_key_exists('ean', $data) && $data['ean'] !== null ? (string) $data['ean'] : null,
            updateEan: array_key_exists('ean', $data),
            shippable: $shippable,
            updateShippable: $hasShippable,
        );
    }

    /** @return array<int, string> */
    private static function campaignOptions(): array
    {
        $tz = (string) config('app.display_timezone');
        $options = [];
        foreach (app(Campaigns::class)->forShopSelection() as $campaign) {
            $window = Carbon::instance($campaign->startsAt)->timezone($tz)->format('d.m.Y H:i')
                .' do '
                .Carbon::instance($campaign->endsAt)->timezone($tz)->format('d.m.Y H:i');
            $threshold = $campaign->minDiscountPercent !== null
                ? " · min. obniżka {$campaign->minDiscountPercent}%"
                : '';
            $options[$campaign->id] = "{$campaign->name} ({$window}{$threshold})";
        }

        return $options;
    }

    private static function name(Offer $offer): string
    {
        return app(Catalog::class)->labels($offer->area, [$offer->legacy_id])[$offer->legacy_id] ?? $offer->legacy_id.' (poza katalogiem)';
    }

    public static function getPages(): array
    {
        return ['index' => ListOffers::route('/')];
    }
}
