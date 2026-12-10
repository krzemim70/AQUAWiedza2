<?php

namespace App\Domain\Shops\Actions;

use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Shops\Models\RecordWatch;

class UnwatchRecord
{
    public function handle(int $watchId, int $ownerId): bool
    {
        return RecordWatch::whereKey($watchId)->where('user_id', $ownerId)->whereNull('removed_at')
            ->update(['removed_at' => now()]) > 0;
    }

    public function byRecord(int $ownerId, Area $area, string $legacyId): bool
    {
        return RecordWatch::where('user_id', $ownerId)
            ->where('area', $area)
            ->where('legacy_id', $legacyId)
            ->whereNull('removed_at')
            ->update(['removed_at' => now()]) > 0;
    }

    public function viaSignedLink(int $watchId, string $activation): bool
    {
        return RecordWatch::whereKey($watchId)->where('activation', $activation)->whereNull('removed_at')
            ->update(['removed_at' => now()]) > 0;
    }
}
