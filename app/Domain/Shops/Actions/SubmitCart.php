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
use App\Domain\Shops\Data\OrderInvoiceData;
use App\Domain\Shops\Models\Checkout;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentMode;
use App\Domain\Shops\Models\ShopTermsVersion;
use App\Domain\Shops\Orders;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Wysyła cały koszyk atomowo: jedno zamówienie per sklep (nagłówek, pozycje z migawką, kontakt, opcjonalna faktura, historia),
 * naliczenie dziennego limitu i opróżnienie koszyka w jednej transakcji. Klucz ponowienia ze skrótem treści zwraca pierwszy wynik.
 * Bez rezerwacji; ilość może się zmienić do decyzji sklepu.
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
    ) {}

    /** @return list<Order> */
    public function handle(
        User $user,
        string $idempotencyKey,
        string $phone,
        ?OrderInvoiceData $invoice = null,
        bool $livingNoticeAccepted = false,
    ): array {
        $decision = $this->access->handle($user, Feature::ShopCart);
        $decision->allowed || throw new AuthorizationException($decision->message);

        Validator::make(['key' => $idempotencyKey, 'phone' => $phone], [
            'key' => ['required', 'string', 'min:8', 'max:64'],
            'phone' => ['required', 'regex:/^[0-9 +()-]{7,32}$/'],
        ], ['phone.regex' => 'Podaj numer telefonu (cyfry, spacje, + i -).', 'phone.required' => 'Podaj numer telefonu.'], ['phone' => 'telefon'])->validate();

        $normalizedInvoice = $this->validateInvoice($invoice);

        return DB::transaction(function () use ($user, $idempotencyKey, $phone, $normalizedInvoice, $livingNoticeAccepted) {
            // blokada klienta serializuje wysyłki, zmiany koszyka i licznik dzienny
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

                    $incomingHash = $this->cartHash($incomingItems, $phone, $normalizedInvoice);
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

            $groups = [];
            foreach ($lines as $line) {
                $groups[$line->shopId][] = $line;
            }
            foreach ($groups as $group) {
                count(array_unique(array_map(fn (CartLine $l) => $l->locationId, $group))) === 1
                    || throw ValidationException::withMessages(['cart' => "{$group[0]->shopName}: pozycje z różnych placówek odbioru. Zamów je osobno."]);
            }

            $date = now()->timezone(config('app.display_timezone'))->toDateString();
            DB::table('shop_customer_request_days')->insertOrIgnore(['user_id' => $user->id, 'business_date' => $date, 'used_orders' => 0]);
            $used = (int) DB::table('shop_customer_request_days')->where('user_id', $user->id)->where('business_date', $date)->lockForUpdate()->value('used_orders');
            $limit = (int) $this->settings->get(SettingKey::ShopOrders)['daily_orders'];
            if ($used + count($groups) > $limit) {
                throw ValidationException::withMessages(['cart' => "Dzienny limit zamówień to $limit (wykorzystano $used, w koszyku jest ".count($groups).' sklepów). Pozostało: '.max($limit - $used, 0).'.']);
            }

            $cartHash = $this->cartHash(
                array_map(static fn (CartLine $l) => [
                    'offer_id' => $l->offerId,
                    'qty' => $l->qty,
                    'price_seen_grosze' => $l->priceSeenGrosze,
                ], $lines),
                $phone,
                $normalizedInvoice,
            );

            $checkout = Checkout::create([
                'user_id' => $user->id,
                'idempotency_key' => $idempotencyKey,
                'cart_hash' => $cartHash,
                'business_date' => $date,
                'orders_count' => count($groups),
                'submitted_at' => now(),
            ]);

            ksort($groups);
            $created = [];
            $paymentMode = PaymentMode::from($this->settings->get(SettingKey::ShopPaymentModes)['default_mode']);
            $decisionDueAt = now()->addHours((int) $this->settings->get(SettingKey::ShopOrderDeadlines)['decision_hours']);
            $billing = $this->settings->get(SettingKey::ShopBilling);
            $commissionBps = ((bool) ($billing['pilot_free'] ?? true) || $paymentMode === PaymentMode::AtPickup || ! (bool) ($billing['online_commission_enabled'] ?? false))
                ? 0
                : (int) ($billing['online_commission_bps'] ?? 0);
            $customerTermsVersion = (string) $this->settings->get(SettingKey::ConsentVersion);
            $shopTermsVersion = ShopTermsVersion::currentAt()?->version;
            $sellers = ($this->publicShops ?? app(PublicShops::class))->sellersByIds(array_keys($groups));

            foreach ($groups as $shopId => $group) {
                $totalGrosze = array_sum(array_map(fn (CartLine $l) => $l->total(), $group));
                $commissionGrosze = $commissionBps === 0 ? 0 : (int) round($totalGrosze * $commissionBps / 10000);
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
                ];

                $order = Order::create([
                    'checkout_id' => $checkout->id,
                    'shop_id' => $shopId,
                    'location_id' => $group[0]->locationId,
                    'user_id' => $user->id,
                    'state' => OrderState::New,
                    'version' => 1,
                    'total_grosze' => $totalGrosze,
                    'payment_mode' => $paymentMode,
                    'decision_due_at' => $decisionDueAt,
                    'commission_bps' => $commissionBps,
                    'commission_grosze' => $commissionGrosze,
                    'customer_terms_version' => $customerTermsVersion,
                    'shop_terms_version' => $shopTermsVersion,
                    'withdrawal_notice_version' => $orderHasNoticeArea ? $noticeVersion : null,
                    'seller_snapshot' => $sellerSnapshot,
                ]);
                foreach ($group as $l) {
                    $order->items()->create([
                        'shop_id' => $shopId, 'offer_id' => $l->offerId, 'area' => $l->area, 'legacy_id' => $l->legacyId, 'name' => $l->name,
                        'variant' => $l->variant, 'price_grosze' => $l->priceGrosze, 'regular_price_grosze' => $l->regularPriceGrosze, 'terms_version' => $l->termsVersion, 'qty' => $l->qty,
                    ]);
                }
                $order->contact()->create(['nick' => $user->name, 'email' => $user->email, 'phone' => $phone]);
                if ($normalizedInvoice !== null) {
                    $order->invoice()->create([
                        'buyer_nip' => $normalizedInvoice['buyer_nip'],
                        'company_name' => $normalizedInvoice['company_name'],
                        'address' => $normalizedInvoice['address'],
                        'created_at' => now(),
                    ]);
                }
                $this->orders->event($order, null, $user);
                $this->orders->notify($order, 'submitted');
                ($this->alerts ?? app(PanelAlerts::class))->orderSubmitted($order->shop_id, $order->id);
                $created[] = $order;
            }

            DB::table('shop_customer_request_days')->where('user_id', $user->id)->where('business_date', $date)->update(['used_orders' => $used + count($groups)]);
            DB::table('shop_cart_items')->where('user_id', $user->id)->delete();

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
     * @param  list<array{offer_id: int, qty: int, price_seen_grosze: int}>  $items
     * @param  array{buyer_nip: string, company_name: string, address: string}|null  $invoice
     */
    private function cartHash(array $items, string $phone, ?array $invoice): string
    {
        usort(
            $items,
            static fn ($a, $b): int => [$a['offer_id'], $a['qty'], $a['price_seen_grosze']] <=> [$b['offer_id'], $b['qty'], $b['price_seen_grosze']],
        );

        $payload = [
            'items' => array_values($items),
            'phone' => preg_replace('/\s+/', ' ', trim($phone)) ?? trim($phone),
            'invoice' => $invoice,
        ];

        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
