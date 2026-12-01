<?php

namespace App\Filament\Resources\RecordSpecs\Pages;

use App\Domain\KnowledgeBase\Models\RecordSpec;
use App\Domain\KnowledgeBase\Models\RecordSpecStatus;
use App\Filament\Resources\RecordSpecs\RecordSpecResource;
use App\Filament\StatusBadges;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListRecordSpecs extends ListRecords
{
    protected static string $resource = RecordSpecResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Dodaj specyfikację'),
        ];
    }

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $counts = RecordSpec::query()
            ->toBase()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->all();

        $total = (int) array_sum($counts);

        return [
            'all' => Tab::make('Wszystkie')
                ->badge($total),
            'draft' => Tab::make(RecordSpecStatus::Draft->label())
                ->badge((int) ($counts[RecordSpecStatus::Draft->value] ?? 0))
                ->badgeColor(StatusBadges::color(RecordSpecStatus::Draft))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', RecordSpecStatus::Draft->value)),
            'verified' => Tab::make(RecordSpecStatus::Verified->label())
                ->badge((int) ($counts[RecordSpecStatus::Verified->value] ?? 0))
                ->badgeColor(StatusBadges::color(RecordSpecStatus::Verified))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', RecordSpecStatus::Verified->value)),
            'disabled' => Tab::make(RecordSpecStatus::Disabled->label())
                ->badge((int) ($counts[RecordSpecStatus::Disabled->value] ?? 0))
                ->badgeColor(StatusBadges::color(RecordSpecStatus::Disabled))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', RecordSpecStatus::Disabled->value)),
        ];
    }
}
