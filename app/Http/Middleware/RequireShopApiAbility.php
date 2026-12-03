<?php

namespace App\Http\Middleware;

use App\Http\Api\ShopApiContext;
use App\Http\Api\ShopApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Egzekwuje wymagany zakres uprawnień (`ability`) na uwierzytelnionym tokenie sklepu. */
class RequireShopApiAbility
{
    public function handle(Request $request, Closure $next, string $ability): Response
    {
        $token = ShopApiContext::token($request);

        if (! $token->can($ability)) {
            throw new ShopApiException(
                403,
                'insufficient_scope',
                "Token API nie posiada wymaganego zakresu uprawnień: {$ability}.",
            );
        }

        return $next($request);
    }
}
