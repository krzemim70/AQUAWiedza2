<?php

namespace App\Domain\Shops;

use App\Domain\Shops\Contracts\MerchantVerification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Domyślny odczyt statusu KYC submerchanta z tabeli `shop_merchant_accounts`.
 * Przed wdrożeniem modułu płatności online (brak tabeli) bezpiecznie zwraca `false` dla wszystkich sklepów.
 */
class DatabaseMerchantVerification implements MerchantVerification
{
    /**
     * @param  list<int>  $shopIds
     * @return array<int, bool>
     */
    public function verifiedByShopIds(array $shopIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $shopIds)));
        if ($ids === []) {
            return [];
        }

        $result = array_fill_keys($ids, false);
        if (! OnlinePayments::isAvailable() || ! Schema::hasTable('shop_merchant_accounts')) {
            return $result;
        }

        $provider = OnlinePayments::driver();

        $verified = DB::table('shop_merchant_accounts')
            ->whereIn('shop_id', $ids)
            ->where('provider', $provider)
            ->where('kyc_status', 'verified')
            ->distinct()
            ->pluck('shop_id')
            ->all();

        foreach ($verified as $shopId) {
            $result[(int) $shopId] = true;
        }

        return $result;
    }
}
