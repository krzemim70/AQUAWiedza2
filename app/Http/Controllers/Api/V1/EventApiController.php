<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Analytics\Actions\RecordEvent;
use App\Domain\Analytics\Data\RecordEventData;
use App\Domain\Analytics\Models\AnalyticsChannel;
use App\Domain\Analytics\Models\FunnelEvent;
use App\Http\Api\MobileApiContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** Zapisuje partię zdarzeń telemetrycznych z aplikacji mobilnej (także w trybie gościa) po zgodzie na statystyki. */
class EventApiController
{
    public function __invoke(Request $request, RecordEvent $recordEvent): Response|JsonResponse
    {
        /** @var array{consent_statistics?: bool|int|string} $consent */
        $consent = $request->validate([
            'consent_statistics' => ['sometimes', 'boolean'],
        ]);

        if (! (bool) ($consent['consent_statistics'] ?? false)) {
            return response()->noContent();
        }

        /** @var array{
         *     installation_id: string,
         *     app_version?: string|null,
         *     events: list<array{name: string, occurred_at?: string|null, properties?: array<array-key, mixed>|null}>
         * } $validated
         */
        $validated = $request->validate([
            'installation_id' => ['required', 'string', 'min:8', 'max:64', 'regex:'.RecordEvent::SESSION_ID_REGEX],
            'app_version' => ['nullable', 'string', 'max:32'],
            'events' => ['required', 'array', 'min:1', 'max:'.RecordEvent::MAX_BATCH_SIZE],
            'events.*.name' => ['required', 'string', Rule::in(FunnelEvent::values())],
            'events.*.occurred_at' => ['nullable', 'date'],
            'events.*.properties' => ['nullable', 'array', 'max:'.RecordEvent::MAX_PROPERTIES],
        ]);

        $user = MobileApiContext::optionalUser($request);
        $headerVersion = $request->header('X-App-Version');
        $appVersion = $validated['app_version'] ?? (is_string($headerVersion) && trim($headerVersion) !== '' ? trim($headerVersion) : null);

        $batch = [];
        foreach ($validated['events'] as $event) {
            $occurredAt = isset($event['occurred_at']) && $event['occurred_at'] !== ''
                ? Carbon::parse($event['occurred_at'])->utc()
                : null;

            $batch[] = new RecordEventData(
                eventName: $event['name'],
                sessionId: $validated['installation_id'],
                channel: AnalyticsChannel::App,
                consentStatistics: true,
                userId: $user?->id,
                appVersion: $appVersion,
                properties: $event['properties'] ?? [],
                occurredAt: $occurredAt,
            );
        }

        $recorded = $recordEvent->handleBatch($batch);

        return new JsonResponse([
            'data' => [
                'recorded' => $recorded,
            ],
        ], 201);
    }
}
