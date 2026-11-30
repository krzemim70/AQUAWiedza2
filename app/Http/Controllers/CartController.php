<?php

namespace App\Http\Controllers;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Actions\AcceptCartPrices;
use App\Domain\Shops\Actions\ChangeCart;
use App\Domain\Shops\Actions\ListCart;
use App\Domain\Shops\Actions\SubmitCart;
use App\Domain\Shops\Contracts\PublicShops;
use App\Domain\Shops\Data\CartLine;
use App\Domain\Shops\Data\OrderInvoiceData;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** Koszyk klienta: cienka warstwa nad operacjami Shops (błędy walidacji wracają do formularza). */
class CartController
{
    public function show(Request $request, ListCart $cart, PublicShops $shops, Settings $settings): View
    {
        $lines = $cart->handle($request->user());
        $groups = collect($lines)->groupBy('shopId');
        /** @var list<int> $shopIds */
        $shopIds = $groups->keys()->map(static fn (int|string $id): int => (int) $id)->values()->all();
        $withdrawalNotice = $settings->get(SettingKey::ShopWithdrawalNotice);
        $noticeAreas = array_values((array) ($withdrawalNotice['areas'] ?? []));

        return view('cart.show', [
            'groups' => $groups,
            'sellers' => $shops->sellersByIds($shopIds),
            'total' => array_sum(array_map(static fn (CartLine $l): int => $l->total(), $lines)),
            'blocked' => collect($lines)->contains(static fn (CartLine $l): bool => $l->issue !== null && ! str_contains($l->issue, 'Zaakceptuj')),
            'priceChanged' => collect($lines)->contains(static fn (CartLine $l): bool => $l->priceGrosze !== $l->priceSeenGrosze),
            'needsLivingNotice' => collect($lines)->contains(static fn (CartLine $l): bool => in_array($l->area, $noticeAreas, true)),
            'withdrawalNotice' => $withdrawalNotice,
            'key' => (string) Str::uuid(),
        ]);
    }

    public function add(Request $request, ChangeCart $cart): RedirectResponse
    {
        $data = $request->validate(['offer_id' => ['required', 'integer'], 'qty' => ['required', 'integer', 'min:1']]);
        $cart->handle($request->user(), (int) $data['offer_id'], (int) $data['qty'], add: true);

        return redirect()->route('cart.show')->with('status', 'Dodano do koszyka.');
    }

    public function update(Request $request, ChangeCart $cart, int $offer): RedirectResponse
    {
        $data = $request->validate(['qty' => ['required', 'integer', 'min:0']]);
        $cart->handle($request->user(), $offer, (int) $data['qty']);

        return redirect()->route('cart.show');
    }

    public function remove(Request $request, ChangeCart $cart, int $offer): RedirectResponse
    {
        $cart->handle($request->user(), $offer, 0);

        return redirect()->route('cart.show')->with('status', 'Usunięto z koszyka.');
    }

    public function acceptPrices(Request $request, AcceptCartPrices $accept): RedirectResponse
    {
        $accept->handle($request->user());

        return redirect()->route('cart.show');
    }

    public function submit(Request $request, SubmitCart $submit): RedirectResponse
    {
        $data = $request->validate([
            'key' => ['required', 'string'],
            'phone' => ['required', 'string'],
            'buyer_nip' => ['nullable', 'string'],
            'company_name' => ['nullable', 'string'],
            'company_address' => ['nullable', 'string'],
        ]);

        $invoice = $request->boolean('invoice_requested')
            ? new OrderInvoiceData(
                buyerNip: (string) ($data['buyer_nip'] ?? ''),
                companyName: (string) ($data['company_name'] ?? ''),
                address: (string) ($data['company_address'] ?? ''),
            )
            : null;

        $submit->handle(
            $request->user(),
            $data['key'],
            $data['phone'],
            $invoice,
            $request->boolean('living_notice'),
        );

        return redirect()->route('orders.index')->with('status', 'Koszyk wysłany do sklepów. Każdy sklep zdecyduje o swoim zamówieniu.');
    }
}
