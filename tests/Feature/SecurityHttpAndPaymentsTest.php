<?php

use App\Domain\Shops\Actions\CreatePaymentIntent;
use App\Domain\Shops\Contracts\MerchantVerification;
use App\Domain\Shops\Contracts\PaymentGateway;
use App\Domain\Shops\Data\Payments\PaymentWebhookSignatureException;
use App\Domain\Shops\Gateways\DisabledPaymentGateway;
use App\Domain\Shops\Gateways\FakePaymentGateway;
use App\Domain\Shops\InStockEligibility;
use App\Domain\Shops\Models\Checkout;
use App\Domain\Shops\Models\FulfilmentMethod;
use App\Domain\Shops\Models\FulfilmentMode;
use App\Domain\Shops\Models\MerchantAccount;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentMode;
use App\Domain\Shops\OnlinePayments;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

afterEach(function (): void {
    app()->detectEnvironment(static fn (): string => 'testing');
});

it('blocks fake payment gateway outside local/testing unless explicitly allowed outside production', function (): void {
    config()->set('payments.driver', 'fake');
    config()->set('payments.allow_fake', false);

    app()->detectEnvironment(static fn (): string => 'testing');
    expect(OnlinePayments::fakeAllowed())->toBeTrue();
    expect(OnlinePayments::isAvailable())->toBeTrue();
    expect(app(PaymentGateway::class))->toBeInstanceOf(FakePaymentGateway::class);

    app()->detectEnvironment(static fn (): string => 'local');
    expect(OnlinePayments::fakeAllowed())->toBeTrue();
    expect(OnlinePayments::isAvailable())->toBeTrue();
    expect(app(PaymentGateway::class))->toBeInstanceOf(FakePaymentGateway::class);

    app()->detectEnvironment(static fn (): string => 'staging');
    expect(OnlinePayments::fakeAllowed())->toBeFalse();
    expect(OnlinePayments::isAvailable())->toBeFalse();
    expect(app(PaymentGateway::class))->toBeInstanceOf(DisabledPaymentGateway::class);

    config()->set('payments.allow_fake', true);
    expect(OnlinePayments::fakeAllowed())->toBeTrue();
    expect(OnlinePayments::isAvailable())->toBeTrue();
    expect(app(PaymentGateway::class))->toBeInstanceOf(FakePaymentGateway::class);

    // Produkcja zawsze blokuje sterownik fake, nawet przy PAYMENTS_ALLOW_FAKE=true.
    app()->detectEnvironment(static fn (): string => 'production');
    expect(OnlinePayments::fakeAllowed())->toBeFalse();
    expect(OnlinePayments::isAvailable())->toBeFalse();
    expect(app(PaymentGateway::class))->toBeInstanceOf(DisabledPaymentGateway::class);
});

it('returns 404 for fake webhook and payment simulator in production and disables online payment initiation', function (): void {
    config()->set('payments.driver', 'fake');
    config()->set('payments.allow_fake', false);

    [$shop, $owner, $location] = openShop();
    $customer = aquarist();

    MerchantAccount::create([
        'shop_id' => $shop->id,
        'provider' => 'fake',
        'external_merchant_id' => 'fake_merchant_'.$shop->id,
        'kyc_status' => MerchantAccount::STATUS_VERIFIED,
        'verified_at' => now(),
    ]);

    expect(app(MerchantVerification::class)->verifiedByShopIds([$shop->id]))->toBe([$shop->id => true]);

    $checkout = Checkout::create([
        'user_id' => $customer->id,
        'idempotency_key' => 'checkout-prod-guard-1',
        'business_date' => now()->toDateString(),
        'orders_count' => 1,
        'submitted_at' => now(),
    ]);

    $order = Order::create([
        'checkout_id' => $checkout->id,
        'shop_id' => $shop->id,
        'location_id' => $location->id,
        'user_id' => $customer->id,
        'state' => OrderState::Confirmed,
        'version' => 1,
        'total_grosze' => 4500,
        'payment_mode' => PaymentMode::Online,
        'fulfilment_mode' => FulfilmentMode::InStock,
        'fulfilment_method' => FulfilmentMethod::Pickup,
        'ean13' => '2000100000017',
    ]);

    app()->detectEnvironment(static fn (): string => 'production');

    // Weryfikacja KYC, kwalifikacja „Na stanie” oraz inicjacja płatności są wyłączone.
    expect(app(MerchantVerification::class)->verifiedByShopIds([$shop->id]))->toBe([$shop->id => false]);

    $decision = app(InStockEligibility::class)->evaluate(new Offer);
    expect($decision->eligible)->toBeFalse();
    expect($decision->reason)->toBe('online_payments_disabled');

    expect(fn () => app(CreatePaymentIntent::class)->handle($customer, [$order], 'intent-prod-blocked-1'))
        ->toThrow(ValidationException::class);

    // Bezpośrednie wywołanie FakePaymentGateway w produkcji też jest zablokowane.
    expect(fn () => app(FakePaymentGateway::class)->verifyAndParseWebhook('{}', []))
        ->toThrow(PaymentWebhookSignatureException::class);

    // Webhook fake i symulator zwracają 404.
    $this->postJson('/webhooki/platnosci/fake', ['event_id' => 'evt_1'])
        ->assertNotFound();

    $this->actingAs($customer)
        ->get('/_symulator-platnosci/fake_tx_12345')
        ->assertNotFound();

    // Próba inicjacji płatności z kontrolera zamówienia zwraca błąd walidacji i nie tworzy intencji.
    $this->actingAs($customer)
        ->withSession(['_token' => 'test-csrf-token'])
        ->post(route('orders.pay', $order->id), ['_token' => 'test-csrf-token'])
        ->assertSessionHasErrors('payment');

    // Widok zamówienia ukrywa przycisk płatności online.
    $this->actingAs($customer)
        ->get(route('orders.show', $order->id))
        ->assertOk()
        ->assertDontSee('Opłać zamówienie online');

    // Wysłanie koszyka nie kończy się błędem 500 przy rozwiązywaniu CreatePaymentIntent.
    $this->actingAs($customer)
        ->withSession(['_token' => 'test-csrf-token'])
        ->post(route('cart.submit'), [
            '_token' => 'test-csrf-token',
            'key' => 'submit-prod-at-pickup-1',
            'phone' => '500600700',
        ])
        ->assertRedirect()
        ->assertSessionHasErrors('cart');
});

it('trusts forwarded proxy headers only when TRUSTED_PROXIES matches the caller IP', function (): void {
    app()->detectEnvironment(static fn (): string => 'production');

    // Puste TRUSTED_PROXIES -> brak zaufanych proxy, brak HSTS mimo X-Forwarded-Proto: https.
    config()->set('trustedproxy.proxies', null);

    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->withHeaders([
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-For' => '203.0.113.10',
        ])
        ->get('http://localhost/logowanie')
        ->assertOk()
        ->assertHeaderMissing('Strict-Transport-Security');

    // Skonfigurowane zaufane proxy -> rozpoznaje HTTPS i wysyła HSTS.
    config()->set('trustedproxy.proxies', '127.0.0.1');

    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->withHeaders([
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-For' => '203.0.113.10',
        ])
        ->get('http://localhost/logowanie')
        ->assertOk()
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000');

    // Niezaufany nadawca nie może podszyć się pod proxy.
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
        ->withHeaders([
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-For' => '203.0.113.10',
        ])
        ->get('http://localhost/logowanie')
        ->assertOk()
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('switches CSP between Report-Only and enforcing mode and applies security headers to API routes', function (): void {
    // Domyślnie tryb Report-Only z report-uri.
    config()->set('security.csp.enforce', false);

    $reportOnlyResponse = $this->get('/logowanie')->assertOk();
    $reportOnlyResponse->assertHeaderMissing('Content-Security-Policy');
    expect((string) $reportOnlyResponse->headers->get('Content-Security-Policy-Report-Only'))
        ->toContain('report-uri /csp-raport');

    // Przełączenie na tryb egzekwujący.
    config()->set('security.csp.enforce', true);

    $enforcedResponse = $this->get('/logowanie')->assertOk();
    $enforcedResponse->assertHeaderMissing('Content-Security-Policy-Report-Only');
    expect((string) $enforcedResponse->headers->get('Content-Security-Policy'))
        ->toContain('report-uri /csp-raport');

    // Ścieżki API dostają nosniff, Referrer-Policy, X-Frame-Options oraz HSTS w produkcji po HTTPS.
    app()->detectEnvironment(static fn (): string => 'production');
    config()->set('trustedproxy.proxies', '127.0.0.1');

    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->withHeaders(['X-Forwarded-Proto' => 'https'])
        ->getJson('http://localhost/api/v1/shop/status')
        ->assertStatus(401)
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000')
        ->assertHeaderMissing('Content-Security-Policy')
        ->assertHeaderMissing('Content-Security-Policy-Report-Only');
});

it('accepts CSP violation reports without CSRF, strips query strings before logging, rejects oversized payloads and throttles', function (): void {
    Log::spy();

    $payload = json_encode([
        'csp-report' => [
            'document-uri' => 'https://aikwarium.pl/zamowienia/1?token=tajny',
            'violated-directive' => 'script-src-elem',
            'effective-directive' => 'script-src',
            'blocked-uri' => 'https://evil.example/a.js?x=1',
            'source-file' => 'https://aikwarium.pl/zamowienia/1?secret=2',
            'line-number' => 42,
            'disposition' => 'report',
        ],
    ], JSON_THROW_ON_ERROR);

    $this->call('POST', '/csp-raport', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], $payload)
        ->assertNoContent();

    Log::shouldHaveReceived('warning')->once()->withArgs(static function (string $message, array $context): bool {
        return $message === 'Raport naruszenia CSP.'
            && $context['document_uri'] === 'https://aikwarium.pl/zamowienia/1'
            && $context['blocked_uri'] === 'https://evil.example/a.js'
            && $context['source_file'] === 'https://aikwarium.pl/zamowienia/1'
            && $context['line_number'] === 42;
    });

    // Zbyt duży ładunek jest odrzucany z kodem 413.
    $this->call('POST', '/csp-raport', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], str_repeat('a', 17000))
        ->assertStatus(413);

    // Limit 30 raportów na minutę z jednego IP (2 już poszły wyżej).
    for ($i = 0; $i < 28; $i++) {
        $this->call('POST', '/csp-raport', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], '{}')
            ->assertNoContent();
    }

    $this->call('POST', '/csp-raport', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], '{}')
        ->assertStatus(429);
});

it('renders order show view without inline onclick handlers', function (): void {
    [$shop, $owner, $location] = openShop();
    $customer = aquarist();

    $checkout = Checkout::create([
        'user_id' => $customer->id,
        'idempotency_key' => 'checkout-no-inline-js-1',
        'business_date' => now()->toDateString(),
        'orders_count' => 1,
        'submitted_at' => now(),
    ]);

    $order = Order::create([
        'checkout_id' => $checkout->id,
        'shop_id' => $shop->id,
        'location_id' => $location->id,
        'user_id' => $customer->id,
        'state' => OrderState::New,
        'version' => 1,
        'total_grosze' => 2500,
        'payment_mode' => PaymentMode::AtPickup,
        'fulfilment_mode' => FulfilmentMode::ToConfirm,
        'fulfilment_method' => FulfilmentMethod::Pickup,
        'ean13' => '2000100000024',
    ]);

    $response = $this->actingAs($customer)
        ->get(route('orders.show', $order->id))
        ->assertOk();

    $html = (string) $response->getContent();
    expect($html)->not->toContain('onclick=');
    expect($html)->toContain('data-copy-text="2000100000024"');
    expect($html)->toContain('data-confirm="Wycofać to zamówienie?"');
});

it('throttles login by IP across distinct emails and isolates clients behind trusted proxy', function (): void {
    config()->set('trustedproxy.proxies', '127.0.0.1');

    for ($i = 1; $i <= 20; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeaders(['X-Forwarded-For' => '203.0.113.100'])
            ->post('/logowanie', [
                'email' => "user{$i}@example.com",
                'password' => 'wrong-password',
            ])
            ->assertRedirect();
    }

    // 21. próba z tego samego IP klienta (mimo kolejnego nowego adresu e-mail) dostaje 429.
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->withHeaders(['X-Forwarded-For' => '203.0.113.100'])
        ->post('/logowanie', [
            'email' => 'user21@example.com',
            'password' => 'wrong-password',
        ])
        ->assertStatus(429);

    // Inny klient za tym samym zaufanym proxy ma osobny limit.
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->withHeaders(['X-Forwarded-For' => '203.0.113.200'])
        ->post('/logowanie', [
            'email' => 'other@example.com',
            'password' => 'wrong-password',
        ])
        ->assertRedirect();
});

it('throttles password change, account deletion, cart submission and payment webhooks', function (): void {
    $user = aquarist();

    // Zmiana hasła: 6/min
    for ($i = 0; $i < 6; $i++) {
        $this->actingAs($user)
            ->post(route('account.password'), [
                'current_password' => 'wrong-pass',
                'password' => 'NoweHaslo123!',
                'password_confirmation' => 'NoweHaslo123!',
            ])
            ->assertRedirect();
    }
    $this->actingAs($user)
        ->post(route('account.password'), [
            'current_password' => 'wrong-pass',
            'password' => 'NoweHaslo123!',
            'password_confirmation' => 'NoweHaslo123!',
        ])
        ->assertStatus(429);

    // Usunięcie konta: 5/min
    for ($i = 0; $i < 5; $i++) {
        $this->actingAs($user)
            ->delete(route('account.privacy.delete'), [
                'current_password' => 'wrong-pass',
                'confirmation' => 'NIE',
            ])
            ->assertRedirect();
    }
    $this->actingAs($user)
        ->delete(route('account.privacy.delete'), [
            'current_password' => 'wrong-pass',
            'confirmation' => 'NIE',
        ])
        ->assertStatus(429);

    // Wysyłka koszyka: 10/min
    for ($i = 0; $i < 10; $i++) {
        $this->actingAs($user)
            ->post(route('cart.submit'), [])
            ->assertRedirect();
    }
    $this->actingAs($user)
        ->post(route('cart.submit'), [])
        ->assertStatus(429);

    // Webhook płatności: 60/min
    for ($i = 0; $i < 60; $i++) {
        $this->postJson('/webhooki/platnosci/fake', ['event_id' => "evt_{$i}"])
            ->assertStatus(401);
    }
    $this->postJson('/webhooki/platnosci/fake', ['event_id' => 'evt_61'])
        ->assertStatus(429);
});
