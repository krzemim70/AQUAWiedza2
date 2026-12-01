<?php

use App\Domain\Shops\Data\Payments\CreateSplitPaymentCommand;
use App\Domain\Shops\Data\Payments\MerchantOnboardingData;
use App\Domain\Shops\Data\Payments\PaymentAllocationItem;
use App\Domain\Shops\Data\Payments\PaymentGatewayException;
use App\Domain\Shops\Data\Payments\PaymentWebhookSignatureException;
use App\Domain\Shops\Data\Payments\RefundSplitCommand;
use App\Domain\Shops\Gateways\FakePaymentGateway;
use App\Domain\Shops\Models\MerchantAccount;
use App\Domain\Shops\Models\PaymentIntent;
use App\Domain\Shops\Models\PaymentRefund;

it('creates idempotent split payments and validates grosze allocation sums', function () {
    $gateway = new FakePaymentGateway;
    $command = new CreateSplitPaymentCommand(
        idempotencyKey: 'split-key-0001',
        checkoutId: 10,
        totalGrosze: 3500,
        currency: 'PLN',
        description: 'Zamówienie testowe',
        buyerEmail: 'klient@example.test',
        returnUrl: 'http://localhost/zamowienia',
        notifyUrl: 'http://localhost/webhooki/platnosci/fake',
        expiresAt: now()->addMinutes(15),
        allocations: [
            new PaymentAllocationItem(1, 10, 'fake_merchant_10', 2000, 50, 1950, 'Zamówienie #1'),
            new PaymentAllocationItem(2, 11, 'fake_merchant_11', 1500, 0, 1500, 'Zamówienie #2'),
        ],
    );

    $first = $gateway->createSplitPayment($command);
    $second = $gateway->createSplitPayment($command);

    expect($first->providerTxId)->toBe($second->providerTxId)
        ->and($first->status)->toBe(PaymentIntent::STATUS_PENDING)
        ->and($first->redirectUrl)->toContain($first->providerTxId)
        ->and($gateway->createdPayments)->toHaveCount(2);

    $badSum = new CreateSplitPaymentCommand(
        idempotencyKey: 'split-key-bad',
        checkoutId: 10,
        totalGrosze: 4000,
        currency: 'PLN',
        description: 'Błędna suma',
        buyerEmail: 'klient@example.test',
        returnUrl: 'http://localhost/zamowienia',
        notifyUrl: 'http://localhost/webhooki/platnosci/fake',
        expiresAt: now()->addMinutes(15),
        allocations: [
            new PaymentAllocationItem(1, 10, 'fake_merchant_10', 2000, 0, 2000, 'Zamówienie #1'),
        ],
    );

    expect(fn () => $gateway->createSplitPayment($badSum))->toThrow(PaymentGatewayException::class);
});

it('verifies HMAC webhook signatures and rejects tampered payloads', function () {
    $gateway = new FakePaymentGateway;
    $raw = json_encode([
        'event_id' => 'evt-100',
        'provider_tx_id' => 'fake_tx_abc',
        'event_type' => 'payment.succeeded',
        'status' => 'succeeded',
        'amount_grosze' => 4500,
        'currency' => 'PLN',
    ], JSON_THROW_ON_ERROR);

    $signature = $gateway->signWebhook($raw);
    $parsed = $gateway->verifyAndParseWebhook($raw, [FakePaymentGateway::SIGNATURE_HEADER => $signature]);

    expect($parsed->eventId)->toBe('evt-100')
        ->and($parsed->providerTxId)->toBe('fake_tx_abc')
        ->and($parsed->amountGrosze)->toBe(4500)
        ->and($parsed->currency)->toBe('PLN');

    expect(fn () => $gateway->verifyAndParseWebhook($raw, [FakePaymentGateway::SIGNATURE_HEADER => 'bad']))
        ->toThrow(PaymentWebhookSignatureException::class)
        ->and(fn () => $gateway->verifyAndParseWebhook($raw, []))
        ->toThrow(PaymentWebhookSignatureException::class);
});

it('supports configurable refund outcomes and merchant onboarding without network calls', function () {
    $gateway = new FakePaymentGateway;
    $refundCmd = new RefundSplitCommand(
        idempotencyKey: 'refund-key-001',
        providerTxId: 'fake_tx_1',
        externalMerchantId: 'fake_merchant_1',
        orderId: 5,
        amountGrosze: 2500,
        commissionRefundGrosze: 0,
        currency: 'PLN',
        reasonCode: 'livestock_mortality_or_illness',
    );

    $ok = $gateway->refund($refundCmd);
    expect($ok->status)->toBe(PaymentRefund::STATUS_SUCCEEDED)
        ->and($ok->providerRefundId)->toStartWith('fake_rf_');

    $gateway->configure(failRefunds: true);
    $failed = $gateway->refund($refundCmd);
    expect($failed->status)->toBe(PaymentRefund::STATUS_FAILED)
        ->and($failed->failureReason)->not->toBeNull();

    $merchant = $gateway->registerOrSyncMerchant(new MerchantOnboardingData(7, 'Sklep Test', '5260250274'));
    expect($merchant->kycStatus)->toBe(MerchantAccount::STATUS_VERIFIED)
        ->and($merchant->externalMerchantId)->toBe('fake_merchant_7');
});
