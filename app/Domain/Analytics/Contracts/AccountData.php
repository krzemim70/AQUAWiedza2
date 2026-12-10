<?php

namespace App\Domain\Analytics\Contracts;

use App\Domain\Analytics\Models\AnalyticsEvent;

/** Kontrakt obsługi zdarzeń telemetrycznych przy usuwaniu konta użytkownika. */
class AccountData
{
    /** Odpina zdarzenia telemetryczne od usuwanego konta (ustawia `user_id` na `null`). */
    public function detachFor(int $userId): void
    {
        AnalyticsEvent::where('user_id', $userId)->update(['user_id' => null]);
    }
}
