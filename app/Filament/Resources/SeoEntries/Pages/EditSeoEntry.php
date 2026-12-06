<?php

namespace App\Filament\Resources\SeoEntries\Pages;

use App\Domain\Seo\Actions\DeleteSeoEntry;
use App\Domain\Seo\Actions\RestoreSeoEntryVersion;
use App\Domain\Seo\Models\SeoEntry;
use App\Domain\Seo\Models\SeoEntryVersion;
use App\Filament\Resources\SeoEntries\SeoEntryResource;
use App\Filament\Support;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;

class EditSeoEntry extends EditRecord
{
    protected static string $resource = SeoEntryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('versionHistory')
                ->label('Historia wersji')
                ->color('gray')
                ->authorize(fn (): bool => Gate::allows('manage-settings'))
                ->modalHeading('Historia wersji metadanych SEO')
                ->modalWidth(Width::FourExtraLarge)
                ->modalSubmitActionLabel('Przywróć wybraną wersję')
                ->modalCancelActionLabel('Zamknij')
                ->modalContent(fn (): HtmlString => $this->renderHistoryTable())
                ->schema([
                    Select::make('version')
                        ->label('Wersja do przywrócenia')
                        ->options(fn (): array => $this->versionOptions())
                        ->required(),
                    TextInput::make('reason')
                        ->label('Powód przywrócenia')
                        ->required()
                        ->maxLength(255),
                ])
                ->action(function (array $data, Action $action): void {
                    /** @var SeoEntry $entry */
                    $entry = $this->getRecord();
                    Support::run($action, function () use ($entry, $data): void {
                        app(RestoreSeoEntryVersion::class)->handle(
                            Support::user(),
                            $entry,
                            (int) ($data['version'] ?? 0),
                            (string) ($data['reason'] ?? ''),
                        );
                    });

                    $entry->refresh();
                    $this->fillForm();
                })
                ->successNotificationTitle('Przywrócono wybraną wersję jako nową wersję'),

            Action::make('restoreDefaults')
                ->label('Przywróć domyślne')
                ->color('danger')
                ->authorize(fn (): bool => Gate::allows('manage-settings'))
                ->requiresConfirmation()
                ->modalHeading('Przywróć domyślne metadane')
                ->modalDescription('Nadpisanie SEO i jego historia wersji zostaną usunięte, a strona wróci do domyślnego tytułu i opisu z kodu lub katalogu.')
                ->schema([
                    TextInput::make('reason')
                        ->label('Powód usunięcia')
                        ->required()
                        ->maxLength(255),
                ])
                ->action(function (array $data, Action $action): void {
                    /** @var SeoEntry $entry */
                    $entry = $this->getRecord();
                    Support::run($action, fn () => app(DeleteSeoEntry::class)->handle(
                        Support::user(),
                        $entry,
                        (string) ($data['reason'] ?? ''),
                    ));
                })
                ->successNotificationTitle('Przywrócono domyślne metadane')
                ->successRedirectUrl(SeoEntryResource::getUrl('index')),
        ];
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return 'Zapisano nową wersję metadanych SEO';
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();
        if ($record instanceof SeoEntry && $record->kind === SeoEntry::KIND_CATALOG && $record->area !== null && $record->legacy_id !== null) {
            $data['catalog_key'] = "{$record->area->value}:{$record->legacy_id}";
        }
        $data['reason'] = '';

        return $data;
    }

    /** @param array<string, mixed> $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var SeoEntry $record */
        $saved = SeoEntryResource::saveFromForm($data, $record);
        $record->refresh();
        if (is_array($this->data)) {
            $this->data['reason'] = '';
        }

        return $saved;
    }

    /** @return array<int, string> */
    private function versionOptions(): array
    {
        /** @var SeoEntry $entry */
        $entry = $this->getRecord();

        return $entry->versions()
            ->get()
            ->mapWithKeys(fn (SeoEntryVersion $v): array => [
                $v->version => "Wersja {$v->version}: {$v->title} ({$v->reason})",
            ])
            ->all();
    }

    private function renderHistoryTable(): HtmlString
    {
        /** @var SeoEntry $entry */
        $entry = $this->getRecord();
        $versions = $entry->versions()->with('author')->get();
        $tz = (string) config('app.display_timezone');

        if ($versions->isEmpty()) {
            return new HtmlString('<p class="text-sm text-gray-500">Brak zapisanych wersji.</p>');
        }

        $rows = $versions->map(function (SeoEntryVersion $v) use ($tz): string {
            $when = e($v->created_at->timezone($tz)->format('Y-m-d H:i'));
            $author = e($v->author->name ?? 'brak danych');
            $reason = e($v->reason);
            $title = e($v->title);
            $description = e($v->description);

            return '<tr class="border-b border-gray-200 align-top dark:border-gray-700">'
                ."<td class=\"px-3 py-2 font-semibold whitespace-nowrap\">v{$v->version}</td>"
                ."<td class=\"px-3 py-2 whitespace-nowrap\">{$when}</td>"
                ."<td class=\"px-3 py-2 whitespace-nowrap\">{$author}</td>"
                ."<td class=\"px-3 py-2\">{$reason}</td>"
                ."<td class=\"px-3 py-2\">{$title}</td>"
                ."<td class=\"px-3 py-2\">{$description}</td>"
                .'</tr>';
        })->implode('');

        return new HtmlString(
            '<div class="overflow-x-auto">'
            .'<table class="w-full text-left text-sm">'
            .'<thead><tr class="border-b border-gray-300 dark:border-gray-600">'
            .'<th class="px-3 py-2">Wersja</th>'
            .'<th class="px-3 py-2">Kiedy</th>'
            .'<th class="px-3 py-2">Autor</th>'
            .'<th class="px-3 py-2">Powód</th>'
            .'<th class="px-3 py-2">Tytuł</th>'
            .'<th class="px-3 py-2">Opis</th>'
            .'</tr></thead>'
            .'<tbody>'.$rows.'</tbody>'
            .'</table>'
            .'</div>',
        );
    }
}
