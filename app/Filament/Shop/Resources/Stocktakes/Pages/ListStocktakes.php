<?php

namespace App\Filament\Shop\Resources\Stocktakes\Pages;

use App\Domain\Shops\Actions\OpenStocktake;
use App\Domain\Shops\Data\OpenStocktakeData;
use App\Domain\Shops\Models\Stocktake;
use App\Domain\Shops\Models\StocktakeScope;
use App\Domain\Shops\Models\StocktakeState;
use App\Filament\Shop\Resources\Stocktakes\StocktakeResource;
use App\Filament\Shop\Support;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class ListStocktakes extends ListRecords
{
    protected static string $resource = StocktakeResource::class;

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $shopId = Support::shop()->id;
        $base = Stocktake::query()->where('shop_id', $shopId);

        $total = (clone $base)->count();
        $open = (clone $base)->where('state', StocktakeState::Open->value)->count();
        $closed = (clone $base)->where('state', StocktakeState::Closed->value)->count();
        $cancelled = (clone $base)->where('state', StocktakeState::Cancelled->value)->count();

        return [
            'all' => Tab::make('Wszystkie')->badge($total),
            'open' => Tab::make('Otwarte')
                ->badge($open)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('state', StocktakeState::Open->value)),
            'closed' => Tab::make('Zamknięte')
                ->badge($closed)
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('state', StocktakeState::Closed->value)),
            'cancelled' => Tab::make('Anulowane')
                ->badge($cancelled)
                ->badgeColor('gray')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('state', StocktakeState::Cancelled->value)),
        ];
    }

    protected function getHeaderActions(): array
    {
        $tz = (string) config('app.display_timezone', 'Europe/Warsaw');
        $today = now()->setTimezone($tz);

        return [
            Action::make('openStocktake')
                ->label('Otwórz nowy spis')
                ->icon(Heroicon::OutlinedPlusCircle)
                ->visible(fn (): bool => Support::canWriteBackoffice())
                ->schema([
                    TextInput::make('name')
                        ->label('Nazwa spisu')
                        ->default('Spis z natury '.$today->format('d.m.Y'))
                        ->required()
                        ->maxLength(120),
                    DatePicker::make('stocktake_date')
                        ->label('Data spisu')
                        ->default($today->toDateString())
                        ->required(),
                    Select::make('location_id')
                        ->label('Placówka (puste = cały sklep)')
                        ->options(fn (): array => Support::shop()->locations()->orderBy('name')->pluck('name', 'id')->all())
                        ->placeholder('Cały sklep (wszystkie placówki)'),
                    Select::make('scope_type')
                        ->label('Zakres kartoteki')
                        ->options([
                            StocktakeScope::All->value => StocktakeScope::All->label(),
                            StocktakeScope::Categories->value => StocktakeScope::Categories->label(),
                        ])
                        ->default(StocktakeScope::All->value)
                        ->live()
                        ->required(),
                    CheckboxList::make('scope_categories')
                        ->label('Wybierz kategorie do spisu')
                        ->options(StocktakeScope::categoryOptions())
                        ->visible(fn (Get $get): bool => $get('scope_type') === StocktakeScope::Categories->value)
                        ->required(fn (Get $get): bool => $get('scope_type') === StocktakeScope::Categories->value)
                        ->columns(2),
                    Textarea::make('note')
                        ->label('Uwagi (opcjonalnie)')
                        ->maxLength(500),
                ])
                ->action(function (array $data, Action $action): mixed {
                    /** @var Stocktake|null $opened */
                    $opened = null;
                    $rawCategories = is_array($data['scope_categories'] ?? null) ? $data['scope_categories'] : [];
                    $categories = array_values(array_map('strval', $rawCategories));

                    Support::run($action, function () use ($data, $categories, &$opened): void {
                        $opened = app(OpenStocktake::class)->handle(
                            Support::user(),
                            Support::shop(),
                            new OpenStocktakeData(
                                name: (string) $data['name'],
                                stocktakeDate: Carbon::parse((string) $data['stocktake_date']),
                                scope: StocktakeScope::from((string) ($data['scope_type'] ?? StocktakeScope::All->value)),
                                categories: $categories,
                                locationId: filled($data['location_id'] ?? null) ? (int) $data['location_id'] : null,
                                note: filled($data['note'] ?? null) ? (string) $data['note'] : null,
                            ),
                        );
                    });

                    if ($opened instanceof Stocktake) {
                        return redirect()->to(StocktakeResource::getUrl('view', ['record' => $opened]));
                    }

                    return null;
                })
                ->successNotificationTitle('Otwarto spis z natury z migawką stanów'),
        ];
    }
}
