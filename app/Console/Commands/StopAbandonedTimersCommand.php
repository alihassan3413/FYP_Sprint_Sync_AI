<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\TimeTracking\Actions\GuardSilentTimerAction;
use App\Modules\TimeTracking\Actions\StopAbandonedTimerAction;
use App\Modules\TimeTracking\Models\TimeSession;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

final class StopAbandonedTimersCommand extends Command
{
    protected $signature = 'time:stop-abandoned-timers';

    protected $description = 'Warn about and pause timers nobody is near, and stop timers past the shift end or the longest allowed run';

    public function handle(StopAbandonedTimerAction $stop, GuardSilentTimerAction $silent): int
    {
        $stopped = 0;
        $paused = 0;
        $warned = 0;

        TimeSession::query()
            ->whereNotNull('active_person_id')
            ->with('person.workspace', 'person.user', 'workspace')
            ->chunkById(200, function (Collection $sessions) use ($stop, $silent, &$stopped, &$paused, &$warned) {
                foreach ($sessions as $session) {
                    if ($stop->handle($session) !== null) {
                        $stopped++;

                        continue;
                    }

                    match ($silent->handle($session)) {
                        'warned' => $warned++,
                        'paused' => $paused++,
                        default => null,
                    };
                }
            });

        $this->info("Stopped {$stopped}, paused {$paused} and warned about {$warned} ".($stopped + $paused + $warned === 1 ? 'timer' : 'timers').'.');

        return self::SUCCESS;
    }
}
