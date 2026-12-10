<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\IdentityAccess\Actions\ExportAccount;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Http\Api\ApiError;
use App\Http\Api\MobileApiContext;
use App\Http\Api\MobileAquariumPayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class PrivacyApiController
{
    public function export(
        Request $request,
        ExportAccount $exportAccount,
        ResolveAccess $resolveAccess,
        Settings $settings,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        if (! $resolveAccess->handle($user, Feature::OwnData)->allowed) {
            return MobileAquariumPayload::denyAccess($request, $resolveAccess, $user, Feature::OwnData);
        }

        $minutes = max(1, (int) $settings->get(SettingKey::ExportIntervalMinutes));
        $retrySeconds = $minutes * 60;

        if (! Cache::add('account-export:'.$user->id, true, $retrySeconds)) {
            return ApiError::response(
                $request,
                429,
                'rate_limit_exceeded',
                'Limit pobrań danych został wykorzystany. Spróbuj ponownie później.',
                headers: ['Retry-After' => (string) $retrySeconds],
            );
        }

        return new JsonResponse(
            ['data' => $exportAccount->handle($user)],
            200,
            [
                'Cache-Control' => 'private, no-store',
                'Content-Disposition' => 'attachment; filename="aikwarium-moje-dane.json"',
            ],
            JSON_UNESCAPED_UNICODE,
        );
    }
}
