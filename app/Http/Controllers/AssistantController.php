<?php

namespace App\Http\Controllers;

use App\Domain\Advisor\Actions\ParseAssistantQuery;
use App\Domain\IdentityAccess\Actions\GetProTrialStatus;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/** Strona zapytań do Asystenta korzystająca z tej samej akcji domenowej i dziennego limitu co API v1. */
class AssistantController
{
    public function show(
        Request $request,
        ParseAssistantQuery $assistant,
        GetProTrialStatus $proTrial,
    ): View {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return view('advisor.assistant', [
            'quota' => $assistant->quotaFor($user),
            'proTrial' => $proTrial->handle($user),
            'queryText' => '',
            'parsed' => null,
            'limitMessage' => null,
        ]);
    }

    public function parse(
        Request $request,
        ParseAssistantQuery $assistant,
        GetProTrialStatus $proTrial,
    ): View|Response {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        /** @var array{text: string} $validated */
        $validated = $request->validate([
            'text' => ['required', 'string', 'max:500'],
        ], [
            'text.required' => 'Podaj treść pytania do Asystenta.',
            'text.string' => 'Pytanie musi być tekstem.',
            'text.max' => 'Pytanie może mieć maksymalnie 500 znaków.',
        ]);

        try {
            $parsed = $assistant->handle($user, $validated['text']);
        } catch (AuthorizationException $e) {
            return response()->view('advisor.assistant', [
                'quota' => $assistant->quotaFor($user),
                'proTrial' => $proTrial->handle($user),
                'queryText' => $validated['text'],
                'parsed' => null,
                'limitMessage' => $e->getMessage(),
            ], 403);
        }

        return view('advisor.assistant', [
            'quota' => $assistant->quotaFor($user),
            'proTrial' => $proTrial->handle($user),
            'queryText' => $validated['text'],
            'parsed' => $parsed,
            'limitMessage' => null,
        ]);
    }
}
