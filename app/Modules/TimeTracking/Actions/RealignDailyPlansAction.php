<?php

declare(strict_types=1);

namespace App\Modules\TimeTracking\Actions;

use App\Modules\TimeTracking\Models\DailyPlan;
use App\Modules\TimeTracking\Models\DailyPlanItem;
use App\Modules\TimeTracking\Support\Schedules;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class RealignDailyPlansAction
{
    private const array PROGRESS = ['planned' => 0, 'in_progress' => 1, 'done' => 2];

    public function __construct(private readonly Schedules $schedules) {}

    /**
     * @return array{moved: int, merged: int}
     */
    public function handle(): array
    {
        $moved = 0;
        $merged = 0;

        DailyPlan::query()->with('person.workspace')->orderBy('id')->chunkById(200, function (Collection $plans) use (&$moved, &$merged) {
            foreach ($plans as $plan) {
                $workday = $this->schedules->workday($plan->person, $plan->created_at, $plan->person->workspace->timezone);

                if ($workday === $plan->work_date->toDateString()) {
                    continue;
                }

                DB::transaction(function () use ($plan, $workday, &$moved, &$merged) {
                    $target = DailyPlan::query()->where('person_id', $plan->person_id)->whereDate('work_date', $workday)->lockForUpdate()->first();

                    if ($target === null) {
                        $plan->forceFill(['work_date' => $workday])->save();
                        $moved++;

                        return;
                    }

                    $this->merge($plan, $target);
                    $merged++;
                });
            }
        });

        return ['moved' => $moved, 'merged' => $merged];
    }

    private function merge(DailyPlan $source, DailyPlan $target): void
    {
        $position = (int) DailyPlanItem::query()->where('daily_plan_id', $target->id)->max('position');

        foreach (DailyPlanItem::query()->where('daily_plan_id', $source->id)->orderBy('position')->get() as $item) {
            $existing = $item->task_id === null ? null : DailyPlanItem::query()->where('daily_plan_id', $target->id)->where('task_id', $item->task_id)->first();

            if ($existing === null) {
                $item->forceFill(['daily_plan_id' => $target->id, 'position' => ++$position])->save();

                continue;
            }

            $ahead = self::PROGRESS[$item->status->value] > self::PROGRESS[$existing->status->value];
            $existing->forceFill([
                'status' => $ahead ? $item->status : $existing->status,
                'started_at' => collect([$existing->started_at, $item->started_at])->filter()->min(),
                'completed_at' => $ahead ? $item->completed_at : $existing->completed_at,
            ])->save();
            $item->delete();
        }

        if ($source->blockers !== null) {
            $target->forceFill(['blockers' => $target->blockers === null ? $source->blockers : mb_substr($target->blockers."\n".$source->blockers, 0, 1000)])->save();
        }

        $source->delete();
    }
}
