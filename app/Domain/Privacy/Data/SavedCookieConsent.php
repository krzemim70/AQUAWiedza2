<?php

namespace App\Domain\Privacy\Data;

/** Wynik zapisu zgody na ciasteczka gotowy do przekazania warstwie HTTP. */
final readonly class SavedCookieConsent
{
    /** @param  list<string>  $cookiesToForget */
    public function __construct(
        public ConsentChoice $choice,
        public string $cookieName,
        public string $cookieValue,
        public int $ttlMinutes,
        public array $cookiesToForget,
    ) {}
}
