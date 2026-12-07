<?php

namespace App\Domain\Campaigns\Contracts;

use App\Domain\Campaigns\Data\CampaignSummary;
use App\Domain\Campaigns\Models\Campaign;
use Illuminate\Support\Carbon;

/** Kontrakt odczytu kampanii promocyjnych dla modułu Shops oraz warstwy HTTP. */
class Campaigns
{
    /**
     * Opublikowane i jeszcze niezakończone kampanie dostępne przy ustawianiu promocji w sklepie.
     *
     * @return list<CampaignSummary>
     */
    public function forShopSelection(): array
    {
        return Campaign::query()
            ->availableForShop()
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get()
            ->map(fn (Campaign $campaign): CampaignSummary => $this->dto($campaign))
            ->values()
            ->all();
    }

    /** Pojedyncza opublikowana, niewygasła kampania do walidacji w Shops (null, gdy niedostępna). */
    public function findForShop(int $id): ?CampaignSummary
    {
        $campaign = Campaign::query()
            ->availableForShop()
            ->find($id);

        return $campaign !== null ? $this->dto($campaign) : null;
    }

    /**
     * Obecnie trwające kampanie (Published, starts_at <= now() < ends_at).
     *
     * @return list<CampaignSummary>
     */
    public function active(): array
    {
        return Campaign::query()
            ->active()
            ->orderBy('ends_at')
            ->orderBy('id')
            ->get()
            ->map(fn (Campaign $campaign): CampaignSummary => $this->dto($campaign))
            ->values()
            ->all();
    }

    /** Aktywna kampania po slug (null dla szkicu, zaplanowanej, wygasłej lub zakończonej). */
    public function findActiveBySlug(string $slug): ?CampaignSummary
    {
        $campaign = Campaign::query()
            ->active()
            ->where('slug', $slug)
            ->first();

        return $campaign !== null ? $this->dto($campaign) : null;
    }

    /**
     * Mapa aktywnych kampanii po identyfikatorach (do dołączania plakietki w PublicOffers bez N+1).
     *
     * @param  list<int>  $ids
     * @return array<int, CampaignSummary>
     */
    public function activeByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return Campaign::query()
            ->active()
            ->whereIn('id', $ids)
            ->get()
            ->mapWithKeys(fn (Campaign $campaign): array => [$campaign->id => $this->dto($campaign)])
            ->all();
    }

    /**
     * Aktywne kampanie promocyjne do mapy witryny (`/sitemap-promotions.xml`).
     *
     * @return list<array{slug: string, updatedAt: Carbon|null}>
     */
    public function activeForSitemap(): array
    {
        /** @var list<array{slug: string, updatedAt: Carbon|null}> $rows */
        $rows = [];
        $campaigns = Campaign::query()
            ->active()
            ->orderBy('ends_at')
            ->orderBy('id')
            ->get(['slug', 'updated_at']);

        foreach ($campaigns as $campaign) {
            $rows[] = [
                'slug' => $campaign->slug,
                'updatedAt' => $campaign->updated_at,
            ];
        }

        return $rows;
    }

    /**
     * Lekki podpis i ostatnia data aktualizacji aktywnych kampanii do cache i lastmod mapy witryny.
     *
     * @return array{count: int, lastmod: Carbon|null, signature: string}
     */
    public function sitemapMeta(): array
    {
        $stats = Campaign::query()
            ->active()
            ->selectRaw('COUNT(*) as cnt, MAX(updated_at) as last_updated')
            ->toBase()
            ->first();

        $count = 0;
        $lastmod = null;
        if (is_object($stats)) {
            $count = is_numeric($stats->cnt ?? null) ? (int) $stats->cnt : 0;
            $rawMod = $stats->last_updated ?? null;
            $lastmod = is_string($rawMod) && $rawMod !== '' ? Carbon::parse($rawMod) : null;
        }

        return [
            'count' => $count,
            'lastmod' => $lastmod,
            'signature' => $count.':'.($lastmod?->toAtomString() ?? ''),
        ];
    }

    private function dto(Campaign $campaign): CampaignSummary
    {
        return new CampaignSummary(
            id: $campaign->id,
            slug: $campaign->slug,
            name: $campaign->name,
            description: $campaign->description,
            badgeText: $campaign->badge_text,
            startsAt: $campaign->starts_at,
            endsAt: $campaign->ends_at,
            minDiscountPercent: $campaign->min_discount_percent,
            state: $campaign->state,
        );
    }
}
