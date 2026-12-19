<?php

declare(strict_types=1);

namespace App\Modules\TimeTracking\Support;

use App\Modules\TimeTracking\Models\TimeSession;

final class TimerHeartbeat
{
    private const int THROTTLE_SECONDS = 60;

    public static function record(int $personId, bool $force = false): void
    {
        TimeSession::query()
            ->where('active_person_id', $personId)
            ->when(! $force, fn ($query) => $query->where(fn ($q) => $q->whereNull('last_activity_at')->orWhere('last_activity_at', '<', now()->subSeconds(self::THROTTLE_SECONDS))))
            ->toBase()
            ->update(['last_activity_at' => now(), 'silence_warned_at' => null]);
    }
}
