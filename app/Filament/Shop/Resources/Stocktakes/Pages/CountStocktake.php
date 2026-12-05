<?php

namespace App\Filament\Shop\Resources\Stocktakes\Pages;

use App\Domain\Shops\Actions\CancelStocktake;
use App\Domain\Shops\Actions\CloseStocktake;
use App\Domain\Shops\Actions\RecordStocktakeCount;
use App\Domain\Shops\Backoffice\StocktakeCsvExporter;
use App\Domain\Shops\Data\CancelStocktakeData;
use App\Domain\Shops\Data\CloseStocktakeData;
use App\Domain\Shops\Data\RecordStocktakeCountData;
use App\Domain\Shops\EanNumber;
use App\Domain\Shops\Models\Stocktake;
use App\Domain\Shops\Models\StocktakeCountMode;
use App\Domain\Shops\Models\StocktakeLine;
use App\Filament\Shop\Pages\ShopDpa;
use App\Filament\Shop\Resources\Stocktakes\StocktakeResource;
use App\Filament\Shop\Support;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Ekran liczenia i podglądu spisu z natury:
 * jedno pole „Kod lub nazwa” (czytnik USB + Enter oraz aparat przez moduł JS),
 * filtr „Tylko niepoliczone” i bieżący podgląd ilości księgowych, ruchów oraz różnic.
 */
class CountStocktake extends ViewRecord
{
    protected static string $resource = StocktakeResource::class;

    protected string $view = 'filament.shop.resources.stocktakes.pages.count-stocktake';

    public string $scanInput = '';

    public bool $onlyUncounted = false;

    public bool $onlyDifferences = false;

    public string $listFilter = '';

    /** @var array<int, string> */
    public array $countedInputs = [];

    /** @var array<int, string> */
    public array $noteInputs = [];

    /** @var list<array{stock_item_id: int, name: string, variant: string, ean: string|null, internal_ean13: string|null, expected_qty: int, counted_qty: int|null, unit_label: string}> */
    public array $scanMatches = [];

    public ?string $scanMessage = null;

    public ?string $scanError = null;

    public ?int $lastTouchedStockItemId = null;

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        $this->authorizeAccess();
        $this->syncLineInputs();
    }

    public function updatedOnlyUncounted(): void
    {
        $this->scanMessage = null;
        $this->scanError = null;
    }

    public function getTitle(): string|Htmlable
    {
        $stocktake = $this->stocktake();

        return $stocktake->isOpen()
            ? "Liczenie: {$stocktake->name}"
            : "Arkusz spisu: {$stocktake->name}";
    }

    public function getSubheading(): string|Htmlable|null
    {
        $stocktake = $this->stocktake();

        return sprintf(
            'Data spisu: %s · Stan: %s · Zakres: %s',
            $stocktake->stocktake_date->format('d.m.Y'),
            $stocktake->state->label(),
            $stocktake->scopeLabel(),
        );
    }

    public function submitScan(): void
    {
        $this->scanError = null;
        $this->scanMessage = null;
        $this->scanMatches = [];

        $stocktake = $this->stocktake();
        if (! $stocktake->isOpen()) {
            $this->scanError = 'Ten spis nie jest już otwarty — liczenie jest zablokowane.';

            return;
        }

        if (! Support::canWriteBackoffice()) {
            $this->scanError = Support::backofficeDecision(true)->message ?? 'Brak dostępu do zapisu w module magazynu.';

            return;
        }

        $query = trim($this->scanInput);
        if ($query === '') {
            $this->scanError = 'Wpisz kod kreskowy EAN, kod 29… albo nazwę pozycji.';

            return;
        }

        $matches = $this->findMatchingLines($stocktake, $query);

        if ($matches === []) {
            $this->scanError = "Nie znaleziono pozycji „{$query}” w zakresie tego spisu.";
            $this->scanInput = '';
            $this->dispatch('stocktake-focus-input');

            return;
        }

        if (count($matches) === 1) {
            $this->scanInput = '';
            $this->incrementItem($matches[0]->stock_item_id);

            return;
        }

        $this->scanMatches = array_map(static fn (StocktakeLine $line): array => [
            'stock_item_id' => $line->stock_item_id,
            'name' => $line->stockItem->name,
            'variant' => $line->stockItem->variant,
            'ean' => $line->stockItem->ean,
            'internal_ean13' => $line->stockItem->internal_ean13,
            'expected_qty' => $line->expected_qty,
            'counted_qty' => $line->counted_qty,
            'unit_label' => $line->stockItem->unit->label(),
        ], array_slice($matches, 0, 12));

        $this->scanMessage = 'Znaleziono '.count($matches).' pasujących pozycji — wybierz właściwą, aby dodać +1.';
    }

    public function incrementItem(int $stockItemId): void
    {
        $this->scanError = null;
        $this->scanMatches = [];

        try {
            $line = app(RecordStocktakeCount::class)->handle(
                Support::user(),
                $this->stocktake(),
                new RecordStocktakeCountData(
                    stockItemId: $stockItemId,
                    qty: 1,
                    mode: StocktakeCountMode::Increment,
                ),
            );
        } catch (ValidationException $e) {
            $this->scanError = collect($e->errors())->flatten()->implode(' ');

            return;
        } catch (AuthorizationException $e) {
            $this->scanError = $e->getMessage();

            return;
        }

        $this->countedInputs[$stockItemId] = (string) ($line->counted_qty ?? 0);
        $this->lastTouchedStockItemId = $stockItemId;
        $label = $line->stockItem->name.($line->stockItem->variant !== '' ? " ({$line->stockItem->variant})" : '');
        $this->scanMessage = "Dodano +1: {$label} — policzono {$line->counted_qty} {$line->stockItem->unit->label()}.";
        $this->dispatch('stocktake-focus-input');
    }

    public function decrementItem(int $stockItemId): void
    {
        $this->scanError = null;
        $this->scanMessage = null;

        $line = StocktakeLine::query()
            ->where('stocktake_id', $this->stocktake()->id)
            ->where('stock_item_id', $stockItemId)
            ->first();

        if ($line === null) {
            return;
        }

        $current = $line->counted_qty ?? 0;
        $next = max(0, $current - 1);

        $this->recordSet($stockItemId, $next, $this->noteInputs[$stockItemId] ?? null, false);
    }

    public function saveLine(int $stockItemId): void
    {
        $this->scanError = null;
        $this->scanMessage = null;

        $rawQty = trim($this->countedInputs[$stockItemId] ?? '');
        if ($rawQty === '' || ! ctype_digit($rawQty)) {
            $this->scanError = 'Podaj nieujemną liczbę całkowitą w polu ilości policzonej.';

            return;
        }

        $note = $this->noteInputs[$stockItemId] ?? '';
        $this->recordSet($stockItemId, (int) $rawQty, $note, true);
    }

    protected function getHeaderActions(): array
    {
        $stocktake = $this->stocktake();

        return [
            Action::make('close')
                ->label('Zamknij spis')
                ->icon(Heroicon::OutlinedCheckCircle)
                ->color('success')
                ->visible(fn (): bool => Support::canWriteBackoffice() && $this->stocktake()->isOpen())
                ->requiresConfirmation()
                ->modalHeading('Zamknij spis z natury i zapisz korekty INW')
                ->modalDescription(function (): string {
                    $uncounted = $this->stocktake()->lines()->whereNull('counted_qty')->count();
                    $base = 'Różnice zostaną zapisane jako ruchy korekty INW (z uwzględnieniem sprzedaży, dostaw i zamówień od otwarcia), a powiązane oferty zostaną zsynchronizowane.';

                    return $uncounted > 0
                        ? "Uwaga: pozostało niepoliczonych pozycji: {$uncounted}. {$base}"
                        : $base;
                })
                ->schema([
                    Toggle::make('treat_uncounted_as_zero')
                        ->label('Potraktuj niepoliczone pozycje jako 0')
                        ->default(false),
                    Textarea::make('note')
                        ->label('Uwagi końcowe (opcjonalnie)')
                        ->maxLength(500),
                ])
                ->action(function (array $data, Action $action): void {
                    Support::run($action, function () use ($data): void {
                        $closed = app(CloseStocktake::class)->handle(
                            Support::user(),
                            $this->stocktake(),
                            new CloseStocktakeData(
                                treatUncountedAsZero: (bool) ($data['treat_uncounted_as_zero'] ?? false),
                                note: filled($data['note'] ?? null) ? (string) $data['note'] : null,
                            ),
                        );

                        $this->record = $closed;
                        $this->syncLineInputs();
                    });
                })
                ->successNotificationTitle('Zamknięto spis z natury i zapisano korekty INW'),
            Action::make('cancel')
                ->label('Anuluj spis')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->visible(fn (): bool => Support::canWriteBackoffice() && $this->stocktake()->isOpen())
                ->requiresConfirmation()
                ->modalHeading('Anuluj otwarty spis z natury')
                ->modalDescription('Anulowanie nie wprowadza żadnych korekt magazynowych ani zmian w ofertach.')
                ->schema([
                    Textarea::make('reason')
                        ->label('Powód anulowania (opcjonalnie)')
                        ->maxLength(500),
                ])
                ->action(function (array $data, Action $action): void {
                    Support::run($action, function () use ($data): void {
                        $cancelled = app(CancelStocktake::class)->handle(
                            Support::user(),
                            $this->stocktake(),
                            new CancelStocktakeData(
                                reason: filled($data['reason'] ?? null) ? (string) $data['reason'] : null,
                            ),
                        );

                        $this->record = $cancelled;
                    });
                })
                ->successNotificationTitle('Anulowano spis z natury'),
            Action::make('printSheet')
                ->label('Drukuj arkusz (HTML)')
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->url(fn (): string => route('shop.backoffice.stocktake-print', [
                    'shop' => Support::shop(),
                    'stocktake' => $stocktake,
                ]), shouldOpenInNewTab: true),
            Action::make('exportCsv')
                ->label('Eksport CSV')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->url(fn (): string => route('shop.backoffice.stocktake-csv', [
                    'shop' => Support::shop(),
                    'stocktake' => $stocktake,
                ])),
        ];
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $shop = Support::shop();
        $stocktake = $this->stocktake()->refresh()->load(['location', 'opener', 'closer', 'canceller']);
        $lines = $stocktake->lines()->with(['stockItem.location'])->get();

        $stockItemIds = $lines->pluck('stock_item_id')->map(static fn (mixed $id): int => (int) $id)->values()->all();
        $liveMovements = $stocktake->isClosed()
            ? []
            : $stocktake->movementsSinceSnapshot($stockItemIds);

        $sheet = StocktakeCsvExporter::buildSheet($stocktake, $lines, $liveMovements);
        $needle = mb_strtolower(trim($this->listFilter));

        $visibleRows = array_values(array_filter($sheet['rows'], function (array $row) use ($needle): bool {
            if ($this->onlyUncounted && $row['counted_qty'] !== null) {
                return false;
            }
            if ($this->onlyDifferences && ($row['diff_qty'] === null || $row['diff_qty'] === 0)) {
                return false;
            }
            if ($needle !== '') {
                $item = $row['line']->stockItem;
                $haystack = mb_strtolower(implode(' ', array_filter([
                    $item->name,
                    $item->variant,
                    $item->ean,
                    $item->internal_ean13,
                    $item->sku,
                    $row['line']->note,
                ])));

                return str_contains($haystack, $needle);
            }

            return true;
        }));

        $writeDecision = Support::backofficeDecision(true);

        return [
            'shop' => $shop,
            'stocktake' => $stocktake,
            'rows' => $visibleRows,
            'totals' => $sheet['totals'],
            'canWrite' => $writeDecision->allowed ?? false,
            'writeDecision' => $writeDecision,
            'dpaUrl' => ShopDpa::getUrl(tenant: $shop),
            'printUrl' => route('shop.backoffice.stocktake-print', ['shop' => $shop, 'stocktake' => $stocktake]),
            'csvUrl' => route('shop.backoffice.stocktake-csv', ['shop' => $shop, 'stocktake' => $stocktake]),
            'disclaimer' => Stocktake::OPERATIONAL_DISCLAIMER,
        ];
    }

    private function recordSet(int $stockItemId, int $qty, ?string $note, bool $updateNote): void
    {
        try {
            $line = app(RecordStocktakeCount::class)->handle(
                Support::user(),
                $this->stocktake(),
                new RecordStocktakeCountData(
                    stockItemId: $stockItemId,
                    qty: $qty,
                    mode: StocktakeCountMode::Set,
                    note: $note,
                    updateNote: $updateNote,
                ),
            );
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->implode(' ');
            $this->scanError = $message;
            Notification::make()->danger()->title($message)->send();

            return;
        } catch (AuthorizationException $e) {
            $this->scanError = $e->getMessage();
            Notification::make()->danger()->title($e->getMessage())->send();

            return;
        }

        $this->countedInputs[$stockItemId] = (string) ($line->counted_qty ?? 0);
        $this->noteInputs[$stockItemId] = $line->note ?? '';
        $this->lastTouchedStockItemId = $stockItemId;
        $label = $line->stockItem->name.($line->stockItem->variant !== '' ? " ({$line->stockItem->variant})" : '');
        $this->scanMessage = "Zapisano: {$label} — policzono {$line->counted_qty} {$line->stockItem->unit->label()}.";
    }

    /**
     * Szuka pozycji w zakresie bieżącego spisu: 1) dokładny `internal_ean13` (29…), 2) dokładny `ean`/`sku`, 3) fragment nazwy/wariantu/kodu.
     *
     * @return list<StocktakeLine>
     */
    private function findMatchingLines(Stocktake $stocktake, string $query): array
    {
        $base = StocktakeLine::query()
            ->with('stockItem')
            ->where('shop_id', $stocktake->shop_id)
            ->where('stocktake_id', $stocktake->id);

        $parsedId = EanNumber::parseStockItemId($query);
        if ($parsedId !== null) {
            $byInternal = (clone $base)
                ->where('stock_item_id', $parsedId)
                ->whereHas('stockItem', static fn (Builder $q) => $q->where('internal_ean13', $query))
                ->get()
                ->all();

            if ($byInternal !== []) {
                return $byInternal;
            }
        }

        $byExactCode = (clone $base)
            ->whereHas('stockItem', static function (Builder $q) use ($query): void {
                $q->where('internal_ean13', $query)
                    ->orWhere('ean', $query)
                    ->orWhere('sku', $query);
            })
            ->orderBy('id')
            ->get()
            ->all();

        if ($byExactCode !== []) {
            return $byExactCode;
        }

        $like = '%'.addcslashes($query, '%_\\').'%';

        return (clone $base)
            ->whereHas('stockItem', static function (Builder $q) use ($like): void {
                $q->where('name', 'like', $like)
                    ->orWhere('variant', 'like', $like)
                    ->orWhere('ean', 'like', $like)
                    ->orWhere('internal_ean13', 'like', $like)
                    ->orWhere('sku', 'like', $like);
            })
            ->orderBy('id')
            ->limit(25)
            ->get()
            ->all();
    }

    private function syncLineInputs(): void
    {
        $lines = $this->stocktake()->lines()->get(['stock_item_id', 'counted_qty', 'note']);
        $this->countedInputs = [];
        $this->noteInputs = [];

        foreach ($lines as $line) {
            $this->countedInputs[$line->stock_item_id] = $line->counted_qty !== null ? (string) $line->counted_qty : '';
            $this->noteInputs[$line->stock_item_id] = $line->note ?? '';
        }
    }

    private function stocktake(): Stocktake
    {
        /** @var Stocktake */
        return $this->getRecord();
    }
}
