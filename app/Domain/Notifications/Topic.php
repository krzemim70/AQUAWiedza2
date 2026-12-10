<?php

namespace App\Domain\Notifications;

enum Topic: string
{
    case Availability = 'availability';
    case Reminders = 'reminders';
    case Reviews = 'reviews';
    case LowStock = 'low_stock';
    case CityShops = 'city_shops';
    case OrderMessages = 'order_messages';
    case ServiceRequests = 'service_requests';
    case Orders = 'orders';
    case AccountSecurity = 'account_security';
    case Marketing = 'marketing';

    public function isTransactional(): bool
    {
        return $this === self::Orders || $this === self::AccountSecurity;
    }

    public function defaultEmail(): bool
    {
        return match ($this) {
            self::Reminders, self::LowStock, self::Marketing => false,
            default => true,
        };
    }

    public function requiresMarketingConsent(): bool
    {
        return $this === self::Marketing;
    }

    public function label(): string
    {
        return match ($this) {
            self::Reminders => 'Przypomnienia o badaniach i pracach',
            self::LowStock => 'Kończące się zapasy',
            self::CityShops => 'Nowe sklepy w okolicy',
            self::Availability => 'Dostępność obserwowanych produktów',
            self::OrderMessages => 'Wiadomości w zamówieniach',
            self::ServiceRequests => 'Zgłoszenia usług',
            self::Orders => 'Zamówienia i dostawy',
            self::AccountSecurity => 'Bezpieczeństwo konta',
            self::Marketing => 'Wiadomości marketingowe',
            self::Reviews => 'Opinie o sklepach',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Reminders => 'E-mail w dniu zaplanowanego przypomnienia w Twoim akwarium.',
            self::LowStock => 'E-mail, gdy szacowany zapas karmy lub preparatu zbliża się do końca.',
            self::CityShops => 'E-mail po otwarciu aktywnej placówki sklepu w wybranym przez Ciebie mieście.',
            self::Availability => 'E-mail, gdy obserwowany gatunek lub produkt pojawi się w ofercie.',
            self::OrderMessages => 'Zbiorczy e-mail o nowej odpowiedzi w wątku zamówienia.',
            self::ServiceRequests => 'E-mail o statusie zgłoszenia usługi oraz nowych wiadomościach.',
            self::Orders => 'Transakcyjne informacje o statusie zamówień i dostaw. Zawsze wysyłane; niepilne respektują ciszę nocną.',
            self::AccountSecurity => 'Transakcyjne wiadomości bezpieczeństwa (weryfikacja e-maila, zmiana hasła). Zawsze wysyłane natychmiast.',
            self::Marketing => 'Informacje o nowościach i funkcjach serwisu (osobna zgoda marketingowa).',
            self::Reviews => 'Informacje związane z opiniami po odebranych zamówieniach.',
        };
    }

    public function consentQuestion(): ?string
    {
        return match ($this) {
            self::Reminders => 'Czy wysyłać Ci e-mail, gdy zbliża się termin badania lub pracy w akwarium?',
            self::LowStock => 'Czy wysyłać Ci e-mail, gdy zapas preparatu lub karmy będzie się kończył?',
            self::CityShops => 'Czy wysyłać Ci e-mail, gdy w okolicy pojawi się nowy sklep?',
            default => null,
        };
    }

    /** @return list<self> */
    public static function manageable(): array
    {
        return [
            self::Reminders,
            self::LowStock,
            self::CityShops,
            self::Availability,
            self::OrderMessages,
            self::ServiceRequests,
            self::Orders,
            self::Marketing,
        ];
    }

    /** @return list<self> */
    public static function contextualTopics(): array
    {
        return [
            self::Reminders,
            self::LowStock,
            self::CityShops,
        ];
    }
}
