<?php

namespace App\Domain\Shops\Models;

/** Zakresy uprawnień tokenów API sklepu (zasada najmniejszych uprawnień). */
enum ShopApiAbility: string
{
    case StockRead = 'stock:read';
    case StockWrite = 'stock:write';
    case OrdersRead = 'orders:read';
    case OrdersWrite = 'orders:write';
    case WebhooksManage = 'webhooks:manage';

    public function label(): string
    {
        return match ($this) {
            self::StockRead => 'Odczyt kartoteki i stanów (stock:read)',
            self::StockWrite => 'Stany i ceny (stock:write)',
            self::OrdersRead => 'Odczyt zamówień (orders:read)',
            self::OrdersWrite => 'Obsługa zamówień (orders:write)',
            self::WebhooksManage => 'Zarządzanie webhookami (webhooks:manage)',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::StockRead => 'Wyszukiwanie pozycji kartoteki po kodzie kreskowym (EAN / 29…), odczyt stanów (wolny, zarezerwowany, kwarantanna) i powiązanych ofert.',
            self::StockWrite => 'Lista ofert, mapowanie external_sku oraz wsadowa aktualizacja stanów i cen (bez danych klientów).',
            self::OrdersRead => 'Odczyt zamówień, pozycji, danych kontaktowych i danych do faktury VAT (bez kodu odbioru).',
            self::OrdersWrite => 'Zmiany stanu zamówień: prepare, ready, confirm-pickup, cancel, approve, reject.',
            self::WebhooksManage => 'Konfiguracja adresu HTTPS webhooków, rotacja sekretu HMAC, ping i historia dostarczeń.',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
