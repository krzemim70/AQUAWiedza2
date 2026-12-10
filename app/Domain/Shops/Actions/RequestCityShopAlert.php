<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Contracts\Accounts;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Data\CityShopAlertData;
use App\Domain\Shops\Models\CityShopAlert;
use App\Domain\Shops\OfferAvailability;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Zapisuje prośbę o powiadomienie e-mail po aktywacji placówki sklepu w mieście. */
class RequestCityShopAlert
{
    public function __construct(
        private Accounts $accounts,
        private Settings $settings,
    ) {}

    public function handle(User $actor, CityShopAlertData $data): CityShopAlert
    {
        Gate::forUser($actor)->authorize('create', CityShopAlert::class);

        $cityLabel = trim($data->city);
        Validator::make(
            ['city' => $cityLabel],
            ['city' => ['required', 'string', 'min:2', 'max:100']],
            [
                'city.required' => 'Podaj nazwę miasta, dla którego chcesz dostać powiadomienie.',
                'city.min' => 'Nazwa miasta musi mieć co najmniej 2 znaki.',
            ],
            ['city' => 'miasto'],
        )->validate();

        $cityKey = OfferAvailability::cityKey($cityLabel);
        if ($cityKey === null) {
            throw ValidationException::withMessages(['city' => 'Podaj poprawną nazwę miasta.']);
        }

        return DB::transaction(function () use ($actor, $cityKey, $cityLabel): CityShopAlert {
            $user = $this->accounts->lock($actor->id) ?? throw new AuthorizationException;

            $existing = CityShopAlert::query()
                ->where('user_id', $user->id)
                ->where('city_key', $cityKey)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $limit = max(1, (int) $this->settings->get(SettingKey::CityShopAlertLimit));
            $currentCount = CityShopAlert::query()->where('user_id', $user->id)->count();
            if ($currentCount >= $limit) {
                throw ValidationException::withMessages([
                    'city' => "Możesz mieć maksymalnie {$limit} aktywnych próśb o powiadomienie o sklepie w mieście.",
                ]);
            }

            try {
                return CityShopAlert::create([
                    'user_id' => $user->id,
                    'city_key' => $cityKey,
                    'city_label' => $cityLabel,
                    'created_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                return CityShopAlert::query()
                    ->where('user_id', $user->id)
                    ->where('city_key', $cityKey)
                    ->firstOrFail();
            }
        }, 3);
    }
}
