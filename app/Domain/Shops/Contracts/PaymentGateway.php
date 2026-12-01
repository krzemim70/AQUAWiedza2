<?php

namespace App\Domain\Shops\Contracts;

use App\Domain\Shops\Data\Payments\CreatedPaymentResult;
use App\Domain\Shops\Data\Payments\CreateSplitPaymentCommand;
use App\Domain\Shops\Data\Payments\MerchantOnboardingData;
use App\Domain\Shops\Data\Payments\MerchantStatusResult;
use App\Domain\Shops\Data\Payments\ParsedWebhookEvent;
use App\Domain\Shops\Data\Payments\RefundResult;
use App\Domain\Shops\Data\Payments\RefundSplitCommand;

/**
 * Kontrakt operatora płatności Marketplace (split payment, idempotentne webhooki, zwroty, KYC submerchanta).
 * Kwoty w całej domenie przekazywane są jako liczby całkowite w groszach.
 */
interface PaymentGateway
{
    public function providerKey(): string;

    public function createSplitPayment(CreateSplitPaymentCommand $command): CreatedPaymentResult;

    /** @param array<string, string> $headers */
    public function verifyAndParseWebhook(string $rawBody, array $headers, ?string $sourceIp = null): ParsedWebhookEvent;

    public function refund(RefundSplitCommand $command): RefundResult;

    public function registerOrSyncMerchant(MerchantOnboardingData $data): MerchantStatusResult;
}
