<?php

use App\Support\Operations\SchedulerHeartbeat;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

afterEach(function () {
    Carbon::setTestNow();
});

it('serves lightweight /up endpoint', function () {
    $this->get('/up')->assertOk();
});

it('rejects /up/szczegoly with 403 when token is not configured', function () {
    config(['operations.health.token' => null]);

    $this->getJson('/up/szczegoly')
        ->assertForbidden()
        ->assertJsonPath('status', 'error');
});

it('rejects /up/szczegoly with 401 when token is missing or invalid', function () {
    config(['operations.health.token' => 'tajny-token-monitoringu']);

    $this->getJson('/up/szczegoly')->assertUnauthorized();
    $this->withToken('niepoprawny')->getJson('/up/szczegoly')->assertUnauthorized();
    $this->withHeader('X-Health-Token', 'niepoprawny')->getJson('/up/szczegoly')->assertUnauthorized();
});

it('returns 200 with healthy database, queue, failed jobs and scheduler heartbeat', function () {
    Carbon::setTestNow('2026-12-05 14:30:00');
    config(['operations.health.token' => 'tajny-token-monitoringu']);

    app(SchedulerHeartbeat::class)->beat();

    $response = $this->withToken('tajny-token-monitoringu')
        ->getJson('/up/szczegoly');

    $response->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex')
        ->assertJsonPath('status', 'ok')
        ->assertJsonPath('checks.database.ok', true)
        ->assertJsonPath('checks.queue.ok', true)
        ->assertJsonPath('checks.queue.pending_jobs', 0)
        ->assertJsonPath('checks.queue.oldest_job_age_seconds', null)
        ->assertJsonPath('checks.failed_jobs.ok', true)
        ->assertJsonPath('checks.failed_jobs.count', 0)
        ->assertJsonPath('checks.scheduler.ok', true)
        ->assertJsonPath('checks.scheduler.age_seconds', 0);

    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store');

    $this->withHeader('X-Health-Token', 'tajny-token-monitoringu')
        ->getJson('/up/szczegoly')
        ->assertOk()
        ->assertJsonPath('status', 'ok');
});

it('returns 503 when scheduler heartbeat is missing or stale', function () {
    Carbon::setTestNow('2026-12-05 14:30:00');
    config([
        'operations.health.token' => 'tajny-token-monitoringu',
        'operations.health.heartbeat_max_age_seconds' => 180,
    ]);

    $heartbeat = app(SchedulerHeartbeat::class);
    Cache::forget($heartbeat->cacheKey());

    $this->withToken('tajny-token-monitoringu')
        ->getJson('/up/szczegoly')
        ->assertStatus(503)
        ->assertJsonPath('status', 'degraded')
        ->assertJsonPath('checks.scheduler.ok', false)
        ->assertJsonPath('checks.scheduler.last_heartbeat_at', null);

    $heartbeat->beat();
    Carbon::setTestNow('2026-12-05 14:34:00');

    $this->withToken('tajny-token-monitoringu')
        ->getJson('/up/szczegoly')
        ->assertStatus(503)
        ->assertJsonPath('status', 'degraded')
        ->assertJsonPath('checks.scheduler.ok', false)
        ->assertJsonPath('checks.scheduler.age_seconds', 240);
});

it('returns 503 when oldest ready job exceeds threshold and ignores delayed jobs', function () {
    Carbon::setTestNow('2026-12-05 14:30:00');
    config([
        'operations.health.token' => 'tajny-token-monitoringu',
        'operations.health.max_job_age_seconds' => 300,
    ]);

    app(SchedulerHeartbeat::class)->beat();

    // Opóźnione zadanie w przyszłości nie powinno zgłaszać opóźnienia kolejki.
    DB::table('jobs')->insert([
        'queue' => 'default',
        'payload' => '{}',
        'attempts' => 0,
        'reserved_at' => null,
        'available_at' => now()->addMinutes(10)->timestamp,
        'created_at' => now()->subMinutes(10)->timestamp,
    ]);

    $this->withToken('tajny-token-monitoringu')
        ->getJson('/up/szczegoly')
        ->assertOk()
        ->assertJsonPath('status', 'ok')
        ->assertJsonPath('checks.queue.ok', true)
        ->assertJsonPath('checks.queue.pending_jobs', 1)
        ->assertJsonPath('checks.queue.oldest_job_age_seconds', null);

    // Gotowe zadanie zalegające powyżej progu obniża stan do degraded.
    DB::table('jobs')->insert([
        'queue' => 'default',
        'payload' => '{}',
        'attempts' => 0,
        'reserved_at' => null,
        'available_at' => now()->subSeconds(360)->timestamp,
        'created_at' => now()->subSeconds(360)->timestamp,
    ]);

    $this->withToken('tajny-token-monitoringu')
        ->getJson('/up/szczegoly')
        ->assertStatus(503)
        ->assertJsonPath('status', 'degraded')
        ->assertJsonPath('checks.queue.ok', false)
        ->assertJsonPath('checks.queue.pending_jobs', 2)
        ->assertJsonPath('checks.queue.oldest_job_age_seconds', 360);
});

it('returns 503 when failed_jobs exceeds threshold', function () {
    Carbon::setTestNow('2026-12-05 14:30:00');
    config([
        'operations.health.token' => 'tajny-token-monitoringu',
        'operations.health.max_failed_jobs' => 0,
    ]);

    app(SchedulerHeartbeat::class)->beat();

    DB::table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(),
        'connection' => 'database',
        'queue' => 'default',
        'payload' => '{}',
        'exception' => 'RuntimeException',
        'failed_at' => now(),
    ]);

    $this->withToken('tajny-token-monitoringu')
        ->getJson('/up/szczegoly')
        ->assertStatus(503)
        ->assertJsonPath('status', 'degraded')
        ->assertJsonPath('checks.failed_jobs.ok', false)
        ->assertJsonPath('checks.failed_jobs.count', 1);
});

it('registers scheduler heartbeat and backup tasks in console schedule', function () {
    $this->artisan('schedule:list')->assertSuccessful();

    $events = collect(app(Schedule::class)->events())->keyBy('description');

    expect($events->has('scheduler-heartbeat'))->toBeTrue()
        ->and($events->get('scheduler-heartbeat')->expression)->toBe('* * * * *')
        ->and($events->has('backup-run'))->toBeTrue()
        ->and($events->has('backup-verify'))->toBeTrue();
});
