<?php

namespace App\Http\Analytics;

use App\Domain\Analytics\Actions\RecordEvent;
use App\Domain\Analytics\Data\RecordEventData;
use App\Domain\Analytics\Models\AnalyticsChannel;
use App\Domain\Analytics\Models\AnalyticsEvent;
use App\Domain\Analytics\Models\FunnelEvent;
use App\Domain\Privacy\Contracts\ConsentState;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Zapisuje zdarzenia lejka z warstwy HTTP wyłącznie po zgodzie na statystyki i zarządza anonimowym UUID sesji. */
class WebAnalytics
{
    public const ATTR_NEW_SESSION_COOKIE = 'analytics.new_session_id';

    private const ATTR_SESSION_ID = 'analytics.session_id';

    public function __construct(
        private ConsentState $consent,
        private RecordEvent $recordEvent,
    ) {}

    /** @param  array<string, mixed>  $properties */
    public function record(
        FunnelEvent $event,
        array $properties = [],
        ?Request $request = null,
        ?int $userId = null,
    ): ?AnalyticsEvent {
        $request ??= app()->bound('request') ? app('request') : null;
        if (! $request instanceof Request) {
            return null;
        }

        if ($request->is('api', 'api/*', 'admin', 'admin/*', 'panel-sklepu', 'panel-sklepu/*')) {
            return null;
        }

        if (! $this->consent->allowsStatistics($request)) {
            return null;
        }

        $sessionId = $this->resolveSessionId($request);
        $requestUser = $request->user();
        $resolvedUserId = $userId ?? ($requestUser instanceof User ? $requestUser->id : null);

        return $this->recordEvent->handle(new RecordEventData(
            eventName: $event->value,
            sessionId: $sessionId,
            channel: AnalyticsChannel::Web,
            consentStatistics: true,
            userId: $resolvedUserId,
            appVersion: null,
            properties: $properties,
        ));
    }

    private function resolveSessionId(Request $request): string
    {
        $cached = $request->attributes->get(self::ATTR_SESSION_ID);
        if (is_string($cached) && Str::isUuid($cached)) {
            return $cached;
        }

        $fromCookie = $request->cookie(ConsentState::STATISTICS_COOKIE);
        if (is_string($fromCookie) && Str::isUuid($fromCookie)) {
            $request->attributes->set(self::ATTR_SESSION_ID, $fromCookie);

            return $fromCookie;
        }

        $sessionId = Str::uuid()->toString();
        $request->attributes->set(self::ATTR_SESSION_ID, $sessionId);
        $request->attributes->set(self::ATTR_NEW_SESSION_COOKIE, $sessionId);

        return $sessionId;
    }
}
