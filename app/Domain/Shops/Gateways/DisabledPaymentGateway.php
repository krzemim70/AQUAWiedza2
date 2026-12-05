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

/**
 * Sterownik zastępczy używany, gdy płatności online są wyłączone (np. produkcja bez realnego operatora).
 */
class DisabledPaymentGateway implements PaymentGateway
{
    public function providerKey(): string
    {
        return 'disabled';
    }

    public function createSplitPayment(CreateSplitPaymentCommand $command): CreatedPaymentResult
    {
        throw new PaymentGatewayException('Płatności online są obecnie wyłączone.');
    }

    /** @param array<string, string> $headers */
    public function verifyAndParseWebhook(string $rawBody, array $headers, ?string $sourceIp = null): ParsedWebhookEvent
    {
        throw new PaymentWebhookSignatureException('Płatności online są obecnie wyłączone.');
    }

    public function refund(RefundSplitCommand $command): RefundResult
    {
        throw new PaymentGatewayException('Płatności online są obecnie wyłączone.');
    }

    public function registerOrSyncMerchant(MerchantOnboardingData $data): MerchantStatusResult
    {
        throw new PaymentGatewayException('Płatności online są obecnie wyłączone.');
    }
}
