<?php

namespace App\Domain\Privacy\Data;

/** Dane wejściowe zapisu zgody na ciasteczka. */
final readonly class SaveCookieConsentData
{
    public function __construct(
        public bool $personalization,
        public bool $marketing,
        public bool $statistics = false,
    ) {}
}
