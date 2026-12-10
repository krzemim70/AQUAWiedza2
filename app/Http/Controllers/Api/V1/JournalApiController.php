<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Actions\DeleteJournalEntry;
use App\Domain\Aquarium\Actions\ListJournalEntries;
use App\Domain\Aquarium\Actions\SaveJournalEntry;
use App\Domain\Aquarium\Data\JournalEntryData;
use App\Domain\Aquarium\Models\JournalEntry;
use App\Domain\Aquarium\Models\Tank;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Http\Api\ApiError;
use App\Http\Api\MobileApiContext;
use App\Http\Api\MobileAquariumPayload;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Adapter API v1 dla dziennika zbiornika (Pro; po zakończeniu Pro zapisane wpisy tylko do odczytu). */
class JournalApiController
{
    public function index(
        Request $request,
        int $tank,
        Access $aquariumAccess,
        ListJournalEntries $list,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        /** @var array{page?: int|string|null, per_page?: int|string|null} $validated */
        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ], [
            'page.integer' => 'Parametr „page” musi być liczbą całkowitą.',
            'page.min' => 'Parametr „page” musi być nie mniejszy niż 1.',
            'page.max' => 'Parametr „page” może mieć maksymalnie wartość 10000.',
            'per_page.integer' => 'Parametr „per_page” musi być liczbą całkowitą.',
            'per_page.min' => 'Parametr „per_page” musi być nie mniejszy niż 1.',
            'per_page.max' => 'Parametr „per_page” może mieć maksymalnie wartość 100.',
        ]);

        $page = isset($validated['page']) && $validated['page'] !== '' ? (int) $validated['page'] : 1;
        $perPage = isset($validated['per_page']) && $validated['per_page'] !== '' ? (int) $validated['per_page'] : 20;

        try {
            $tankModel = $aquariumAccess->tank($user, $tank, Feature::TankView);
            $paginator = $list->handle($user, $tank, $perPage, $page);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::Journal,
                fallbackMessage: $e->getMessage(),
            );
        }

        $createDecision = Gate::forUser($user)->inspect('create', [JournalEntry::class, $tankModel]);
        $readOnly = ! $createDecision->allowed();
        $readOnlyMessage = null;
        if ($readOnly) {
            $readOnlyMessage = $aquariumAccess->allows($user, Feature::Journal)
                ? ($createDecision->message() ?? $aquariumAccess->tankReadOnlyMessage($user))
                : $aquariumAccess->journalReadOnlyMessage();
        }

        $items = [];
        foreach ($paginator->items() as $entry) {
            $items[] = self::entryPayload($entry);
        }

        return new JsonResponse([
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'read_only' => $readOnly,
                'can_add' => $createDecision->allowed(),
                'read_only_message' => $readOnlyMessage,
            ],
        ]);
    }

    public function store(
        Request $request,
        int $tank,
        Access $aquariumAccess,
        SaveJournalEntry $save,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        /** @var array{entry_date: string, content: string} $validated */
        $validated = $request->validate([
            'entry_date' => ['required', 'string', 'max:16'],
            'content' => ['required', 'string', 'max:5000'],
        ], [
            'entry_date.required' => 'Pole „Data” jest wymagane.',
            'content.required' => 'Pole „Treść” jest wymagane.',
            'content.max' => 'Pole „Treść” może mieć najwyżej 5000 znaków.',
        ]);

        try {
            $entry = $save->handle($user, $tank, new JournalEntryData($validated['entry_date'], $validated['content']));
        } catch (AuthorizationException $e) {
            if ($aquariumAccess->allows($user, Feature::Journal)) {
                $tankModel = Tank::ownedBy($user)->find($tank);
                if ($tankModel instanceof Tank && $aquariumAccess->isTankReadOnly($user, $tankModel)) {
                    return ApiError::response($request, 403, 'tank_read_only', $e->getMessage());
                }
            }

            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::Journal,
                fallbackMessage: $e->getMessage(),
            );
        }

        return new JsonResponse([
            'data' => self::entryPayload($entry),
        ], 201);
    }

    public function destroy(
        Request $request,
        int $tank,
        int $entry,
        DeleteJournalEntry $delete,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        try {
            $delete->handle($user, $tank, $entry);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::TankView,
                fallbackMessage: $e->getMessage(),
            );
        }

        return new JsonResponse([
            'data' => [
                'id' => $entry,
                'deleted' => true,
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private static function entryPayload(JournalEntry $entry): array
    {
        return [
            'id' => (int) $entry->id,
            'tank_id' => (int) $entry->tank_id,
            'entry_date' => $entry->entry_date->toDateString(),
            'content' => $entry->content,
            'created_at' => MobileAquariumPayload::isoUtc($entry->created_at),
            'updated_at' => MobileAquariumPayload::isoUtc($entry->updated_at),
        ];
    }
}
