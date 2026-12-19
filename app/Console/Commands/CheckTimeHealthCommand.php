<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\TimeTracking\Actions\CheckTimeHealthAction;
use App\Modules\Workspace\Models\Workspace;
use Illuminate\Console\Command;

final class CheckTimeHealthCommand extends Command
{
    protected $signature = 'time:health-check';

    protected $description = 'Flag timers active for over a day, entries longer than the timer limit, and a growing review backlog';

    public function handle(CheckTimeHealthAction $action): int
    {
        Workspace::query()->orderBy('id')
            ->each(function (Workspace $workspace) use ($action) {
                $result = $action->handle($workspace);

                if ($result['stale'] + $result['overlong'] + $result['resolved'] > 0 || $result['backlog_alert']) {
                    $this->line("{$workspace->slug}: {$result['stale']} stale timers, {$result['overlong']} over-long entries flagged, {$result['resolved']} resolved".($result['backlog_alert'] ? ', backlog alert sent' : '').'.');
                }
            });

        return self::SUCCESS;
    }
}
