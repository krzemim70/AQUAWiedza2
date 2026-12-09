<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\IdentityAccess\Actions\AcceptConsents;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Http\Api\MobileApiContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConsentApiController
{
    public function __construct(private Settings $settings) {}

    public function store(Request $request, AcceptConsents $consents): JsonResponse
    {
        $user = MobileApiContext::user($request);

        /** @var array{newsletter?: bool} $validated */
        $validated = $request->validate([
            'terms' => ['accepted'],
            'privacy' => ['accepted'],
            'adult' => ['accepted'],
            'newsletter' => ['sometimes', 'boolean'],
        ]);

        $consents->handle($user, (bool) ($validated['newsletter'] ?? false), $request->ip());

        return new JsonResponse([
            'data' => [
                'version' => (string) $this->settings->get(SettingKey::ConsentVersion),
                'consents_current' => true,
            ],
        ]);
    }
}
