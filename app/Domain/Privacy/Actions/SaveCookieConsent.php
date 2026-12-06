<?php

namespace App\Domain\Privacy\Actions;

use App\Domain\Privacy\Contracts\ConsentState;
use App\Domain\Privacy\Data\ConsentChoice;
use App\Domain\Privacy\Data\SaveCookieConsentData;
use App\Domain\Privacy\Data\SavedCookieConsent;

/** Zapisuje wybór zgody na ciasteczka w oparciu o aktualną wersję i czas życia z ustawień. */
class SaveCookieConsent
{
    public function __construct(
        private ConsentState $consentState,
    ) {}

    public function handle(SaveCookieConsentData $data): SavedCookieConsent
    {
        $choice = new ConsentChoice(
            version: $this->consentState->currentVersion(),
            personalization: $data->personalization,
            marketing: $data->marketing,
        );

        return new SavedCookieConsent(
            choice: $choice,
            cookieName: ConsentState::COOKIE_NAME,
            cookieValue: $choice->toCookieValue(),
            ttlMinutes: $this->consentState->ttlDays() * 24 * 60,
            cookiesToForget: $data->personalization ? [] : ConsentState::PERSONALIZATION_COOKIES,
        );
    }
}
