<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Advisor\AssistantQueryParser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Deterministyczne parsowanie zapytania tekstowego na JSON intencji bez zapisu treści w bazie ani logach. */
class AssistantParseController
{
    public function parse(Request $request, AssistantQueryParser $parser): JsonResponse
    {
        /** @var array{text: string} $validated */
        $validated = $request->validate([
            'text' => ['required', 'string', 'max:500'],
        ], [
            'text.required' => 'Podaj treść zapytania do przetworzenia.',
            'text.string' => 'Zapytanie musi być tekstem.',
            'text.max' => 'Zapytanie może mieć maksymalnie 500 znaków.',
        ]);

        $parsed = $parser->parse($validated['text']);

        return new JsonResponse([
            'data' => $parsed->toArray(),
        ]);
    }
}
