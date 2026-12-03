<?php

namespace App\Filament\Shop\Pages;

use App\Domain\Shops\Actions\BuildCashflowReport;
use App\Domain\Shops\Models\CashflowDirection;
use App\Filament\Shop\Resources\CashflowEntries\CashflowEntryResource;
use App\Filament\Shop\Support;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use UnitEnum;

/**
 * Strona „Przychody i rozchody”: okresowe zestawienie przychodów, kosztów, VAT wg stawek,
 * szacunkowej marży oraz eksport CSV / wydruk dla księgowej (wyłącznie pomocniczo — nie stanowi KPiR).
 */
class CashflowReportPage extends Page
{
    protected static ?string $title = 'Przychody i rozchody';

    protected static ?string $slug = 'przychody-i-rozchody';

    protected static string|UnitEnum|null $navigationGroup = 'Analizy i opinie';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPresentationChartLine;

    protected static ?int $navigationSort = 3;

    protected static string|array $routeMiddleware = 'access:shop_panel';

    protected ?string $subheading = 'Zestawienie operacyjne — nie stanowi księgi podatkowej ani KPiR.';

    protected string $view = 'filament.shop.pages.cashflow-report';

    public string $fromDate = '';

    public string $toDate = '';

    public string $locationId = '';

    public static function canAccess(): bool
    {
        return Support::canReadBackoffice();
    }

    public function mount(): void
    {
        $this->setCurrentMonth();
    }

    public function setCurrentMonth(): void
    {
        $tz = (string) config('app.display_timezone', 'Europe/Warsaw');
        $now = now()->setTimezone($tz);
        $this->fromDate = $now->copy()->startOfMonth()->toDateString();
        $this->toDate = $now->copy()->endOfMonth()->toDateString();
    }

    public function setPreviousMonth(): void
    {
        $tz = (string) config('app.display_timezone', 'Europe/Warsaw');
        $prev = now()->setTimezone($tz)->startOfMonth()->subMonth();
        $this->fromDate = $prev->copy()->startOfMonth()->toDateString();
        $this->toDate = $prev->copy()->endOfMonth()->toDateString();
    }

    public function setLast30Days(): void
    {
        $tz = (string) config('app.display_timezone', 'Europe/Warsaw');
        $now = now()->setTimezone($tz);
        $this->fromDate = $now->copy()->subDays(29)->toDateString();
        $this->toDate = $now->toDateString();
    }

    protected function getHeaderActions(): array
    {
        return [
            CashflowEntryResource::manualEntryAction(CashflowDirection::Expense),
            CashflowEntryResource::manualEntryAction(CashflowDirection::Income),
            Action::make('register')
                ->label('Pełny rejestr wpisów')
                ->icon(Heroicon::OutlinedTableCells)
                ->color('gray')
                ->url(fn (): string => CashflowEntryResource::getUrl()),
            Action::make('exportCsv')
                ->label('Eksport CSV dla księgowej')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->url(fn (): string => route('shop.backoffice.cashflow-csv', [
                    'shop' => Support::shop(),
                    'from' => $this->fromDate,
                    'to' => $this->toDate,
                    'location_id' => $this->resolvedLocationId(),
                ])),
            Action::make('printReport')
                ->label('Drukuj / Zapisz PDF')
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->url(fn (): string => route('shop.backoffice.cashflow-print', [
                    'shop' => Support::shop(),
                    'from' => $this->fromDate,
                    'to' => $this->toDate,
                    'location_id' => $this->resolvedLocationId(),
                ]), shouldOpenInNewTab: true),
        ];
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $shop = Support::shop();
        $actor = Support::user();
        $tz = (string) config('app.display_timezone', 'Europe/Warsaw');
        $nowLocal = now()->setTimezone($tz);

        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->fromDate) === 1
            ? Carbon::parse($this->fromDate, $tz)->startOfDay()
            : $nowLocal->copy()->startOfMonth();
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->toDate) === 1
            ? Carbon::parse($this->toDate, $tz)->startOfDay()
            : $nowLocal->copy()->endOfMonth()->startOfDay();

        $locationId = $this->resolvedLocationId();
        $builder = app(BuildCashflowReport::class);
        $report = $builder->handle($actor, $shop, $from, $to, $locationId);
        $entries = $builder->entriesForPeriod($shop->id, $report->fromDate, $report->toDate, $locationId)
            ->reverse()
            ->take(25)
            ->values();

        $locations = $shop->locations()->orderBy('name')->get(['id', 'name']);
        $writeDecision = Support::backofficeDecision(true);

        return [
            'shop' => $shop,
            'locations' => $locations,
            'report' => $report,
            'recentEntries' => $entries,
            'canWrite' => $writeDecision->allowed ?? false,
            'writeDecision' => $writeDecision,
            'dpaUrl' => ShopDpa::getUrl(tenant: $shop),
            'registerUrl' => CashflowEntryResource::getUrl(tenant: $shop),
            'csvUrl' => route('shop.backoffice.cashflow-csv', [
                'shop' => $shop,
                'from' => $report->fromDate,
                'to' => $report->toDate,
                'location_id' => $report->locationId,
            ]),
            'printUrl' => route('shop.backoffice.cashflow-print', [
                'shop' => $shop,
                'from' => $report->fromDate,
                'to' => $report->toDate,
                'location_id' => $report->locationId,
            ]),
        ];
    }

    private function resolvedLocationId(): ?int
    {
        return $this->locationId !== '' && ctype_digit($this->locationId) ? (int) $this->locationId : null;
    }
}
