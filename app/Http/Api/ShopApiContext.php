<?php

namespace App\Http\Api;

use App\Domain\Shops\Data\ShopApiActor;
use App\Domain\Shops\Models\Shop;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use RuntimeException;

/** Odczyt uwierzytelnionego sklepu i tokenu Sanctum przypiętych do bieżącego żądania API. */
final class ShopApiContext
{
    public const ATTR_SHOP = 'shop_api.shop';

    public const ATTR_TOKEN = 'shop_api.token';

    public const ATTR_ACTOR = 'shop_api.actor';

    public static function shop(Request $request): Shop
    {
        $shop = $request->attributes->get(self::ATTR_SHOP);
        if (! $shop instanceof Shop) {
            throw new RuntimeException('Brak uwierzytelnionego sklepu w kontekście żądania API.');
        }

        return $shop;
    }

    public static function token(Request $request): PersonalAccessToken
    {
        $token = $request->attributes->get(self::ATTR_TOKEN);
        if (! $token instanceof PersonalAccessToken) {
            throw new RuntimeException('Brak uwierzytelnionego tokenu w kontekście żądania API.');
        }

        return $token;
    }

    public static function actor(Request $request): ShopApiActor
    {
        $actor = $request->attributes->get(self::ATTR_ACTOR);
        if (! $actor instanceof ShopApiActor) {
            throw new RuntimeException('Brak kontekstu aktora API w żądaniu.');
        }

        return $actor;
    }
}
