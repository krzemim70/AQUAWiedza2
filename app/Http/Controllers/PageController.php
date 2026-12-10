<?php

namespace App\Http\Controllers;

use App\Domain\Privacy\Contracts\ConsentState;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;

/** Strony treści w przygotowaniu: jeden widok, tytuł po adresie. */
class PageController
{
    private const TITLES = [
        'regulamin' => 'Regulamin',
        'prywatnosc' => 'Polityka prywatności',
        'kontakt' => 'Kontakt',
        'dla-sklepow' => 'Dla sklepów',
        'zasady-plasowania' => 'Zasady plasowania i ofert promowanych',
    ];

    public const SLUGS = ['regulamin', 'prywatnosc', 'kontakt', 'dla-sklepow', 'zasady-plasowania'];

    /**
     * Slugi opublikowanych stron gotowych do indeksowania i publikacji w mapie witryny.
     * Strony w przygotowaniu pozostają z `noindex` i poza mapą.
     *
     * @return list<string>
     */
    public static function indexableSlugs(): array
    {
        return [];
    }

    public function show(string $page, Settings $settings, ConsentState $consentState): View
    {
        $cookies = [];
        if ($page === 'prywatnosc') {
            /** @var SessionGuard $guard */
            $guard = Auth::guard('web');
            $sessionLifetime = config('session.lifetime').' min';
            $consentTtl = 'Do '.$consentState->ttlDays().' dni';
            $cookies = [
                [config('session.cookie'), 'Niezbędne', 'Utrzymuje sesję, w tym stan zalogowania.', config('session.expire_on_close') ? 'Do zamknięcia przeglądarki' : $sessionLifetime],
                ['XSRF-TOKEN', 'Niezbędne', 'Chroni formularze przed nieautoryzowanym wysłaniem z innej strony.', $sessionLifetime],
                [DropController::COOKIE, 'Niezbędne', 'Zapamiętuje wykorzystanie szybkiego doboru przez gościa.', 'Do '.$settings->get(SettingKey::DropCookieDays).' dni'],
                [$guard->getRecallerName(), 'Niezbędne', 'Utrzymuje logowanie po wybraniu opcji „Zapamiętaj mnie”.', 'Do 400 dni'],
                [ConsentState::COOKIE_NAME, 'Niezbędne', 'Zapamiętuje wybrany zakres zgody na ciasteczka oraz wersję ustawień.', $consentTtl],
                [ConsentState::RECENT_COOKIE, 'Personalizacja', 'Zapamiętuje ostatnio oglądane pozycje katalogu (bez danych osobowych), aby dopasować wyświetlane oferty. Zapisywane wyłącznie po zgodzie na personalizację.', $consentTtl],
                [ConsentState::CITY_COOKIE, 'Personalizacja', 'Zapamiętuje wybrane miasto na stronach publicznych (bez danych osobowych), aby pokazywać oferty z okolicy. Zapisywane wyłącznie po zgodzie na personalizację.', $consentTtl],
                [ConsentState::STATISTICS_COOKIE, 'Statystyki', 'Przechowuje losowy identyfikator sesji (UUID) bez danych osobowych do pomiaru korzystania z serwisu. Zapisywane wyłącznie po zgodzie na statystyki.', $consentTtl],
            ];
        }

        return view('public.page', [
            'page' => $page,
            'title' => self::TITLES[$page],
            'cookies' => $cookies,
            'analyticsRetentionMonths' => (int) $settings->get(SettingKey::AnalyticsRetentionMonths),
        ]);
    }
}
