<?php

namespace App\Filament\Shop\Resources\ServiceRequests;

use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Services\Actions\CancelServiceRequest;
use App\Domain\Shops\Services\Actions\CompleteServiceRequest;
use App\Domain\Shops\Services\Actions\DecideServiceRequest;
use App\Domain\Shops\Services\Models\ServiceMode;
use App\Domain\Shops\Services\Models\ServiceRequest;
use App\Domain\Shops\Services\Models\ServiceRequestEvent;
use App\Domain\Shops\Services\Models\ServiceRequestMessageAuthor;
use App\Domain\Shops\Services\Models\ServiceRequestState;
use App\Domain\Shops\Services\ServiceRequestMessages;
use App\Filament\Shop\Resources\ServiceRequests\Pages\ListServiceRequests;
use App\Filament\Shop\Resources\ServiceRequests\Pages\ViewServiceRequest;
use App\Filament\Shop\Support;
use App\Filament\StatusBadges;
use App\Livewire\Shop\ServiceRequestMessagesThread;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Livewire as LivewireComponent;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/** Zgłoszenia usług w panelu sklepu (`/panel-sklepu/{shop}/zgloszenia-uslug`). */
class ServiceRequestResource extends Resource
{
    protected static ?string $model = ServiceRequest::class;

    protected static ?string $slug = 'zgloszenia-uslug';

    protected static ?string $modelLabel = 'zgłoszenie usługi';

    protected static ?string $pluralModelLabel = 'Zgłoszenia usług';

    protected static ?string $navigationLabel = 'Zgłoszenia usług';

    protected static string|UnitEnum|null $navigationGroup = 'Sprzedaż';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxStack;

    protected static ?int $navigationSort = 5;

    protected static ?string $recordTitleAttribute = 'public_id';

    protected static string|Htmlable|null $navigationBadgeTooltip = 'Nowe zgłoszenia usług czekające na decyzję';

    public static function getViewAnyAuthorizationResponse(): Response
    {
        $user = Filament::auth()->user();
        $shop = Filament::getTenant();
        if (! $user instanceof User || ! $shop instanceof Shop) {
            return Response::deny('Brak dostępu do zgłoszeń usług.');
        }

        return Gate::forUser($user)->inspect('viewAny', [ServiceRequest::class, $shop]);
    }

    public static function getViewAuthorizationResponse(Model $record): Response
    {
        $user = Filament::auth()->user();
        $shop = Filament::getTenant();
        if (! $user instanceof User || ! $shop instanceof Shop || ! $record instanceof ServiceRequest || $record->shop_id !== $shop->id) {
            return Response::deny('Brak dostępu do tego zgłoszenia usługi.');
        }

        return Gate::forUser($user)->inspect('view', [$record, ServiceRequestMessageAuthor::Shop]);
    }

    public static function canViewAny(): bool
    {
        return static::getViewAnyAuthorizationResponse()->allowed();
    }

    public static function canView(Model $record): bool
    {
        return static::getViewAuthorizationResponse($record)->allowed();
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
        if (! Support::supportsServices()) {
            return null;
        }

        $shop = Filament::getTenant();
        if (! $shop instanceof Shop) {
            return null;
        }

        $newCount = ServiceRequest::query()
            ->where('shop_id', $shop->id)
            ->where('state', ServiceRequestState::New->value)
            ->count();
        $unreadCount = app(ServiceRequestMessages::class)->unreadCountForShop($shop->id);

        if ($newCount === 0 && $unreadCount === 0) {
            return null;
        }
        if ($unreadCount === 0) {
            return (string) $newCount;
        }
        if ($newCount === 0) {
            return "{$unreadCount} wiad.";
        }

        return "{$newCount} · {$unreadCount} wiad.";
    }

    public static function getNavigationBadgeTooltip(): string|Htmlable|null
    {
        if (! Support::supportsServices()) {
            return null;
        }

        $shop = Filament::getTenant();
        if (! $shop instanceof Shop) {
            return static::$navigationBadgeTooltip;
        }

        $newCount = ServiceRequest::query()
            ->where('shop_id', $shop->id)
            ->where('state', ServiceRequestState::New->value)
            ->count();
        $unreadCount = app(ServiceRequestMessages::class)->unreadCountForShop($shop->id);

        if ($unreadCount === 0) {
            return 'Nowe zgłoszenia usług czekające na decyzję';
        }
        if ($newCount === 0) {
            return "Nieprzeczytane wiadomości od klientów: {$unreadCount}";
        }

        return "Nowe zgłoszenia: {$newCount}; nieprzeczytane wiadomości: {$unreadCount}";
    }

    /** @return string|array<string>|null */
    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'warning';
    }

    public static function table(Table $table): Table
    {
        $tz = (string) config('app.display_timezone');

        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['shop', 'contact', 'offer'])->withCount([
                'messages as unread_customer_messages_count' => static function ($q): void {
                    $q->where('author_role', ServiceRequestMessageAuthor::Customer->value)
                        ->whereNull('read_at')
                        ->whereNull('pseudonymized_at');
                },
            ]))
            ->columns([
                TextColumn::make('public_id')
                    ->label('Numer')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('service_title')
                    ->label('Usługa')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('state')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (ServiceRequestState $state): string => $state->label())
                    ->color(fn (ServiceRequestState $state): string => StatusBadges::color($state))
                    ->icon(fn (ServiceRequestState $state): ?Heroicon => StatusBadges::icon($state)),
                TextColumn::make('customer')
                    ->label('Klient')
                    ->getStateUsing(function (ServiceRequest $r): ?string {
                        if (! $r->contactVisible()) {
                            return null;
                        }
                        $name = $r->contact?->name;
                        if ($name === null) {
                            return null;
                        }

                        return $r->isGuest() ? "{$name} (gość)" : $name;
                    })
                    ->description(function (ServiceRequest $r): ?string {
                        if (! $r->contactVisible()) {
                            return null;
                        }
                        $count = (int) ($r->getAttribute('unread_customer_messages_count') ?? 0);

                        return $count > 0 ? "Nieprzeczytane wiadomości: {$count}" : null;
                    })
                    ->placeholder('Dane usunięte'),
                TextColumn::make('city')
                    ->label('Miejscowość')
                    ->searchable(),
                TextColumn::make('preferred_date')
                    ->label('Preferowana data')
                    ->date('d.m.Y')
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label('Złożone')
                    ->dateTime('d.m.Y H:i')
                    ->timezone($tz)
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('state')
                    ->label('Status')
                    ->options(ServiceRequestState::options()),
                Filter::make('unread_messages')
                    ->label('Nieprzeczytane wiadomości')
                    ->query(function (Builder $query) {
                        $now = now();

                        return $query->whereNull('pseudonymized_at')
                            ->where(static function ($q) use ($now): void {
                                $q->whereNull('pseudonymize_at')
                                    ->orWhere('pseudonymize_at', '>', $now);
                            })
                            ->whereHas('messages', static function ($q): void {
                                $q->where('author_role', ServiceRequestMessageAuthor::Customer->value)
                                    ->whereNull('read_at')
                                    ->whereNull('pseudonymized_at');
                            });
                    }),
            ])
            ->recordActions([
                Action::make('view')
                    ->label('Szczegóły')
                    ->icon(Heroicon::OutlinedEye)
                    ->url(fn (ServiceRequest $r): string => self::getUrl('view', ['record' => $r])),
                ActionGroup::make(self::actions())->label('Akcje'),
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
                            Section::make('Szczegóły zgłoszenia')
                                ->columns(['default' => 1, 'sm' => 2])
                                ->schema([
                                    TextEntry::make('public_id')->label('Numer zgłoszenia'),
                                    TextEntry::make('service_title')->label('Usługa'),
                                    TextEntry::make('price_snapshot')
                                        ->label('Cena orientacyjna')
                                        ->getStateUsing(fn (ServiceRequest $r): string => self::formatPrice($r)),
                                    TextEntry::make('service_mode')
                                        ->label('Tryb realizacji')
                                        ->formatStateUsing(fn (ServiceMode $state): string => $state->label()),
                                    TextEntry::make('city')->label('Miejscowość'),
                                    TextEntry::make('preferred_date')
                                        ->label('Preferowana data')
                                        ->date('d.m.Y')
                                        ->placeholder('brak danych'),
                                    TextEntry::make('preferred_time_note')
                                        ->label('Preferowana pora')
                                        ->getStateUsing(fn (ServiceRequest $r): ?string => $r->contactVisible() ? $r->preferred_time_note : null)
                                        ->placeholder('brak danych'),
                                    TextEntry::make('tank_volume_l')
                                        ->label('Pojemność akwarium')
                                        ->formatStateUsing(fn (mixed $state): string => is_numeric($state) ? ((int) $state).' l' : 'brak danych')
                                        ->placeholder('brak danych'),
                                    TextEntry::make('description')
                                        ->label('Opis zlecenia')
                                        ->getStateUsing(fn (ServiceRequest $r): ?string => $r->contactVisible() ? $r->description : null)
                                        ->placeholder(fn (ServiceRequest $r): string => $r->contactVisible() ? 'brak danych' : 'Dane usunięte po okresie przechowywania')
                                        ->columnSpanFull(),
                                    TextEntry::make('rejection_reason')
                                        ->label('Powód odrzucenia')
                                        ->getStateUsing(fn (ServiceRequest $r): ?string => $r->contactVisible() ? $r->rejection_reason : null)
                                        ->visible(fn (ServiceRequest $r): bool => $r->state === ServiceRequestState::Rejected)
                                        ->placeholder('Dane usunięte po okresie przechowywania')
                                        ->columnSpanFull(),
                                    TextEntry::make('cancellation_reason')
                                        ->label('Powód anulowania')
                                        ->getStateUsing(fn (ServiceRequest $r): ?string => $r->contactVisible() ? $r->cancellation_reason : null)
                                        ->visible(fn (ServiceRequest $r): bool => $r->state === ServiceRequestState::Cancelled)
                                        ->placeholder('Dane usunięte po okresie przechowywania')
                                        ->columnSpanFull(),
                                ]),
                            Section::make('Dane kontaktowe klienta')
                                ->columns(['default' => 1, 'sm' => 2])
                                ->schema([
                                    TextEntry::make('contact_name')
                                        ->label('Imię / nazwa')
                                        ->getStateUsing(fn (ServiceRequest $r): ?string => $r->contactVisible() ? $r->contact?->name : null)
                                        ->placeholder('Dane usunięte po okresie przechowywania'),
                                    TextEntry::make('customer_type')
                                        ->label('Typ zgłoszenia')
                                        ->getStateUsing(fn (ServiceRequest $r): string => $r->isGuest() ? 'Gość (bez konta)' : 'Zalogowany użytkownik'),
                                    TextEntry::make('contact_email')
                                        ->label('E-mail')
                                        ->getStateUsing(fn (ServiceRequest $r): ?string => $r->contactVisible() ? $r->contact?->email : null)
                                        ->placeholder('brak danych'),
                                    TextEntry::make('contact_phone')
                                        ->label('Telefon')
                                        ->getStateUsing(fn (ServiceRequest $r): ?string => $r->contactVisible() ? $r->contact?->phone : null)
                                        ->placeholder('brak danych'),
                                    TextEntry::make('contact_address')
                                        ->label('Adres')
                                        ->getStateUsing(fn (ServiceRequest $r): ?string => $r->contactVisible() ? $r->contact?->address : null)
                                        ->placeholder('brak danych')
                                        ->columnSpanFull(),
                                ]),
                            Section::make('Wiadomości z klientem')
                                ->schema([
                                    LivewireComponent::make(ServiceRequestMessagesThread::class),
                                ]),
                            Section::make('Historia zdarzeń')
                                ->schema([
                                    RepeatableEntry::make('history')
                                        ->hiddenLabel()
                                        ->getStateUsing(fn (ServiceRequest $r): array => $r->events()->with('actor')->get()->map(fn (ServiceRequestEvent $e): array => [
                                            'at' => $e->occurred_at->timezone($tz)->format('d.m.Y H:i'),
                                            'state' => $e->to_state->label(),
                                            'actor' => $e->actor->name ?? 'system',
                                            'reason' => $e->reason ?? 'brak danych',
                                        ])->all())
                                        ->schema([
                                            TextEntry::make('at')->label('Kiedy'),
                                            TextEntry::make('state')->label('Stan'),
                                            TextEntry::make('actor')->label('Kto'),
                                            TextEntry::make('reason')->label('Powód'),
                                        ])
                                        ->columns(['default' => 1, 'sm' => 2, 'lg' => 4]),
                                ]),
                        ]),
                    Section::make('Status i terminy')
                        ->columnSpan(['default' => 1, 'lg' => 1])
                        ->schema([
                            TextEntry::make('state')
                                ->label('Status')
                                ->badge()
                                ->formatStateUsing(fn (ServiceRequestState $state): string => $state->label())
                                ->color(fn (ServiceRequestState $state): string => StatusBadges::color($state))
                                ->icon(fn (ServiceRequestState $state): ?Heroicon => StatusBadges::icon($state)),
                            TextEntry::make('created_at')
                                ->label('Złożone')
                                ->dateTime('d.m.Y H:i')
                                ->timezone($tz),
                            TextEntry::make('decided_at')
                                ->label('Decyzja')
                                ->dateTime('d.m.Y H:i')
                                ->timezone($tz)
                                ->placeholder('brak danych'),
                            TextEntry::make('finished_at')
                                ->label('Zakończone')
                                ->dateTime('d.m.Y H:i')
                                ->timezone($tz)
                                ->placeholder('brak danych'),
                            TextEntry::make('version')->label('Wersja'),
                        ]),
                ]),
        ]);
    }

    /**
     * Czynności sterowane przez ServiceRequestPolicy.
     *
     * @return list<Action>
     */
    public static function actions(): array
    {
        return [
            Action::make('accept')
                ->label('Przyjmij zgłoszenie')
                ->icon(Heroicon::OutlinedCheckCircle)
                ->color('success')
                ->visible(fn (ServiceRequest $r): bool => Gate::forUser(Support::user())->allows('decide', $r))
                ->requiresConfirmation()
                ->extraAttributes(['style' => 'min-height: 44px'])
                ->action(fn (ServiceRequest $record, Action $action) => Support::run(
                    $action,
                    fn () => app(DecideServiceRequest::class)->handle(Support::user(), $record, true),
                ))
                ->successNotificationTitle('Przyjęto zgłoszenie usługi'),
            Action::make('reject')
                ->label('Odrzuć zgłoszenie')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->visible(fn (ServiceRequest $r): bool => Gate::forUser(Support::user())->allows('decide', $r))
                ->extraAttributes(['style' => 'min-height: 44px'])
                ->schema([
                    Textarea::make('rejection_reason')
                        ->label('Powód odrzucenia')
                        ->required()
                        ->minLength(3)
                        ->maxLength(500),
                ])
                ->action(fn (ServiceRequest $record, array $data, Action $action) => Support::run(
                    $action,
                    fn () => app(DecideServiceRequest::class)->handle(
                        Support::user(),
                        $record,
                        false,
                        is_string($data['rejection_reason'] ?? null) ? $data['rejection_reason'] : null,
                    ),
                ))
                ->successNotificationTitle('Odrzucono zgłoszenie usługi'),
            Action::make('complete')
                ->label('Oznacz jako zrealizowane')
                ->icon(Heroicon::OutlinedCheckBadge)
                ->color('success')
                ->visible(fn (ServiceRequest $r): bool => Gate::forUser(Support::user())->allows('complete', $r))
                ->extraAttributes(['style' => 'min-height: 44px'])
                ->schema([
                    Textarea::make('note')
                        ->label('Notatka (opcjonalnie)')
                        ->maxLength(500),
                ])
                ->action(fn (ServiceRequest $record, array $data, Action $action) => Support::run(
                    $action,
                    fn () => app(CompleteServiceRequest::class)->handle(
                        Support::user(),
                        $record,
                        is_string($data['note'] ?? null) ? $data['note'] : null,
                    ),
                ))
                ->successNotificationTitle('Oznaczono zgłoszenie jako zrealizowane'),
            Action::make('cancel')
                ->label('Anuluj zgłoszenie')
                ->icon(Heroicon::OutlinedNoSymbol)
                ->color('danger')
                ->visible(fn (ServiceRequest $r): bool => Gate::forUser(Support::user())->allows('cancel', $r))
                ->extraAttributes(['style' => 'min-height: 44px'])
                ->schema([
                    Textarea::make('reason')
                        ->label('Powód anulowania')
                        ->required()
                        ->minLength(3)
                        ->maxLength(500),
                ])
                ->action(fn (ServiceRequest $record, array $data, Action $action) => Support::run(
                    $action,
                    fn () => app(CancelServiceRequest::class)->handle(
                        Support::user(),
                        $record,
                        is_string($data['reason'] ?? null) ? $data['reason'] : null,
                    ),
                ))
                ->successNotificationTitle('Anulowano zgłoszenie usługi'),
        ];
    }

    public static function formatPrice(ServiceRequest $request): string
    {
        $from = Support::money($request->price_from_grosze);
        $unit = $request->price_unit->unitSuffix();
        if ($request->price_to_grosze !== null && $request->price_to_grosze > $request->price_from_grosze) {
            return $from.' do '.Support::money($request->price_to_grosze).' / '.$unit;
        }

        return 'od '.$from.' / '.$unit;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListServiceRequests::route('/'),
            'view' => ViewServiceRequest::route('/{record}'),
        ];
    }
}
