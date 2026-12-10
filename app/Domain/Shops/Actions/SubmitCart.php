<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\IdentityAccess\Nip;
use App\Domain\Notifications\Contracts\PanelAlerts;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Contracts\PublicShops;
use App\Domain\Shops\Data\CartLine;
use App\Domain\Shops\Data\DeliveryAddressData;
use App\Domain\Shops\Data\OrderInvoiceData;
use App\Domain\Shops\Data\ShippingAddressData;
use App\Domain\Shops\EanNumber;
use App\Domain\Shops\Events\OrdersPlaced;
use App\Domain\Shops\InStockEligibility;
use App\Domain\Shops\LocalDelivery;
use App\Domain\Shops\Models\Checkout;
use App\Domain\Shops\Models\DeliveryLocality;
use App\Domain\Shops\Models\FulfilmentMethod;
use App\Domain\Shops\Models\FulfilmentMode;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\OfferState;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentMode;
use App\Domain\Shops\Models\Reservation;
use App\Domain\Shops\Models\ShippingMethod;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopTermsVersion;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockMovement;
use App\Domain\Shops\Models\StockSource;
use App\Domain\Shops\OnlinePayments;
use App\Domain\Shops\Orders;
use App\Domain\Shops\Webhooks\EnqueueShopWebhook;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Wysyła cały koszyk atomowo: jedno zamówienie per sklep w jednej transakcji.
 * - Dla grup „Na stanie” (`in_stock`): ponowna weryfikacja `InStockEligibility` pod blokadą, natychmiastowa rezerwacja
 *   stanu (`StockItem` + `Offer` + `Reservation`), stan `Confirmed` z krótkim terminem `payment_due_at`, nadanie `ean13`
 *   oraz wstrzymanie powiadomienia sklepu do chwili potwierdzenia wpłaty online (`Confirmed → Paid`).
 * - Dla grup „Do potwierdzenia” (`to_confirm`): stan `New` bez rezerwacji, powiadomienie sklepu o nowym zamówieniu.
 * Globalny porządek blokad: `User` → `shop_customer_request_days` → `Shop` (asc) → `StockItem` (asc) → `Offer` (asc) → `shop_ean_sequence` → `Location`.
 */
class SubmitCart
{
    public function __construct(
        private ResolveAccess $access,
        private ListCart $cart,
        private Orders $orders,
        private Settings $settings,
        private ?PanelAlerts $alerts = null,
        private ?PublicShops $publicShops = null,
        private ?InStockEligibility $inStock = null,
        private ?EanNumber $ean = null,
    ) {}

    /**
     * @param  array<int, string>  $paymentModesByShop  opcjonalna mapa `shop_id => 'online'|'at_pickup'`
     * @param  array<int, string>  $fulfilmentMethodsByShop  opcjonalna mapa `shop_id => 'pickup'|'delivery'|'shipping'`
     * @param  array<int, DeliveryAddressData>  $deliveryAddressesByShop  opcjonalna mapa `shop_id => DeliveryAddressData`
     * @param  array<int, int>  $shippingMethodIdsByShop  opcjonalna mapa `shop_id => shipping_method_id`
     * @param  array<int, ShippingAddressData>  $shippingAddressesByShop  opcjonalna mapa `shop_id => ShippingAddressData`
     * @return list<Order>
     */
    public function handle(
        User $user,
        string $idempotencyKey,
        string $phone,
        ?OrderInvoiceData $invoice = null,
        bool $livingNoticeAccepted = false,
        array $paymentModesByShop = [],
        array $fulfilmentMethodsByShop = [],
        array $deliveryAddressesByShop = [],
        array $shippingMethodIdsByShop = [],
        array $shippingAddressesByShop = [],
    ): array {
        $decision = $this->access->handle($user, Feature::ShopCart);
        $decision->allowed || throw new AuthorizationException($decision->message);

        Validator::make(['key' => $idempotencyKey, 'phone' => $phone], [
            'key' => ['required', 'string', 'min:8', 'max:64'],
            'phone' => ['required', 'regex:/^[0-9 +()-]{7,32}$/'],
        ], ['phone.regex' => 'Podaj numer telefonu (cyfry, spacje, + i -).', 'phone.required' => 'Podaj numer telefonu.'], ['phone' => 'telefon'])->validate();

        $normalizedInvoice = $this->validateInvoice($invoice);
        $normalizedDeliveryForHash = $this->normalizeDeliveryHashInput($fulfilmentMethodsByShop, $deliveryAddressesByShop, $shippingMethodIdsByShop, $shippingAddressesByShop);

        return DB::transaction(function () use ($user, $idempotencyKey, $phone, $normalizedInvoice, $livingNoticeAccepted, $paymentModesByShop, $fulfilmentMethodsByShop, $deliveryAddressesByShop, $shippingMethodIdsByShop, $shippingAddressesByShop, $normalizedDeliveryForHash) {
            // 1. Blokada klienta serializuje wysyłki, zmiany koszyka i licznik dzienny
            $user = User::lockForUpdate()->findOrFail($user->id);

            $done = Checkout::where('user_id', $user->id)->where('idempotency_key', $idempotencyKey)->first();
            if ($done !== null) {
                if ($done->cart_hash !== null) {
                    $rawCart = DB::table('shop_cart_items')
                        ->where('user_id', $user->id)
                        ->get(['offer_id', 'qty', 'price_seen_grosze']);

                    $incomingItems = [];
                    if ($rawCart->isNotEmpty()) {
                        foreach ($rawCart as $row) {
                            $incomingItems[] = [
                                'offer_id' => (int) $row->offer_id,
                                'qty' => (int) $row->qty,
                                'price_seen_grosze' => (int) $row->price_seen_grosze,
                            ];
                        }
                    } else {
                        foreach ($done->orders()->with('items')->orderBy('id')->get() as $existingOrder) {
                            foreach ($existingOrder->items as $existingItem) {
                                $incomingItems[] = [
                                    'offer_id' => $existingItem->offer_id,
                                    'qty' => $existingItem->qty,
                                    'price_seen_grosze' => $existingItem->price_grosze,
                                ];
                            }
                        }
                    }

                    $incomingHash = $this->cartHash($incomingItems, $phone, $normalizedInvoice, $normalizedDeliveryForHash);
                    if (! hash_equals($done->cart_hash, $incomingHash)) {
                        throw ValidationException::withMessages([
                            'cart' => 'Zawartość koszyka zmieniła się względem wcześniejszej wysyłki o tym samym kluczu. Odśwież koszyk i wyślij ponownie.',
                        ]);
                    }
                }

                return $done->orders()->orderBy('id')->get()->all();
            }

            $lines = $this->cart->handle($user);
            $lines !== [] || throw ValidationException::withMessages(['cart' => 'Koszyk jest pusty.']);
            $problems = array_map(fn (CartLine $l) => "{$l->name}: {$l->issue}", array_filter($lines, fn (CartLine $l) => $l->issue !== null));
            $problems === [] || throw ValidationException::withMessages(['cart' => array_values($problems)]);

            $withdrawalNotice = $this->settings->get(SettingKey::ShopWithdrawalNotice);
            $noticeAreas = array_values((array) ($withdrawalNotice['areas'] ?? []));
            $noticeVersion = (string) ($withdrawalNotice['version'] ?? '1');
            $needsLivingNotice = false;
            foreach ($lines as $line) {
                if (in_array($line->area, $noticeAreas, true)) {
                    $needsLivingNotice = true;
                    break;
                }
            }
            if ($needsLivingNotice && ! $livingNoticeAccepted) {
                throw ValidationException::withMessages([
                    'living_notice' => 'Potwierdź zapoznanie się z informacją o braku prawa odstąpienia dla żywych zwierząt.',
                ]);
            }

            /** @var array<int, list<CartLine>> $groups */
            $groups = [];
            foreach ($lines as $line) {
                $groups[$line->shopId][] = $line;
            }
            ksort($groups);

            /** @var array<int, FulfilmentMode> $groupModes */
            $groupModes = [];
            foreach ($groups as $shopId => $group) {
                count(array_unique(array_map(fn (CartLine $l) => $l->locationId, $group))) === 1
                    || throw ValidationException::withMessages(['cart' => "{$group[0]->shopName}: pozycje z różnych placówek odbioru. Zamów je osobno."]);

                $hasInStockLine = false;
                $hasToConfirmLine = false;
                foreach ($group as $line) {
                    if ($line->inStock) {
                        $hasInStockLine = true;
                    } else {
                        $hasToConfirmLine = true;
                    }
                }
                if ($hasInStockLine && $hasToConfirmLine) {
                    throw ValidationException::withMessages([
                        'cart' => "{$group[0]->shopName}: w jednym sklepie nie można łączyć ofert „Na stanie” z ofertami „Do potwierdzenia”. Złóż je jako osobne zamówienia.",
                    ]);
                }

                $groupModes[$shopId] = $hasInStockLine ? FulfilmentMode::InStock : FulfilmentMode::ToConfirm;
            }

            // 2. Blokada licznika dziennego klienta
            $date = now()->timezone(config('app.display_timezone'))->toDateString();
            DB::table('shop_customer_request_days')->insertOrIgnore(['user_id' => $user->id, 'business_date' => $date, 'used_orders' => 0]);
            $used = (int) DB::table('shop_customer_request_days')->where('user_id', $user->id)->where('business_date', $date)->lockForUpdate()->value('used_orders');
            $limit = (int) $this->settings->get(SettingKey::ShopOrders)['daily_orders'];
            if ($used + count($groups) > $limit) {
                throw ValidationException::withMessages(['cart' => "Dzienny limit zamówień to $limit (wykorzystano $used, w koszyku jest ".count($groups).' sklepów). Pozostało: '.max($limit - $used, 0).'.']);
            }

            // 3. Blokada wszystkich sklepów rosnąco po id
            $shopIds = array_keys($groups);
            $lockedShops = Shop::whereIn('id', $shopIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            // 4. Dla wszystkich grup „Na stanie”: blokada StockItem (asc) → Offer (asc) przed jakimkolwiek zapisem i EAN
            $inStockOfferIds = [];
            foreach ($groups as $shopId => $group) {
                if ($groupModes[$shopId] === FulfilmentMode::InStock) {
                    foreach ($group as $l) {
                        $inStockOfferIds[] = $l->offerId;
                    }
                }
            }
            $inStockOfferIds = array_values(array_unique($inStockOfferIds));
            sort($inStockOfferIds);

            /** @var array<int, StockItem> $lockedStockItems */
            $lockedStockItems = [];
            /** @var array<int, Offer> $lockedInStockOffers */
            $lockedInStockOffers = [];

            $now = now();
            if ($inStockOfferIds !== []) {
                $stockItemIds = Offer::whereIn('id', $inStockOfferIds)
                    ->whereNotNull('stock_item_id')
                    ->pluck('stock_item_id')
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();

                if ($stockItemIds !== []) {
                    $lockedStockItems = StockItem::whereIn('id', $stockItemIds)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('id')
                        ->all();
                }

                $offersCollection = Offer::with('location')
                    ->whereIn('id', $inStockOfferIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $eligibility = $this->inStock ?? app(InStockEligibility::class);
                foreach ($offersCollection as $offer) {
                    if (isset($lockedShops[$offer->shop_id])) {
                        $offer->setRelation('shop', $lockedShops[$offer->shop_id]);
                    }
                    $lockedInStockOffers[$offer->id] = $offer;
                }

                $inStockProblems = [];
                foreach ($groups as $shopId => $group) {
                    if ($groupModes[$shopId] !== FulfilmentMode::InStock) {
                        continue;
                    }
                    foreach ($group as $l) {
                        $offer = $lockedInStockOffers[$l->offerId] ?? null;
                        if ($offer === null) {
                            $inStockProblems[] = "{$l->name}: oferta nie jest już dostępna.";

                            continue;
                        }
                        if ($offer->stock_item_id !== null && ! isset($lockedStockItems[$offer->stock_item_id])) {
                            $inStockProblems[] = "{$l->name}: powiązanie oferty z magazynem zmieniło się w trakcie wysyłki. Spróbuj ponownie.";

                            continue;
                        }
                        $stockItem = $offer->stock_item_id !== null ? $lockedStockItems[$offer->stock_item_id] : null;
                        $availableQty = $stockItem !== null ? min($offer->free_qty, $stockItem->sellable_qty) : $offer->free_qty;

                        if ($offer->state !== OfferState::Published || $offer->valid_from->gt($now) || $offer->valid_to->lte($now)) {
                            $inStockProblems[] = "{$l->name}: oferta nie jest już ważna.";

                            continue;
                        }
                        if ($offer->price_grosze !== ($l->regularPriceGrosze ?? $l->priceGrosze) || $offer->terms_version !== $l->termsVersion) {
                            $inStockProblems[] = "{$l->name}: zmieniły się warunki oferty. Odśwież koszyk.";

                            continue;
                        }
                        if ($availableQty < $l->qty) {
                            $inStockProblems[] = "{$l->name}: dostępna ilość to {$availableQty}, zamówiono {$l->qty}.";

                            continue;
                        }
                        $decisionInStock = $eligibility->evaluate($offer, at: $now);
                        if (! $decisionInStock->eligible) {
                            $inStockProblems[] = "{$l->name}: oferta utraciła status „Na stanie”. Odśwież koszyk, aby złożyć ją jako „Do potwierdzenia”.";
                        }
                    }
                }

                if ($inStockProblems !== []) {
                    throw ValidationException::withMessages(['cart' => $inStockProblems]);
                }
            }

            $paymentModeSettings = $this->settings->get(SettingKey::ShopPaymentModes);
            $allowedToConfirmModes = array_values((array) ($paymentModeSettings['allowed_modes'] ?? ['at_pickup']));
            $defaultToConfirmMode = PaymentMode::from((string) ($paymentModeSettings['default_mode'] ?? PaymentMode::AtPickup->value));
            $decisionDueAt = $now->copy()->addHours((int) $this->settings->get(SettingKey::ShopOrderDeadlines)['decision_hours']);
            $inStockPolicy = $this->settings->get(SettingKey::ShopInStockPolicy);
            $checkoutPaymentMinutes = (int) ($inStockPolicy['checkout_payment_minutes'] ?? 15);
            $billing = $this->settings->get(SettingKey::ShopBilling);
            $customerTermsVersion = (string) $this->settings->get(SettingKey::ConsentVersion);
            $shopTermsVersion = ShopTermsVersion::currentAt()?->version;
            $sellers = ($this->publicShops ?? app(PublicShops::class))->sellersByIds($shopIds);

            $locationIds = array_values(array_unique(array_map(static fn (array $group): int => $group[0]->locationId, $groups)));
            /** @var array<int, Location> $locationsById */
            $locationsById = Location::whereIn('id', $locationIds)->get()->keyBy('id')->all();

            /** @var array<int, FulfilmentMethod> $resolvedFulfilmentMethods */
            $resolvedFulfilmentMethods = [];
            /** @var array<int, array{locality: DeliveryLocality, street: string, postal_code: string, distance_km: float}> $resolvedDeliveries */
            $resolvedDeliveries = [];
            /** @var array<int, array{method: ShippingMethod, recipient_name: string, street: string, postal_code: string, city: string, phone: string}> $resolvedShippings */
            $resolvedShippings = [];
            $deliveryErrors = [];

            foreach ($groups as $shopId => $group) {
                $rawMethod = isset($fulfilmentMethodsByShop[$shopId]) ? (string) $fulfilmentMethodsByShop[$shopId] : FulfilmentMethod::Pickup->value;
                $method = FulfilmentMethod::tryFrom($rawMethod);
                if ($method === null) {
                    $deliveryErrors["fulfilment_methods.{$shopId}"] = ["{$group[0]->shopName}: nieprawidłowa metoda realizacji zamówienia."];

                    continue;
                }

                $resolvedFulfilmentMethods[$shopId] = $method;
                if ($method === FulfilmentMethod::Pickup) {
                    continue;
                }

                $location = $locationsById[$group[0]->locationId] ?? null;

                if ($method === FulfilmentMethod::Shipping) {
                    $nonShippable = [];
                    foreach ($group as $line) {
                        if (! $line->shippable) {
                            $nonShippable[] = $line->name.($line->variant !== '' ? " ({$line->variant})" : '');
                        }
                    }
                    if ($nonShippable !== []) {
                        $deliveryErrors["fulfilment_methods.{$shopId}"] = [
                            "{$group[0]->shopName}: wysyłka kurierska jest niedostępna, ponieważ nie można wysłać pozycji: ".implode(', ', $nonShippable).'.',
                        ];

                        continue;
                    }

                    $shippingMethodId = (int) ($shippingMethodIdsByShop[$shopId] ?? 0);
                    $shippingMethod = ($location !== null && $shippingMethodId > 0)
                        ? ShippingMethod::where('id', $shippingMethodId)
                            ->where('shop_id', $shopId)
                            ->where('location_id', $location->id)
                            ->where('active', true)
                            ->first()
                        : null;

                    if ($shippingMethod === null) {
                        $deliveryErrors["shipping_method_ids.{$shopId}"] = ["{$group[0]->shopName}: wybierz aktywną metodę wysyłki dla tej placówki."];

                        continue;
                    }

                    $shippingAddress = $shippingAddressesByShop[$shopId] ?? null;
                    if ($shippingAddress === null) {
                        $deliveryErrors["shipping_addresses.{$shopId}.recipient_name"] = ['Podaj adres dostawy dla zamówienia z wysyłką kurierską.'];

                        continue;
                    }

                    $recipientName = trim($shippingAddress->recipientName);
                    $street = trim($shippingAddress->street);
                    $postalCode = self::normalizePostalCode($shippingAddress->postalCode);
                    $city = trim($shippingAddress->city);
                    $shippingPhone = trim($shippingAddress->phone);

                    $hasShippingAddressError = false;
                    if ($recipientName === '' || mb_strlen($recipientName) < 2 || mb_strlen($recipientName) > 120) {
                        $deliveryErrors["shipping_addresses.{$shopId}.recipient_name"] = ['Podaj imię i nazwisko odbiorcy (od 2 do 120 znaków).'];
                        $hasShippingAddressError = true;
                    }
                    if ($street === '' || mb_strlen($street) < 2 || mb_strlen($street) > 255) {
                        $deliveryErrors["shipping_addresses.{$shopId}.street"] = ['Podaj ulicę i numer domu lub mieszkania (od 2 do 255 znaków).'];
                        $hasShippingAddressError = true;
                    }
                    if (! preg_match('/^\d{2}-\d{3}$/', $postalCode)) {
                        $deliveryErrors["shipping_addresses.{$shopId}.postal_code"] = ['Podaj kod pocztowy w formacie 00-000.'];
                        $hasShippingAddressError = true;
                    }
                    if ($city === '' || mb_strlen($city) < 2 || mb_strlen($city) > 120) {
                        $deliveryErrors["shipping_addresses.{$shopId}.city"] = ['Podaj miejscowość dostawy (od 2 do 120 znaków).'];
                        $hasShippingAddressError = true;
                    }
                    if (! preg_match('/^[0-9 +()-]{7,32}$/', $shippingPhone)) {
                        $deliveryErrors["shipping_addresses.{$shopId}.phone"] = ['Podaj poprawny numer telefonu do dostawy.'];
                        $hasShippingAddressError = true;
                    }

                    if (! $hasShippingAddressError) {
                        $resolvedShippings[$shopId] = [
                            'method' => $shippingMethod,
                            'recipient_name' => $recipientName,
                            'street' => $street,
                            'postal_code' => $postalCode,
                            'city' => $city,
                            'phone' => $shippingPhone,
                        ];
                    }

                    continue;
                }

                if ($location === null || ! $location->offersDelivery()) {
                    $deliveryErrors["fulfilment_methods.{$shopId}"] = ["{$group[0]->shopName}: ta placówka nie oferuje dowozu lokalnego."];

                    continue;
                }

                $address = $deliveryAddressesByShop[$shopId] ?? null;
                if ($address === null) {
                    $deliveryErrors["delivery_addresses.{$shopId}.locality_id"] = ['Podaj adres dostawy dla zamówienia z dowozem.'];

                    continue;
                }

                $street = trim($address->street);
                $postalCode = trim($address->postalCode);
                $locality = $address->localityId > 0 ? DeliveryLocality::find($address->localityId) : null;

                if ($locality === null) {
                    $deliveryErrors["delivery_addresses.{$shopId}.locality_id"] = ['Wybierz miejscowość dostawy z listy.'];
                }
                if ($street === '' || mb_strlen($street) < 2 || mb_strlen($street) > 255) {
                    $deliveryErrors["delivery_addresses.{$shopId}.street"] = ['Podaj ulicę i numer domu lub mieszkania (od 2 do 255 znaków).'];
                }
                if (! preg_match('/^\d{2}-\d{3}$/', $postalCode)) {
                    $deliveryErrors["delivery_addresses.{$shopId}.postal_code"] = ['Podaj kod pocztowy w formacie 00-000.'];
                }

                if ($locality !== null) {
                    $distanceKm = LocalDelivery::distanceKm($location, $locality);
                    if ($distanceKm === null || $distanceKm > (float) $location->delivery_radius_km) {
                        $deliveryErrors["delivery_addresses.{$shopId}.locality_id"] = [
                            LocalDelivery::outOfRangeMessage((int) $location->delivery_radius_km, $distanceKm ?? 0.0),
                        ];
                    } elseif (! isset($deliveryErrors["delivery_addresses.{$shopId}.street"]) && ! isset($deliveryErrors["delivery_addresses.{$shopId}.postal_code"])) {
                        $resolvedDeliveries[$shopId] = [
                            'locality' => $locality,
                            'street' => $street,
                            'postal_code' => $postalCode,
                            'distance_km' => $distanceKm,
                        ];
                    }
                }
            }

            if ($deliveryErrors !== []) {
                throw ValidationException::withMessages($deliveryErrors);
            }

            $onlineAvailable = OnlinePayments::isAvailable();

            /** @var array<int, PaymentMode> $resolvedPaymentModes */
            $resolvedPaymentModes = [];
            foreach ($groups as $shopId => $group) {
                $requestedMode = isset($paymentModesByShop[$shopId]) ? (string) $paymentModesByShop[$shopId] : null;
                $isDelivery = $resolvedFulfilmentMethods[$shopId] === FulfilmentMethod::Delivery;
                $isShipping = $resolvedFulfilmentMethods[$shopId] === FulfilmentMethod::Shipping;

                if ($groupModes[$shopId] === FulfilmentMode::InStock) {
                    if (! $onlineAvailable) {
                        throw ValidationException::withMessages([
                            'payment_modes' => "{$group[0]->shopName}: płatności online są obecnie wyłączone.",
                        ]);
                    }
                    if ($requestedMode !== null && $requestedMode !== PaymentMode::Online->value) {
                        throw ValidationException::withMessages([
                            'payment_modes' => "{$group[0]->shopName}: oferty „Na stanie” wymagają płatności online („Kup i zapłać”).",
                        ]);
                    }
                    $resolvedPaymentModes[$shopId] = PaymentMode::Online;
                } elseif ($isDelivery) {
                    if (! $onlineAvailable) {
                        throw ValidationException::withMessages([
                            'payment_modes' => "{$group[0]->shopName}: dowóz lokalny wymaga płatności online, które są obecnie wyłączone.",
                        ]);
                    }
                    if ($requestedMode !== null && $requestedMode !== PaymentMode::Online->value) {
                        throw ValidationException::withMessages([
                            'payment_modes' => "{$group[0]->shopName}: dowóz lokalny wymaga płatności online (bez płatności przy odbiorze).",
                        ]);
                    }
                    $resolvedPaymentModes[$shopId] = PaymentMode::Online;
                } elseif ($isShipping) {
                    if (! $onlineAvailable) {
                        throw ValidationException::withMessages([
                            'payment_modes' => "{$group[0]->shopName}: wysyłka kurierska wymaga płatności online, które są obecnie wyłączone.",
                        ]);
                    }
                    if ($requestedMode !== null && $requestedMode !== PaymentMode::Online->value) {
                        throw ValidationException::withMessages([
                            'payment_modes' => "{$group[0]->shopName}: wysyłka kurierska wymaga płatności online (bez płatności przy odbiorze).",
                        ]);
                    }
                    $resolvedPaymentModes[$shopId] = PaymentMode::Online;
                } else {
                    $fallbackMode = $defaultToConfirmMode === PaymentMode::Online
                        && ! $onlineAvailable
                        && in_array(PaymentMode::AtPickup->value, $allowedToConfirmModes, true)
                        ? PaymentMode::AtPickup->value
                        : $defaultToConfirmMode->value;
                    $modeValue = $requestedMode ?? $fallbackMode;
                    if (! in_array($modeValue, $allowedToConfirmModes, true)) {
                        throw ValidationException::withMessages([
                            'payment_modes' => "{$group[0]->shopName}: wybrany sposób płatności nie jest dostępny dla ofert „Do potwierdzenia”.",
                        ]);
                    }
                    $mode = PaymentMode::from($modeValue);
                    if ($mode === PaymentMode::Online && ! $onlineAvailable) {
                        throw ValidationException::withMessages([
                            'payment_modes' => "{$group[0]->shopName}: płatności online są obecnie wyłączone. Wybierz płatność w sklepie przy odbiorze.",
                        ]);
                    }
                    $shopModel = $lockedShops->get($shopId);
                    if ($mode === PaymentMode::AtPickup && $shopModel !== null && ! $shopModel->allows_at_pickup) {
                        throw ValidationException::withMessages([
                            'payment_modes' => "{$group[0]->shopName}: sklep nie obsługuje płatności przy odbiorze.",
                        ]);
                    }
                    $resolvedPaymentModes[$shopId] = $mode;
                }
            }

            $cartHash = $this->cartHash(
                array_map(static fn (CartLine $l) => [
                    'offer_id' => $l->offerId,
                    'qty' => $l->qty,
                    'price_seen_grosze' => $l->priceSeenGrosze,
                ], $lines),
                $phone,
                $normalizedInvoice,
                $normalizedDeliveryForHash,
            );

            $checkout = Checkout::create([
                'user_id' => $user->id,
                'idempotency_key' => $idempotencyKey,
                'cart_hash' => $cartHash,
                'business_date' => $date,
                'orders_count' => count($groups),
                'submitted_at' => $now,
            ]);

            $created = [];
            /** @var list<Order> $inStockOrdersForEan */
            $inStockOrdersForEan = [];

            foreach ($groups as $shopId => $group) {
                $fulfilmentMode = $groupModes[$shopId];
                $fulfilmentMethod = $resolvedFulfilmentMethods[$shopId];
                $locationModel = $locationsById[$group[0]->locationId] ?? null;
                $paymentMode = $resolvedPaymentModes[$shopId];
                $commissionBps = ((bool) ($billing['pilot_free'] ?? true) || $paymentMode === PaymentMode::AtPickup || ! (bool) ($billing['online_commission_enabled'] ?? false))
                    ? 0
                    : (int) ($billing['online_commission_bps'] ?? 0);
                $itemsSubtotalGrosze = array_sum(array_map(fn (CartLine $l) => $l->total(), $group));
                $deliveryFeeGrosze = ($fulfilmentMethod === FulfilmentMethod::Delivery && $locationModel !== null)
                    ? $locationModel->deliveryFeeFor($itemsSubtotalGrosze)
                    : 0;
                $resolvedShipping = $fulfilmentMethod === FulfilmentMethod::Shipping ? ($resolvedShippings[$shopId] ?? null) : null;
                $shippingFeeGrosze = $resolvedShipping !== null
                    ? $resolvedShipping['method']->feeFor($itemsSubtotalGrosze)
                    : 0;
                $totalGrosze = $itemsSubtotalGrosze + $deliveryFeeGrosze + $shippingFeeGrosze;
                $commissionGrosze = $commissionBps === 0 ? 0 : (int) round($itemsSubtotalGrosze * $commissionBps / 10000);
                $orderHasNoticeArea = false;
                foreach ($group as $l) {
                    if (in_array($l->area, $noticeAreas, true)) {
                        $orderHasNoticeArea = true;
                        break;
                    }
                }
                $seller = $sellers[$shopId] ?? null;
                $sellerSnapshot = $seller === null ? null : [
                    'name' => $seller->name,
                    'nip' => $seller->nip,
                    'address' => $seller->address,
                    'email' => $seller->contactEmail,
                    'phone' => $seller->contactPhone,
                    'return_policy' => $seller->returnPolicy,
                ];

                $isInStock = $fulfilmentMode === FulfilmentMode::InStock;

                $order = Order::create([
                    'checkout_id' => $checkout->id,
                    'shop_id' => $shopId,
                    'location_id' => $group[0]->locationId,
                    'user_id' => $user->id,
                    'state' => $isInStock ? OrderState::Confirmed : OrderState::New,
                    'version' => 1,
                    'total_grosze' => $totalGrosze,
                    'delivery_fee_grosze' => $deliveryFeeGrosze,
                    'shipping_fee_grosze' => $shippingFeeGrosze,
                    'payment_mode' => $paymentMode,
                    'fulfilment_mode' => $fulfilmentMode,
                    'fulfilment_method' => $fulfilmentMethod,
                    'shipping_method_id' => $resolvedShipping !== null ? $resolvedShipping['method']->id : null,
                    'shipping_method_name' => $resolvedShipping !== null ? $resolvedShipping['method']->name : null,
                    'decided_at' => $isInStock ? $now : null,
                    'decision_due_at' => $isInStock ? null : $decisionDueAt,
                    'payment_due_at' => $isInStock ? $now->copy()->addMinutes($checkoutPaymentMinutes) : null,
                    'commission_bps' => $commissionBps,
                    'commission_grosze' => $commissionGrosze,
                    'customer_terms_version' => $customerTermsVersion,
                    'shop_terms_version' => $shopTermsVersion,
                    'withdrawal_notice_version' => $orderHasNoticeArea ? $noticeVersion : null,
                    'seller_snapshot' => $sellerSnapshot,
                ]);

                foreach ($group as $l) {
                    $orderItem = $order->items()->create([
                        'shop_id' => $shopId,
                        'offer_id' => $l->offerId,
                        'area' => $l->area,
                        'legacy_id' => $l->legacyId,
                        'name' => $l->name,
                        'variant' => $l->variant,
                        'price_grosze' => $l->priceGrosze,
                        'regular_price_grosze' => $l->regularPriceGrosze,
                        'terms_version' => $l->termsVersion,
                        'qty' => $l->qty,
                        'qty_confirmed' => $isInStock ? $l->qty : null,
                    ]);

                    if ($isInStock) {
                        $offer = $lockedInStockOffers[$l->offerId];
                        $stockItem = $offer->stock_item_id !== null ? $lockedStockItems[$offer->stock_item_id] : null;
                        if ($stockItem !== null) {
                            $stockItem->forceFill([
                                'sellable_qty' => $stockItem->sellable_qty - $l->qty,
                                'reserved_qty' => $stockItem->reserved_qty + $l->qty,
                                'version' => $stockItem->version + 1,
                            ])->save();
                            $offer->forceFill([
                                'free_qty' => $stockItem->sellable_qty,
                                'reserved_qty' => $stockItem->reserved_qty,
                                'stock_source' => StockSource::Backoffice,
                                'stock_synced_at' => $now,
                                'version' => $offer->version + 1,
                            ])->save();
                        } else {
                            $offer->forceFill([
                                'free_qty' => $offer->free_qty - $l->qty,
                                'reserved_qty' => $offer->reserved_qty + $l->qty,
                                'version' => $offer->version + 1,
                            ])->save();
                        }

                        StockMovement::create([
                            'shop_id' => $offer->shop_id,
                            'offer_id' => $offer->id,
                            'stock_item_id' => $stockItem?->id,
                            'kind' => 'reserve',
                            'delta_free' => -$l->qty,
                            'delta_reserved' => $l->qty,
                            'delta_quarantine' => 0,
                            'free_after' => $offer->free_qty,
                            'reserved_after' => $offer->reserved_qty,
                            'quarantine_after' => $stockItem?->quarantine_qty,
                            'actor_id' => $user->id,
                            'reason' => "Zamówienie Na stanie #{$order->id}",
                            'occurred_at' => $now,
                        ]);

                        Reservation::create([
                            'order_item_id' => $orderItem->id,
                            'shop_id' => $offer->shop_id,
                            'offer_id' => $offer->id,
                            'qty' => $l->qty,
                            'state' => 'held',
                            'held_at' => $now,
                        ]);
                    }
                }

                $contactData = [
                    'nick' => $user->name,
                    'email' => $user->email,
                    'phone' => $phone,
                ];
                if ($fulfilmentMethod === FulfilmentMethod::Delivery && isset($resolvedDeliveries[$shopId])) {
                    $resolved = $resolvedDeliveries[$shopId];
                    $contactData += [
                        'delivery_locality_id' => $resolved['locality']->id,
                        'delivery_street' => $resolved['street'],
                        'delivery_postal_code' => $resolved['postal_code'],
                        'delivery_locality_name' => $resolved['locality']->name,
                        'delivery_commune' => $resolved['locality']->commune,
                        'delivery_voivodeship' => $resolved['locality']->voivodeship,
                        'delivery_distance_km' => $resolved['distance_km'],
                    ];
                } elseif ($resolvedShipping !== null) {
                    $contactData += [
                        'shipping_recipient_name' => $resolvedShipping['recipient_name'],
                        'shipping_street' => $resolvedShipping['street'],
                        'shipping_postal_code' => $resolvedShipping['postal_code'],
                        'shipping_city' => $resolvedShipping['city'],
                        'shipping_phone' => $resolvedShipping['phone'],
                    ];
                }
                $order->contact()->create($contactData);
                if ($normalizedInvoice !== null) {
                    $order->invoice()->create([
                        'buyer_nip' => $normalizedInvoice['buyer_nip'],
                        'company_name' => $normalizedInvoice['company_name'],
                        'address' => $normalizedInvoice['address'],
                        'created_at' => $now,
                    ]);
                }

                if ($isInStock) {
                    $this->orders->event($order, null, $user, 'Zamówienie „Na stanie”: rezerwacja do czasu opłacenia');
                    $inStockOrdersForEan[] = $order;
                } else {
                    $this->orders->event($order, null, $user);
                    $this->orders->notify($order, 'submitted');
                    ($this->alerts ?? app(PanelAlerts::class))->orderSubmitted($order->shop_id, $order->id);
                    app(EnqueueShopWebhook::class)->forOrderCreated($order);
                }

                $created[] = $order;
            }

            // 5. Na końcu porządku blokad (`shop_ean_sequence` → `Location`): nadanie numerów EAN-13 dla zamówień „Na stanie”
            if ($inStockOrdersForEan !== []) {
                $ean = $this->ean ?? app(EanNumber::class);
                foreach ($inStockOrdersForEan as $order) {
                    $order->forceFill(['ean13' => $ean->next($order->location)])->save();
                }
            }

            DB::table('shop_customer_request_days')->where('user_id', $user->id)->where('business_date', $date)->update(['used_orders' => $used + count($groups)]);
            DB::table('shop_cart_items')->where('user_id', $user->id)->delete();

            OrdersPlaced::dispatch($user->id, count($created));

            return $created;
        });
    }

    /** @return array{buyer_nip: string, company_name: string, address: string}|null */
    private function validateInvoice(?OrderInvoiceData $invoice): ?array
    {
        if ($invoice === null) {
            return null;
        }

        $buyerNip = Nip::normalize($invoice->buyerNip);
        $companyName = trim($invoice->companyName);
        $companyAddress = trim($invoice->address);

        $errors = [];
        if (! Nip::isValid($buyerNip)) {
            $errors['buyer_nip'] = ['Podaj poprawny 10-cyfrowy numer NIP.'];
        }
        if ($companyName === '' || mb_strlen($companyName) > 255) {
            $errors['company_name'] = ['Podaj nazwę firmy do faktury (do 255 znaków).'];
        }
        if ($companyAddress === '' || mb_strlen($companyAddress) > 255) {
            $errors['company_address'] = ['Podaj adres firmy do faktury (do 255 znaków).'];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'buyer_nip' => $buyerNip,
            'company_name' => $companyName,
            'address' => $companyAddress,
        ];
    }

    /**
     * @param  array<int, string>  $fulfilmentMethodsByShop
     * @param  array<int, DeliveryAddressData>  $deliveryAddressesByShop
     * @param  array<int, int>  $shippingMethodIdsByShop
     * @param  array<int, ShippingAddressData>  $shippingAddressesByShop
     * @return array<int, array<string, mixed>>
     */
    private function normalizeDeliveryHashInput(
        array $fulfilmentMethodsByShop,
        array $deliveryAddressesByShop,
        array $shippingMethodIdsByShop = [],
        array $shippingAddressesByShop = [],
    ): array {
        $normalized = [];
        foreach ($fulfilmentMethodsByShop as $shopId => $method) {
            if ($method === FulfilmentMethod::Delivery->value) {
                $address = $deliveryAddressesByShop[$shopId] ?? null;
                $normalized[$shopId] = [
                    'method' => FulfilmentMethod::Delivery->value,
                    'locality_id' => $address?->localityId,
                    'street' => $address !== null ? trim($address->street) : '',
                    'postal_code' => $address !== null ? trim($address->postalCode) : '',
                ];
            } elseif ($method === FulfilmentMethod::Shipping->value) {
                $address = $shippingAddressesByShop[$shopId] ?? null;
                $normalized[$shopId] = [
                    'method' => FulfilmentMethod::Shipping->value,
                    'shipping_method_id' => isset($shippingMethodIdsByShop[$shopId]) ? (int) $shippingMethodIdsByShop[$shopId] : null,
                    'recipient_name' => $address !== null ? trim($address->recipientName) : '',
                    'street' => $address !== null ? trim($address->street) : '',
                    'postal_code' => $address !== null ? self::normalizePostalCode($address->postalCode) : '',
                    'city' => $address !== null ? trim($address->city) : '',
                    'phone' => $address !== null ? trim($address->phone) : '',
                ];
            }
        }
        ksort($normalized);

        return $normalized;
    }

    private static function normalizePostalCode(string $raw): string
    {
        $trimmed = trim($raw);
        $digits = preg_replace('/\s+/', '', $trimmed) ?? $trimmed;
        if (preg_match('/^\d{5}$/', $digits) === 1) {
            return substr($digits, 0, 2).'-'.substr($digits, 2, 3);
        }

        return $trimmed;
    }

    /**
     * @param  list<array{offer_id: int, qty: int, price_seen_grosze: int}>  $items
     * @param  array{buyer_nip: string, company_name: string, address: string}|null  $invoice
     * @param  array<int, array<string, mixed>>  $delivery
     */
    private function cartHash(array $items, string $phone, ?array $invoice, array $delivery = []): string
    {
        usort(
            $items,
            static fn ($a, $b): int => [$a['offer_id'], $a['qty'], $a['price_seen_grosze']] <=> [$b['offer_id'], $b['qty'], $b['price_seen_grosze']],
        );

        $payload = [
            'items' => $items,
            'phone' => preg_replace('/\s+/', ' ', trim($phone)) ?? trim($phone),
            'invoice' => $invoice,
        ];
        if ($delivery !== []) {
            $payload['delivery'] = $delivery;
        }

        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
