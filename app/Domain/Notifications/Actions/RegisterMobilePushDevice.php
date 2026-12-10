<?php

namespace App\Domain\Notifications\Actions;

use App\Domain\Notifications\Data\MobilePushDeviceData;
use App\Domain\Notifications\Models\MobilePushDevice;
use App\Domain\Notifications\Models\MobilePushPlatform;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Rejestruje lub odświeża token push Expo powiązany z kontem użytkownika i bieżącym tokenem API. */
class RegisterMobilePushDevice
{
    public function __construct(private Settings $settings) {}

    public function handle(User $actor, MobilePushDeviceData $data): MobilePushDevice
    {
        Gate::forUser($actor)->authorize('create', MobilePushDevice::class);

        $validated = Validator::make([
            'expo_token' => trim($data->expoToken),
            'platform' => mb_strtolower(trim($data->platform)),
            'device_name' => trim($data->deviceName),
        ], [
            'expo_token' => [
                'required',
                'string',
                'max:255',
                'regex:/^Expo(nent)?PushToken\[[A-Za-z0-9._-]{1,200}\]$/',
            ],
            'platform' => ['required', 'string', Rule::enum(MobilePushPlatform::class)],
            'device_name' => ['required', 'string', 'min:1', 'max:100'],
        ], [
            'expo_token.required' => 'Podaj token push urządzenia Expo.',
            'expo_token.max' => 'Token push urządzenia może mieć najwyżej 255 znaków.',
            'expo_token.regex' => 'Podaj poprawny token Expo Push (ExponentPushToken[...] lub ExpoPushToken[...]).',
            'platform.required' => 'Wybierz platformę urządzenia (ios lub android).',
            'platform.enum' => 'Wybierz poprawną platformę urządzenia (ios lub android).',
            'device_name.required' => 'Podaj nazwę urządzenia.',
            'device_name.max' => 'Nazwa urządzenia może mieć najwyżej 100 znaków.',
        ])->validate();

        /** @var array<string, mixed> $mobileConfig */
        $mobileConfig = (array) $this->settings->get(SettingKey::MobileApi);
        $maxDevicesPerUser = max(10, ((int) ($mobileConfig['max_devices_per_user'] ?? 5)) * 2);

        $hash = MobilePushDevice::hashToken($validated['expo_token']);

        return DB::transaction(function () use ($actor, $data, $validated, $hash, $maxDevicesPerUser): MobilePushDevice {
            User::whereKey($actor->id)->lockForUpdate()->firstOrFail();

            $device = MobilePushDevice::updateOrCreate(
                ['token_hash' => $hash],
                [
                    'user_id' => $actor->id,
                    'personal_access_token_id' => $data->personalAccessTokenId,
                    'expo_token' => $validated['expo_token'],
                    'platform' => MobilePushPlatform::from($validated['platform']),
                    'device_name' => $validated['device_name'],
                    'last_used_at' => now(),
                ],
            );

            $userDevices = MobilePushDevice::where('user_id', $actor->id)
                ->orderByDesc('last_used_at')
                ->orderByDesc('id')
                ->pluck('id')
                ->all();

            if (count($userDevices) > $maxDevicesPerUser) {
                $staleIds = array_slice($userDevices, $maxDevicesPerUser);
                MobilePushDevice::whereIn('id', $staleIds)->delete();
            }

            return $device;
        }, attempts: 3);
    }
}
