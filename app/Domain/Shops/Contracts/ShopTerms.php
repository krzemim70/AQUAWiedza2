<?php

namespace App\Domain\Shops\Contracts;

use App\Domain\Shops\Models\ShopTermsVersion;

class ShopTerms
{
    public function currentVersion(): ?string
    {
        return ShopTermsVersion::currentAt()?->version;
    }
}
