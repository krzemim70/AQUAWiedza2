<?php

namespace App\Filament\Resources\Campaigns\Pages;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignState;
use App\Filament\Resources\Campaigns\CampaignResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditCampaign extends EditRecord
{
    protected static string $resource = CampaignResource::class;

    protected function getHeaderActions(): array
    {
        $refresh = function (): void {
            $this->getRecord()->refresh();
            $this->fillForm();
        };

        return [
            CampaignResource::publishAction($refresh),
            CampaignResource::endAction($refresh),
        ];
    }

    protected function getFormActions(): array
    {
        $record = $this->getRecord();
        if ($record instanceof Campaign && $record->state === CampaignState::Ended) {
            return [$this->getCancelFormAction()->label('Wróć do listy')];
        }

        return parent::getFormActions();
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return 'Zapisano zmiany w kampanii promocyjnej';
    }

    /** @param array<string, mixed> $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Campaign $record */
        $saved = CampaignResource::saveFromForm($data, $record);
        $record->refresh();

        return $saved;
    }
}
