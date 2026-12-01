<?php

namespace App\Http\Controllers;

use App\Domain\Shops\Access;
use App\Domain\Shops\Actions\AcceptShopDpa;
use App\Domain\Shops\Models\Shop;
use App\Filament\Shop\Pages\ShopDpa;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ShopDpaController
{
    public function __construct(private Access $access) {}

    public function accept(Request $request, Shop $shop, AcceptShopDpa $acceptShopDpa): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $this->access->authorizeOwner($actor, $shop->id);

        $validated = $request->validate([
            'accepted' => ['accepted'],
            'version' => ['required', 'string', 'max:16'],
        ], [
            'accepted.accepted' => 'Potwierdź zapoznanie się z treścią umowy i jej akceptację.',
        ]);

        $acceptShopDpa->handle($actor, $shop, (string) $validated['version']);

        return redirect(ShopDpa::getUrl(panel: 'shop', tenant: $shop))
            ->with('shop_dpa_accepted', true);
    }
}
