<?php

namespace App\Filament\Pages;

use App\Domain\KnowledgeBase\Actions\ApprovePhotos;
use App\Domain\KnowledgeBase\Actions\UploadSpeciesPhoto;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Data\UploadSpeciesPhotoData;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Filament\Support;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use UnitEnum;

class SpeciesPhotos extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Zdjęcia gatunków';

    protected static ?string $navigationLabel = 'Zdjęcia gatunków';

    protected static ?string $slug = 'zdjecia-gatunkow';

    protected static string|UnitEnum|null $navigationGroup = 'Baza wiedzy';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCamera;

    protected static ?int $navigationSort = 5;

    protected string $view = 'filament.pages.species-photos';

    public static function canAccess(): bool
    {
        return Gate::allows('manage-knowledge');
    }

    /** @return array{with_photo: int, total: int} */
    #[Computed]
    public function photoStats(): array
    {
        $total = Entry::query()->inActiveBatch()->count();
        $withPhoto = Entry::query()
            ->inActiveBatch()
            ->whereHas('photos', fn ($q) => $q->where('verified', true)->orWhere('is_test', true))
            ->count();

        return ['with_photo' => $withPhoto, 'total' => $total];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => Entry::query()->inActiveBatch()->with(['record', 'photos']))
            ->defaultSort('id')
            ->columns([
                TextColumn::make('name_pl')
                    ->label('Nazwa polska')
                    ->getStateUsing(fn (Entry $record): string => $record->label())
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::applySearch($query, $search))
                    ->wrap(),
                TextColumn::make('name_latin')
                    ->label('Nazwa łacińska')
                    ->placeholder('—')
                    ->wrap(),
                TextColumn::make('record.area')
                    ->label('Obszar')
                    ->badge()
                    ->formatStateUsing(fn (Area $state): string => $state->label()),
                ImageColumn::make('current_photo')
                    ->label('Miniatura')
                    ->disk('public')
                    ->imageSize(64)
                    ->state(fn (Entry $record): ?string => self::thumbnailState($record))
                    ->placeholder('brak zdjęcia')
                    ->alt(fn (Entry $record): string => 'Zdjęcie: '.$record->label())
                    ->extraImgAttributes(['loading' => 'lazy', 'referrerpolicy' => 'no-referrer']),
                TextColumn::make('photo_status')
                    ->label('Status')
                    ->badge()
                    ->state(fn (Entry $record): string => self::photoStatus($record))
                    ->color(fn (string $state): string => match ($state) {
                        'Zweryfikowane' => 'success',
                        'Testowe' => 'warning',
                        default => 'gray',
                    }),
            ])
            ->filters([
                SelectFilter::make('area')
                    ->label('Obszar')
                    ->options(collect(Area::cases())->mapWithKeys(fn (Area $a): array => [$a->value => $a->label()])->all())
                    ->query(fn (Builder $query, array $data) => $query->when(
                        $data['value'] ?? null,
                        fn ($q, string $area) => $q->whereHas('record', fn ($r) => $r->where('area', $area)),
                    )),
                Filter::make('without_photo')
                    ->label('Bez zdjęcia')
                    ->toggle()
                    ->query(fn (Builder $query) => $query->whereDoesntHave(
                        'photos',
                        fn ($p) => $p->where('verified', true)->orWhere('is_test', true),
                    )),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'none' => 'Brak',
                        'test' => 'Testowe',
                        'verified' => 'Zweryfikowane',
                    ])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'verified' => $query->whereHas('photos', fn ($p) => $p->where('verified', true)),
                        'test' => $query->whereDoesntHave('photos', fn ($p) => $p->where('verified', true))
                            ->whereHas('photos', fn ($p) => $p->where('is_test', true)),
                        'none' => $query->whereDoesntHave('photos', fn ($p) => $p->where('verified', true)->orWhere('is_test', true)),
                        default => $query,
                    }),
            ])
            ->recordActions([
                Action::make('uploadPhoto')
                    ->label('Wgraj zdjęcie')
                    ->authorize('manage-knowledge')
                    ->modalHeading(fn (Entry $record): string => 'Wgraj zdjęcie: '.$record->label())
                    ->schema(fn (): array => self::uploadSchema())
                    ->action(function (Entry $record, array $data, Action $action): void {
                        Support::run($action, function () use ($record, $data): void {
                            $filePath = is_string($data['file_path'] ?? null) ? $data['file_path'] : '';
                            app(UploadSpeciesPhoto::class)->handle(new UploadSpeciesPhotoData(
                                actor: Support::user(),
                                record: $record->record,
                                filePath: $filePath,
                                author: is_string($data['author'] ?? null) ? $data['author'] : null,
                                licence: is_string($data['licence'] ?? null) ? $data['licence'] : null,
                                sourceUrl: is_string($data['source_url'] ?? null) ? $data['source_url'] : null,
                                isTest: (bool) ($data['is_test'] ?? true),
                            ));
                        });
                        unset($this->photoStats);
                    })
                    ->successNotificationTitle('Zapisano zdjęcie'),
                Action::make('approvePhoto')
                    ->label('Zatwierdź jako zweryfikowane')
                    ->color('success')
                    ->authorize('manage-knowledge')
                    ->visible(function (Entry $record): bool {
                        $current = Photo::currentFrom($record->photos);

                        return $current !== null && ! $current->verified;
                    })
                    ->requiresConfirmation()
                    ->modalHeading(fn (Entry $record): string => 'Zatwierdź zdjęcie: '.$record->label())
                    ->modalDescription('Zatwierdzenie wymaga podania autora i licencji. Zdjęcie zastąpi wersję testową na stronach publicznych.')
                    ->fillForm(function (Entry $record): array {
                        $current = Photo::currentFrom($record->photos);

                        return [
                            'author' => $current?->author,
                            'licence' => $current?->licence,
                            'source_url' => $current?->source_url,
                        ];
                    })
                    ->schema([
                        TextInput::make('author')->label('Autor')->required()->maxLength(255),
                        TextInput::make('licence')->label('Licencja')->required()->maxLength(255),
                        TextInput::make('source_url')->label('Adres źródła')->maxLength(512),
                    ])
                    ->action(function (Entry $record, array $data, Action $action): void {
                        $current = Photo::currentFrom($record->photos);
                        if ($current === null || $current->verified) {
                            return;
                        }

                        Support::run($action, function () use ($current, $data): void {
                            app(ApprovePhotos::class)->handle(
                                Support::user(),
                                [$current->id],
                                requireAttribution: true,
                                attribution: [
                                    'author' => is_string($data['author'] ?? null) ? $data['author'] : null,
                                    'licence' => is_string($data['licence'] ?? null) ? $data['licence'] : null,
                                    'source_url' => is_string($data['source_url'] ?? null) ? $data['source_url'] : null,
                                ],
                            );
                        });
                        unset($this->photoStats);
                    })
                    ->successNotificationTitle('Zatwierdzono zdjęcie jako zweryfikowane'),
            ]);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private static function applySearch(Builder $query, string $search): Builder
    {
        $needle = Catalog::fold($search);
        $escaped = addcslashes($needle, '%_\\');

        return $query->where(fn ($q) => $q
            ->where('search_text', 'like', '%'.$escaped.'%')
            ->orWhereHas('record', fn ($r) => $r->whereRaw('lower(legacy_id) like ?', ['%'.$escaped.'%'])));
    }

    private static function thumbnailState(Entry $record): ?string
    {
        $photo = Photo::currentFrom($record->photos);
        if ($photo === null) {
            return null;
        }

        if (filled($photo->file_path)) {
            return $photo->file_path;
        }

        return filled($photo->url) ? url($photo->url) : null;
    }

    private static function photoStatus(Entry $record): string
    {
        $photo = Photo::currentFrom($record->photos);
        if ($photo === null) {
            return 'Brak';
        }

        return $photo->verified ? 'Zweryfikowane' : 'Testowe';
    }

    /** @return list<mixed> */
    private static function uploadSchema(): array
    {
        $uploadConfig = app(Settings::class)->get(SettingKey::ShopLogo);
        $maxBytes = is_array($uploadConfig) && is_numeric($uploadConfig['max_bytes'] ?? null)
            ? (int) $uploadConfig['max_bytes']
            : 2097152;
        $maxKilobytes = max(1, (int) ceil($maxBytes / 1024));
        $mimes = is_array($uploadConfig) && is_array($uploadConfig['mimes'] ?? null) && $uploadConfig['mimes'] !== []
            ? array_values(array_filter($uploadConfig['mimes'], 'is_string'))
            : ['image/png', 'image/jpeg', 'image/webp'];

        return [
            FileUpload::make('file_path')
                ->label('Plik zdjęcia')
                ->disk('public')
                ->directory('photos/species')
                ->visibility('public')
                ->acceptedFileTypes($mimes)
                ->maxSize($maxKilobytes)
                ->required(),
            TextInput::make('author')
                ->label('Autor')
                ->maxLength(255)
                ->required(fn (Get $get): bool => ! (bool) $get('is_test')),
            TextInput::make('licence')
                ->label('Licencja')
                ->maxLength(255)
                ->required(fn (Get $get): bool => ! (bool) $get('is_test')),
            TextInput::make('source_url')
                ->label('Adres źródła')
                ->maxLength(512),
            Toggle::make('is_test')
                ->label('Zdjęcie testowe')
                ->default(true)
                ->live(),
        ];
    }
}
