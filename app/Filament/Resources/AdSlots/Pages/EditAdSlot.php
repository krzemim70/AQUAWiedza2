<?php

namespace App\Filament\Resources\AdSlots\Pages;

use App\Domain\Campaigns\Models\AdSlot;
use App\Filament\Resources\AdSlots\AdSlotResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditAdSlot extends EditRecord
{
    protected static string $resource = AdSlotResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return 'Zapisano ustawienia slotu reklamowego';
    }

    /** @param array<string, mixed> $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var AdSlot $record */
        $saved = AdSlotResource::saveFromForm($data, $record);
        $record->refresh();

        return $saved;
    }
}
