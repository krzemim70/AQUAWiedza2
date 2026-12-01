<?php

namespace App\Filament\Shop\Resources\Members;

use App\Domain\Shops\Access;
use App\Domain\Shops\Actions\RemoveMember;
use App\Domain\Shops\Models\Member;
use App\Domain\Shops\Models\MemberRole;
use App\Domain\Shops\Models\Shop;
use App\Filament\Shop\Resources\Members\Pages\ListMembers;
use App\Filament\Shop\Support;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/** Zespół sklepu: właściciel dodaje pracownika po adresie e-mail istniejącego konta i go usuwa. */
class MemberResource extends Resource
{
    protected static ?string $model = Member::class;

    protected static ?string $slug = 'zespol';

    protected static ?string $modelLabel = 'członek zespołu';

    protected static ?string $pluralModelLabel = 'Zespół';

    protected static string|UnitEnum|null $navigationGroup = 'Sklep';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?int $navigationSort = 2;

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

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('user'))
            ->columns([
                TextColumn::make('user.name')
                    ->label('Nazwa')
                    ->searchable(),
                TextColumn::make('user.email')
                    ->label('E-mail')
                    ->searchable(),
                TextColumn::make('role')
                    ->label('Rola')
                    ->badge()
                    ->formatStateUsing(fn (MemberRole $state): string => $state->label())
                    ->color(fn (MemberRole $state): string => $state === MemberRole::Owner ? 'primary' : 'gray')
                    ->icon(fn (MemberRole $state): Heroicon => $state === MemberRole::Owner ? Heroicon::OutlinedShieldCheck : Heroicon::OutlinedUser),
                TextColumn::make('created_at')
                    ->label('Dodano')
                    ->dateTime()
                    ->timezone((string) config('app.display_timezone'))
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('remove')
                        ->label('Usuń z zespołu')
                        ->icon(Heroicon::OutlinedTrash)
                        ->color('danger')
                        ->visible(fn (Member $r): bool => $r->role === MemberRole::Staff)
                        ->requiresConfirmation()
                        ->action(fn (Member $record, Action $action) => Support::run($action, fn () => app(RemoveMember::class)->handle(Support::user(), $record)))
                        ->successNotificationTitle('Usunięto z zespołu'),
                ])->label('Akcje'),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListMembers::route('/')];
    }
}
