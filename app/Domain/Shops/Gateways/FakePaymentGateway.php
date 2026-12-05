<?php

namespace App\Domain\Shops\Gateways;

use App\Domain\Shops\Contracts\PaymentGateway;
use App\Domain\Shops\Data\Payments\CreatedPaymentResult;
use App\Domain\Shops\Data\Payments\CreateSplitPaymentCommand;
use App\Domain\Shops\Data\Payments\MerchantOnboardingData;
use App\Domain\Shops\Data\Payments\MerchantStatusResult;
use App\Domain\Shops\Data\Payments\ParsedWebhookEvent;
use App\Domain\Shops\Data\Payments\PaymentGatewayException;
use App\Domain\Shops\Data\Payments\PaymentWebhookSignatureException;
use App\Domain\Shops\Data\Payments\RefundResult;
use App\Domain\Shops\Data\Payments\RefundSplitCommand;
use App\Domain\Shops\Models\MerchantAccount;
use App\Domain\Shops\Models\PaymentIntent;
use App\Domain\Shops\Models\PaymentRefund;
use App\Domain\Shops\OnlinePayments;
use Illuminate\Support\Carbon;
use JsonException;

/**
 * Konfigurowalny sterownik testowy operatora płatności (bez wywołań sieciowych).
 * Obsługuje podział koszyka, podpisywane HMAC webhooki, zwroty oraz symulację błędów.
 */
class FakePaymentGateway implements PaymentGateway
{
    public const SIGNATURE_HEADER = 'X-Fake-Signature';

    /** @var list<CreateSplitPaymentCommand> */
    public array $createdPayments = [];

    /** @var list<RefundSplitCommand> */
    public array $requestedRefunds = [];

    private ?bool $overrideFailPayments = null;

    private ?bool $overrideFailRefunds = null;

    private ?bool $overrideAutoSucceedRefunds = null;

    private ?string $overrideWebhookSecret = null;

    public function providerKey(): string
    {
        return 'fake';
    }

    public function configure(
        ?bool $failPayments = null,
        ?bool $failRefunds = null,
        ?bool $autoSucceedRefunds = null,
        ?string $webhookSecret = null,
    ): self {
        if ($failPayments !== null) {
            $this->overrideFailPayments = $failPayments;
        }
        if ($failRefunds !== null) {
            $this->overrideFailRefunds = $failRefunds;
        }
        if ($autoSucceedRefunds !== null) {
            $this->overrideAutoSucceedRefunds = $autoSucceedRefunds;
        }
        if ($webhookSecret !== null) {
            $this->overrideWebhookSecret = $webhookSecret;
        }

        return $this;
    }

    public function reset(): void
    {
        $this->createdPayments = [];
        $this->requestedRefunds = [];
        $this->overrideFailPayments = null;
        $this->overrideFailRefunds = null;
        $this->overrideAutoSucceedRefunds = null;
        $this->overrideWebhookSecret = null;
    }

    public function signWebhook(string $rawBody): string
    {
        return hash_hmac('sha256', $rawBody, $this->webhookSecret());
    }

    public function createSplitPayment(CreateSplitPaymentCommand $command): CreatedPaymentResult
    {
        if (! OnlinePayments::fakeAllowed()) {
            throw new PaymentGatewayException('Sterownik testowy płatności jest zablokowany w tym środowisku.');
        }

        if ($command->totalGrosze <= 0) {
            throw new PaymentGatewayException('Kwota płatności musi być większa od zera.');
        }

        $allocatedSum = 0;
        foreach ($command->allocations as $allocation) {
            if ($allocation->grossGrosze <= 0 || $allocation->netShopGrosze < 0 || $allocation->commissionGrosze < 0) {
                throw new PaymentGatewayException('Nieprawidłowe kwoty podziału transakcji.');
            }
            if ($allocation->commissionGrosze + $allocation->netShopGrosze !== $allocation->grossGrosze) {
                throw new PaymentGatewayException('Suma prowizji i kwoty sklepu musi odpowiadać kwocie brutto.');
            }
            $allocatedSum += $allocation->grossGrosze;
        }

        if ($allocatedSum !== $command->totalGrosze) {
            throw new PaymentGatewayException('Suma alokacji musi być równa łącznej kwocie płatności.');
        }

        if ($this->shouldFailPayments()) {
            throw new PaymentGatewayException('Sterownik testowy odrzucił utworzenie płatności.');
        }

        $this->createdPayments[] = $command;

        $providerTxId = 'fake_tx_'.substr(hash('sha256', $command->idempotencyKey), 0, 24);
        $baseUrl = rtrim((string) config('payments.fake.redirect_base_url', '/_symulator-platnosci'), '/');

        return new CreatedPaymentResult(
            providerTxId: $providerTxId,
            status: PaymentIntent::STATUS_PENDING,
            redirectUrl: "{$baseUrl}/{$providerTxId}",
        );
    }

    /** @param array<string, string> $headers */
    public function verifyAndParseWebhook(string $rawBody, array $headers, ?string $sourceIp = null): ParsedWebhookEvent
    {
        if (! OnlinePayments::fakeAllowed()) {
            throw new PaymentWebhookSignatureException('Sterownik testowy płatności jest zablokowany w tym środowisku.');
        }

        $signature = $this->extractHeader($headers, self::SIGNATURE_HEADER);
        if ($signature === null || ! hash_equals($this->signWebhook($rawBody), trim($signature))) {
            throw new PaymentWebhookSignatureException('Nieprawidłowy podpis webhooka płatności.');
        }

        try {
            $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new PaymentWebhookSignatureException('Niepoprawny format JSON webhooka płatności.', 0, $e);
        }

        if (! is_array($decoded)) {
            throw new PaymentWebhookSignatureException('Ładunek webhooka musi być obiektem JSON.');
        }

        $eventId = isset($decoded['event_id']) && is_string($decoded['event_id']) ? trim($decoded['event_id']) : '';
        $providerTxId = isset($decoded['provider_tx_id']) && is_string($decoded['provider_tx_id']) ? trim($decoded['provider_tx_id']) : '';
        $eventType = isset($decoded['event_type']) && is_string($decoded['event_type']) ? trim($decoded['event_type']) : '';
        $status = isset($decoded['status']) && is_string($decoded['status']) ? trim($decoded['status']) : '';
        $currency = isset($decoded['currency']) && is_string($decoded['currency']) ? strtoupper(trim($decoded['currency'])) : 'PLN';

        if ($eventId === '' || $providerTxId === '' || $eventType === '' || $status === '' || ! isset($decoded['amount_grosze']) || ! is_int($decoded['amount_grosze'])) {
            throw new PaymentWebhookSignatureException('Brak wymaganych pól w webhooku płatności.');
        }

        $occurredAt = isset($decoded['occurred_at']) && is_string($decoded['occurred_at'])
            ? Carbon::parse($decoded['occurred_at'])->utc()
            : now();

        return new ParsedWebhookEvent(
            eventId: $eventId,
            providerTxId: $providerTxId,
            eventType: $eventType,
            status: $status,
            amountGrosze: $decoded['amount_grosze'],
            currency: $currency,
            occurredAt: $occurredAt,
            rawPayload: $decoded,
            providerRefundId: isset($decoded['provider_refund_id']) && is_string($decoded['provider_refund_id']) ? $decoded['provider_refund_id'] : null,
            failureReason: isset($decoded['failure_reason']) && is_string($decoded['failure_reason']) ? $decoded['failure_reason'] : null,
        );
    }

    public function refund(RefundSplitCommand $command): RefundResult
    {
        if (! OnlinePayments::fakeAllowed()) {
            throw new PaymentGatewayException('Sterownik testowy płatności jest zablokowany w tym środowisku.');
        }

        if ($command->amountGrosze <= 0) {
            throw new PaymentGatewayException('Kwota zwrotu musi być większa od zera.');
        }

        $this->requestedRefunds[] = $command;

        if ($this->shouldFailRefunds()) {
            return new RefundResult(
                providerRefundId: '',
                status: PaymentRefund::STATUS_FAILED,
                failureReason: 'Sterownik testowy zasymulował odrzucenie zwrotu.',
            );
        }

        $providerRefundId = 'fake_rf_'.substr(hash('sha256', $command->idempotencyKey), 0, 24);
        $status = $this->shouldAutoSucceedRefunds()
            ? PaymentRefund::STATUS_SUCCEEDED
            : PaymentRefund::STATUS_PROCESSING;

        return new RefundResult(
            providerRefundId: $providerRefundId,
            status: $status,
        );
    }

    public function registerOrSyncMerchant(MerchantOnboardingData $data): MerchantStatusResult
    {
        if (! OnlinePayments::fakeAllowed()) {
            throw new PaymentGatewayException('Sterownik testowy płatności jest zablokowany w tym środowisku.');
        }

        return new MerchantStatusResult(
            externalMerchantId: "fake_merchant_{$data->shopId}",
            externalPosId: "fake_pos_{$data->shopId}",
            kycStatus: MerchantAccount::STATUS_VERIFIED,
            payoutIbanMasked: $data->ibanMasked ?? 'PL**...0001',
        );
    }

    private function webhookSecret(): string
    {
        return $this->overrideWebhookSecret ?? (string) config('payments.fake.webhook_secret', 'aikwarium-fake-webhook-secret');
    }

    private function shouldFailPayments(): bool
    {
        return $this->overrideFailPayments ?? (bool) config('payments.fake.fail_payments', false);
    }

    private function shouldFailRefunds(): bool
    {
        return $this->overrideFailRefunds ?? (bool) config('payments.fake.fail_refunds', false);
    }

    private function shouldAutoSucceedRefunds(): bool
    {
        return $this->overrideAutoSucceedRefunds ?? (bool) config('payments.fake.auto_succeed_refunds', true);
    }

    /** @param array<string, string> $headers */
    private function extractHeader(array $headers, string $name): ?string
    {
        $needle = strtolower($name);
        foreach ($headers as $key => $value) {
            if (strtolower($key) === $needle) {
                return $value;
            }
        }

        return null;
    }
}
