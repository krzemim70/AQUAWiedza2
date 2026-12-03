<?php

namespace App\Domain\Shops\Models;

/** Typy zdarzeń wysyłanych w wychodzących webhookach sklepu. */
enum ShopWebhookEvent: string
{
    case OrderCreated = 'order.created';
    case OrderStateChanged = 'order.state_changed';
    case InStockStatusChanged = 'stock.in_stock_status_changed';
    case Ping = 'webhook.ping';

    public function label(): string
    {
        return match ($this) {
            self::OrderCreated => 'Nowe zamówienie gotowe do realizacji (order.created)',
            self::OrderStateChanged => 'Zmiana stanu zamówienia (order.state_changed)',
            self::InStockStatusChanged => 'Zmiana statusu kwalifikacji „Na stanie” (stock.in_stock_status_changed)',
            self::Ping => 'Zdarzenie testowe (webhook.ping)',
        };
    }

    /** @return list<string> */
    public static function subscribableValues(): array
    {
        return [
            self::OrderCreated->value,
            self::OrderStateChanged->value,
            self::InStockStatusChanged->value,
        ];
    }

    /** @return array<string, string> */
    public static function subscribableOptions(): array
    {
        return [
            self::OrderCreated->value => self::OrderCreated->label(),
            self::OrderStateChanged->value => self::OrderStateChanged->label(),
            self::InStockStatusChanged->value => self::InStockStatusChanged->label(),
        ];
    }
}
