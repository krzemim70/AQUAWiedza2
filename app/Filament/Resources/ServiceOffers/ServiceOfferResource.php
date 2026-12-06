<?php

namespace App\Filament\Resources\ServiceOffers;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Services\Actions\ModerateServiceOffer;
use App\Domain\Shops\Services\Models\ServiceCategory;
use App\Domain\Shops\Services\Models\ServiceMode;
use App\Domain\Shops\Services\Models\ServiceOffer;
use App\Domain\Shops\Services\Models\ServiceOfferPhoto;
use App\Domain\Shops\Services\Models\ServiceOfferState;
use App\Domain\Shops\Services\Models\ServicePhotoVerificationState;
use App\Filament\Resources\ServiceOffers\Pages\ListServiceOffers;
use App\Filament\Resources\ServiceOffers\Pages\ViewServiceOffer;
use App\Filament\StatusBadges;
use App\Filament\Support;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/** Moderacja ofert usług i ich zdjęć w panelu administratora (`/admin/oferty-uslug`). */
class ServiceOfferResource extends Resource
{
    protected static ?string $model = ServiceOffer::class;

    protected static ?string $slug = 'oferty-uslug';

    protected static ?string $modelLabel = 'oferta usługi';

    protected static ?string $pluralModelLabel = 'Oferty usług';

    protected static ?string $navigationLabel = 'Oferty usług';

    protected static string|UnitEnum|null $navigationGroup = 'Konta i sklepy';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWrenchScrewdriver;

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'title';

    protected static string|Htmlable|null $navigationBadgeTooltip = 'Oferty usług oczekujące na moderację';

    public static function canViewAny(): bool
    {
        $user = self::actor();

        return $user !== null && Gate::forUser($user)->allows('viewAny', ServiceOffer::class);
    }

    public static function canView(Model $record): bool
    {
        $user = self::actor();

        return $user !== null && Gate::forUser($user)->allows('view', $record);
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

    public static function getNavigationBadge(): ?string
    {
        $count = ServiceOffer::query()
            ->where('state', ServiceOfferState::PendingModeration->value)
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    /** @return string|array<string>|null */
    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'warning';
    }

    /** @return Builder<ServiceOffer> */
    public static function getEloquentQuery(): Builder
    {
        return ServiceOffer::query()
            ->with(['shop', 'location', 'category.parent', 'photos'])
            ->withCount([
                'photos',
                'photos as pending_photos_count' => static function ($query): void {
                    $query->where('verification_state', ServicePhotoVerificationState::Pending->value);
                },
            ]);
    }

    public static function table(Table $table): Table
    {
        /** @var array<string, mixed> $config */
        $config = app(Settings::class)->get(SettingKey::ServiceOffers);
        $moderationEnabled = (bool) ($config['moderation_enabled'] ?? false);

        return $table
            ->description($moderationEnabled
                ? 'Moderacja publikacji ofert usług jest włączona w ustawieniach (shops.services.offers).'
                : 'Moderacja przed publikacją jest wyłączona w ustawieniach (shops.services.offers). Nadal możesz odrzucić opublikowaną ofertę lub zatwierdzić zdjęcia.')
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('title')
                    ->label('Usługa')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('shop.name')
                    ->label('Firma')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('category_name')
                    ->label('Kategoria')
                    ->getStateUsing(fn (ServiceOffer $r): string => $r->category->displayName())
                    ->wrap(),
                TextColumn::make('price_from_grosze')
                    ->label('Cena')
                    ->getStateUsing(fn (ServiceOffer $r): string => self::formatPrice($r))
                    ->sortable(),
                TextColumn::make('state')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (ServiceOfferState $state): string => $state->label())
                    ->color(fn (ServiceOfferState $state): string => StatusBadges::color($state))
                    ->icon(fn (ServiceOfferState $state): ?Heroicon => StatusBadges::icon($state)),
                TextColumn::make('pending_photos_count')
                    ->label('Zdjęcia do zatw.')
                    ->badge()
                    ->color(fn (int $state): string => $state > 0 ? 'warning' : 'gray')
                    ->toggleable(),
                TextColumn::make('moderation_reason')
                    ->label('Powód odrzucenia')
                    ->placeholder('brak danych')
                    ->wrap()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label('Zmieniono')
                    ->dateTime('d.m.Y H:i')
                    ->timezone((string) config('app.display_timezone'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('state')
                    ->label('Status')
                    ->options(ServiceOfferState::options()),
                SelectFilter::make('category_id')
                    ->label('Kategoria')
                    ->options(fn (): array => ServiceCategory::query()
                        ->with('parent')
                        ->orderBy('sort_order')
                        ->orderBy('name')
                        ->get()
                        ->mapWithKeys(fn (ServiceCategory $c): array => [$c->id => $c->displayName()])
                        ->all()),
                SelectFilter::make('service_mode')
                    ->label('Tryb realizacji')
                    ->options(ServiceMode::options()),
                Filter::make('pending_photos')
                    ->label('Oczekujące zdjęcia')
                    ->toggle()
                    ->query(fn (Builder $query) => $query->whereHas(
                        'photos',
                        static fn ($q) => $q->where('verification_state', ServicePhotoVerificationState::Pending->value),
                    )),
            ])
            ->recordActions([
                ViewAction::make()->label('Szczegóły'),
                ActionGroup::make(self::moderationActions())->label('Moderacja'),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        $tz = (string) config('app.display_timezone');

        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 3])
                ->columnSpanFull()
                ->schema([
                    Grid::make(1)
                        ->columnSpan(['default' => 1, 'lg' => 2])
                        ->schema([
                            Section::make('Szczegóły oferty usługi')
                                ->columns(2)
                                ->schema([
                                    TextEntry::make('title')->label('Tytuł')->columnSpanFull(),
                                    TextEntry::make('shop.name')->label('Firma'),
                                    TextEntry::make('shop.nip')->label('NIP'),
                                    TextEntry::make('category_label')
                                        ->label('Kategoria')
                                        ->state(fn (ServiceOffer $r): string => $r->category->displayName()),
                                    TextEntry::make('location_label')
                                        ->label('Lokalizacja / baza')
                                        ->state(fn (ServiceOffer $r): string => $r->location->name.' ('.$r->location->city.')'),
                                    TextEntry::make('price_label')
                                        ->label('Cena')
                                        ->state(fn (ServiceOffer $r): string => self::formatPrice($r)),
                                    TextEntry::make('mode_label')
                                        ->label('Tryb i zasięg')
                                        ->state(fn (ServiceOffer $r): string => self::formatMode($r)),
                                    TextEntry::make('lead_time_label')
                                        ->label('Czas realizacji')
                                        ->placeholder('brak danych'),
                                    TextEntry::make('description')
                                        ->label('Opis')
                                        ->columnSpanFull(),
                                ]),
                            Section::make('Zdjęcia')
                                ->schema([
                                    RepeatableEntry::make('photos')
                                        ->hiddenLabel()
                                        ->schema([
                                            ImageEntry::make('path')
                                                ->label('Podgląd')
                                                ->disk('public')
                                                ->imageSize(96),
                                            TextEntry::make('alt_text')
                                                ->label('Opis (alt)')
                                                ->placeholder('brak danych'),
                                            TextEntry::make('verification_state')
                                                ->label('Weryfikacja')
                                                ->badge()
                                                ->formatStateUsing(fn (ServicePhotoVerificationState $state): string => $state->label())
                                                ->color(fn (ServicePhotoVerificationState $state): string => StatusBadges::color($state)),
                                        ])
                                        ->columns(3),
                                ]),
                        ]),
                    Section::make('Status i moderacja')
                        ->columnSpan(['default' => 1, 'lg' => 1])
                        ->schema([
                            TextEntry::make('state')
                                ->label('Status')
                                ->badge()
                                ->formatStateUsing(fn (ServiceOfferState $state): string => $state->label())
                                ->color(fn (ServiceOfferState $state): string => StatusBadges::color($state))
                                ->icon(fn (ServiceOfferState $state): ?Heroicon => StatusBadges::icon($state)),
                            TextEntry::make('moderation_reason')
                                ->label('Powód odrzucenia')
                                ->placeholder('brak danych'),
                            TextEntry::make('published_at')
                                ->label('Opublikowano')
                                ->dateTime('d.m.Y H:i')
                                ->timezone($tz)
                                ->placeholder('brak danych'),
                            TextEntry::make('version')->label('Wersja'),
                            TextEntry::make('updated_at')
                                ->label('Ostatnia zmiana')
                                ->dateTime('d.m.Y H:i')
                                ->timezone($tz),
                        ]),
                ]),
        ]);
    }

    /** @return list<Action> */
    public static function moderationActions(): array
    {
        return [
            Action::make('approve')
                ->label('Zatwierdź i opublikuj')
                ->icon(Heroicon::OutlinedCheckCircle)
                ->color('success')
                ->visible(fn (ServiceOffer $r): bool => in_array($r->state, [ServiceOfferState::PendingModeration, ServiceOfferState::Rejected], true))
                ->requiresConfirmation()
                ->action(fn (ServiceOffer $record, Action $action) => Support::run(
                    $action,
                    fn () => app(ModerateServiceOffer::class)->approve(Support::user(), $record),
                ))
                ->successNotificationTitle('Zatwierdzono ofertę usługi'),
            Action::make('reject')
                ->label('Odrzuć')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->visible(fn (ServiceOffer $r): bool => in_array($r->state, [ServiceOfferState::PendingModeration, ServiceOfferState::Published], true))
                ->schema([
                    Textarea::make('reason')
                        ->label('Powód odrzucenia')
                        ->required()
                        ->minLength(3)
                        ->maxLength(500),
                ])
                ->action(fn (ServiceOffer $record, array $data, Action $action) => Support::run(
                    $action,
                    fn () => app(ModerateServiceOffer::class)->reject(Support::user(), $record, (string) ($data['reason'] ?? '')),
                ))
                ->successNotificationTitle('Odrzucono ofertę usługi'),
            Action::make('approvePhotos')
                ->label('Zatwierdź oczekujące zdjęcia')
                ->icon(Heroicon::OutlinedPhoto)
                ->color('info')
                ->visible(fn (ServiceOffer $r): bool => $r->photos->contains(
                    static fn (ServiceOfferPhoto $p): bool => $p->verification_state === ServicePhotoVerificationState::Pending,
                ))
                ->requiresConfirmation()
                ->action(fn (ServiceOffer $record, Action $action) => Support::run(
                    $action,
                    fn () => app(ModerateServiceOffer::class)->approvePendingPhotos(Support::user(), $record),
                ))
                ->successNotificationTitle('Zatwierdzono oczekujące zdjęcia'),
        ];
    }

    public static function formatPrice(ServiceOffer $offer): string
    {
        $from = number_format($offer->price_from_grosze / 100, 2, ',', ' ').' zł';
        $unit = $offer->price_unit->unitSuffix();
        if ($offer->price_to_grosze !== null && $offer->price_to_grosze > $offer->price_from_grosze) {
            $to = number_format($offer->price_to_grosze / 100, 2, ',', ' ').' zł';

            return $from.' do '.$to.' / '.$unit;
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
            default => 'dojazd: '.number_format($offer->travel_fee_grosze / 100, 2, ',', ' ').' zł',
        };

        return $offer->service_mode->label()." ({$radius}, {$fee})";
    }

    public static function actor(): ?User
    {
        $user = Filament::auth()->user() ?? auth()->user();

        return $user instanceof User ? $user : null;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListServiceOffers::route('/'),
            'view' => ViewServiceOffer::route('/{record}'),
        ];
    }
}
