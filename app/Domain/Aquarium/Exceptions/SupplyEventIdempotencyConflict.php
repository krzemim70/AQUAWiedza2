<?php

namespace App\Domain\Aquarium\Exceptions;

use RuntimeException;

/** Ten sam klucz idempotencji użyty z innym rodzajem lub czasem zdarzenia zapasu. */
class SupplyEventIdempotencyConflict extends RuntimeException {}
