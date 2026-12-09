<?php

namespace App\Filament\Resources\ShopApplications;

use App\Domain\IdentityAccess\Actions\ApproveShopApplication;
use App\Domain\IdentityAccess\Actions\CheckShopApplicationInWhiteList;
use App\Domain\IdentityAccess\Actions\RejectShopApplication;
use App\Domain\IdentityAccess\Models\ShopApplication;
use App\Domain\Shops\Models\ShopProfile;
use App\Filament\Resources\ShopApplications\Pages\ListShopApplications;
use App\Filament\Resources\ShopApplications\Pages\ViewShopApplication;
use App\Filament\StatusBadges;
use App\Filament\Support;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class ShopApplicationResource extends Resource
{
    protected static ?string $model = ShopApplication::class;

    protected static ?string $slug = 'zgloszenia-sklepow';

    protected static ?string $modelLabel = 'zgłoszenie sklepu';

    protected static ?string $pluralModelLabel = 'Zgłoszenia sklepów';

    protected static string|UnitEnum|null $navigationGroup = 'Konta i sklepy';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'company_name';

    protected static string|Htmlable|null $navigationBadgeTooltip = 'Oczekujące zgłoszenia sklepów';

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

    public static function getNavigationBadge(): ?string
    {
        $count = ShopApplication::query()
            ->where('status', ShopApplication::PENDING)
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    /** @return string|array<string>|null */
    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'warning';
    }

    /** @return array<string> */
    public static function getGloballySearchableAttributes(): array
    {
        return ['company_name', 'nip'];
    }

    /** @return array<string, string> */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        if (! $record instanceof ShopApplication) {
            return [];
        }

        return [
            'NIP' => $record->nip,
            'Status' => self::statuses()[$record->status] ?? $record->status,
        ];
    }

    public static function getGlobalSearchResultUrl(Model $record): ?string
    {
        if (! $record instanceof ShopApplication) {
            return null;
        }

        return static::getUrl('index', ['search' => $record->nip]);
    }

    /** @return Builder<ShopApplication> */
    public static function getEloquentQuery(): Builder
    {
        return ShopApplication::query()->with(['user', 'decider']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('company_name')->label('Firma')->searchable(),
                TextColumn::make('nip')->label('NIP')->searchable(),
                TextColumn::make('profile_type')->label('Profil')->badge()
                    ->formatStateUsing(fn (?string $state): string => (ShopProfile::tryFrom((string) $state) ?? ShopProfile::Shop)->label())
                    ->color(fn (?string $state): string => StatusBadges::color(ShopProfile::tryFrom((string) $state) ?? ShopProfile::Shop))
                    ->icon(fn (?string $state): ?Heroicon => StatusBadges::icon(ShopProfile::tryFrom((string) $state) ?? ShopProfile::Shop)),
                TextColumn::make('user.email')->label('E-mail właściciela')->searchable(),
                TextColumn::make('registry_status')->label('Biała lista')->badge()
                    ->getStateUsing(fn (ShopApplication $record): string => self::registryStatusLabel($record->registry_status))
                    ->color(fn (ShopApplication $record): string => self::registryStatusColor($record->registry_status))
                    ->icon(fn (ShopApplication $record): Heroicon => self::registryStatusIcon($record->registry_status)),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (string $state): string => self::statuses()[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        ShopApplication::PENDING => 'warning',
                        ShopApplication::APPROVED => 'success',
                        ShopApplication::REJECTED => 'danger',
                        default => 'gray',
                    })
                    ->icon(fn (string $state): Heroicon => match ($state) {
                        ShopApplication::PENDING => Heroicon::OutlinedClock,
                        ShopApplication::APPROVED => Heroicon::OutlinedCheckCircle,
                        ShopApplication::REJECTED => Heroicon::OutlinedXCircle,
                        default => Heroicon::OutlinedDocumentText,
                    }),
                TextColumn::make('phone')->label('Telefon')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('address')->label('Adres')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('prohibited_species_declared_at')->label('Oświadczenie NIP/IGO')
                    ->dateTime('d.m.Y H:i')
                    ->timezone((string) config('app.display_timezone'))
                    ->placeholder('Brak')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('shop_terms_version')->label('Regulamin')
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('decision_reason')->label('Uzasadnienie')
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('decider.name')->label('Rozpatrzył')
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('decided_at')->label('Data decyzji')
                    ->dateTime()
                    ->timezone((string) config('app.display_timezone'))
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->label('Zgłoszono')
                    ->dateTime()
                    ->timezone((string) config('app.display_timezone'))
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->label('Status')->options(self::statuses()),
                SelectFilter::make('profile_type')->label('Profil')->options(ShopProfile::options()),
            ])
            ->recordActions([
                ViewAction::make()->label('Szczegóły')->authorize('manage-users'),
                ActionGroup::make(self::applicationActions())->label('Akcje'),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        $tz = (string) config('app.display_timezone');

        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 2])
                ->columnSpanFull()
                ->schema([
                    Section::make('Dane zgłoszone przez firmę')
                        ->columns(['default' => 1, 'sm' => 2])
                        ->schema([
                            TextEntry::make('company_name')->label('Firma')->columnSpanFull(),
                            TextEntry::make('nip')->label('NIP'),
                            TextEntry::make('profile_type')->label('Profil')->badge()
                                ->formatStateUsing(fn (?string $state): string => (ShopProfile::tryFrom((string) $state) ?? ShopProfile::Shop)->label())
                                ->color(fn (?string $state): string => StatusBadges::color(ShopProfile::tryFrom((string) $state) ?? ShopProfile::Shop))
                                ->icon(fn (?string $state): ?Heroicon => StatusBadges::icon(ShopProfile::tryFrom((string) $state) ?? ShopProfile::Shop)),
                            TextEntry::make('user.email')->label('E-mail właściciela'),
                            TextEntry::make('phone')->label('Telefon')->placeholder('brak danych'),
                            TextEntry::make('address')->label('Adres')->placeholder('brak danych')->columnSpanFull(),
                            TextEntry::make('status')->label('Status')->badge()
                                ->formatStateUsing(fn (string $state): string => self::statuses()[$state] ?? $state)
                                ->color(fn (string $state): string => match ($state) {
                                    ShopApplication::PENDING => 'warning',
                                    ShopApplication::APPROVED => 'success',
                                    ShopApplication::REJECTED => 'danger',
                                    default => 'gray',
                                })
                                ->icon(fn (string $state): Heroicon => match ($state) {
                                    ShopApplication::PENDING => Heroicon::OutlinedClock,
                                    ShopApplication::APPROVED => Heroicon::OutlinedCheckCircle,
                                    ShopApplication::REJECTED => Heroicon::OutlinedXCircle,
                                    default => Heroicon::OutlinedDocumentText,
                                }),
                            TextEntry::make('created_at')->label('Zgłoszono')
                                ->dateTime('d.m.Y H:i')
                                ->timezone($tz),
                            TextEntry::make('prohibited_species_declared_at')->label('Oświadczenie NIP/IGO')
                                ->dateTime('d.m.Y H:i')
                                ->timezone($tz)
                                ->placeholder('brak danych'),
                            TextEntry::make('shop_terms_version')->label('Regulamin')->placeholder('brak danych'),
                            TextEntry::make('decider.name')->label('Rozpatrzył')->placeholder('brak danych'),
                            TextEntry::make('decided_at')->label('Data decyzji')
                                ->dateTime('d.m.Y H:i')
                                ->timezone($tz)
                                ->placeholder('brak danych'),
                            TextEntry::make('decision_reason')->label('Uzasadnienie')
                                ->placeholder('brak danych')
                                ->columnSpanFull(),
                        ]),
                    Section::make('Dane z Białej listy VAT')
                        ->columns(['default' => 1, 'sm' => 2])
                        ->schema([
                            TextEntry::make('registry_status_badge')->label('Wynik sprawdzenia')->badge()
                                ->state(fn (ShopApplication $record): string => self::registryStatusLabel($record->registry_status))
                                ->color(fn (ShopApplication $record): string => self::registryStatusColor($record->registry_status))
                                ->icon(fn (ShopApplication $record): Heroicon => self::registryStatusIcon($record->registry_status)),
                            TextEntry::make('registry_vat_status')->label('Status VAT')
                                ->state(fn (ShopApplication $record): ?string => self::registryString($record, 'statusVat'))
                                ->placeholder('brak danych'),
                            TextEntry::make('registry_name')->label('Nazwa')
                                ->state(fn (ShopApplication $record): ?string => self::registryString($record, 'name'))
                                ->placeholder('brak danych')
                                ->columnSpanFull(),
                            TextEntry::make('registry_regon')->label('REGON')
                                ->state(fn (ShopApplication $record): ?string => self::registryString($record, 'regon'))
                                ->placeholder('brak danych'),
                            TextEntry::make('registry_krs')->label('KRS')
                                ->state(fn (ShopApplication $record): ?string => self::registryString($record, 'krs'))
                                ->placeholder('brak danych'),
                            TextEntry::make('registry_address')->label('Adres')
                                ->state(fn (ShopApplication $record): ?string => self::registryString($record, 'address'))
                                ->placeholder('brak danych')
                                ->columnSpanFull(),
                            TextEntry::make('registry_accounts')->label('Rachunki')
                                ->state(fn (ShopApplication $record) => self::registryAccountNumbers($record))
                                ->listWithLineBreaks()
                                ->placeholder('brak danych')
                                ->columnSpanFull(),
                            TextEntry::make('registry_checked_at')->label('Data sprawdzenia')
                                ->dateTime('d.m.Y H:i')
                                ->timezone($tz)
                                ->placeholder('brak danych'),
                            TextEntry::make('registry_request_id')->label('Identyfikator zapytania MF')
                                ->state(fn (ShopApplication $record): ?string => self::registryString($record, 'requestId'))
                                ->placeholder('brak danych'),
                            TextEntry::make('registry_error')->label('Błąd API')
                                ->state(fn (ShopApplication $record): ?string => self::registryErrorSummary($record))
                                ->visible(fn (ShopApplication $record): bool => $record->registry_status === ShopApplication::REGISTRY_ERROR)
                                ->columnSpanFull(),
                        ]),
                ]),
        ]);
    }

    /** @return list<Action> */
    public static function applicationActions(): array
    {
        return [
            Action::make('checkWhiteList')
                ->label('Sprawdź ponownie')
                ->authorize('manage-users')
                ->color('info')
                ->icon(Heroicon::OutlinedArrowPath)
                ->action(fn (ShopApplication $record, Action $action) => Support::run($action, function () use ($record): void {
                    app(CheckShopApplicationInWhiteList::class)->handle($record, Support::user());
                    $record->refresh();
                }))
                ->successNotificationTitle('Sprawdzono dane na Białej liście VAT'),
            self::decide('approve', 'Zatwierdź', false, fn ($record, $reason) => app(ApproveShopApplication::class)->handle(Support::user(), $record, $reason), true)
                ->color('success')
                ->icon(Heroicon::OutlinedCheckCircle),
            self::decide('reject', 'Odrzuć', true, fn ($record, $reason) => app(RejectShopApplication::class)->handle(Support::user(), $record, (string) $reason), false)
                ->color('danger')
                ->icon(Heroicon::OutlinedXCircle),
        ];
    }

    public static function registryStatusLabel(?string $status): string
    {
        return match ($status) {
            ShopApplication::REGISTRY_MATCH => 'Zgodna',
            ShopApplication::REGISTRY_MISMATCH => 'Nazwa się różni',
            ShopApplication::REGISTRY_NOT_FOUND => 'Brak w wykazie',
            ShopApplication::REGISTRY_INACTIVE => 'Nieaktywny VAT',
            ShopApplication::REGISTRY_ERROR => 'Błąd sprawdzenia',
            default => 'Nie sprawdzono',
        };
    }

    public static function registryStatusColor(?string $status): string
    {
        return match ($status) {
            ShopApplication::REGISTRY_MATCH => 'success',
            ShopApplication::REGISTRY_MISMATCH, ShopApplication::REGISTRY_ERROR => 'warning',
            ShopApplication::REGISTRY_NOT_FOUND, ShopApplication::REGISTRY_INACTIVE => 'danger',
            default => 'gray',
        };
    }

    public static function registryStatusIcon(?string $status): Heroicon
    {
        return match ($status) {
            ShopApplication::REGISTRY_MATCH => Heroicon::OutlinedCheckCircle,
            ShopApplication::REGISTRY_MISMATCH => Heroicon::OutlinedExclamationTriangle,
            ShopApplication::REGISTRY_NOT_FOUND => Heroicon::OutlinedXCircle,
            ShopApplication::REGISTRY_INACTIVE => Heroicon::OutlinedNoSymbol,
            ShopApplication::REGISTRY_ERROR => Heroicon::OutlinedExclamationCircle,
            default => Heroicon::OutlinedQuestionMarkCircle,
        };
    }

    /** @return array<string, string> */
    private static function statuses(): array
    {
        return [
            ShopApplication::PENDING => 'Oczekuje na weryfikację',
            ShopApplication::APPROVED => 'Zatwierdzone',
            ShopApplication::REJECTED => 'Odrzucone',
        ];
    }

    private static function decide(string $name, string $label, bool $reasonRequired, Closure $call, bool $withRegistryWarning): Action
    {
        return Action::make($name)
            ->label($label)
            ->authorize('manage-users')
            ->visible(fn (ShopApplication $record) => $record->status === ShopApplication::PENDING)
            ->requiresConfirmation()
            ->schema(fn (ShopApplication $record) => self::decisionSchema($record, $reasonRequired, $withRegistryWarning))
            ->action(fn (ShopApplication $record, array $data, Action $action) => Support::run($action, fn () => $call($record, $data['reason'] ?? null)))
            ->successNotificationTitle('Zapisano decyzję');
    }

    /** @return list<Component> */
    private static function decisionSchema(ShopApplication $record, bool $reasonRequired, bool $withRegistryWarning): array
    {
        $components = [];

        if ($withRegistryWarning && $record->registry_status !== ShopApplication::REGISTRY_MATCH) {
            $components[] = Callout::make('Brak pełnej zgodności na Białej liście VAT')
                ->warning()
                ->description(self::approvalRegistryWarning($record));
        }

        $components[] = TextInput::make('reason')
            ->label('Uzasadnienie')
            ->required($reasonRequired)
            ->maxLength(255);

        return $components;
    }

    private static function approvalRegistryWarning(ShopApplication $record): string
    {
        $label = self::registryStatusLabel($record->registry_status);

        return match ($record->registry_status) {
            ShopApplication::REGISTRY_MISMATCH => 'Wynik sprawdzenia: '.$label.'. Nazwa w wykazie MF: '.(self::registryString($record, 'name') ?? 'brak danych').' (status VAT: '.(self::registryString($record, 'statusVat') ?? 'brak danych').'). Sprawdź dane przed zatwierdzeniem.',
            ShopApplication::REGISTRY_NOT_FOUND => 'Wynik sprawdzenia: '.$label.'. Podmiot o tym NIP nie widnieje na Białej liście VAT. Firmy bez rejestracji VAT potwierdź ręcznie (np. w CEIDG lub KRS).',
            ShopApplication::REGISTRY_INACTIVE => 'Wynik sprawdzenia: '.$label.' (status VAT: '.(self::registryString($record, 'statusVat') ?? 'brak danych').'). Zweryfikuj status firmy przed zatwierdzeniem.',
            ShopApplication::REGISTRY_ERROR => 'Wynik sprawdzenia: '.$label.' ('.(self::registryErrorSummary($record) ?? 'brak danych').'). Użyj akcji „Sprawdź ponownie” lub potwierdź dane ręcznie.',
            default => 'Wynik sprawdzenia: '.$label.'. Zgłoszenie nie zostało jeszcze sprawdzone na Białej liście VAT.',
        };
    }

    private static function registryString(ShopApplication $record, string $key): ?string
    {
        $value = $record->registry_data[$key] ?? null;

        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /** @return list<string>|null */
    private static function registryAccountNumbers(ShopApplication $record): ?array
    {
        $accounts = $record->registry_data['accountNumbers'] ?? null;
        if (! is_array($accounts)) {
            return null;
        }

        $items = [];
        foreach ($accounts as $account) {
            if (is_string($account) && trim($account) !== '') {
                $items[] = trim($account);
            }
        }

        return $items !== [] ? $items : null;
    }

    private static function registryErrorSummary(ShopApplication $record): ?string
    {
        $code = self::registryString($record, 'code');
        $message = self::registryString($record, 'message');

        if ($code === null && $message === null) {
            return null;
        }

        if ($code !== null && $message !== null) {
            return $code.': '.$message;
        }

        return $code ?? $message;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListShopApplications::route('/'),
            'view' => ViewShopApplication::route('/{record}'),
        ];
    }
}
