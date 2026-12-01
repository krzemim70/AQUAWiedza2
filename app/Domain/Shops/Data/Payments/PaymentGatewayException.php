<?php

namespace App\Domain\Shops\Data\Payments;

use RuntimeException;

/** Błąd po stronie adaptera operatora płatności. */
class PaymentGatewayException extends RuntimeException {}
