<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\IdentityAccess\Actions\AcceptConsents;
use App\Domain\IdentityAccess\Actions\CancelProTrial;
use App\Domain\IdentityAccess\Actions\GetProTrialStatus;
use App\Domain\IdentityAccess\Actions\StartProTrial;
use App\Domain\IdentityAccess\Data\ProTrialStatus;
use App\Http\Api\ApiError;
use App\Http\Api\MobileApiContext;
use App\Http\Api\MobileAquariumPayload;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Rozpoczęcie i natychmiastowa rezygnacja z jednorazowego okresu próbnego planu Pro bez karty. */
class ProTrialApiController
{
    public function start(
        Request $request,
        StartProTrial $startTrial,
        GetProTrialStatus $trialStatus,
        AcceptConsents $consents,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        try {
            $updated = $startTrial->handle($user);
        } catch (AuthorizationException $e) {
            $code = $user->hasUsedProTrial() ? 'pro_trial_already_used' : 'pro_trial_unavailable';

            return ApiError::response($request, 403, $code, $e->getMessage());
        }

        return new JsonResponse([
            'data' => [
                'user' => MobileApiContext::userPayload($updated, $consents->current($updated)),
                'trial' => self::trialPayload($trialStatus->handle($updated)),
            ],
        ], 201);
    }

    public function cancel(
        Request $request,
        CancelProTrial $cancelTrial,
        GetProTrialStatus $trialStatus,
        AcceptConsents $consents,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        try {
            $updated = $cancelTrial->handle($user);
        } catch (AuthorizationException $e) {
            return ApiError::response($request, 403, 'pro_trial_not_active', $e->getMessage());
        }

        return new JsonResponse([
            'data' => [
                'user' => MobileApiContext::userPayload($updated, $consents->current($updated)),
                'trial' => self::trialPayload($trialStatus->handle($updated)),
            ],
        ]);
    }

    /** @return array<string, mixed> */
    public static function trialPayload(ProTrialStatus $status): array
    {
        return [
            'can_start' => $status->canStart,
            'can_cancel' => $status->canCancel,
            'active' => $status->active,
            'used' => $status->used,
            'trial_days' => $status->trialDays,
            'started_at' => MobileAquariumPayload::isoUtc($status->startedAt),
            'ends_at' => MobileAquariumPayload::isoUtc($status->endsAt),
            'cancelled_at' => MobileAquariumPayload::isoUtc($status->cancelledAt),
        ];
    }
}
