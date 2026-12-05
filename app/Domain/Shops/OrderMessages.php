<?php

namespace App\Domain\Shops;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Models\OrderMessage;
use App\Domain\Shops\Models\OrderMessageAuthor;

/** Odczyt liczników nieprzeczytanych wiadomości i parametrów wątku zamówienia. */
class OrderMessages
{
    public function __construct(private Settings $settings) {}

    public function maxLength(): int
    {
        /** @var array<string, mixed> $config */
        $config = (array) $this->settings->get(SettingKey::ShopOrderMessages);

        return (int) ($config['max_length'] ?? 1000);
    }

    public function unreadCountForCustomer(int $userId): int
    {
        $now = now();

        return OrderMessage::query()
            ->join('shop_orders', 'shop_orders.id', '=', 'shop_order_messages.order_id')
            ->where('shop_orders.user_id', $userId)
            ->whereNull('shop_orders.pseudonymized_at')
            ->where(static function ($query) use ($now): void {
                $query->whereNull('shop_orders.pseudonymize_at')
                    ->orWhere('shop_orders.pseudonymize_at', '>', $now);
            })
            ->where('shop_order_messages.author_role', OrderMessageAuthor::Shop->value)
            ->whereNull('shop_order_messages.read_at')
            ->whereNull('shop_order_messages.pseudonymized_at')
            ->count();
    }

    /**
     * @param  list<int>  $orderIds
     * @return array<int, int>
     */
    public function unreadCountsByOrderForCustomer(int $userId, array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $now = now();

        /** @var array<int|string, int|string> $rows */
        $rows = OrderMessage::query()
            ->join('shop_orders', 'shop_orders.id', '=', 'shop_order_messages.order_id')
            ->where('shop_orders.user_id', $userId)
            ->whereIn('shop_order_messages.order_id', $orderIds)
            ->whereNull('shop_orders.pseudonymized_at')
            ->where(static function ($query) use ($now): void {
                $query->whereNull('shop_orders.pseudonymize_at')
                    ->orWhere('shop_orders.pseudonymize_at', '>', $now);
            })
            ->where('shop_order_messages.author_role', OrderMessageAuthor::Shop->value)
            ->whereNull('shop_order_messages.read_at')
            ->whereNull('shop_order_messages.pseudonymized_at')
            ->selectRaw('shop_order_messages.order_id as order_id, COUNT(*) as aggregate')
            ->groupBy('shop_order_messages.order_id')
            ->pluck('aggregate', 'order_id')
            ->all();

        $result = [];
        foreach ($rows as $orderId => $count) {
            $result[(int) $orderId] = (int) $count;
        }

        return $result;
    }

    public function unreadCountForShop(int $shopId): int
    {
        $now = now();

        return OrderMessage::query()
            ->join('shop_orders', 'shop_orders.id', '=', 'shop_order_messages.order_id')
            ->where('shop_order_messages.shop_id', $shopId)
            ->whereNull('shop_orders.pseudonymized_at')
            ->where(static function ($query) use ($now): void {
                $query->whereNull('shop_orders.pseudonymize_at')
                    ->orWhere('shop_orders.pseudonymize_at', '>', $now);
            })
            ->where('shop_order_messages.author_role', OrderMessageAuthor::Customer->value)
            ->whereNull('shop_order_messages.read_at')
            ->whereNull('shop_order_messages.pseudonymized_at')
            ->count();
    }

    public function unreadOrdersCountForShop(int $shopId): int
    {
        $now = now();

        return OrderMessage::query()
            ->join('shop_orders', 'shop_orders.id', '=', 'shop_order_messages.order_id')
            ->where('shop_order_messages.shop_id', $shopId)
            ->whereNull('shop_orders.pseudonymized_at')
            ->where(static function ($query) use ($now): void {
                $query->whereNull('shop_orders.pseudonymize_at')
                    ->orWhere('shop_orders.pseudonymize_at', '>', $now);
            })
            ->where('shop_order_messages.author_role', OrderMessageAuthor::Customer->value)
            ->whereNull('shop_order_messages.read_at')
            ->whereNull('shop_order_messages.pseudonymized_at')
            ->distinct('shop_order_messages.order_id')
            ->count('shop_order_messages.order_id');
    }
}
