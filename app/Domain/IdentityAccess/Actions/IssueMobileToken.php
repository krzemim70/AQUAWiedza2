<?php

namespace App\Domain\IdentityAccess\Actions;

use App\Domain\IdentityAccess\Data\IssuedMobileToken;
use App\Domain\IdentityAccess\Data\IssueMobileTokenData;
use App\Domain\IdentityAccess\Data\MobileDeviceData;
use App\Domain\IdentityAccess\MobileTokenPolicy;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\PersonalAccessToken;

/** Wydaje token urządzenia mobilnego (`mobile:app`), pilnując limitu urządzeń i usuwając najdawniej używane. */
class IssueMobileToken
{
    public function __construct(private Settings $settings) {}

    public function handle(IssueMobileTokenData $data): IssuedMobileToken
    {
        $deviceName = trim($data->deviceName);

        Validator::make(
            ['device_name' => $deviceName],
            ['device_name' => ['required', 'string', 'min:2', 'max:100']],
            [],
            ['device_name' => 'nazwa urządzenia'],
        )->validate();

        /** @var array<string, mixed> $config */
        $config = $this->settings->get(SettingKey::MobileApi);
        $maxDevices = max(1, (int) ($config['max_devices_per_user'] ?? 5));

        return DB::transaction(function () use ($data, $deviceName, $config, $maxDevices): IssuedMobileToken {
            $lockedUser = User::lockForUpdate()->findOrFail($data->user->id);
            $now = now();

            $tokens = $lockedUser->tokens()
                ->orderBy('id')
                ->get();

            $active = [];
            foreach ($tokens as $token) {
                if (! MobileTokenPolicy::isMobileToken($token)) {
                    continue;
                }

                if (MobileTokenPolicy::isExpired($token, $config, $now)) {
                    $token->delete();

                    continue;
                }

                $active[] = $token;
            }

            usort($active, static function (PersonalAccessToken $left, PersonalAccessToken $right): int {
                $leftAt = self::activityTimestamp($left);
                $rightAt = self::activityTimestamp($right);

                if ($leftAt !== $rightAt) {
                    return $leftAt <=> $rightAt;
                }

                return (int) $left->getKey() <=> (int) $right->getKey();
            });

            $revokedCount = 0;
            $overflow = count($active) - $maxDevices + 1;
            if ($overflow > 0) {
                foreach (array_slice($active, 0, $overflow) as $oldest) {
                    $oldest->delete();
                    $revokedCount++;
                }
            }

            $created = $lockedUser->createToken($deviceName, [MobileTokenPolicy::ABILITY]);
            $tokenId = (int) $created->accessToken->getKey();

            activity('mobile_api')
                ->performedOn($lockedUser)
                ->causedBy($lockedUser)
                ->event('mobile_login')
                ->withProperties([
                    'token_id' => $tokenId,
                    'device_name' => $deviceName,
                    'revoked_oldest_count' => $revokedCount,
                ])
                ->log('Zalogowano w aplikacji mobilnej.');

            return new IssuedMobileToken(
                token: $created->accessToken,
                plainTextToken: $created->plainTextToken,
                device: MobileDeviceData::fromToken($created->accessToken, $tokenId),
            );
        });
    }

    private static function activityTimestamp(PersonalAccessToken $token): int
    {
        $reference = $token->last_used_at instanceof DateTimeInterface
            ? $token->last_used_at
            : ($token->created_at instanceof DateTimeInterface ? $token->created_at : null);

        return $reference !== null ? Carbon::instance($reference)->getTimestamp() : 0;
    }
}
