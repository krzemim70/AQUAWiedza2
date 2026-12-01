<?php

namespace App\Http\Controllers;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Actions\AcceptCartPrices;
use App\Domain\Shops\Actions\ChangeCart;
use App\Domain\Shops\Actions\CreatePaymentIntent;
use App\Domain\Shops\Actions\ListCart;
use App\Domain\Shops\Actions\SubmitCart;
use App\Domain\Shops\Contracts\MerchantVerification;
use App\Domain\Shops\Contracts\PublicShops;
use App\Domain\Shops\Data\CartLine;
use App\Domain\Shops\Data\OrderInvoiceData;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentMode;
use App\Domain\Shops\Models\Shop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** Koszyk klienta: cienka warstwa nad operacjami Shops (błędy walidacji wracają do formularza). */
class CartController
{
    public function show(
        Request $request,
        ListCart $cart,
        PublicShops $shops,
        Settings $settings,
        MerchantVerification $merchants,
    ): View {
        $lines = $cart->handle($request->user());
        $groups = collect($lines)->groupBy('shopId');
        /** @var list<int> $shopIds */
        $shopIds = $groups->keys()->map(static fn (int|string $id): int => (int) $id)->values()->all();
        $withdrawalNotice = $settings->get(SettingKey::ShopWithdrawalNotice);
        $noticeAreas = array_values((array) ($withdrawalNotice['areas'] ?? []));
        /** @var array<string, mixed> $paymentModeSettings */
        $paymentModeSettings = $settings->get(SettingKey::ShopPaymentModes);
        $allowedToConfirmModes = array_values((array) ($paymentModeSettings['allowed_modes'] ?? ['at_pickup']));
        $defaultToConfirmMode = (string) ($paymentModeSettings['default_mode'] ?? PaymentMode::AtPickup->value);
        /** @var array<string, mixed> $inStockPolicy */
        $inStockPolicy = $settings->get(SettingKey::ShopInStockPolicy);
        $checkoutPaymentMinutes = (int) ($inStockPolicy['checkout_payment_minutes'] ?? 15);

        $verifiedMerchants = $merchants->verifiedByShopIds($shopIds);
        $allowsAtPickupByShop = $shopIds === []
            ? []
            : Shop::whereIn('id', $shopIds)->pluck('allows_at_pickup', 'id')->all();

        /** @var array<int, array{mode: string, inStock: bool, mixed: bool, canOnline: bool, canAtPickup: bool, defaultPaymentMode: string}> $shopMeta */
        $shopMeta = [];
        $hasMixedGroup = false;
        $hasInStockGroups = false;
        $hasToConfirmGroups = false;

        foreach ($groups as $shopIdKey => $groupLines) {
            $shopId = (int) $shopIdKey;
            $hasInStockLine = false;
            $hasToConfirmLine = false;
            foreach ($groupLines as $line) {
                if ($line->inStock) {
                    $hasInStockLine = true;
                } else {
                    $hasToConfirmLine = true;
                }
            }
            $mixed = $hasInStockLine && $hasToConfirmLine;
            $isInStock = $hasInStockLine && ! $hasToConfirmLine;

            if ($mixed) {
                $hasMixedGroup = true;
            } elseif ($isInStock) {
                $hasInStockGroups = true;
            } else {
                $hasToConfirmGroups = true;
            }

            $canOnline = $isInStock || (in_array(PaymentMode::Online->value, $allowedToConfirmModes, true) && ($verifiedMerchants[$shopId] ?? false));
            $canAtPickup = ! $isInStock
                && in_array(PaymentMode::AtPickup->value, $allowedToConfirmModes, true)
                && (bool) ($allowsAtPickupByShop[$shopId] ?? true);
            $defaultPaymentMode = $isInStock
                ? PaymentMode::Online->value
                : ($defaultToConfirmMode === PaymentMode::Online->value && $canOnline ? PaymentMode::Online->value : PaymentMode::AtPickup->value);

            $shopMeta[$shopId] = [
                'mode' => $mixed ? 'mixed' : ($isInStock ? 'in_stock' : 'to_confirm'),
                'inStock' => $isInStock,
                'mixed' => $mixed,
                'canOnline' => $canOnline,
                'canAtPickup' => $canAtPickup,
                'defaultPaymentMode' => $defaultPaymentMode,
            ];
        }

        $lineBlocked = collect($lines)->contains(static fn (CartLine $l): bool => $l->issue !== null && ! str_contains($l->issue, 'Zaakceptuj'));

        return view('cart.show', [
            'groups' => $groups,
            'shopMeta' => $shopMeta,
            'hasInStockGroups' => $hasInStockGroups,
            'hasToConfirmGroups' => $hasToConfirmGroups,
            'checkoutPaymentMinutes' => $checkoutPaymentMinutes,
            'sellers' => $shops->sellersByIds($shopIds),
            'total' => array_sum(array_map(static fn (CartLine $l): int => $l->total(), $lines)),
            'blocked' => $lineBlocked || $hasMixedGroup,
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

    public function submit(Request $request, SubmitCart $submit, CreatePaymentIntent $createIntent): RedirectResponse
    {
        $data = $request->validate([
            'key' => ['required', 'string'],
            'phone' => ['required', 'string'],
            'buyer_nip' => ['nullable', 'string'],
            'company_name' => ['nullable', 'string'],
            'company_address' => ['nullable', 'string'],
            'payment_modes' => ['nullable', 'array'],
            'payment_modes.*' => ['string', 'in:online,at_pickup'],
        ]);

        /** @var array<int, string> $paymentModes */
        $paymentModes = [];
        if (isset($data['payment_modes']) && is_array($data['payment_modes'])) {
            foreach ($data['payment_modes'] as $shopId => $mode) {
                if (is_numeric($shopId) && is_string($mode)) {
                    $paymentModes[(int) $shopId] = $mode;
                }
            }
        }

        $invoice = $request->boolean('invoice_requested')
            ? new OrderInvoiceData(
                buyerNip: (string) ($data['buyer_nip'] ?? ''),
                companyName: (string) ($data['company_name'] ?? ''),
                address: (string) ($data['company_address'] ?? ''),
            )
            : null;

        $orders = $submit->handle(
            $request->user(),
            $data['key'],
            $data['phone'],
            $invoice,
            $request->boolean('living_notice'),
            $paymentModes,
        );

        /** @var list<Order> $inStockOrders */
        $inStockOrders = array_values(array_filter(
            $orders,
            static fn (Order $order): bool => $order->isInStock()
                && $order->state === OrderState::Confirmed
                && $order->paid_grosze === 0,
        ));

        if ($inStockOrders !== []) {
            $provider = (string) config('payments.driver', 'fake');
            $intent = $createIntent->handle(
                actor: $request->user(),
                orders: $inStockOrders,
                idempotencyKey: 'pay-'.mb_substr($data['key'], 0, 56),
                returnUrl: route('orders.index'),
                notifyUrl: route('payments.webhook', ['provider' => $provider]),
            );

            if ($intent->redirect_url !== null) {
                return redirect()->to($intent->redirect_url);
            }

            return redirect()->route('orders.show', $inStockOrders[0]->id)
                ->with('status', 'Zamówienie „Na stanie” zostało zarezerwowane. Dokończ płatność online.');
        }

        return redirect()->route('orders.index')->with('status', 'Koszyk wysłany do sklepów. Każdy sklep zdecyduje o swoim zamówieniu.');
    }
}
