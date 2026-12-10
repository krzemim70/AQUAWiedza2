<?php

namespace App\Domain\Analytics\Models;

/** Zamknięta lista kroków lejka rejestrowanych przez własną telemetrię. */
enum FunnelEvent: string
{
    case HomeVisit = 'home_visit';
    case AdvisorStart = 'advisor_start';
    case AdvisorResult = 'advisor_result';
    case Registration = 'registration';
    case EmailVerified = 'email_verified';
    case FirstTank = 'first_tank';
    case FirstMeasurement = 'first_measurement';
    case OfferClick = 'offer_click';
    case CartAdd = 'cart_add';
    case OrderPlaced = 'order_placed';
    case ProTrialStart = 'pro_trial_start';
    case ProPurchase = 'pro_purchase';

    public function label(): string
    {
        return match ($this) {
            self::HomeVisit => 'Wejście na stronę główną',
            self::AdvisorStart => 'Start Doradcy',
            self::AdvisorResult => 'Wynik Doradcy',
            self::Registration => 'Rejestracja',
            self::EmailVerified => 'Potwierdzenie e-maila',
            self::FirstTank => 'Pierwszy zbiornik',
            self::FirstMeasurement => 'Pierwszy pomiar',
            self::OfferClick => 'Kliknięcie oferty',
            self::CartAdd => 'Dodanie do koszyka',
            self::OrderPlaced => 'Zamówienie',
            self::ProTrialStart => 'Start okresu próbnego Pro',
            self::ProPurchase => 'Zakup Pro',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $event): string => $event->value, self::cases());
    }
}
