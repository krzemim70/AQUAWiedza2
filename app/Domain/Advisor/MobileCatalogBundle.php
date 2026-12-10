<?php

namespace App\Domain\Advisor;

use App\Domain\Advisor\Actions\ExportMobileBundle;
use App\Domain\Advisor\Data\MobileBundleData;
use Illuminate\Support\Facades\Cache;

/**
 * Zarządza buforowaną paczką bazy wiedzy offline (wariant podstawowy Free i pełny Pro).
 * Pamięć podręczna wygasa automatycznie przy zmianie partii, zdjęć, zweryfikowanych RecordSpec lub ustawień.
 */
class MobileCatalogBundle
{
    private const CACHE_PREFIX = 'advisor.mobile_kb_bundle.';

    private const GENERATION_KEY = 'advisor.mobile_kb_bundle.generation';

    public function __construct(private ExportMobileBundle $exporter) {}

    public function get(bool $full = false): MobileBundleData
    {
        $variant = $full ? ExportMobileBundle::VARIANT_FULL : ExportMobileBundle::VARIANT_BASIC;
        $generation = (int) Cache::get(self::GENERATION_KEY, 1);
        $signature = $this->exporter->sourceSignature($full);
        $cacheKey = self::CACHE_PREFIX."{$generation}.{$variant}.{$signature}";

        /** @var MobileBundleData */
        return Cache::rememberForever(
            $cacheKey,
            fn (): MobileBundleData => $this->exporter->handle($full),
        );
    }

    /** Unieważnia zbuforowane paczki (wywoływane po zmianie partii bazy wiedzy lub ustawień). */
    public function forget(): void
    {
        $next = ((int) Cache::get(self::GENERATION_KEY, 1)) + 1;
        Cache::forever(self::GENERATION_KEY, $next);
    }
}
