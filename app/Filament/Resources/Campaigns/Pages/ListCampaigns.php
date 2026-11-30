<?php

namespace App\Filament\Resources\Campaigns\Pages;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignState;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Filament\Resources\Campaigns\CampaignResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

/** Lista kampanii promocyjnych z zakładkami stanu i zbiorczym licznikiem podpiętych ofert przez kontrakt. */
class ListCampaigns extends ListRecords
{
    protected static string $resource = CampaignResource::class;

    /** @var array<int, int>|null */
    private ?array $offerCounts = null;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Nowa kampania'),
        ];
    }

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $now = now();

        $total = Campaign::query()->count();
        $active = Campaign::query()->active()->count();
        $upcoming = Campaign::query()
            ->where('state', CampaignState::Published->value)
            ->where('starts_at', '>', $now)
            ->count();
        $draft = Campaign::query()
            ->where('state', CampaignState::Draft->value)
            ->count();
        $ended = Campaign::query()
            ->where(fn (Builder $q) => $q
                ->where('state', CampaignState::Ended->value)
                ->orWhere(fn (Builder $expired) => $expired
                    ->where('state', CampaignState::Published->value)
                    ->where('ends_at', '<=', $now)))
            ->count();

        return [
            'all' => Tab::make('Wszystkie')
                ->badge($total),
            'active' => Tab::make('Trwające')
                ->badge($active)
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query) => (new Campaign)->scopeActive($query)),
            'upcoming' => Tab::make('Zaplanowane')
                ->badge($upcoming)
                ->badgeColor('info')
                ->modifyQueryUsing(fn (Builder $query) => $query
                    ->where('state', CampaignState::Published->value)
                    ->where('starts_at', '>', now())),
            'draft' => Tab::make('Szkice')
                ->badge($draft)
                ->badgeColor('gray')
                ->modifyQueryUsing(fn (Builder $query) => $query
                    ->where('state', CampaignState::Draft->value)),
            'ended' => Tab::make('Zakończone i wygasłe')
                ->badge($ended)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->where(fn (Builder $q) => $q
                    ->where('state', CampaignState::Ended->value)
                    ->orWhere(fn (Builder $expired) => $expired
                        ->where('state', CampaignState::Published->value)
                        ->where('ends_at', '<=', now())))),
        ];
    }

    public function offerCount(int $campaignId): int
    {
        if ($this->offerCounts === null) {
            $ids = [];
            foreach ($this->getTableRecords() as $record) {
                if ($record instanceof Campaign) {
                    $ids[] = $record->id;
                }
            }

            $this->offerCounts = app(PublicOffers::class)->countByCampaigns($ids);
        }

        if (! array_key_exists($campaignId, $this->offerCounts)) {
            $this->offerCounts[$campaignId] = app(PublicOffers::class)->countByCampaigns([$campaignId])[$campaignId] ?? 0;
        }

        return $this->offerCounts[$campaignId];
    }
}
