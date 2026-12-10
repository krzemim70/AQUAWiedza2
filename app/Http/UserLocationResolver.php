<?php

namespace App\Http;

use App\Domain\Privacy\Contracts\ConsentState;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Contracts\PublicServices;
use App\Domain\Shops\OfferAvailability;
use Illuminate\Http\Request;

/**
 * Wspólne rozstrzyganie i zapis okolicy dla strony głównej (`/`, POST `/okolica`) oraz listingów.
 * Priorytet: parametry zapytania (`miasto`, `promien`) > sesja `home_location` > ciasteczko `aikwarium_city` (po zgodzie) > `user->city` (gdy na liście).
 */
final class UserLocationResolver
{
    public const SESSION_KEY = 'home_location';

    public const CLEARED_SESSION_KEY = 'home_location_cleared';

    public const UNKNOWN_CITY_MESSAGE = 'Nie znamy tej miejscowości. Użyj lokalizacji albo wybierz najbliższe miasto z listy.';

    private const MAX_RADIUS_KM = 500;

    public function __construct(
        private PublicOffers $offers,
        private PublicServices $services,
        private Settings $settings,
        private ConsentState $consent,
    ) {}

    /** @return list<int> */
    public function radiusOptions(): array
    {
        /** @var array<string, mixed> $config */
        $config = (array) $this->settings->get(SettingKey::LocationRadii);
        $raw = is_array($config['options'] ?? null) ? $config['options'] : [10, 25, 50];
        $options = [];
        foreach ($raw as $value) {
            if (is_numeric($value) && (int) $value >= 1) {
                $options[] = min((int) $value, self::MAX_RADIUS_KM);
            }
        }

        if ($options === []) {
            $options = [10, 25, 50];
        }

        $options = array_values(array_unique($options));
        sort($options, SORT_NUMERIC);

        return $options;
    }

    public function defaultRadius(): int
    {
        /** @var array<string, mixed> $config */
        $config = (array) $this->settings->get(SettingKey::LocationRadii);
        $default = (int) ($config['default'] ?? 25);

        return max(1, min($default, self::MAX_RADIUS_KM));
    }

    /** @return list<string> */
    public function allActiveCities(): array
    {
        $byKey = [];
        foreach ([...$this->offers->activeCities(), ...$this->services->activeCities()] as $city) {
            $trimmed = trim($city);
            $key = OfferAvailability::cityKey($trimmed);
            if ($key !== null && ! isset($byKey[$key])) {
                $byKey[$key] = $trimmed;
            }
        }
        ksort($byKey, SORT_STRING);

        return array_values($byKey);
    }

    /**
     * Dopasowuje nazwę miasta do listy aktywnych miast (niezależnie od wielkości liter i polskich znaków).
     *
     * @param  list<string>  $activeCities
     */
    public function matchActiveCity(string $input, array $activeCities): ?string
    {
        $wantedKey = OfferAvailability::cityKey($input);
        if ($wantedKey === null) {
            return null;
        }

        foreach ($activeCities as $city) {
            if (OfferAvailability::cityKey($city) === $wantedKey) {
                return $city;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $activeCities
     * @return array{
     *     location: UserLocation|null,
     *     unknownCityMessage: string|null,
     *     unknownCity: string|null,
     *     fromQuery: bool,
     *     explicitlyCleared: bool,
     *     hasImplicitDefault: bool,
     *     canSaveAsUserCity: bool,
     *     radiusOptions: list<int>,
     * }
     */
    public function resolve(
        Request $request,
        array $activeCities,
        bool $applyDefaultRadius = true,
        bool $allowSessionAndCookie = true,
        bool $allowUserCity = true,
    ): array {
        $radiusOptions = $this->radiusOptions();
        $defaultRadius = $this->defaultRadius();
        $parsedQueryRadius = self::parseRadiusKm($request->query('promien'));
        if ($parsedQueryRadius !== null && ! in_array($parsedQueryRadius, $radiusOptions, true)) {
            $radiusOptions[] = $parsedQueryRadius;
            sort($radiusOptions, SORT_NUMERIC);
        }

        $location = null;
        $unknownCityMessage = null;
        $unknownCity = null;
        $fromQuery = false;
        $explicitlyCleared = false;
        $hasImplicitDefault = false;

        $user = $request->user();
        $userCityRaw = $user !== null ? trim((string) ($user->city ?? '')) : '';
        $matchedUserCity = $userCityRaw !== '' ? $this->matchActiveCity($userCityRaw, $activeCities) : null;
        $sessionCleared = $allowSessionAndCookie && (bool) $request->session()->get(self::CLEARED_SESSION_KEY, false);
        $sessionData = $allowSessionAndCookie ? $request->session()->get(self::SESSION_KEY) : null;
        $cookieCity = null;
        if ($allowSessionAndCookie && $this->consent->allowsPersonalization($request)) {
            $rawCookie = $request->cookie(ConsentState::CITY_COOKIE);
            if (is_string($rawCookie) && trim($rawCookie) !== '') {
                $cookieCity = $this->matchActiveCity(trim($rawCookie), $activeCities);
            }
        }

        if ($allowSessionAndCookie && ! $sessionCleared && (is_array($sessionData) || $cookieCity !== null)) {
            $hasImplicitDefault = true;
        } elseif ($allowUserCity && ! $sessionCleared && $matchedUserCity !== null) {
            $hasImplicitDefault = true;
        }

        if ($request->query->has('miasto')) {
            $fromQuery = true;
            $rawCity = $request->query('miasto');
            $trimmed = is_string($rawCity) ? trim($rawCity) : '';

            if ($trimmed === '' || mb_strtolower($trimmed) === 'wszystkie') {
                $explicitlyCleared = true;
            } else {
                $matched = $this->matchActiveCity($trimmed, $activeCities);
                if ($matched !== null) {
                    $coords = $this->offers->cityLocation($matched);
                    $radius = $parsedQueryRadius;
                    if ($radius === null && $applyDefaultRadius && $coords !== null) {
                        $radius = $defaultRadius;
                    }
                    $location = new UserLocation(
                        source: 'city',
                        label: $matched,
                        city: $matched,
                        latitude: $coords['lat'] ?? null,
                        longitude: $coords['lng'] ?? null,
                        radiusKm: $radius,
                    );
                } else {
                    $unknownCity = $trimmed;
                    $unknownCityMessage = self::UNKNOWN_CITY_MESSAGE;
                    $location = new UserLocation(
                        source: 'city',
                        label: $trimmed,
                        city: $trimmed,
                        latitude: null,
                        longitude: null,
                        radiusKm: $parsedQueryRadius,
                        unknown: true,
                    );
                }
            }
        } elseif ($allowSessionAndCookie && ! $sessionCleared && is_array($sessionData)) {
            /** @var array<string, mixed> $sessionData */
            $location = $this->fromSessionArray($sessionData, $activeCities, $parsedQueryRadius, $applyDefaultRadius, $defaultRadius);
        } elseif ($allowSessionAndCookie && ! $sessionCleared && $cookieCity !== null) {
            $coords = $this->offers->cityLocation($cookieCity);
            $radius = $parsedQueryRadius ?? ($applyDefaultRadius && $coords !== null ? $defaultRadius : null);
            $location = new UserLocation(
                source: 'city',
                label: $cookieCity,
                city: $cookieCity,
                latitude: $coords['lat'] ?? null,
                longitude: $coords['lng'] ?? null,
                radiusKm: $radius,
            );
        } elseif ($allowUserCity && ! $sessionCleared && $matchedUserCity !== null) {
            $coords = $this->offers->cityLocation($matchedUserCity);
            $radius = $parsedQueryRadius ?? ($applyDefaultRadius && $coords !== null ? $defaultRadius : null);
            $location = new UserLocation(
                source: 'city',
                label: $matchedUserCity,
                city: $matchedUserCity,
                latitude: $coords['lat'] ?? null,
                longitude: $coords['lng'] ?? null,
                radiusKm: $radius,
            );
        }

        if ($location !== null && $location->radiusKm !== null && ! in_array($location->radiusKm, $radiusOptions, true)) {
            $radiusOptions[] = $location->radiusKm;
            sort($radiusOptions, SORT_NUMERIC);
        }

        $canSaveAsUserCity = $user !== null
            && ! $user->isSuspended()
            && $location !== null
            && ! $location->unknown
            && $location->city !== null
            && OfferAvailability::cityKey($userCityRaw) !== OfferAvailability::cityKey($location->city);

        return [
            'location' => $location,
            'unknownCityMessage' => $unknownCityMessage,
            'unknownCity' => $unknownCity,
            'fromQuery' => $fromQuery,
            'explicitlyCleared' => $explicitlyCleared,
            'hasImplicitDefault' => $hasImplicitDefault,
            'canSaveAsUserCity' => $canSaveAsUserCity,
            'radiusOptions' => $radiusOptions,
        ];
    }

    public function buildCityLocation(string $matchedCity, ?int $radiusKm = null): UserLocation
    {
        $coords = $this->offers->cityLocation($matchedCity);
        $radius = $radiusKm ?? $this->defaultRadius();

        return new UserLocation(
            source: 'city',
            label: $matchedCity,
            city: $matchedCity,
            latitude: $coords['lat'] ?? null,
            longitude: $coords['lng'] ?? null,
            radiusKm: $coords !== null ? $radius : null,
        );
    }

    public function buildCoordsLocation(float $lat, float $lng, ?int $radiusKm = null): UserLocation
    {
        return new UserLocation(
            source: 'coords',
            label: 'Twoja lokalizacja',
            city: null,
            latitude: round($lat, 2),
            longitude: round($lng, 2),
            radiusKm: $radiusKm ?? $this->defaultRadius(),
        );
    }

    public static function parseRadiusKm(mixed $raw): ?int
    {
        if (! is_scalar($raw)) {
            return null;
        }

        $trimmed = trim((string) $raw);
        if ($trimmed === '' || ! ctype_digit($trimmed)) {
            return null;
        }

        $value = (int) $trimmed;
        if ($value < 1) {
            return null;
        }

        return min($value, self::MAX_RADIUS_KM);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $activeCities
     */
    private function fromSessionArray(
        array $data,
        array $activeCities,
        ?int $queryRadius,
        bool $applyDefaultRadius,
        int $defaultRadius,
    ): ?UserLocation {
        $city = is_string($data['city'] ?? null) && trim($data['city']) !== '' ? trim($data['city']) : null;
        $source = is_string($data['source'] ?? null) ? $data['source'] : ($city !== null ? 'city' : 'coords');
        $lat = isset($data['lat']) && is_numeric($data['lat']) ? (float) $data['lat'] : null;
        $lng = isset($data['lng']) && is_numeric($data['lng']) ? (float) $data['lng'] : null;
        $storedRadius = isset($data['radius']) && is_numeric($data['radius']) && (int) $data['radius'] >= 1
            ? min((int) $data['radius'], self::MAX_RADIUS_KM)
            : null;

        if ($source === 'city' && $city !== null) {
            $matched = $this->matchActiveCity($city, $activeCities) ?? $city;
            if ($lat === null || $lng === null) {
                $coords = $this->offers->cityLocation($matched);
                $lat = $coords['lat'] ?? null;
                $lng = $coords['lng'] ?? null;
            }
            $radius = $queryRadius ?? $storedRadius ?? ($applyDefaultRadius && $lat !== null && $lng !== null ? $defaultRadius : null);

            return new UserLocation(
                source: 'city',
                label: $matched,
                city: $matched,
                latitude: $lat,
                longitude: $lng,
                radiusKm: $radius,
            );
        }

        if ($lat === null || $lng === null) {
            return null;
        }

        $label = is_string($data['label'] ?? null) && trim($data['label']) !== ''
            ? trim($data['label'])
            : 'Twoja lokalizacja';
        $radius = $queryRadius ?? $storedRadius ?? $defaultRadius;

        return new UserLocation(
            source: 'coords',
            label: $label,
            city: null,
            latitude: round($lat, 2),
            longitude: round($lng, 2),
            radiusKm: $radius,
        );
    }
}
