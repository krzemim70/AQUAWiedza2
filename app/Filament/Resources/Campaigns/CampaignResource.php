<?php

namespace App\Filament\Resources\Campaigns;

use App\Domain\Campaigns\Actions\EndCampaign;
use App\Domain\Campaigns\Actions\PublishCampaign;
use App\Domain\Campaigns\Actions\SaveCampaign;
use App\Domain\Campaigns\Data\CampaignData;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignState;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Filament\Resources\Campaigns\Pages\CreateCampaign;
use App\Filament\Resources\Campaigns\Pages\EditCampaign;
use App\Filament\Resources\Campaigns\Pages\ListCampaigns;
use App\Filament\StatusBadges;
use App\Filament\Support;
use App\Models\User;
use BackedEnum;
use Closure;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/** Zarządzanie kampaniami promocyjnymi (`/admin/kampanie`). */
class CampaignResource extends Resource
{
    protected static ?string $model = Campaign::class;

    protected static ?string $slug = 'kampanie';

    protected static ?string $modelLabel = 'kampania promocyjna';

    protected static ?string $pluralModelLabel = 'Kampanie promocyjne';

    protected static ?string $navigationLabel = 'Kampanie promocyjne';

    protected static string|UnitEnum|null $navigationGroup = 'Konta i sklepy';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static ?int $navigationSort = 6;

    protected static ?string $recordTitleAttribute = 'name';

    protected static string|Htmlable|null $navigationBadgeTooltip = 'Trwające kampanie promocyjne';

    public static function canViewAny(): bool
    {
        return Gate::allows('manage-users');
    }

    public static function canCreate(): bool
    {
        return Gate::allows('manage-users');
    }

    public static function canEdit(Model $record): bool
    {
        return Gate::allows('manage-users');
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        $count = Campaign::query()->active()->count();

        return $count > 0 ? (string) $count : null;
    }

    /** @return string|array<string>|null */
    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'success';
    }

    /** @return array<string> */
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'slug', 'badge_text'];
    }

    /** @return array<string, string> */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        if (! $record instanceof Campaign) {
            return [];
        }

        return [
            'Adres' => '/promocje/'.$record->slug,
            'Stan' => self::statusLabel($record),
            'Termin' => self::formatWindow($record),
        ];
    }

    /** @return Builder<Campaign> */
    public static function getEloquentQuery(): Builder
    {
        return Campaign::query()->with('creator');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 3])
                ->columnSpanFull()
                ->schema([
                    Grid::make(1)
                        ->columnSpan(['default' => 1, 'lg' => 2])
                        ->schema([
                            Section::make('Szczegóły kampanii')
                                ->columns(2)
                                ->schema([
                                    TextInput::make('name')
                                        ->label('Nazwa kampanii')
                                        ->required()
                                        ->maxLength(120)
                                        ->live(onBlur: true)
                                        ->disabled(fn (?Campaign $record): bool => $record?->state === CampaignState::Ended)
                                        ->afterStateUpdated(function (?string $state, Get $get, Set $set, ?Campaign $record): void {
                                            if ($record !== null || blank($state) || filled($get('slug'))) {
                                                return;
                                            }
                                            $set('slug', Str::slug($state));
                                        }),

                                    TextInput::make('slug')
                                        ->label('Adres URL (slug)')
                                        ->required()
                                        ->maxLength(120)
                                        ->regex('/^[a-z0-9-]+$/')
                                        ->prefix('/promocje/')
                                        ->disabled(fn (?Campaign $record): bool => $record !== null && $record->state !== CampaignState::Draft)
                                        ->dehydrated()
                                        ->helperText('Małe litery a-z, cyfry i myślniki. Po publikacji adres nie może zostać zmieniony.'),

                                    TextInput::make('badge_text')
                                        ->label('Tekst plakietki')
                                        ->required()
                                        ->maxLength(40)
                                        ->disabled(fn (?Campaign $record): bool => $record?->state === CampaignState::Ended)
                                        ->helperText('Rzeczowy podpis przy cenie oferty (do 40 znaków, bez procentów i haseł „najtaniej”).'),

                                    TextInput::make('min_discount_percent')
                                        ->label('Minimalna obniżka (%)')
                                        ->numeric()
                                        ->integer()
                                        ->minValue(1)
                                        ->maxValue(99)
                                        ->default(fn (): ?int => self::defaultMinDiscount())
                                        ->disabled(fn (?Campaign $record): bool => $record?->state === CampaignState::Ended)
                                        ->helperText('Opcjonalny próg obniżki od ceny regularnej. Po publikacji nie można go podnieść.'),

                                    DateTimePicker::make('starts_at')
                                        ->label('Początek kampanii')
                                        ->required()
                                        ->timezone((string) config('app.display_timezone'))
                                        ->disabled(fn (?Campaign $record): bool => $record?->state === CampaignState::Ended),

                                    DateTimePicker::make('ends_at')
                                        ->label('Koniec kampanii')
                                        ->required()
                                        ->after('starts_at')
                                        ->timezone((string) config('app.display_timezone'))
                                        ->disabled(fn (?Campaign $record): bool => $record?->state === CampaignState::Ended),

                                    Textarea::make('description')
                                        ->label('Opis kampanii')
                                        ->rows(4)
                                        ->maxLength(5000)
                                        ->disabled(fn (?Campaign $record): bool => $record?->state === CampaignState::Ended)
                                        ->helperText('Wyświetlany na publicznej stronie kampanii /promocje/{slug}.')
                                        ->columnSpanFull(),
                                ]),

                            Section::make('Podpięte oferty')
                                ->description('Lista ofert sklepów powiązanych z tą kampanią (pobierana przez kontrakt PublicOffers).')
                                ->visible(fn (?Campaign $record): bool => $record !== null)
                                ->schema([
                                    SchemaView::make('filament.campaigns.offers-preview')
                                        ->viewData(fn (?Campaign $record): array => self::offersPreviewData($record))
                                        ->columnSpanFull(),
                                ]),
                        ]),

                    Section::make('Stan i metadane')
                        ->columnSpan(['default' => 1, 'lg' => 1])
                        ->schema([
                            TextEntry::make('status_badge')
                                ->label('Stan kampanii')
                                ->badge()
                                ->state(fn (?Campaign $record): string => $record !== null ? self::statusLabel($record) : CampaignState::Draft->label())
                                ->color(fn (?Campaign $record): string => $record !== null ? self::statusColor($record) : StatusBadges::color(CampaignState::Draft))
                                ->icon(fn (?Campaign $record): ?Heroicon => $record !== null ? self::statusIcon($record) : StatusBadges::icon(CampaignState::Draft)),

                            TextEntry::make('public_url')
                                ->label('Adres publiczny')
                                ->state(fn (?Campaign $record): string => $record !== null ? url('/promocje/'.$record->slug) : 'Powstanie po zapisaniu i publikacji'),

                            TextEntry::make('attached_offers_count')
                                ->label('Podpięte oferty')
                                ->state(fn (?Campaign $record): string => $record !== null
                                    ? (string) (app(PublicOffers::class)->countByCampaigns([$record->id])[$record->id] ?? 0)
                                    : '0'),

                            TextEntry::make('creator_name')
                                ->label('Utworzył')
                                ->state(fn (?Campaign $record): string => $record->creator->name ?? 'brak danych')
                                ->visible(fn (?Campaign $record): bool => $record !== null),

                            TextEntry::make('created_at_display')
                                ->label('Utworzono')
                                ->state(fn (?Campaign $record): string => $record !== null
                                    ? $record->created_at->timezone((string) config('app.display_timezone'))->format('d.m.Y H:i')
                                    : 'brak danych')
                                ->visible(fn (?Campaign $record): bool => $record !== null),

                            TextEntry::make('updated_at_display')
                                ->label('Ostatnia zmiana')
                                ->state(fn (?Campaign $record): string => $record !== null
                                    ? $record->updated_at->timezone((string) config('app.display_timezone'))->format('d.m.Y H:i')
                                    : 'brak danych')
                                ->visible(fn (?Campaign $record): bool => $record !== null),
                        ]),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('starts_at', 'desc')
            ->columns([
                TextColumn::make('name')
                    ->label('Nazwa')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('badge_text')
                    ->label('Plakietka')
                    ->badge()
                    ->color('primary')
                    ->searchable(),
                TextColumn::make('window')
                    ->label('Termin')
                    ->state(fn (Campaign $record): string => self::formatWindow($record)),
                TextColumn::make('min_discount_percent')
                    ->label('Min. obniżka')
                    ->formatStateUsing(fn (int $state): string => $state.'%')
                    ->placeholder('Brak')
                    ->toggleable(),
                TextColumn::make('state')
                    ->label('Stan')
                    ->badge()
                    ->formatStateUsing(fn (Campaign $record): string => self::statusLabel($record))
                    ->color(fn (Campaign $record): string => self::statusColor($record))
                    ->icon(fn (Campaign $record): ?Heroicon => self::statusIcon($record)),
                TextColumn::make('offers_count')
                    ->label('Podpięte oferty')
                    ->state(fn (Campaign $record, mixed $livewire): int => $livewire instanceof ListCampaigns
                        ? $livewire->offerCount($record->id)
                        : (app(PublicOffers::class)->countByCampaigns([$record->id])[$record->id] ?? 0))
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('state')
                    ->label('Stan')
                    ->options([
                        CampaignState::Draft->value => CampaignState::Draft->label(),
                        CampaignState::Published->value => CampaignState::Published->label(),
                        CampaignState::Ended->value => CampaignState::Ended->label(),
                    ]),
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make()->label('Edytuj'),
                    self::publishAction(),
                    self::endAction(),
                ])->label('Akcje'),
            ]);
    }

    public static function publishAction(?Closure $after = null): Action
    {
        return Action::make('publish')
            ->label('Opublikuj')
            ->icon(Heroicon::OutlinedMegaphone)
            ->color('success')
            ->authorize('manage-users')
            ->visible(fn (Campaign $record): bool => $record->state === CampaignState::Draft)
            ->requiresConfirmation()
            ->modalHeading('Opublikuj kampanię promocyjną')
            ->modalDescription('Po publikacji sklepy będą mogły podpinać oferty do tej kampanii. Adres (slug), okno dat (zawężanie) oraz minimalny próg obniżki (podnoszenie) zostaną zablokowane.')
            ->modalSubmitActionLabel('Opublikuj')
            ->action(function (Campaign $record, Action $action) use ($after): void {
                Support::run($action, fn () => app(PublishCampaign::class)->handle(Support::user(), $record));

                if ($after !== null) {
                    $after($record);
                }
            })
            ->successNotificationTitle('Opublikowano kampanię promocyjną');
    }

    public static function endAction(?Closure $after = null): Action
    {
        return Action::make('end')
            ->label('Zakończ')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->authorize('manage-users')
            ->visible(fn (Campaign $record): bool => $record->state === CampaignState::Published)
            ->requiresConfirmation()
            ->modalHeading('Zakończ kampanię przed czasem')
            ->modalDescription('Kampania zniknie ze stron /promocje, a plakietka kampanii przestanie być wyświetlana. Aktywne promocje ofert sklepów będą działać dalej jako zwykłe promocje sklepu.')
            ->modalSubmitActionLabel('Zakończ kampanię')
            ->schema([
                TextInput::make('reason')
                    ->label('Powód zakończenia')
                    ->required()
                    ->maxLength(255),
            ])
            ->action(function (Campaign $record, array $data, Action $action) use ($after): void {
                Support::run($action, fn () => app(EndCampaign::class)->handle(
                    Support::user(),
                    $record,
                    (string) ($data['reason'] ?? ''),
                ));

                if ($after !== null) {
                    $after($record);
                }
            })
            ->successNotificationTitle('Zakończono kampanię promocyjną');
    }

    /** @param array<string, mixed> $data */
    public static function saveFromForm(array $data, ?Campaign $existing = null): Campaign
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

        $rawMin = $data['min_discount_percent'] ?? null;
        $minDiscount = ($rawMin !== null && $rawMin !== '') ? (int) $rawMin : null;

        try {
            return app(SaveCampaign::class)->handle(
                $actor,
                new CampaignData(
                    slug: is_string($data['slug'] ?? null) ? $data['slug'] : '',
                    name: is_string($data['name'] ?? null) ? $data['name'] : '',
                    description: is_string($data['description'] ?? null) ? $data['description'] : null,
                    badgeText: is_string($data['badge_text'] ?? null) ? $data['badge_text'] : '',
                    startsAt: $startsAt,
                    endsAt: $endsAt,
                    minDiscountPercent: $minDiscount,
                ),
                $existing,
            );
        } catch (ValidationException $e) {
            Notification::make()
                ->danger()
                ->title('Nie udało się zapisać kampanii')
                ->body(collect($e->errors())->flatten()->unique()->implode(' '))
                ->send();

            $prefixed = [];
            foreach ($e->errors() as $key => $messages) {
                $prefixed['data.'.$key] = $messages;
            }

            throw ValidationException::withMessages($prefixed);
        }
    }

    public static function defaultMinDiscount(): ?int
    {
        $value = app(Settings::class)->get(SettingKey::CampaignMinDiscount);
        if (! is_numeric($value)) {
            return null;
        }
        $int = (int) $value;

        return $int >= 1 && $int <= 99 ? $int : null;
    }

    public static function statusLabel(Campaign $campaign): string
    {
        return $campaign->isExpired() ? 'Wygasła' : $campaign->state->label();
    }

    public static function statusColor(Campaign $campaign): string
    {
        return $campaign->isExpired() ? 'warning' : StatusBadges::color($campaign->state);
    }

    public static function statusIcon(Campaign $campaign): ?Heroicon
    {
        return $campaign->isExpired() ? Heroicon::OutlinedClock : StatusBadges::icon($campaign->state);
    }

    public static function formatWindow(Campaign $campaign): string
    {
        $tz = (string) config('app.display_timezone');

        return $campaign->starts_at->timezone($tz)->format('d.m.Y H:i')
            .' do '
            .$campaign->ends_at->timezone($tz)->format('d.m.Y H:i');
    }

    public static function actor(): ?User
    {
        $user = Filament::auth()->user() ?? auth()->user();

        return $user instanceof User ? $user : null;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCampaigns::route('/'),
            'create' => CreateCampaign::route('/create'),
            'edit' => EditCampaign::route('/{record}/edit'),
        ];
    }

    /** @return array<string, mixed> */
    private static function offersPreviewData(?Campaign $record): array
    {
        return [
            'offers' => $record !== null ? app(PublicOffers::class)->forCampaign($record->id) : [],
            'displayTimezone' => (string) config('app.display_timezone'),
        ];
    }
}
