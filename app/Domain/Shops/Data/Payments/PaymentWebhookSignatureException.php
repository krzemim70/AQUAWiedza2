<?php

namespace App\Domain\Shops\Data\Payments;

use RuntimeException;

/** Wyjątek rzucany, gdy podpis kryptograficzny lub format webhooka płatności jest nieprawidłowy. */
class PaymentWebhookSignatureException extends RuntimeException {}
