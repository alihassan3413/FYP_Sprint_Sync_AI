<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\TimeTracking\Actions\RealignDailyPlansAction;
use Illuminate\Console\Command;

final class RealignDailyPlansCommand extends Command
{
    protected $signature = 'time:realign-daily-plans';

    protected $description = 'Move My Day plans that were dated by the calendar day onto the person\'s scheduled workday, merging duplicates';

    public function handle(RealignDailyPlansAction $action): int
    {
        ['moved' => $moved, 'merged' => $merged] = $action->handle();

        $this->info("Moved {$moved} and merged {$merged} daily ".($moved + $merged === 1 ? 'plan' : 'plans').'.');

        return self::SUCCESS;
    }
}
