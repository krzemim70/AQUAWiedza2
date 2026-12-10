<?php

namespace App\Filament\Resources\Photos;

use App\Domain\KnowledgeBase\Actions\ApprovePhotos;
use App\Domain\KnowledgeBase\Actions\RemoveCatalogPhoto;
use App\Domain\KnowledgeBase\Actions\SavePhoto;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\KnowledgeBase\Models\ShopPhotoStatus;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Filament\Resources\Photos\Pages\ListPhotos;
use App\Filament\Support;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use UnitEnum;

class PhotoResource extends Resource
{
    protected static ?string $model = Photo::class;

    protected static ?string $slug = 'zdjecia';

    protected static ?string $modelLabel = 'zdjęcie';

    protected static ?string $pluralModelLabel = 'Zdjęcia katalogu';

    protected static string|UnitEnum|null $navigationGroup = 'Baza wiedzy';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPhoto;

    protected static ?int $navigationSort = 2;

    protected static string|Htmlable|null $navigationBadgeTooltip = 'Niezatwierdzone zdjęcia katalogu';

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', Photo::class);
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
        $count = Photo::query()->where('verified', false)->count();

        return $count > 0 ? (string) $count : null;
    }

    /** @return string|array<string>|null */
    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'warning';
    }

    /** @return Builder<Photo> */
    public static function getEloquentQuery(): Builder
    {
        return Photo::query()
            ->with(['record.activeEntry', 'reports.reporter'])
            ->withCount('reports');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                ImageColumn::make('preview')->label('Miniatura')->disk('public')->size(64)
                    ->state(fn (Photo $record): ?string => $record->url ? url($record->url) : $record->file_path)
                    ->placeholder('brak')
                    ->alt(fn (Photo $record): string => 'Zdjęcie: '.($record->record->activeEntry?->label() ?? $record->record->legacy_id))
                    ->extraImgAttributes(['loading' => 'lazy', 'referrerpolicy' => 'no-referrer']),
                TextColumn::make('record.legacy_id')->label('ID rekordu')->searchable(),
                TextColumn::make('name')->label('Nazwa')->state(fn (Photo $record): ?string => $record->record->activeEntry?->label())->placeholder('brak danych'),
                TextColumn::make('status_label')->label('Status')->badge()
                    ->state(fn (Photo $record): string => self::statusLabel($record))
                    ->description(fn (Photo $record): ?string => $record->verified && ! $record->hasLicence() ? 'Brak licencji (niepubliczne)' : null)
                    ->color(fn (string $state): string => match ($state) {
                        'Zatwierdzone' => 'success',
                        'Od sklepu' => 'info',
                        'Oczekuje', 'Testowe' => 'warning',
                        'Odrzucone' => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('source_label')
                    ->label('Źródło')
                    ->state(fn (Photo $record): string => $record->isFromShop()
                        ? 'Sklep: '.($record->shop_name ?? (string) $record->shop_id)
                        : ($record->is_test ? 'Testowe' : 'Redakcja'))
                    ->wrap()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('author')->label('Autor')->placeholder('brak danych')->wrap()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('licence')->label('Licencja')->placeholder('brak danych')->wrap()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('source_url')->label('Adres źródła')->limit(40)->placeholder('brak danych')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('reports_count')
                    ->label('Zgłoszenia')
                    ->badge()
                    ->color(fn (int $state): string => $state > 0 ? 'danger' : 'gray')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('area')
                    ->label('Obszar')
                    ->options(collect(Area::cases())->mapWithKeys(fn (Area $a): array => [$a->value => $a->label()])->all())
                    ->query(fn (Builder $query, array $data) => $query->when(
                        $data['value'] ?? null,
                        fn ($q, string $area) => $q->whereHas('record', fn ($r) => $r->where('area', $area)),
                    )),
                TernaryFilter::make('verified')->label('Status zdjęcia')->placeholder('Wszystkie')
                    ->trueLabel('Zatwierdzone')->falseLabel('Niezatwierdzone'),
                Filter::make('from_shops')
                    ->label('Od sklepów')
                    ->toggle()
                    ->query(fn (Builder $query) => $query->whereNotNull('shop_id')),
                Filter::make('shop_pending')
                    ->label('Oczekuje')
                    ->toggle()
                    ->query(fn (Builder $query) => $query
                        ->whereNotNull('shop_id')
                        ->where('shop_status', ShopPhotoStatus::Pending->value)),
                Filter::make('has_reports')
                    ->label('Ze zgłoszeniami')
                    ->toggle()
                    ->query(fn (Builder $query) => $query->has('reports')),
            ])
            ->headerActions([
                Action::make('uploadPhoto')
                    ->label('Wgraj zdjęcie')
                    ->icon(Heroicon::OutlinedArrowUpTray)
                    ->visible(fn (): bool => Gate::allows('create', Photo::class))
                    ->schema(function (): array {
                        $settings = app(Settings::class);
                        $rawMaxMb = $settings->get(SettingKey::SpeciesPhotoMaxMb);
                        $maxMb = is_numeric($rawMaxMb) ? max(1, (int) $rawMaxMb) : 12;
                        /** @var list<string> $allowedMimes */
                        $allowedMimes = $settings->get(SettingKey::SpeciesPhotoAllowedMimes);

                        return [
                            Select::make('record_id')
                                ->label('Rekord katalogu')
                                ->required()
                                ->searchable()
                                ->getSearchResultsUsing(fn (string $search): array => self::searchActiveRecords($search))
                                ->getOptionLabelUsing(fn (mixed $value): ?string => self::recordLabel($value)),
                            FileUpload::make('file_path')
                                ->label('Plik zdjęcia')
                                ->disk('public')
                                ->directory('photos/species')
                                ->visibility('public')
                                ->acceptedFileTypes($allowedMimes)
                                ->maxSize($maxMb * 1024)
                                ->required()
                                ->helperText("Dozwolone formaty wg ustawień, maks. {$maxMb} MB. Wgrane zdjęcie wymaga osobnej weryfikacji."),
                            TextInput::make('author')->label('Autor')->maxLength(255),
                            TextInput::make('licence')
                                ->label('Licencja')
                                ->maxLength(255)
                                ->helperText('Zdjęcie bez licencji nie będzie widoczne publicznie.'),
                            TextInput::make('source_url')->label('Adres źródła')->maxLength(512),
                        ];
                    })
                    ->action(fn (array $data, Action $action) => Support::run($action, function () use ($data): void {
                        $record = Record::query()->findOrFail((int) ($data['record_id'] ?? 0));
                        app(SavePhoto::class)->handle(Support::user(), $record, [
                            'file_path' => is_string($data['file_path'] ?? null) ? $data['file_path'] : null,
                            'author' => is_string($data['author'] ?? null) ? $data['author'] : null,
                            'licence' => is_string($data['licence'] ?? null) ? $data['licence'] : null,
                            'source_url' => is_string($data['source_url'] ?? null) ? $data['source_url'] : null,
                            'verified' => false,
                            'is_test' => false,
                        ]);
                    }))
                    ->successNotificationTitle('Wgrano zdjęcie (oczekuje na weryfikację)'),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('edit')
                        ->label('Edytuj metadane')
                        ->icon(Heroicon::OutlinedPencilSquare)
                        ->authorize('manage-knowledge')
                        ->fillForm(fn (Photo $record): array => [
                            'author' => $record->author,
                            'licence' => $record->licence,
                            'source_url' => $record->source_url,
                            'verified' => $record->verified,
                        ])
                        ->schema([
                            TextInput::make('author')->label('Autor')->maxLength(255),
                            TextInput::make('licence')->label('Licencja')->maxLength(255),
                            TextInput::make('source_url')->label('Adres źródła')->maxLength(512),
                            Toggle::make('verified')->label('Zatwierdzone'),
                        ])
                        ->action(fn (Photo $record, array $data, Action $action) => Support::run(
                            $action,
                            fn () => app(SavePhoto::class)->handle(
                                Support::user(),
                                $record->record,
                                [
                                    'url' => $record->url,
                                    'file_path' => $record->file_path,
                                    'source_url' => $data['source_url'] ?? null,
                                    'author' => $data['author'] ?? null,
                                    'licence' => $data['licence'] ?? null,
                                    'verified' => (bool) ($data['verified'] ?? false),
                                ],
                                $record,
                            ),
                        ))
                        ->successNotificationTitle('Zapisano metadane zdjęcia'),
                    Action::make('approve')
                        ->label('Zweryfikuj')
                        ->icon(Heroicon::OutlinedCheckCircle)
                        ->color('success')
                        ->authorize('manage-knowledge')
                        ->visible(fn (Photo $record): bool => ! $record->verified && $record->shop_status !== ShopPhotoStatus::Rejected)
                        ->requiresConfirmation()
                        ->modalHeading('Zweryfikuj zdjęcie')
                        ->modalDescription('Do publicznej widoczności zdjęcia wymagane są autor i licencja.')
                        ->fillForm(fn (Photo $record): array => [
                            'author' => $record->author,
                            'licence' => $record->licence,
                            'source_url' => $record->source_url,
                        ])
                        ->schema([
                            TextInput::make('author')->label('Autor')->required()->maxLength(255),
                            TextInput::make('licence')->label('Licencja')->required()->maxLength(255),
                            TextInput::make('source_url')->label('Adres źródła')->maxLength(512),
                        ])
                        ->action(fn (Photo $record, array $data, Action $action) => Support::run(
                            $action,
                            fn () => app(ApprovePhotos::class)->handle(
                                Support::user(),
                                [$record->id],
                                requireAttribution: true,
                                attribution: [
                                    'author' => is_string($data['author'] ?? null) ? $data['author'] : null,
                                    'licence' => is_string($data['licence'] ?? null) ? $data['licence'] : null,
                                    'source_url' => is_string($data['source_url'] ?? null) ? $data['source_url'] : null,
                                ],
                            ),
                        ))
                        ->successNotificationTitle('Zweryfikowano zdjęcie'),
                    Action::make('remove')
                        ->label('Usuń')
                        ->icon(Heroicon::OutlinedTrash)
                        ->color('danger')
                        ->authorize('manage-knowledge')
                        ->visible(fn (Photo $record): bool => $record->shop_status !== ShopPhotoStatus::Rejected)
                        ->requiresConfirmation()
                        ->schema([
                            Textarea::make('reason')
                                ->label('Powód usunięcia')
                                ->required()
                                ->minLength(2)
                                ->maxLength(500),
                        ])
                        ->action(fn (Photo $record, array $data, Action $action) => Support::run(
                            $action,
                            fn () => app(RemoveCatalogPhoto::class)->handle(Support::user(), $record, (string) ($data['reason'] ?? '')),
                        ))
                        ->successNotificationTitle('Usunięto zdjęcie'),
                    Action::make('reports')
                        ->label('Zgłoszenia')
                        ->icon(Heroicon::OutlinedFlag)
                        ->color('warning')
                        ->visible(fn (Photo $record): bool => ($record->reports_count ?? 0) > 0)
                        ->modalHeading(fn (Photo $record): string => 'Zgłoszenia zdjęcia #'.$record->id)
                        ->modalContent(fn (Photo $record): HtmlString => self::reportsModalContent($record))
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel('Zamknij'),
                ])->label('Akcje'),
            ])
            ->toolbarActions([
                BulkAction::make('approve')
                    ->label('Zatwierdź zdjęcia')
                    ->authorize('manage-knowledge')
                    ->requiresConfirmation()
                    ->modalDescription('Potwierdź, że sprawdzone zdjęcia mogą zostać opublikowane z podanym autorstwem i licencją.')
                    ->action(fn (Collection $records, BulkAction $action) => Support::run(
                        $action,
                        fn () => app(ApprovePhotos::class)->handle(Support::user(), $records->modelKeys()),
                    ))
                    ->successNotificationTitle('Zatwierdzono wybrane zdjęcia')
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    public static function statusLabel(Photo $photo): string
    {
        if ($photo->shop_status === ShopPhotoStatus::Rejected) {
            return 'Odrzucone';
        }
        if ($photo->verified) {
            return 'Zatwierdzone';
        }
        if ($photo->shop_status === ShopPhotoStatus::Pending) {
            return 'Oczekuje';
        }
        if ($photo->isApprovedShopPhoto()) {
            return 'Od sklepu';
        }

        return $photo->is_test ? 'Testowe' : 'Niezatwierdzone';
    }

    public static function reportsModalContent(Photo $photo): HtmlString
    {
        $photo->loadMissing('reports.reporter');
        $tz = (string) config('app.display_timezone');

        if ($photo->reports->isEmpty()) {
            return new HtmlString('<p class="text-sm">Brak zgłoszeń dla tego zdjęcia.</p>');
        }

        $items = $photo->reports->map(function ($report) use ($tz): string {
            $reason = e($report->reason->label());
            $when = e($report->created_at->copy()->timezone($tz)->format('d.m.Y H:i'));
            $who = e($report->reporter->name ?? 'Gość');
            $desc = filled($report->description) ? '<p class="mt-1 text-gray-700 dark:text-gray-300">'.e((string) $report->description).'</p>' : '';

            return '<li class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">'
                .'<div class="flex flex-wrap justify-between gap-2 font-semibold">'
                ."<span>{$reason}</span><span class=\"text-xs font-normal text-gray-500\">{$who} · {$when}</span>"
                .'</div>'
                .$desc
                .'</li>';
        })->implode('');

        return new HtmlString('<ul class="space-y-3 text-sm">'.$items.'</ul>');
    }

    public static function getPages(): array
    {
        return ['index' => ListPhotos::route('/')];
    }

    /** @return array<int, string> */
    private static function searchActiveRecords(string $search): array
    {
        $needle = Catalog::fold($search);
        if (mb_strlen($needle) < 2) {
            return [];
        }

        return Entry::query()
            ->inActiveBatch()
            ->with('record')
            ->where(fn ($q) => $q
                ->where('search_text', 'like', '%'.addcslashes($needle, '%_\\').'%')
                ->orWhereHas('record', fn ($r) => $r->whereRaw('lower(legacy_id) like ?', ['%'.addcslashes(trim($needle), '%_\\').'%'])))
            ->orderBy('id')
            ->limit(25)
            ->get()
            ->mapWithKeys(fn (Entry $entry): array => [
                $entry->record_id => "{$entry->record->area->label()}: {$entry->record->legacy_id} ({$entry->label()})",
            ])
            ->all();
    }

    private static function recordLabel(mixed $value): ?string
    {
        if (! is_numeric($value)) {
            return null;
        }
        $record = Record::query()->with('activeEntry')->find((int) $value);
        if ($record === null) {
            return null;
        }
        $name = $record->activeEntry?->label();

        return $name !== null
            ? "{$record->area->label()}: {$record->legacy_id} ({$name})"
            : "{$record->area->label()}: {$record->legacy_id}";
    }
}
