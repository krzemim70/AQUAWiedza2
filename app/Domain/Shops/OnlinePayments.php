<?php

namespace App\Domain\Shops;

/**
 * Rozstrzyga, czy w bieżącym środowisku wolno korzystać ze sterownika testowego `fake`
 * oraz czy inicjacja płatności online jest aktywna.
 */
final class OnlinePayments
{
    public static function driver(): string
    {
        return trim((string) config('payments.driver', 'fake'));
    }

    public static function fakeAllowed(): bool
    {
        if (app()->isProduction()) {
            return false;
        }

        if (app()->environment(['local', 'testing'])) {
            return true;
        }

        return (bool) config('payments.allow_fake', false);
    }

    public static function isAvailable(): bool
    {
        $driver = self::driver();

        if ($driver === '' || $driver === 'disabled') {
            return false;
        }

        if ($driver === 'fake') {
            return self::fakeAllowed();
        }

        return true;
    }
}
