<?php

namespace App\Filament\Shop;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Data\AccessDecision;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Shops\Access;
use App\Domain\Shops\Models\Shop;
use App\Models\User;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/** Wspólne drobiazgi panelu sklepu: bieżący sklep, dostęp zaplecza, kwoty i obsługa błędów operacji domenowych. */
final class Support
{
    public static function shop(): Shop
    {
        /** @var Shop */
        return Filament::getTenant();
    }

    public static function user(): User
    {
        /** @var User */
        return auth()->user();
    }

    public static function canReadBackoffice(): bool
    {
        return self::backofficeDecision(false)->allowed ?? false;
    }

    public static function canWriteBackoffice(): bool
    {
        return self::backofficeDecision(true)->allowed ?? false;
    }

    public static function supportsProducts(): bool
    {
        $shop = Filament::getTenant();

        return $shop instanceof Shop && app(Access::class)->supportsProducts($shop);
    }

    public static function supportsServices(): bool
    {
        $shop = Filament::getTenant();

        return $shop instanceof Shop && app(Access::class)->supportsServices($shop);
    }

    public static function backofficeDecision(bool $write = true): ?AccessDecision
    {
        $user = Filament::auth()->user();
        $shop = Filament::getTenant();
        if (! $user instanceof User || ! $shop instanceof Shop) {
            return null;
        }

        return app(ResolveAccess::class)->handle(
            $user,
            $write ? Feature::ShopBackofficeWrite : Feature::ShopBackofficeRead,
            ['shop_id' => $shop->id],
        );
    }

    public static function money(int $grosze): string
    {
        return number_format($grosze / 100, 2, ',', ' ').' zł';
    }

    /** Wykonuje operację domenową; błąd walidacji lub uprawnień pokazuje jako powiadomienie i przerywa akcję. */
    public static function run(Action $action, Closure $call): void
    {
        try {
            $call();
        } catch (ValidationException $e) {
            $action->failureNotificationTitle(collect($e->errors())->flatten()->implode(' '))->failure();
            $action->halt();
        } catch (AuthorizationException $e) {
            $action->failureNotificationTitle($e->getMessage())->failure();
            $action->halt();
        }
        $action->success();
    }
}
