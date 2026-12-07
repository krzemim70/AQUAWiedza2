<?php

namespace App\Filament\Resources\ShopApplications;

use App\Domain\IdentityAccess\Actions\ApproveShopApplication;
use App\Domain\IdentityAccess\Actions\RejectShopApplication;
use App\Domain\IdentityAccess\Models\ShopApplication;
use App\Domain\Shops\Models\ShopProfile;
use App\Filament\Resources\ShopApplications\Pages\ListShopApplications;
use App\Filament\StatusBadges;
use App\Filament\Support;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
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

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['user', 'decider']))
            ->columns([
                TextColumn::make('company_name')->label('Firma')->searchable(),
                TextColumn::make('nip')->label('NIP')->searchable(),
                TextColumn::make('profile_type')->label('Profil')->badge()
                    ->formatStateUsing(fn (?string $state): string => (ShopProfile::tryFrom((string) $state) ?? ShopProfile::Shop)->label())
                    ->color(fn (?string $state): string => StatusBadges::color(ShopProfile::tryFrom((string) $state) ?? ShopProfile::Shop))
                    ->icon(fn (?string $state): ?Heroicon => StatusBadges::icon(ShopProfile::tryFrom((string) $state) ?? ShopProfile::Shop)),
                TextColumn::make('user.email')->label('E-mail właściciela')->searchable(),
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
                ActionGroup::make([
                    self::decide('approve', 'Zatwierdź', false, fn ($record, $reason) => app(ApproveShopApplication::class)->handle(Support::user(), $record, $reason))
                        ->color('success')
                        ->icon(Heroicon::OutlinedCheckCircle),
                    self::decide('reject', 'Odrzuć', true, fn ($record, $reason) => app(RejectShopApplication::class)->handle(Support::user(), $record, (string) $reason))
                        ->color('danger')
                        ->icon(Heroicon::OutlinedXCircle),
                ])->label('Akcje'),
            ]);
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

    private static function decide(string $name, string $label, bool $reasonRequired, Closure $call): Action
    {
        return Action::make($name)
            ->label($label)
            ->authorize('manage-users')
            ->visible(fn (ShopApplication $record) => $record->status === ShopApplication::PENDING)
            ->requiresConfirmation()
            ->schema([TextInput::make('reason')->label('Uzasadnienie')->required($reasonRequired)->maxLength(255)])
            ->action(fn (ShopApplication $record, array $data, Action $action) => Support::run($action, fn () => $call($record, $data['reason'] ?? null)))
            ->successNotificationTitle('Zapisano decyzję');
    }

    public static function getPages(): array
    {
        return ['index' => ListShopApplications::route('/')];
    }
}
