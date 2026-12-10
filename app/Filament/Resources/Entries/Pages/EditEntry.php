<?php

namespace App\Filament\Resources\Entries\Pages;

use App\Domain\KnowledgeBase\Models\Entry;
use App\Filament\Resources\Entries\EntryResource;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditEntry extends EditRecord
{
    protected static string $resource = EntryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make()->label('Szczegóły'),
        ];
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return 'Zapisano zmiany w rekordzie bazy wiedzy';
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Entry $entry */
        $entry = $this->getRecord();
        $entry->loadMissing(['record', 'description']);

        return EntryResource::formDataFromEntry($entry);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Entry $record */
        $saved = EntryResource::saveFromForm($data, $record);
        $record->refresh();

        return $saved;
    }
}
