<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderMessage;
use App\Domain\Shops\Models\OrderMessageAuthor;
use App\Domain\Shops\Policies\OrderMessagePolicy;
use App\Models\User;

/** Oznacza nieprzeczytane wiadomości drugiej strony w wątku zamówienia jako przeczytane. */
class MarkOrderMessagesRead
{
    public function __construct(private OrderMessagePolicy $policy) {}

    public function handle(User $actor, Order $order, ?OrderMessageAuthor $asRole = null): int
    {
        $this->policy->markRead($actor, $order, $asRole)->authorize();

        if (! $order->contactVisible()) {
            return 0;
        }

        $readerRole = $this->policy->resolveAuthorRole($actor, $order, $asRole);
        if ($readerRole === null) {
            return 0;
        }

        $otherRole = $readerRole === OrderMessageAuthor::Customer
            ? OrderMessageAuthor::Shop
            : OrderMessageAuthor::Customer;

        return OrderMessage::query()
            ->where('order_id', $order->id)
            ->where('author_role', $otherRole->value)
            ->whereNull('read_at')
            ->whereNull('pseudonymized_at')
            ->update(['read_at' => now()]);
    }
}
