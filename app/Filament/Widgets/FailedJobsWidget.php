<?php

namespace App\Filament\Widgets;

use App\Domain\Admin\Models\FailedJob;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/** Rząd 4 pulpitu `/admin`: 10 ostatnich błędów kolejki (tylko do odczytu, bez surowego `payload`). */
class FailedJobsWidget extends TableWidget
{
    protected static ?bool $isLazyLoaded = false;

    protected static ?int $sort = 5;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return Gate::allows('manage-settings');
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Ostatnie błędy kolejki')
            ->extraAttributes(['id' => 'failed-jobs'])
            ->query(
                FailedJob::query()
                    ->select(['id', 'uuid', 'connection', 'queue', 'exception', 'failed_at'])
                    ->orderByDesc('failed_at')
                    ->orderByDesc('id')
                    ->limit(10),
            )
            ->paginated(false)
            ->emptyStateHeading('Brak nieudanych zadań w kolejce')
            ->columns([
                TextColumn::make('failed_at')
                    ->label('Data błędu')
                    ->dateTime()
                    ->timezone((string) config('app.display_timezone')),
                TextColumn::make('queue')
                    ->label('Kolejka')
                    ->badge()
                    ->color('danger'),
                TextColumn::make('exception')
                    ->label('Wyjątek')
                    ->state(fn (FailedJob $record): string => Str::limit(strtok($record->exception, "\r\n") ?: $record->exception, 90))
                    ->wrap(),
            ])
            ->recordActions([
                Action::make('details')
                    ->label('Szczegóły błędu')
                    ->icon(Heroicon::OutlinedEye)
                    ->modalHeading('Szczegóły błędu kolejki')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Zamknij')
                    ->modalContent(fn (FailedJob $record): HtmlString => self::exceptionModal($record)),
            ]);
    }

    private static function exceptionModal(FailedJob $record): HtmlString
    {
        $failedAt = $record->failed_at->timezone((string) config('app.display_timezone'))->format('Y-m-d H:i:s');

        return new HtmlString(
            '<div class="space-y-3 text-sm">'
            .'<dl class="grid grid-cols-1 gap-2 sm:grid-cols-2">'
            .'<div><dt class="font-medium text-gray-500">UUID</dt><dd class="font-mono text-xs break-all">'.e($record->uuid).'</dd></div>'
            .'<div><dt class="font-medium text-gray-500">Data</dt><dd>'.e($failedAt).'</dd></div>'
            .'<div><dt class="font-medium text-gray-500">Połączenie</dt><dd>'.e($record->connection).'</dd></div>'
            .'<div><dt class="font-medium text-gray-500">Kolejka</dt><dd>'.e($record->queue).'</dd></div>'
            .'</dl>'
            .'<div><p class="mb-1 font-medium text-gray-500">Wyjątek</p>'
            .'<pre class="max-h-96 overflow-auto rounded-lg bg-gray-100 p-3 text-xs whitespace-pre-wrap dark:bg-gray-900">'.e($record->exception).'</pre>'
            .'</div>'
            .'</div>',
        );
    }
}
