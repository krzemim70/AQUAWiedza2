<?php

namespace App\Http\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Ujednolicona koperta błędów JSON dla tras `/api/*` z identyfikatorem `request_id`. */
final class ApiError
{
    public static function requestId(Request $request): string
    {
        $existing = $request->attributes->get('api_request_id');
        if (is_string($existing) && $existing !== '') {
            return $existing;
        }

        $id = 'req_'.Str::ulid()->toBase32();
        $request->attributes->set('api_request_id', $id);

        return $id;
    }

    /**
     * @param  array<string, mixed>|null  $details
     * @param  array<string, string|int>  $headers
     */
    public static function response(
        Request $request,
        int $status,
        string $code,
        string $message,
        ?array $details = null,
        array $headers = [],
    ): JsonResponse {
        $requestId = self::requestId($request);
        $error = [
            'code' => $code,
            'message' => $message,
            'request_id' => $requestId,
        ];

        if ($details !== null && $details !== []) {
            $error['details'] = $details;
        }

        return new JsonResponse(
            ['error' => $error],
            $status,
            ['X-Request-Id' => $requestId, ...$headers],
        );
    }
}
