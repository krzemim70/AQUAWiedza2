<?php

namespace App\Http\Controllers;

use App\Support\Operations\SchedulerHeartbeat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class HealthDetailsController
{
    public function __construct(private SchedulerHeartbeat $heartbeat) {}

    public function __invoke(Request $request): JsonResponse
    {
        $expectedToken = config('operations.health.token');
        if (! is_string($expectedToken) || trim($expectedToken) === '') {
            return $this->jsonResponse([
                'status' => 'error',
                'message' => 'Szczegółowa kontrola zdrowia nie jest skonfigurowana.',
            ], 403);
        }

        $providedToken = $this->extractToken($request);
        if ($providedToken === null || ! hash_equals(trim($expectedToken), $providedToken)) {
            return $this->jsonResponse([
                'status' => 'error',
                'message' => 'Brak lub nieprawidłowy token kontroli zdrowia.',
            ], 401);
        }

        $database = $this->checkDatabase();
        $queue = $this->checkQueue($database['ok']);
        $failedJobs = $this->checkFailedJobs($database['ok']);
        $scheduler = $this->checkScheduler();

        $healthy = $database['ok'] && $queue['ok'] && $failedJobs['ok'] && $scheduler['ok'];

        return $this->jsonResponse([
            'status' => $healthy ? 'ok' : 'degraded',
            'checked_at' => now()->utc()->toIso8601String(),
            'checks' => [
                'database' => $database,
                'queue' => $queue,
                'failed_jobs' => $failedJobs,
                'scheduler' => $scheduler,
            ],
        ], $healthy ? 200 : 503);
    }

    private function extractToken(Request $request): ?string
    {
        $bearer = $request->bearerToken();
        if (is_string($bearer) && $bearer !== '') {
            return $bearer;
        }

        $header = $request->header('X-Health-Token');

        return is_string($header) && $header !== '' ? $header : null;
    }

    /** @return array{ok: bool} */
    private function checkDatabase(): array
    {
        try {
            DB::connection()->select('SELECT 1');

            return ['ok' => true];
        } catch (Throwable) {
            return ['ok' => false];
        }
    }

    /** @return array{ok: bool, pending_jobs: int|null, oldest_job_age_seconds: int|null, max_job_age_seconds: int} */
    private function checkQueue(bool $databaseOk): array
    {
        $maxAge = max(0, (int) config('operations.health.max_job_age_seconds', 300));

        if (! $databaseOk) {
            return [
                'ok' => false,
                'pending_jobs' => null,
                'oldest_job_age_seconds' => null,
                'max_job_age_seconds' => $maxAge,
            ];
        }

        try {
            $connection = config('queue.connections.database.connection');
            $table = config('queue.connections.database.table', 'jobs');
            $connName = is_string($connection) && $connection !== '' ? $connection : null;
            $tableName = is_string($table) && $table !== '' ? $table : 'jobs';

            $nowTs = now()->utc()->timestamp;
            $query = DB::connection($connName)->table($tableName);
            $pendingJobs = (int) (clone $query)->count();
            $oldestAvailableAt = (clone $query)->where('available_at', '<=', $nowTs)->min('available_at');

            $oldestAge = is_numeric($oldestAvailableAt)
                ? max(0, $nowTs - (int) $oldestAvailableAt)
                : null;

            return [
                'ok' => $oldestAge === null || $oldestAge <= $maxAge,
                'pending_jobs' => $pendingJobs,
                'oldest_job_age_seconds' => $oldestAge,
                'max_job_age_seconds' => $maxAge,
            ];
        } catch (Throwable) {
            return [
                'ok' => false,
                'pending_jobs' => null,
                'oldest_job_age_seconds' => null,
                'max_job_age_seconds' => $maxAge,
            ];
        }
    }

    /** @return array{ok: bool, count: int|null, max_allowed: int} */
    private function checkFailedJobs(bool $databaseOk): array
    {
        $maxAllowed = max(0, (int) config('operations.health.max_failed_jobs', 0));

        if (! $databaseOk) {
            return [
                'ok' => false,
                'count' => null,
                'max_allowed' => $maxAllowed,
            ];
        }

        try {
            $connection = config('queue.failed.database');
            $table = config('queue.failed.table', 'failed_jobs');
            $connName = is_string($connection) && $connection !== '' ? $connection : null;
            $tableName = is_string($table) && $table !== '' ? $table : 'failed_jobs';

            $count = (int) DB::connection($connName)->table($tableName)->count();

            return [
                'ok' => $count <= $maxAllowed,
                'count' => $count,
                'max_allowed' => $maxAllowed,
            ];
        } catch (Throwable) {
            return [
                'ok' => false,
                'count' => null,
                'max_allowed' => $maxAllowed,
            ];
        }
    }

    /** @return array{ok: bool, last_heartbeat_at: string|null, age_seconds: int|null, max_age_seconds: int} */
    private function checkScheduler(): array
    {
        $maxAge = max(1, (int) config('operations.health.heartbeat_max_age_seconds', 180));

        try {
            $lastBeat = $this->heartbeat->lastBeat();
            if ($lastBeat === null) {
                return [
                    'ok' => false,
                    'last_heartbeat_at' => null,
                    'age_seconds' => null,
                    'max_age_seconds' => $maxAge,
                ];
            }

            $ageSeconds = max(0, now()->utc()->timestamp - $lastBeat->timestamp);

            return [
                'ok' => $ageSeconds <= $maxAge,
                'last_heartbeat_at' => $lastBeat->toIso8601String(),
                'age_seconds' => $ageSeconds,
                'max_age_seconds' => $maxAge,
            ];
        } catch (Throwable) {
            return [
                'ok' => false,
                'last_heartbeat_at' => null,
                'age_seconds' => null,
                'max_age_seconds' => $maxAge,
            ];
        }
    }

    /** @param  array<string, mixed>  $payload */
    private function jsonResponse(array $payload, int $status): JsonResponse
    {
        return response()->json($payload, $status, [
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
