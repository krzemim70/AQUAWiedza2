<?php

namespace App\Support\Operations;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

class SchedulerHeartbeat
{
    public function beat(): void
    {
        Cache::forever($this->cacheKey(), now()->utc()->timestamp);
    }

    public function lastBeat(): ?CarbonImmutable
    {
        $raw = Cache::get($this->cacheKey());

        if (is_int($raw) || (is_string($raw) && ctype_digit($raw))) {
            return CarbonImmutable::createFromTimestamp((int) $raw, 'UTC');
        }

        if (is_string($raw) && $raw !== '') {
            return CarbonImmutable::parse($raw)->utc();
        }

        return null;
    }

    public function cacheKey(): string
    {
        $key = config('operations.health.heartbeat_cache_key');

        return is_string($key) && $key !== '' ? $key : 'ops.scheduler.heartbeat';
    }
}
