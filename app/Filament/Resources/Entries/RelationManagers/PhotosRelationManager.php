<?php

namespace App\Filament\Resources\Entries\RelationManagers;

use App\Domain\KnowledgeBase\Actions\ApprovePhotos;
use App\Domain\KnowledgeBase\Actions\SavePhoto;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\ShopPhotoStatus;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Filament\Support;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/** Zdjęcia rekordu: wgrywanie pliku z licencją, edycja metadanych i osobna weryfikacja. */
class PhotosRelationManager extends RelationManager
{
    protected static string $relationship = 'photos';

    protected static ?string $title = 'Zdjęcia';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Gate::allows('viewAny', Photo::class);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('preview')->label('Miniatura')->disk('public')->size(48)
                    ->state(fn (Photo $record): ?string => $record->url ? url($record->url) : $record->file_path)
                    ->placeholder('brak')
                    ->extraImgAttributes(['loading' => 'lazy', 'referrerpolicy' => 'no-referrer']),
                TextColumn::make('author')->label('Autor')->placeholder('brak danych')->wrap(),
                TextColumn::make('licence')->label('Licencja')->placeholder('brak danych')->wrap(),
                IconColumn::make('verified')->label('Zweryfikowane')->boolean(),
                TextColumn::make('source_url')->label('Adres źródła')->limit(40)->placeholder('brak danych')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('url')->label('Adres URL')->limit(50)->placeholder('brak danych')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('file_path')->label('Plik')->placeholder('brak danych')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->headerActions([$this->save('add', 'Dodaj zdjęcie')->icon(Heroicon::OutlinedPlus)])
            ->recordActions([
                $this->save('edit', 'Edytuj')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->fillForm(fn (Photo $record) => $record->only(['url', 'file_path', 'source_url', 'author', 'licence', 'verified'])),
                Action::make('verify')
                    ->label('Zweryfikuj')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->visible(fn (Photo $record): bool => ! $record->verified
                        && $record->shop_status !== ShopPhotoStatus::Rejected
                        && Gate::allows('verify', $record))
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
            ]);
    }

    private function save(string $name, string $label): Action
    {
        return Action::make($name)
            ->label($label)
            ->authorize('manage-knowledge')
            ->schema(function (): array {
                $settings = app(Settings::class);
                $rawMaxMb = $settings->get(SettingKey::SpeciesPhotoMaxMb);
                $maxMb = is_numeric($rawMaxMb) ? max(1, (int) $rawMaxMb) : 12;
                /** @var list<string> $allowedMimes */
                $allowedMimes = $settings->get(SettingKey::SpeciesPhotoAllowedMimes);

                return [
                    FileUpload::make('file_path')
                        ->label('Plik zdjęcia')
                        ->disk('public')
                        ->directory('photos/species')
                        ->visibility('public')
                        ->acceptedFileTypes($allowedMimes)
                        ->maxSize($maxMb * 1024)
                        ->helperText("Dozwolone formaty wg ustawień, maks. {$maxMb} MB. Możesz wgrać plik albo podać adres URL poniżej."),
                    TextInput::make('url')->label('Adres URL')->maxLength(512),
                    TextInput::make('source_url')->label('Adres źródła')->maxLength(512),
                    TextInput::make('author')->label('Autor')->maxLength(255),
                    TextInput::make('licence')
                        ->label('Licencja')
                        ->maxLength(255)
                        ->helperText('Zdjęcie bez podanej licencji nie jest wyświetlane publicznie.'),
                    Toggle::make('verified')->label('Zweryfikowane')->default(false),
                ];
            })
            ->action(fn (array $data, Action $action, ?Photo $record = null) => Support::run($action, function () use ($data, $record): void {
                /** @var Entry $entry */
                $entry = $this->getOwnerRecord();
                if ($record !== null && blank($data['file_path'] ?? null) && blank($data['url'] ?? null)) {
                    $data['file_path'] = $record->file_path;
                    $data['url'] = $record->url;
                }
                app(SavePhoto::class)->handle(Support::user(), $entry->record, $data, $record);
            }))
            ->successNotificationTitle('Zapisano zdjęcie');
    }
}
