<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Advisor\Actions\ParseAssistantQuery;
use App\Http\Api\ApiError;
use App\Http\Api\MobileApiContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Deterministyczne parsowanie zapytania tekstowego na JSON intencji z egzekwowaniem dziennego limitu Free/Pro, bez zapisu treści. */
class AssistantParseController
{
    public function parse(Request $request, ParseAssistantQuery $parseQuery): JsonResponse
    {
        $user = MobileApiContext::user($request);

        /** @var array{text: string} $validated */
        $validated = $request->validate([
            'text' => ['required', 'string', 'max:500'],
        ], [
            'text.required' => 'Podaj treść zapytania do przetworzenia.',
            'text.string' => 'Zapytanie musi być tekstem.',
            'text.max' => 'Zapytanie może mieć maksymalnie 500 znaków.',
        ]);

        try {
            $parsed = $parseQuery->handle($user, $validated['text']);
        } catch (AuthorizationException $e) {
            return ApiError::response($request, 403, 'assistant_daily_limit', $e->getMessage());
        }

        $quota = $parseQuery->quotaFor($user);

        return new JsonResponse([
            'data' => $parsed->toArray(),
            'meta' => [
                'daily_used' => $quota->used,
                'daily_limit' => $quota->limit,
                'daily_remaining' => $quota->remaining,
            ],
        ]);
    }
}
