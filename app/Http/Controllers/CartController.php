<?php

namespace App\Http\Controllers;

use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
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
use App\Domain\Shops\Data\CartSuggestion;
use App\Domain\Shops\Data\CartUpsellSuggestions;
use App\Domain\Shops\Data\DeliveryAddressData;
use App\Domain\Shops\Data\OrderInvoiceData;
use App\Domain\Shops\Data\PublicOffer;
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
use App\Domain\Shops\OfferAvailability;
use App\Domain\Shops\OnlinePayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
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
        SuggestCartAdditions $suggest,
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

        $onlineAvailable = OnlinePayments::isAvailable();
        $verifiedMerchants = $merchants->verifiedByShopIds($shopIds);
        $allowsAtPickupByShop = $shopIds === []
            ? []
            : Shop::whereIn('id', $shopIds)->pluck('allows_at_pickup', 'id')->all();

        /** @var list<int> $locationIds */
        $locationIds = [];
        foreach ($groups as $groupLines) {
            $firstLine = $groupLines->first();
            if ($firstLine !== null) {
                $locationIds[] = $firstLine->locationId;
            }
        }
        $locationIds = array_values(array_unique($locationIds));
        /** @var array<int, Location> $locationsById */
        $locationsById = $locationIds === []
            ? []
            : Location::with('activeShippingMethods')->whereIn('id', $locationIds)->get()->keyBy('id')->all();

        /** @var array<int, array{
         *     mode: string,
         *     inStock: bool,
         *     mixed: bool,
         *     canOnline: bool,
         *     canAtPickup: bool,
         *     defaultPaymentMode: string,
         *     offersDelivery: bool,
         *     offersShipping: bool,
         *     locationHasShipping: bool,
         *     allShippable: bool,
         *     nonShippableItems: list<string>,
         *     shippingOptions: list<array{id: int, name: string, feeGrosze: int, freeFromGrosze: int|null, effectiveFeeGrosze: int}>,
         *     locationId: int,
         *     locationCity: string,
         *     locationLatitude: float|null,
         *     locationLongitude: float|null,
         *     deliveryRadiusKm: int|null,
         *     deliveryFeeGrosze: int,
         *     deliveryFreeFromGrosze: int|null,
         *     effectiveDeliveryFeeGrosze: int,
         *     itemsSubtotalGrosze: int,
         * }> $shopMeta
         */
        $shopMeta = [];
        /** @var array<int, CartUpsellSuggestions> $shopSuggestions */
        $shopSuggestions = [];
        $hasMixedGroup = false;
        $hasInStockGroups = false;
        $hasToConfirmGroups = false;
        $anyOffersDelivery = false;
        $anyOffersShipping = false;

        foreach ($groups as $shopIdKey => $groupLines) {
            $shopId = (int) $shopIdKey;
            $firstLine = $groupLines->first();
            if ($firstLine === null) {
                continue;
            }
            $location = $locationsById[$firstLine->locationId] ?? null;
            $singleLocation = $groupLines->pluck('locationId')->unique()->count() === 1;
            $itemsSubtotalGrosze = (int) $groupLines->sum(static fn (CartLine $l): int => $l->total());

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

            $offersDelivery = $onlineAvailable && $singleLocation && $location !== null && $location->offersDelivery();
            if ($offersDelivery) {
                $anyOffersDelivery = true;
            }

            /** @var list<string> $nonShippableItems */
            $nonShippableItems = [];
            foreach ($groupLines as $line) {
                if (! $line->shippable) {
                    $nonShippableItems[] = $line->name.($line->variant !== '' ? " ({$line->variant})" : '');
                }
            }
            $allShippable = $nonShippableItems === [];
            $locationHasShipping = $singleLocation && $location !== null && $location->offersShipping();
            $offersShipping = $onlineAvailable && $locationHasShipping && $allShippable;
            if ($offersShipping) {
                $anyOffersShipping = true;
            }

            /** @var list<array{id: int, name: string, feeGrosze: int, freeFromGrosze: int|null, effectiveFeeGrosze: int}> $shippingOptions */
            $shippingOptions = [];
            if ($offersShipping) {
                foreach ($location->activeShippingMethods as $method) {
                    $shippingOptions[] = [
                        'id' => $method->id,
                        'name' => $method->name,
                        'feeGrosze' => $method->fee_grosze,
                        'freeFromGrosze' => $method->free_from_grosze,
                        'effectiveFeeGrosze' => $method->feeFor($itemsSubtotalGrosze),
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

            $shopMeta[$shopId] = [
                'mode' => $mixed ? 'mixed' : ($isInStock ? 'in_stock' : 'to_confirm'),
                'inStock' => $isInStock,
                'mixed' => $mixed,
                'canOnline' => $canOnline,
                'canAtPickup' => $canAtPickup,
                'defaultPaymentMode' => $defaultPaymentMode,
                'offersDelivery' => $offersDelivery,
                'offersShipping' => $offersShipping,
                'locationHasShipping' => $locationHasShipping,
                'allShippable' => $allShippable,
                'nonShippableItems' => $nonShippableItems,
                'shippingOptions' => $shippingOptions,
                'locationId' => $firstLine->locationId,
                'locationCity' => $location->city ?? '',
                'locationLatitude' => $location?->latitude,
                'locationLongitude' => $location?->longitude,
                'deliveryRadiusKm' => $offersDelivery ? $location->delivery_radius_km : null,
                'deliveryFeeGrosze' => $offersDelivery ? $location->delivery_fee_grosze : 0,
                'deliveryFreeFromGrosze' => $offersDelivery ? $location->delivery_free_from_grosze : null,
                'effectiveDeliveryFeeGrosze' => $offersDelivery ? $location->deliveryFeeFor($itemsSubtotalGrosze) : 0,
                'itemsSubtotalGrosze' => $itemsSubtotalGrosze,
            ];

            if ($singleLocation) {
                /** @var list<int> $groupOfferIds */
                $groupOfferIds = $groupLines->pluck('offerId')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->values()
                    ->all();

                $shopSuggestions[$shopId] = $suggest->handle(new SuggestCartAdditionsData(
                    user: $request->user(),
                    shopId: $shopId,
                    locationId: $firstLine->locationId,
                    subtotalGrosze: $itemsSubtotalGrosze,
                    excludeOfferIds: $groupOfferIds,
                    context: 'cart',
                ));
            }
        }

        $deliveryLocalities = $anyOffersDelivery
            ? DeliveryLocality::query()->orderBy('name')->orderBy('voivodeship')->limit(500)->get()
            : collect();

        $lineBlocked = collect($lines)->contains(static fn (CartLine $l): bool => $l->issue !== null && ! str_contains($l->issue, 'Zaakceptuj'));

        return view('cart.show', [
            'groups' => $groups,
            'shopMeta' => $shopMeta,
            'shopSuggestions' => $shopSuggestions,
            'hasInStockGroups' => $hasInStockGroups,
            'hasToConfirmGroups' => $hasToConfirmGroups,
            'anyOffersDelivery' => $anyOffersDelivery,
            'anyOffersShipping' => $anyOffersShipping,
            'deliveryLocalities' => $deliveryLocalities,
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

    public function localities(Request $request): JsonResponse
    {
        $q = is_string($request->query('q')) ? trim($request->query('q')) : '';
        $locationId = $request->integer('location_id');
        $location = $locationId > 0
            ? Location::query()->where('active', true)->find($locationId)
            : null;

        $query = DeliveryLocality::query()->orderBy('name')->orderBy('voivodeship');
        if ($q !== '') {
            $escaped = addcslashes($q, '%_\\');
            $query->where('name', 'like', "%{$escaped}%");
        }

        $localities = $query->limit(50)->get();
        if ($q !== '' && $localities->isEmpty()) {
            $folded = OfferAvailability::cityKey($q);
            if ($folded !== null) {
                $localities = DeliveryLocality::query()
                    ->orderBy('name')
                    ->orderBy('voivodeship')
                    ->get()
                    ->filter(static fn (DeliveryLocality $l): bool => str_contains(OfferAvailability::cityKey($l->name) ?? '', $folded))
                    ->take(50)
                    ->values();
            }
        }

        $items = [];
        foreach ($localities as $locality) {
            $distanceKm = null;
            $withinRadius = null;
            $message = null;

            if ($location !== null && $location->offersDelivery() && $location->delivery_radius_km !== null) {
                $distanceKm = LocalDelivery::distanceKm($location, $locality);
                if ($distanceKm !== null) {
                    $withinRadius = $distanceKm <= (float) $location->delivery_radius_km;
                    if (! $withinRadius) {
                        $message = LocalDelivery::outOfRangeMessage($location->delivery_radius_km, $distanceKm);
                    }
                }
            }

            $items[] = [
                'id' => $locality->id,
                'name' => $locality->name,
                'commune' => $locality->commune,
                'voivodeship' => $locality->voivodeship,
                'label' => $locality->displayLabel(),
                'latitude' => $locality->latitude,
                'longitude' => $locality->longitude,
                'distance_km' => $distanceKm,
                'within_radius' => $withinRadius,
                'message' => $message,
            ];
        }

        return response()->json(['data' => $items]);
    }

    public function add(
        Request $request,
        ChangeCart $cart,
        ListCart $listCart,
        SuggestCartAdditions $suggest,
        Catalog $catalog,
    ): RedirectResponse|JsonResponse {
        $data = $request->validate(['offer_id' => ['required', 'integer'], 'qty' => ['required', 'integer', 'min:1']]);
        $offerId = (int) $data['offer_id'];
        $qty = (int) $data['qty'];
        $cart->handle($request->user(), $offerId, $qty, add: true);

        if (! $request->expectsJson()) {
            return redirect()->route('cart.show')->with('status', 'Dodano do koszyka.');
        }

        $lines = $listCart->handle($request->user());
        $cartCount = array_sum(array_map(static fn (CartLine $line): int => $line->qty, $lines));
        $addedLine = null;
        foreach ($lines as $line) {
            if ($line->offerId === $offerId) {
                $addedLine = $line;
                break;
            }
        }

        if ($addedLine === null) {
            return response()->json([
                'message' => 'Dodano do koszyka.',
                'cart_count' => $cartCount,
                'cart_url' => route('cart.show'),
                'added' => null,
                'delivery' => null,
                'upsell_enabled' => false,
                'suggestions' => [],
            ]);
        }

        $locationSubtotalGrosze = 0;
        /** @var list<int> $shopOfferIds */
        $shopOfferIds = [];
        foreach ($lines as $line) {
            if ($line->shopId === $addedLine->shopId && $line->locationId === $addedLine->locationId) {
                $locationSubtotalGrosze += $line->total();
                $shopOfferIds[] = $line->offerId;
            }
        }

        $addedArea = Area::from($addedLine->area);
        $addedThumb = $catalog->offerThumbnails([[
            'area' => $addedArea,
            'legacy_id' => $addedLine->legacyId,
            'shop_id' => $addedLine->shopId,
        ]])[$addedLine->area.':'.$addedLine->legacyId.':'.$addedLine->shopId] ?? null;
        $addedThumbnail = $addedThumb['url'] ?? null;

        $upsell = $suggest->handle(new SuggestCartAdditionsData(
            user: $request->user(),
            shopId: $addedLine->shopId,
            locationId: $addedLine->locationId,
            subtotalGrosze: $locationSubtotalGrosze,
            excludeOfferIds: $shopOfferIds,
            context: 'modal',
        ));

        $progressPercent = null;
        if ($upsell->freeDeliveryThresholdGrosze !== null && $upsell->freeDeliveryThresholdGrosze > 0) {
            $progressPercent = min(100, (int) round(($upsell->subtotalGrosze / $upsell->freeDeliveryThresholdGrosze) * 100));
        }

        return response()->json([
            'message' => 'Dodano do koszyka.',
            'cart_count' => $cartCount,
            'cart_url' => route('cart.show'),
            'added' => [
                'offer_id' => $addedLine->offerId,
                'name' => $addedLine->name,
                'variant' => $addedLine->variant,
                'qty_added' => $qty,
                'qty_in_cart' => $addedLine->qty,
                'price_grosze' => $addedLine->priceGrosze,
                'price_formatted' => $this->formatMoney($addedLine->priceGrosze),
                'line_total_grosze' => $addedLine->total(),
                'line_total_formatted' => $this->formatMoney($addedLine->total()),
                'shop_id' => $addedLine->shopId,
                'shop_name' => $addedLine->shopName,
                'location_id' => $addedLine->locationId,
                'location_name' => $addedLine->locationName,
                'in_stock' => $addedLine->inStock,
                'thumbnail_url' => $addedThumbnail,
                'catalog_url' => route('catalog.show', [$addedLine->area, $addedLine->legacyId]),
            ],
            'delivery' => [
                'offers_delivery' => $upsell->offersDelivery,
                'subtotal_grosze' => $upsell->subtotalGrosze,
                'subtotal_formatted' => $this->formatMoney($upsell->subtotalGrosze),
                'free_from_grosze' => $upsell->freeDeliveryThresholdGrosze,
                'free_from_formatted' => $upsell->freeDeliveryThresholdGrosze !== null
                    ? $this->formatMoney($upsell->freeDeliveryThresholdGrosze)
                    : null,
                'missing_grosze' => $upsell->missingGrosze,
                'missing_formatted' => $upsell->missingGrosze !== null
                    ? $this->formatMoney($upsell->missingGrosze)
                    : null,
                'free_reached' => $upsell->freeDeliveryReached,
                'progress_percent' => $progressPercent,
                'threshold_source' => $upsell->freeDeliverySource,
                'threshold_label' => $upsell->freeDeliveryLabel,
            ],
            'upsell_enabled' => $upsell->enabled,
            'suggestions' => array_map(
                fn (CartSuggestion $item): array => [
                    'offer_id' => $item->offer->id,
                    'name' => $item->recordName,
                    'variant' => $item->offer->variant,
                    'area' => $item->area->value,
                    'area_label' => $item->area->label(),
                    'shop_id' => $item->offer->shopId,
                    'shop_name' => $item->offer->shopName,
                    'shop_url' => $item->offer->shopSlug !== ''
                        ? route('shops.show', $item->offer->shopSlug)
                        : route('shops.show.legacy', $item->offer->shopId),
                    'location_city' => $item->offer->locationCity,
                    'price_grosze' => $item->offer->priceGrosze,
                    'price_formatted' => $this->formatMoney($item->offer->priceGrosze),
                    'regular_price_grosze' => $item->offer->regularPriceGrosze,
                    'is_promo' => $item->offer->promoEndsAt !== null && $item->offer->lowestPriorGrosze !== null,
                    'promo_ends_label' => $item->offer->promoEndsAt !== null && $item->offer->lowestPriorGrosze !== null
                        ? 'Promocja do '.Carbon::instance($item->offer->promoEndsAt)->copy()->subSecond()->timezone((string) config('app.display_timezone'))->format('d.m')
                        : null,
                    'campaign_badge' => $item->offer->campaignBadge,
                    'lowest_prior_grosze' => $item->offer->lowestPriorGrosze,
                    'lowest_prior_formatted' => $item->offer->lowestPriorGrosze !== null
                        ? $this->formatMoney($item->offer->lowestPriorGrosze)
                        : null,
                    'lowest_prior_since_start' => $item->offer->lowestPriorSinceStart,
                    'lookback_days' => $item->offer->lookbackDays,
                    'in_stock' => $item->offer->inStock,
                    'free_qty' => $item->offer->freeQty,
                    'delivery_label' => $this->deliveryLabel($item->offer),
                    'delivery_title' => $this->deliveryTitle($item->offer),
                    'delivery_from_label' => $item->offer->deliveryFromLabel(),
                    'delivery_uses_truck' => $item->offer->offersShipping() || $item->offer->offersDelivery(),
                    'thumbnail_url' => $item->thumbnailUrl,
                    'thumbnail_is_fallback' => $item->thumbnailIsFallback,
                    'photo_fallback_caption' => $item->area->fallbackPhotoCaption(),
                    'catalog_url' => route('catalog.show', [$item->area->value, $item->offer->legacyId]),
                ],
                $upsell->suggestions,
            ),
        ]);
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

        /** @var array<int, int> $shippingMethodIds */
        $shippingMethodIds = [];
        if (isset($data['shipping_method_ids']) && is_array($data['shipping_method_ids'])) {
            foreach ($data['shipping_method_ids'] as $shopId => $methodId) {
                if (is_numeric($shopId) && is_numeric($methodId) && (int) $methodId > 0) {
                    $shippingMethodIds[(int) $shopId] = (int) $methodId;
                }
            }
        }

        /** @var array<int, string> $fulfilmentMethods */
        $fulfilmentMethods = [];
        if (isset($data['fulfilment_methods']) && is_array($data['fulfilment_methods'])) {
            foreach ($data['fulfilment_methods'] as $shopId => $method) {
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
        if (isset($data['delivery_addresses']) && is_array($data['delivery_addresses'])) {
            foreach ($data['delivery_addresses'] as $shopId => $rawAddress) {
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
        if (isset($data['shipping_addresses']) && is_array($data['shipping_addresses'])) {
            foreach ($data['shipping_addresses'] as $shopId => $rawAddress) {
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
            $fulfilmentMethods,
            $deliveryAddresses,
            $shippingMethodIds,
            $shippingAddresses,
        );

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

    private function formatMoney(int $grosze): string
    {
        return number_format($grosze / 100, 2, ',', "\u{00A0}")."\u{00A0}zł";
    }

    private function deliveryLabel(PublicOffer $offer): string
    {
        $parts = [];

        if ($offer->offersShipping()) {
            $parts[] = 'Wysyłka kurierem';
        }
        if ($offer->offersDelivery()) {
            $parts[] = 'Dowóz do '.$offer->deliveryRadiusKm.' km';
        }
        if ($parts === []) {
            $parts[] = 'Odbiór osobisty';
        }

        return implode(', ', $parts);
    }

    private function deliveryTitle(PublicOffer $offer): string
    {
        $city = trim($offer->locationCity) !== '' ? $offer->locationCity : 'brak danych';
        $parts = [];

        if ($offer->offersShipping()) {
            if ($offer->shippingFreeFromGrosze !== null && $offer->shippingFreeFromGrosze > 0) {
                $parts[] = 'Wysyłka';
                $parts[] = 'Darmowa wysyłka od '.$this->formatMoney($offer->shippingFreeFromGrosze);
            } elseif ($offer->minShippingFeeGrosze === 0) {
                $parts[] = 'Wysyłka';
                $parts[] = 'Darmowa wysyłka';
            } elseif ($offer->minShippingFeeGrosze !== null) {
                $parts[] = 'Wysyłka od '.$this->formatMoney($offer->minShippingFeeGrosze);
            } else {
                $parts[] = 'Wysyłka kurierem';
            }

            if ($offer->offersDelivery()) {
                $parts[] = 'Dowóz do '.$offer->deliveryRadiusKm.' km od '.$city;
            }
        } elseif ($offer->offersDelivery()) {
            $parts[] = 'Dowóz do '.$offer->deliveryRadiusKm.' km od '.$city;
            $parts[] = 'Tylko odbiór i dowóz';
        } else {
            $parts[] = 'Tylko odbiór i dowóz';
        }

        return implode(' · ', $parts);
    }
}
