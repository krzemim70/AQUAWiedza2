<?php

namespace App\Domain\Shops\Models;

/** Stan generowania paczki archiwum danych sklepu (ZIP). */
enum ShopArchiveState: string
{
    case Queued = 'queued';
    case Ready = 'ready';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Queued => 'W trakcie generowania',
            self::Ready => 'Gotowe do pobrania',
            self::Failed => 'Błąd generowania',
        };
    }
}
