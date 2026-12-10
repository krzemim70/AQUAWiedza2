<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Actions\AcceptCartPrices;
use App\Domain\Shops\Actions\ChangeCart;
use App\Domain\Shops\Actions\CreatePaymentIntent;
use App\Domain\Shops\Actions\ListCart;
use App\Domain\Shops\Actions\SubmitCart;
use App\Domain\Shops\Actions\SuggestCartAdditions;
use App\Domain\Shops\Contracts\MerchantVerification;
use App\Domain\Shops\Contracts\PublicShops;
use App\Domain\Shops\Data\CartLine;
use App\Domain\Shops\Data\DeliveryAddressData;
use App\Domain\Shops\Data\OrderInvoiceData;
use App\Domain\Shops\Data\ShippingAddressData;
use App\Domain\Shops\Data\SuggestCartAdditionsData;
use App\Domain\Shops\LocalDelivery;
use App\Domain\Shops\Models\DeliveryLocality;
use App\Domain\Shops\Models\FulfilmentMethod;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentMode;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\OnlinePayments;
use App\Http\Api\MobileApiContext;
use App\Http\Api\MobileAquariumPayload;
use App\Http\Api\MobileShopPayload;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CartApiController
{
    public function show(
        Request $request,
        ResolveAccess $resolveAccess,
        ListCart $listCart,
        PublicShops $publicShops,
        Settings $settings,
        MerchantVerification $merchants,
        SuggestCartAdditions $suggest,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        if (! $resolveAccess->handle($user, Feature::ShopCart)->allowed) {
            return MobileAquariumPayload::denyAccess($request, $resolveAccess, $user, Feature::ShopCart);
        }

        return new JsonResponse([
            'data' => $this->buildCartPayload($user, $listCart, $publicShops, $settings, $merchants, $suggest),
        ]);
    }

    public function addItem(
        Request $request,
        ChangeCart $changeCart,
        ResolveAccess $resolveAccess,
        ListCart $listCart,
        PublicShops $publicShops,
        Settings $settings,
        MerchantVerification $merchants,
        SuggestCartAdditions $suggest,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        /** @var array{offer_id: int|string, qty: int|string} $validated */
        $validated = $request->validate([
            'offer_id' => ['required', 'integer', 'min:1'],
            'qty' => ['required', 'integer', 'min:1'],
        ], [
            'offer_id.required' => 'Wskaż ofertę do dodania do koszyka.',
            'qty.required' => 'Podaj ilość sztuk.',
            'qty.min' => 'Minimalna ilość dodawana do koszyka to 1.',
        ]);

        try {
            $changeCart->handle($user, (int) $validated['offer_id'], (int) $validated['qty'], add: true);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::ShopCart,
                fallbackMessage: $e->getMessage(),
            );
        }

        return new JsonResponse([
            'data' => $this->buildCartPayload($user, $listCart, $publicShops, $settings, $merchants, $suggest),
        ], 201);
    }

    public function updateItem(
        Request $request,
        int $offer,
        ChangeCart $changeCart,
        ResolveAccess $resolveAccess,
        ListCart $listCart,
        PublicShops $publicShops,
        Settings $settings,
        MerchantVerification $merchants,
        SuggestCartAdditions $suggest,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        /** @var array{qty: int|string} $validated */
        $validated = $request->validate([
            'qty' => ['required', 'integer', 'min:0'],
        ], [
            'qty.required' => 'Podaj ilość sztuk (0 usuwa pozycję).',
        ]);

        try {
            $changeCart->handle($user, $offer, (int) $validated['qty'], add: false);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::ShopCart,
                fallbackMessage: $e->getMessage(),
            );
        }

        return new JsonResponse([
            'data' => $this->buildCartPayload($user, $listCart, $publicShops, $settings, $merchants, $suggest),
        ]);
    }

    public function removeItem(
        Request $request,
        int $offer,
        ChangeCart $changeCart,
        ResolveAccess $resolveAccess,
        ListCart $listCart,
        PublicShops $publicShops,
        Settings $settings,
        MerchantVerification $merchants,
        SuggestCartAdditions $suggest,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        try {
            $changeCart->handle($user, $offer, 0, add: false);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::ShopCart,
                fallbackMessage: $e->getMessage(),
            );
        }

        return new JsonResponse([
            'data' => $this->buildCartPayload($user, $listCart, $publicShops, $settings, $merchants, $suggest),
        ]);
    }

    public function acceptPrices(
        Request $request,
        AcceptCartPrices $acceptCartPrices,
        ResolveAccess $resolveAccess,
        ListCart $listCart,
        PublicShops $publicShops,
        Settings $settings,
        MerchantVerification $merchants,
        SuggestCartAdditions $suggest,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        if (! $resolveAccess->handle($user, Feature::ShopCart)->allowed) {
            return MobileAquariumPayload::denyAccess($request, $resolveAccess, $user, Feature::ShopCart);
        }

        $acceptCartPrices->handle($user);

        return new JsonResponse([
            'data' => $this->buildCartPayload($user, $listCart, $publicShops, $settings, $merchants, $suggest),
        ]);
    }

    public function submit(
        Request $request,
        SubmitCart $submitCart,
        CreatePaymentIntent $createIntent,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'idempotency_key' => ['nullable', 'string', 'max:64'],
            'phone' => ['required', 'string'],
            'living_notice' => ['sometimes', 'boolean'],
            'invoice_requested' => ['sometimes', 'boolean'],
            'buyer_nip' => ['nullable', 'string'],
            'company_name' => ['nullable', 'string'],
            'company_address' => ['nullable', 'string'],
            'payment_modes' => ['nullable', 'array'],
            'payment_modes.*' => ['string', 'in:online,at_pickup'],
            'fulfilment_methods' => ['nullable', 'array'],
            'fulfilment_methods.*' => ['string', 'regex:/^(pickup|delivery|shipping(:\d+)?)$/'],
            'shipping_method_ids' => ['nullable', 'array'],
            'shipping_method_ids.*' => ['nullable', 'integer', 'min:1'],
            'delivery_addresses' => ['nullable', 'array'],
            'delivery_addresses.*.locality_id' => ['nullable', 'integer'],
            'delivery_addresses.*.street' => ['nullable', 'string', 'max:255'],
            'delivery_addresses.*.postal_code' => ['nullable', 'string', 'max:16'],
            'shipping_addresses' => ['nullable', 'array'],
            'shipping_addresses.*.recipient_name' => ['nullable', 'string', 'max:120'],
            'shipping_addresses.*.street' => ['nullable', 'string', 'max:255'],
            'shipping_addresses.*.postal_code' => ['nullable', 'string', 'max:16'],
            'shipping_addresses.*.city' => ['nullable', 'string', 'max:120'],
            'shipping_addresses.*.phone' => ['nullable', 'string', 'max:32'],
        ], [
            'phone.required' => 'Podaj numer telefonu.',
        ]);

        $headerKey = $request->header('Idempotency-Key');
        $idempotencyKey = is_string($headerKey) && trim($headerKey) !== ''
            ? trim($headerKey)
            : (isset($validated['idempotency_key']) && is_string($validated['idempotency_key']) ? trim($validated['idempotency_key']) : '');

        /** @var array<int, string> $paymentModes */
        $paymentModes = [];
        if (isset($validated['payment_modes']) && is_array($validated['payment_modes'])) {
            foreach ($validated['payment_modes'] as $shopId => $mode) {
                if (is_numeric($shopId) && is_string($mode)) {
                    $paymentModes[(int) $shopId] = $mode;
                }
            }
        }

        /** @var array<int, int> $shippingMethodIds */
        $shippingMethodIds = [];
        if (isset($validated['shipping_method_ids']) && is_array($validated['shipping_method_ids'])) {
            foreach ($validated['shipping_method_ids'] as $shopId => $methodId) {
                if (is_numeric($shopId) && is_numeric($methodId) && (int) $methodId > 0) {
                    $shippingMethodIds[(int) $shopId] = (int) $methodId;
                }
            }
        }

        /** @var array<int, string> $fulfilmentMethods */
        $fulfilmentMethods = [];
        if (isset($validated['fulfilment_methods']) && is_array($validated['fulfilment_methods'])) {
            foreach ($validated['fulfilment_methods'] as $shopId => $method) {
                if (! is_numeric($shopId) || ! is_string($method)) {
                    continue;
                }
                $shopInt = (int) $shopId;
                if (str_starts_with($method, 'shipping:')) {
                    $fulfilmentMethods[$shopInt] = FulfilmentMethod::Shipping->value;
                    $parsedId = (int) substr($method, strlen('shipping:'));
                    if ($parsedId > 0) {
                        $shippingMethodIds[$shopInt] = $parsedId;
                    }
                } else {
                    $fulfilmentMethods[$shopInt] = $method;
                }
            }
        }

        /** @var array<int, DeliveryAddressData> $deliveryAddresses */
        $deliveryAddresses = [];
        if (isset($validated['delivery_addresses']) && is_array($validated['delivery_addresses'])) {
            foreach ($validated['delivery_addresses'] as $shopId => $rawAddress) {
                if (! is_numeric($shopId) || ! is_array($rawAddress)) {
                    continue;
                }
                $shopInt = (int) $shopId;
                if (($fulfilmentMethods[$shopInt] ?? FulfilmentMethod::Pickup->value) !== FulfilmentMethod::Delivery->value) {
                    continue;
                }
                $deliveryAddresses[$shopInt] = new DeliveryAddressData(
                    localityId: (int) ($rawAddress['locality_id'] ?? 0),
                    street: (string) ($rawAddress['street'] ?? ''),
                    postalCode: (string) ($rawAddress['postal_code'] ?? ''),
                );
            }
        }

        /** @var array<int, ShippingAddressData> $shippingAddresses */
        $shippingAddresses = [];
        if (isset($validated['shipping_addresses']) && is_array($validated['shipping_addresses'])) {
            foreach ($validated['shipping_addresses'] as $shopId => $rawAddress) {
                if (! is_numeric($shopId) || ! is_array($rawAddress)) {
                    continue;
                }
                $shopInt = (int) $shopId;
                if (($fulfilmentMethods[$shopInt] ?? FulfilmentMethod::Pickup->value) !== FulfilmentMethod::Shipping->value) {
                    continue;
                }
                $shippingAddresses[$shopInt] = new ShippingAddressData(
                    recipientName: (string) ($rawAddress['recipient_name'] ?? ''),
                    street: (string) ($rawAddress['street'] ?? ''),
                    postalCode: (string) ($rawAddress['postal_code'] ?? ''),
                    city: (string) ($rawAddress['city'] ?? ''),
                    phone: (string) ($rawAddress['phone'] ?? ''),
                );
            }
        }

        $invoice = $request->boolean('invoice_requested')
            ? new OrderInvoiceData(
                buyerNip: (string) ($validated['buyer_nip'] ?? ''),
                companyName: (string) ($validated['company_name'] ?? ''),
                address: (string) ($validated['company_address'] ?? ''),
            )
            : null;

        try {
            $orders = $submitCart->handle(
                user: $user,
                idempotencyKey: $idempotencyKey,
                phone: (string) $validated['phone'],
                invoice: $invoice,
                livingNoticeAccepted: $request->boolean('living_notice'),
                paymentModesByShop: $paymentModes,
                fulfilmentMethodsByShop: $fulfilmentMethods,
                deliveryAddressesByShop: $deliveryAddresses,
                shippingMethodIdsByShop: $shippingMethodIds,
                shippingAddressesByShop: $shippingAddresses,
            );
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::ShopCart,
                fallbackMessage: $e->getMessage(),
            );
        }

        $isCreated = $orders !== [] && $orders[0]->wasRecentlyCreated;
        $paymentPayload = null;

        /** @var list<Order> $inStockOrders */
        $inStockOrders = array_values(array_filter(
            $orders,
            static fn (Order $order): bool => $order->isInStock()
                && $order->state === OrderState::Confirmed
                && $order->paid_grosze === 0,
        ));

        if ($inStockOrders !== []) {
            $provider = OnlinePayments::driver();
            $intent = $createIntent->handle(
                actor: $user,
                orders: $inStockOrders,
                idempotencyKey: 'pay-'.mb_substr($idempotencyKey, 0, 56),
                returnUrl: url('/zamowienia'),
                notifyUrl: url("/webhooki/platnosci/{$provider}"),
            );
            $paymentPayload = [
                'intent_id' => (int) $intent->id,
                'status' => $intent->status,
                'amount_grosze' => (int) $intent->amount_grosze,
                'redirect_url' => $intent->redirect_url,
            ];
        }

        $orderSummaries = [];
        foreach ($orders as $order) {
            $order->loadMissing(['shop', 'location']);
            $orderSummaries[] = MobileShopPayload::orderSummary($order);
        }

        return new JsonResponse([
            'data' => [
                'idempotent_replay' => ! $isCreated,
                'orders' => $orderSummaries,
                'payment' => $paymentPayload,
            ],
        ], $isCreated ? 201 : 200);
    }

    /** @return array<string, mixed> */
    private function buildCartPayload(
        User $user,
        ListCart $listCart,
        PublicShops $publicShops,
        Settings $settings,
        MerchantVerification $merchants,
        SuggestCartAdditions $suggest,
    ): array {
        $lines = $listCart->handle($user);
        /** @var array<int, list<CartLine>> $grouped */
        $grouped = [];
        foreach ($lines as $line) {
            $grouped[$line->shopId][] = $line;
        }
        $shopIds = array_keys($grouped);

        /** @var array<string, mixed> $withdrawalNotice */
        $withdrawalNotice = (array) $settings->get(SettingKey::ShopWithdrawalNotice);
        $noticeAreas = array_values(array_map('strval', (array) ($withdrawalNotice['areas'] ?? [])));
        /** @var array<string, mixed> $paymentModeSettings */
        $paymentModeSettings = (array) $settings->get(SettingKey::ShopPaymentModes);
        $allowedToConfirmModes = array_values(array_map('strval', (array) ($paymentModeSettings['allowed_modes'] ?? ['at_pickup'])));
        $defaultToConfirmMode = (string) ($paymentModeSettings['default_mode'] ?? PaymentMode::AtPickup->value);

        $onlineAvailable = OnlinePayments::isAvailable();
        $verifiedMerchants = $merchants->verifiedByShopIds($shopIds);
        $sellers = $publicShops->sellersByIds($shopIds);
        $allowsAtPickupByShop = $shopIds === []
            ? []
            : Shop::whereIn('id', $shopIds)->pluck('allows_at_pickup', 'id')->all();

        /** @var list<int> $locationIds */
        $locationIds = [];
        foreach ($grouped as $groupLines) {
            $locationIds[] = $groupLines[0]->locationId;
        }
        $locationIds = array_values(array_unique($locationIds));
        /** @var array<int, Location> $locationsById */
        $locationsById = $locationIds === []
            ? []
            : Location::with('activeShippingMethods')->whereIn('id', $locationIds)->get()->keyBy('id')->all();

        $groupsPayload = [];
        $hasMixedGroup = false;

        foreach ($grouped as $shopId => $groupLines) {
            $firstLine = $groupLines[0];
            $location = $locationsById[$firstLine->locationId] ?? null;
            $singleLocation = count(array_unique(array_map(static fn (CartLine $l): int => $l->locationId, $groupLines))) === 1;
            $itemsSubtotalGrosze = array_sum(array_map(static fn (CartLine $l): int => $l->total(), $groupLines));

            $hasInStockLine = false;
            $hasToConfirmLine = false;
            $nonShippableItems = [];
            foreach ($groupLines as $line) {
                if ($line->inStock) {
                    $hasInStockLine = true;
                } else {
                    $hasToConfirmLine = true;
                }
                if (! $line->shippable) {
                    $nonShippableItems[] = $line->name.($line->variant !== '' ? " ({$line->variant})" : '');
                }
            }
            $mixed = $hasInStockLine && $hasToConfirmLine;
            $isInStock = $hasInStockLine && ! $hasToConfirmLine;
            if ($mixed) {
                $hasMixedGroup = true;
            }

            $offersDelivery = $onlineAvailable && $singleLocation && $location !== null && $location->offersDelivery();
            $allShippable = $nonShippableItems === [];
            $locationHasShipping = $singleLocation && $location !== null && $location->offersShipping();
            $offersShipping = $onlineAvailable && $locationHasShipping && $allShippable;

            $shippingOptions = [];
            if ($offersShipping) {
                foreach ($location->activeShippingMethods as $method) {
                    $shippingOptions[] = [
                        'id' => (int) $method->id,
                        'name' => $method->name,
                        'fee_grosze' => (int) $method->fee_grosze,
                        'free_from_grosze' => $method->free_from_grosze,
                        'effective_fee_grosze' => $method->feeFor($itemsSubtotalGrosze),
                    ];
                }
            }

            $canOnline = $onlineAvailable && ($isInStock || (in_array(PaymentMode::Online->value, $allowedToConfirmModes, true) && ($verifiedMerchants[$shopId] ?? false)));
            $canAtPickup = ! $isInStock
                && in_array(PaymentMode::AtPickup->value, $allowedToConfirmModes, true)
                && (bool) ($allowsAtPickupByShop[$shopId] ?? true);
            $defaultPaymentMode = $isInStock
                ? PaymentMode::Online->value
                : ($defaultToConfirmMode === PaymentMode::Online->value && $canOnline ? PaymentMode::Online->value : PaymentMode::AtPickup->value);

            $upsell = null;
            if ($singleLocation) {
                $groupOfferIds = array_map(static fn (CartLine $l): int => $l->offerId, $groupLines);
                $upsell = $suggest->handle(new SuggestCartAdditionsData(
                    user: $user,
                    shopId: $shopId,
                    locationId: $firstLine->locationId,
                    subtotalGrosze: $itemsSubtotalGrosze,
                    excludeOfferIds: $groupOfferIds,
                    context: 'cart',
                ));
            }

            $groupsPayload[] = [
                'shop_id' => $shopId,
                'shop_name' => $firstLine->shopName,
                'location_id' => $firstLine->locationId,
                'location_name' => $firstLine->locationName,
                'location_address' => $firstLine->locationAddress,
                'location_city' => $location->city ?? '',
                'seller' => MobileShopPayload::sellerProfile($sellers[$shopId] ?? null),
                'mode' => $mixed ? 'mixed' : ($isInStock ? 'in_stock' : 'to_confirm'),
                'in_stock' => $isInStock,
                'mixed' => $mixed,
                'can_online' => $canOnline,
                'can_at_pickup' => $canAtPickup,
                'default_payment_mode' => $defaultPaymentMode,
                'items_subtotal_grosze' => $itemsSubtotalGrosze,
                'delivery' => [
                    'offers_delivery' => $offersDelivery,
                    'radius_km' => $offersDelivery ? $location->delivery_radius_km : null,
                    'fee_grosze' => $offersDelivery ? (int) $location->delivery_fee_grosze : 0,
                    'free_from_grosze' => $offersDelivery ? $location->delivery_free_from_grosze : null,
                    'effective_fee_grosze' => $offersDelivery ? $location->deliveryFeeFor($itemsSubtotalGrosze) : 0,
                    'localities' => $offersDelivery ? $this->deliveryLocalitiesFor($location) : [],
                ],
                'shipping' => [
                    'offers_shipping' => $offersShipping,
                    'location_has_shipping' => $locationHasShipping,
                    'all_shippable' => $allShippable,
                    'non_shippable_items' => $nonShippableItems,
                    'options' => $shippingOptions,
                ],
                'free_delivery_threshold' => MobileShopPayload::deliveryThreshold($upsell),
                'upsell' => MobileShopPayload::upsell($upsell),
                'items' => array_map(
                    static fn (CartLine $line): array => MobileShopPayload::cartLine($line),
                    $groupLines,
                ),
            ];
        }

        $lineBlocked = false;
        $priceChanged = false;
        $needsLivingNotice = false;
        $itemsCount = 0;
        $totalGrosze = 0;

        foreach ($lines as $line) {
            $itemsCount += $line->qty;
            $totalGrosze += $line->total();
            if ($line->priceGrosze !== $line->priceSeenGrosze) {
                $priceChanged = true;
            }
            if ($line->issue !== null && ! str_contains($line->issue, 'Zaakceptuj')) {
                $lineBlocked = true;
            }
            if (in_array($line->area, $noticeAreas, true)) {
                $needsLivingNotice = true;
            }
        }

        return [
            'items_count' => $itemsCount,
            'total_grosze' => $totalGrosze,
            'blocked' => $lineBlocked || $hasMixedGroup,
            'price_changed' => $priceChanged,
            'price_change_message' => $priceChanged ? MobileShopPayload::PRICE_CHANGE_MESSAGE : null,
            'needs_living_notice' => $needsLivingNotice,
            'withdrawal_notice' => [
                'version' => (string) ($withdrawalNotice['version'] ?? '1'),
                'text' => (string) ($withdrawalNotice['text'] ?? ''),
                'areas' => $noticeAreas,
            ],
            'groups' => $groupsPayload,
        ];
    }

    /**
     * @return list<array{id: int, name: string, label: string, distance_km: float}>
     */
    private function deliveryLocalitiesFor(Location $location): array
    {
        if (
            ! $location->offersDelivery()
            || $location->latitude === null
            || $location->longitude === null
            || $location->delivery_radius_km === null
        ) {
            return [];
        }

        $radiusKm = (float) $location->delivery_radius_km;
        $latDelta = ($radiusKm / 111.0) + 0.05;
        $cosLat = max(0.1, cos(deg2rad($location->latitude)));
        $lonDelta = ($radiusKm / (111.0 * $cosLat)) + 0.05;

        $candidates = DeliveryLocality::query()
            ->whereBetween('latitude', [$location->latitude - $latDelta, $location->latitude + $latDelta])
            ->whereBetween('longitude', [$location->longitude - $lonDelta, $location->longitude + $lonDelta])
            ->orderBy('name')
            ->orderBy('voivodeship')
            ->get();

        /** @var list<array{id: int, name: string, label: string, distance_km: float}> $items */
        $items = [];
        foreach ($candidates as $locality) {
            $distanceKm = LocalDelivery::distanceKm($location, $locality);
            if ($distanceKm === null || $distanceKm > $radiusKm) {
                continue;
            }

            $items[] = [
                'id' => (int) $locality->id,
                'name' => $locality->name,
                'label' => $locality->displayLabel(),
                'distance_km' => $distanceKm,
            ];
        }

        usort(
            $items,
            static fn ($a, $b): int => [$a['distance_km'], $a['name']] <=> [$b['distance_km'], $b['name']],
        );

        return array_slice($items, 0, 200);
    }
}
