<?php

namespace App\Http\Controllers;

use App\Domain\Privacy\Actions\SaveCookieConsent;
use App\Domain\Privacy\Data\SaveCookieConsentData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/** Obsługuje zapis zgody na ciasteczka z formularza POST (bez JS) i żądań JSON (z JS). */
class CookieConsentController
{
    public function store(Request $request, SaveCookieConsent $saveConsent): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'string', 'in:accept_all,necessary,custom'],
            'personalization' => ['sometimes', 'boolean'],
            'marketing' => ['sometimes', 'boolean'],
            'statistics' => ['sometimes', 'boolean'],
        ]);

        $action = (string) $validated['action'];
        [$personalization, $marketing, $statistics] = match ($action) {
            'accept_all' => [true, true, true],
            'necessary' => [false, false, false],
            default => [
                $request->boolean('personalization'),
                $request->boolean('marketing'),
                $request->boolean('statistics'),
            ],
        };

        $saved = $saveConsent->handle(new SaveCookieConsentData($personalization, $marketing, $statistics));

        $response = $request->expectsJson()
            ? response()->json([
                'saved' => true,
                'version' => $saved->choice->version,
                'personalization' => $saved->choice->personalization,
                'marketing' => $saved->choice->marketing,
                'statistics' => $saved->choice->statistics,
            ])
            : redirect()->to($this->safeBackUrl($request));

        $response->withCookie(cookie(
            $saved->cookieName,
            $saved->cookieValue,
            $saved->ttlMinutes,
        ));

        foreach ($saved->cookiesToForget as $cookieName) {
            Cookie::unqueue($cookieName);
            $response->withCookie(Cookie::forget($cookieName));
        }

        return $response;
    }

    private function safeBackUrl(Request $request): string
    {
        $fallback = route('home');
        $previous = url()->previous($fallback);
        $parts = parse_url($previous);

        if (! is_array($parts)) {
            return $fallback;
        }

        if (isset($parts['host']) && strcasecmp($parts['host'], $request->getHost()) !== 0) {
            return $fallback;
        }

        $path = $parts['path'] ?? '/';
        if ($path === '' || ! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return $fallback;
        }

        $query = [];
        if (isset($parts['query'])) {
            parse_str($parts['query'], $query);
            unset($query['ustawienia-ciasteczek']);
        }

        $qs = http_build_query($query);

        return $qs !== '' ? $path.'?'.$qs : $path;
    }
}
