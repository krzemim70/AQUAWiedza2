<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListUsers extends ListRecords
{
    protected static string $resource = UserResource::class;

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $now = now();

        $total = User::query()->count();
        $active = User::query()->whereNull('suspended_at')->whereNotNull('email_verified_at')->count();
        $fishroom = User::query()->where('fishroom_ends_at', '>', $now)->count();
        $pending = User::query()->whereNull('suspended_at')->whereNull('email_verified_at')->count();
        $suspended = User::query()->whereNotNull('suspended_at')->count();

        return [
            'all' => Tab::make('Wszystkie')
                ->badge($total),
            'active' => Tab::make('Aktywne')
                ->badge($active)
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNull('suspended_at')->whereNotNull('email_verified_at')),
            'fishroom' => Tab::make('Fishroom')
                ->badge($fishroom)
                ->badgeColor('primary')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('fishroom_ends_at', '>', now())),
            'pending' => Tab::make('Oczekują na aktywację')
                ->badge($pending)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNull('suspended_at')->whereNull('email_verified_at')),
            'suspended' => Tab::make('Zawieszone')
                ->badge($suspended)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNotNull('suspended_at')),
        ];
    }
}
