<?php

namespace App\Filament\Shop\Resources\Suppliers\Pages;

use App\Domain\Shops\Actions\SaveSupplier;
use App\Domain\Shops\Models\Supplier;
use App\Filament\Shop\Resources\Suppliers\SupplierResource;
use App\Filament\Shop\Support;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListSuppliers extends ListRecords
{
    protected static string $resource = SupplierResource::class;

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $shopId = Support::shop()->id;

        $total = Supplier::query()->where('shop_id', $shopId)->count();
        $active = Supplier::query()->where('shop_id', $shopId)->where('active', true)->count();
        $inactive = $total - $active;

        return [
            'all' => Tab::make('Wszystkie')->badge($total),
            'active' => Tab::make('Aktywni')
                ->badge($active)
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('active', true)),
            'inactive' => Tab::make('Nieaktywni')
                ->badge($inactive)
                ->badgeColor('gray')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('active', false)),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->label('Dodaj dostawcę')
                ->visible(fn (): bool => Support::canWriteBackoffice())
                ->schema(SupplierResource::fields())
                ->action(fn (array $data, Action $action) => Support::run(
                    $action,
                    fn () => app(SaveSupplier::class)->handle(
                        Support::user(),
                        Support::shop(),
                        SupplierResource::data($data),
                    ),
                ))
                ->successNotificationTitle('Dodano dostawcę'),
        ];
    }
}
