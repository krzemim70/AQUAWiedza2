<?php

namespace App\Domain\Shops\Contracts;

/**
 * Sprawdza, czy sklepy posiadają zweryfikowane konto submerchanta (`kyc_status = 'verified'`)
 * u operatora płatności online (warunek kwalifikacji ofert „Na stanie”).
 */
interface MerchantVerification
{
    /**
     * @param  list<int>  $shopIds
     * @return array<int, bool> mapa `shop_id => bool`
     */
    public function verifiedByShopIds(array $shopIds): array;
}
