<?php

namespace App\Http\Middleware;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Globalny wyłącznik awaryjny kreatora akwarium: przy wyłączonym zwraca 404. */
class EnsureCreatorEnabled
{
    public function __construct(private Settings $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) $this->settings->get(SettingKey::CreatorEnabled), 404);

        return $next($request);
    }
}
