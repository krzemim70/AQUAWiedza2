<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Shops\Access;
use App\Domain\Shops\Data\RecordOfferViewData;
use Illuminate\Support\Facades\DB;

/**
 * Zapisuje anonimowe dzienne wyświetlenie oferty w `shop_offer_views` (bez danych osobowych).
 * Pomija powtórzenia w tej samej sesji, boty, pusty User-Agent oraz właściciela i pracowników sklepu.
 */
class RecordOfferView
{
    public const BOT_UA_PATTERN = '/bot|crawl|spider|slurp|preview/i';

    public function __construct(private Access $access) {}

    public static function isIgnoredUserAgent(?string $userAgent): bool
    {
        $trimmed = trim((string) $userAgent);
        if ($trimmed === '') {
            return true;
        }

        return preg_match(self::BOT_UA_PATTERN, $trimmed) === 1;
    }

    /** Zwraca true, jeśli wyświetlenie zostało doliczone do licznika. */
    public function handle(RecordOfferViewData $data): bool
    {
        if ($data->alreadyCountedInSession) {
            return false;
        }

        if (self::isIgnoredUserAgent($data->userAgent)) {
            return false;
        }

        if ($data->viewer !== null && $this->access->isMember($data->viewer, $data->shopId)) {
            return false;
        }

        $viewDate = now()
            ->timezone((string) config('app.display_timezone'))
            ->toDateString();

        DB::table('shop_offer_views')->upsert(
            [[
                'offer_id' => $data->offerId,
                'view_date' => $viewDate,
                'views' => 1,
            ]],
            ['offer_id', 'view_date'],
            ['views' => DB::raw('shop_offer_views.views + 1')],
        );

        return true;
    }
}
