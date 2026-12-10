<?php

namespace App\Domain\Analytics\Actions;

use App\Domain\Analytics\Data\FunnelReport;
use App\Domain\Analytics\Data\FunnelStepMetrics;
use App\Domain\Analytics\Models\AnalyticsChannel;
use App\Domain\Analytics\Models\FunnelEvent;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** Buduje zestawienie lejka konwersji (liczba unikalnych sesji i konwersja krok do kroku) dla administratora. */
class BuildFunnelReport
{
    /** @var list<int> */
    public const ALLOWED_DAYS = [7, 30, 90];

    public function __construct(private ResolveAccess $access) {}

    public function handle(User $actor, int $days = 30, ?AnalyticsChannel $channel = null): FunnelReport
    {
        $decision = $this->access->handle($actor, Feature::AdminPanel);
        if (! $decision->allowed) {
            throw new AuthorizationException($decision->message ?? 'Brak uprawnień administratora.');
        }

        $days = in_array($days, self::ALLOWED_DAYS, true) ? $days : 30;
        $until = now()->utc();
        $since = $until->copy()->subDays($days);

        $byChannel = [];
        $webEvents = 0;
        $appEvents = 0;

        $channelRows = DB::table('analytics_events')
            ->selectRaw('event_name, channel, COUNT(DISTINCT session_id) as sessions, COUNT(*) as events')
            ->where('occurred_at', '>=', $since)
            ->groupBy('event_name', 'channel')
            ->get();

        foreach ($channelRows as $row) {
            $eventName = (string) $row->event_name;
            $rowChannel = (string) $row->channel;
            $sessions = (int) $row->sessions;
            $events = (int) $row->events;

            $byChannel[$eventName][$rowChannel] = $sessions;

            if ($rowChannel === AnalyticsChannel::Web->value) {
                $webEvents += $events;
            } elseif ($rowChannel === AnalyticsChannel::App->value) {
                $appEvents += $events;
            }
        }

        $totalSessionsByEvent = [];
        $totalRows = DB::table('analytics_events')
            ->selectRaw('event_name, COUNT(DISTINCT session_id) as sessions')
            ->where('occurred_at', '>=', $since)
            ->groupBy('event_name')
            ->get();

        foreach ($totalRows as $row) {
            $totalSessionsByEvent[(string) $row->event_name] = (int) $row->sessions;
        }

        $steps = [];
        $previousTotal = null;
        $previousWeb = null;
        $previousApp = null;

        foreach (FunnelEvent::cases() as $event) {
            $totalSessions = $totalSessionsByEvent[$event->value] ?? 0;
            $webSessions = $byChannel[$event->value][AnalyticsChannel::Web->value] ?? 0;
            $appSessions = $byChannel[$event->value][AnalyticsChannel::App->value] ?? 0;

            $totalConversion = $this->conversion($totalSessions, $previousTotal);
            $webConversion = $this->conversion($webSessions, $previousWeb);
            $appConversion = $this->conversion($appSessions, $previousApp);

            $stepConversion = match ($channel) {
                AnalyticsChannel::Web => $webConversion,
                AnalyticsChannel::App => $appConversion,
                null => $totalConversion,
            };

            $steps[] = new FunnelStepMetrics(
                event: $event,
                totalSessions: $totalSessions,
                webSessions: $webSessions,
                appSessions: $appSessions,
                stepConversionPercent: $stepConversion,
                webConversionPercent: $webConversion,
                appConversionPercent: $appConversion,
            );

            $previousTotal = $totalSessions;
            $previousWeb = $webSessions;
            $previousApp = $appSessions;
        }

        return new FunnelReport(
            days: $days,
            channel: $channel,
            since: $since,
            until: $until,
            totalEvents: $webEvents + $appEvents,
            webEvents: $webEvents,
            appEvents: $appEvents,
            steps: $steps,
        );
    }

    private function conversion(int $current, ?int $previous): ?float
    {
        if ($previous === null || $previous <= 0) {
            return null;
        }

        return round(($current / $previous) * 100, 1);
    }
}
