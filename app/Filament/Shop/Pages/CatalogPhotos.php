<?php

namespace App\Filament\Shop\Pages;

use App\Domain\KnowledgeBase\Actions\SubmitShopPhoto;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Data\SubmitShopPhotoData;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\KnowledgeBase\Models\ShopPhotoStatus;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\Models\Shop;
use App\Filament\Shop\Support;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use UnitEnum;

/** @property-read bool $canSubmit */
class CatalogPhotos extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Zdjęcia do katalogu';

    protected static ?string $navigationLabel = 'Zdjęcia do katalogu';

    protected static ?string $slug = 'zdjecia-katalogu';

    protected static string|UnitEnum|null $navigationGroup = 'Sklep';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCamera;

    protected static string|array $routeMiddleware = 'access:shop_panel';

    protected string $view = 'filament.shop.pages.catalog-photos';

    public static function canAccess(): bool
    {
        $actor = Filament::auth()->user();
        $shop = Filament::getTenant();

        return $actor instanceof User
            && $shop instanceof Shop
            && app(Access::class)->isMember($actor, $shop->id)
            && app(Access::class)->supportsProducts($shop);
    }

    #[Computed]
    public function canSubmit(): bool
    {
        return Gate::forUser(Support::user())->allows('submitByShop', [Photo::class, Support::shop()->id]);
    }

    #[Computed]
    public function eligibilityMessage(): ?string
    {
        $response = Gate::forUser(Support::user())->inspect('submitByShop', [Photo::class, Support::shop()->id]);

        return $response->allowed() ? null : $response->message();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('submitPhoto')
                ->label('Dodaj zdjęcie')
                ->icon(Heroicon::OutlinedPlus)
                ->visible(fn (): bool => $this->canSubmit)
                ->modalHeading('Dodaj zdjęcie do katalogu')
                ->schema(fn (): array => self::submitSchema())
                ->action(function (array $data, Action $action): void {
                    Support::run($action, function () use ($data): void {
                        $rawRecord = is_string($data['record'] ?? null) ? $data['record'] : '';
                        if (! str_contains($rawRecord, ':')) {
                            throw ValidationException::withMessages(['record' => 'Wybierz pozycję katalogu.']);
                        }
                        [$areaValue, $legacyId] = explode(':', $rawRecord, 2);
                        $area = Area::tryFrom($areaValue);
                        $record = $area !== null
                            ? Record::query()->where('area', $area->value)->where('legacy_id', $legacyId)->first()
                            : null;

                        if ($record === null) {
                            throw ValidationException::withMessages(['record' => 'Wybierz pozycję z aktywnego katalogu.']);
                        }

                        app(SubmitShopPhoto::class)->handle(new SubmitShopPhotoData(
                            actor: Support::user(),
                            shopId: Support::shop()->id,
                            record: $record,
                            sourceType: is_string($data['source_type'] ?? null) ? $data['source_type'] : 'file',
                            filePath: is_string($data['file_path'] ?? null) ? $data['file_path'] : null,
                            imageUrl: is_string($data['image_url'] ?? null) ? $data['image_url'] : null,
                            author: is_string($data['author'] ?? null) ? $data['author'] : null,
                            description: is_string($data['description'] ?? null) ? $data['description'] : null,
                            declarationAccepted: (bool) ($data['declaration_accepted'] ?? false),
                        ));
                    });
                })
                ->successNotificationTitle('Zapisano zdjęcie do katalogu'),
        ];
    }

    public function table(Table $table): Table
    {
        $tz = (string) config('app.display_timezone');

        return $table
            ->query(fn () => Photo::query()
                ->fromShop(Support::shop()->id)
                ->with(['record.activeEntry']))
            ->defaultSort('id', 'desc')
            ->columns([
                ImageColumn::make('preview')
                    ->label('Miniatura')
                    ->disk('public')
                    ->imageSize(64)
                    ->state(fn (Photo $record): ?string => filled($record->file_path) ? $record->file_path : (filled($record->url) ? url($record->url) : null))
                    ->placeholder('usunięto')
                    ->alt(fn (Photo $record): string => 'Zdjęcie: '.($record->record->activeEntry?->label() ?? $record->record->legacy_id))
                    ->extraImgAttributes(['loading' => 'lazy', 'referrerpolicy' => 'no-referrer']),
                TextColumn::make('record_name')
                    ->label('Pozycja katalogu')
                    ->state(fn (Photo $record): string => $record->record->activeEntry?->label() ?? $record->record->legacy_id)
                    ->description(fn (Photo $record): ?string => $record->record->activeEntry?->name_latin)
                    ->wrap(),
                TextColumn::make('author')
                    ->label('Autor')
                    ->placeholder('brak danych')
                    ->wrap(),
                TextColumn::make('shop_description')
                    ->label('Opis')
                    ->placeholder('brak danych')
                    ->wrap()
                    ->toggleable(),
                TextColumn::make('shop_status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (?ShopPhotoStatus $state): string => $state?->label() ?? 'brak danych')
                    ->color(fn (?ShopPhotoStatus $state): string => match ($state) {
                        ShopPhotoStatus::Approved => 'success',
                        ShopPhotoStatus::Pending => 'warning',
                        ShopPhotoStatus::Rejected => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('rejected_reason')
                    ->label('Powód odrzucenia')
                    ->placeholder('brak danych')
                    ->wrap(),
                TextColumn::make('created_at')
                    ->label('Dodano')
                    ->dateTime('d.m.Y H:i')
                    ->timezone($tz)
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('shop_status')
                    ->label('Status')
                    ->options([
                        ShopPhotoStatus::Pending->value => ShopPhotoStatus::Pending->label(),
                        ShopPhotoStatus::Approved->value => ShopPhotoStatus::Approved->label(),
                        ShopPhotoStatus::Rejected->value => ShopPhotoStatus::Rejected->label(),
                    ]),
            ]);
    }

    /** @return list<mixed> */
    private static function submitSchema(): array
    {
        $catalog = app(Catalog::class);
        $settings = app(Settings::class);
        $rawMaxMb = $settings->get(SettingKey::SpeciesPhotoMaxMb);
        $maxMb = is_numeric($rawMaxMb) ? max(1, (int) $rawMaxMb) : 12;
        $maxKilobytes = $maxMb * 1024;
        $minChars = (int) $settings->get(SettingKey::SearchMinChars);
        $mimes = ['image/jpeg', 'image/png', 'image/webp'];

        return [
            Select::make('record')
                ->label('Pozycja katalogu')
                ->required()
                ->searchable()
                ->helperText("Wpisz co najmniej {$minChars} znaki nazwy polskiej, łacińskiej, produktu lub ID.")
                ->getSearchResultsUsing(fn (string $search): array => collect($catalog->search($search))
                    ->mapWithKeys(fn ($e): array => [
                        $e->area->value.':'.$e->id => $e->area->label().': '.$e->name.($e->nameLatin ? ' ('.$e->nameLatin.')' : ''),
                    ])->all())
                ->getOptionLabelUsing(function (string $value) use ($catalog): string {
                    if (! str_contains($value, ':')) {
                        return $value;
                    }
                    [$areaValue, $id] = explode(':', $value, 2);
                    $area = Area::tryFrom($areaValue);
                    if ($area === null) {
                        return $value;
                    }
                    $entry = $catalog->find($area, $id);

                    return $entry !== null
                        ? $entry->area->label().': '.$entry->name.($entry->nameLatin ? ' ('.$entry->nameLatin.')' : '')
                        : $value;
                }),
            Radio::make('source_type')
                ->label('Źródło zdjęcia')
                ->options([
                    'file' => 'Plik z dysku',
                    'url' => 'Adres URL zdjęcia',
                ])
                ->default('file')
                ->inline()
                ->required()
                ->live(),
            FileUpload::make('file_path')
                ->label('Plik zdjęcia')
                ->disk('public')
                ->directory('photos/species')
                ->visibility('public')
                ->acceptedFileTypes($mimes)
                ->maxSize($maxKilobytes)
                ->helperText("JPG, PNG lub WebP, maks. {$maxMb} MB.")
                ->visible(fn (Get $get): bool => ($get('source_type') ?? 'file') === 'file')
                ->required(fn (Get $get): bool => ($get('source_type') ?? 'file') === 'file'),
            TextInput::make('image_url')
                ->label('Adres URL zdjęcia')
                ->placeholder('https://...')
                ->url()
                ->maxLength(512)
                ->helperText("Obsługiwane formaty: JPG, PNG lub WebP, maks. {$maxMb} MB.")
                ->visible(fn (Get $get): bool => $get('source_type') === 'url')
                ->required(fn (Get $get): bool => $get('source_type') === 'url'),
            TextInput::make('author')
                ->label('Autor')
                ->default(fn (): string => Support::shop()->name)
                ->required()
                ->maxLength(255)
                ->helperText('Domyślnie nazwa sklepu.'),
            Textarea::make('description')
                ->label('Opis (opcjonalny)')
                ->rows(3)
                ->maxLength(1000),
            Checkbox::make('declaration_accepted')
                ->label(SubmitShopPhoto::DECLARATION_TEXT)
                ->accepted()
                ->required(),
        ];
    }
}
