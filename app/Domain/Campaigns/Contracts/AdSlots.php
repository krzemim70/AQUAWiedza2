<?php

namespace App\Domain\Campaigns\Contracts;

use App\Domain\Campaigns\Data\AdSlotView;
use App\Domain\Campaigns\Models\AdBanner;
use App\Domain\Campaigns\Models\AdSlot;
use App\Domain\Campaigns\Models\AdSlotMode;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use BackedEnum;
use Illuminate\Database\Eloquent\Builder;

/** Kontrakt rozstrzygania slotów reklamowych (baner własny albo kod sieci zewnętrznej po zgodzie marketingowej). */
class AdSlots
{
    public function __construct(
        private Settings $settings,
    ) {}

    public function resolve(
        string $code,
        BackedEnum|string|null $area = null,
        ?string $city = null,
        bool $marketingAllowed = false,
    ): ?AdSlotView {
        $policy = $this->settings->get(SettingKey::AdSlotsPolicy);
        if (! is_array($policy) || ! (bool) ($policy['enabled'] ?? false)) {
            return null;
        }

        $slot = AdSlot::query()
            ->where('code', trim($code))
            ->where('active', true)
            ->first();

        if ($slot === null) {
            return null;
        }

        if ($slot->mode !== AdSlotMode::ExternalOnly) {
            $banner = $this->selectBanner($slot, $area, $city);
            if ($banner !== null) {
                return new AdSlotView(
                    slotCode: $slot->code,
                    slotName: $slot->name,
                    kind: AdSlotView::KIND_BANNER,
                    bannerId: $banner->id,
                    title: $banner->title,
                    imageUrl: $banner->imageUrl(),
                    imageWidth: $banner->image_width,
                    imageHeight: $banner->image_height,
                    altText: $banner->alt_text,
                    targetUrl: $banner->target_url,
                );
            }
        }

        if ($slot->mode === AdSlotMode::OwnOnly) {
            return null;
        }

        if (! $marketingAllowed || ! (bool) ($policy['external_enabled'] ?? false)) {
            return null;
        }

        if ($slot->external_html === null || trim($slot->external_html) === '') {
            return null;
        }

        return new AdSlotView(
            slotCode: $slot->code,
            slotName: $slot->name,
            kind: AdSlotView::KIND_EXTERNAL,
            externalHtml: $slot->external_html,
            externalProvider: $slot->external_provider,
        );
    }

    private function selectBanner(AdSlot $slot, BackedEnum|string|null $area, ?string $city): ?AdBanner
    {
        $areaValue = match (true) {
            $area instanceof BackedEnum => (string) $area->value,
            is_string($area) => trim($area) !== '' ? trim($area) : null,
            default => null,
        };
        $cityKey = AdBanner::normalizeCityKey($city);

        return AdBanner::query()
            ->where('slot_id', $slot->id)
            ->live()
            ->where(function (Builder $query) use ($areaValue): void {
                $query->whereNull('area_filter');
                if ($areaValue !== null) {
                    $query->orWhere('area_filter', $areaValue);
                }
            })
            ->where(function (Builder $query) use ($cityKey): void {
                $query->whereNull('city_key');
                if ($cityKey !== null) {
                    $query->orWhere('city_key', $cityKey);
                }
            })
            ->orderByDesc('priority')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }
}
