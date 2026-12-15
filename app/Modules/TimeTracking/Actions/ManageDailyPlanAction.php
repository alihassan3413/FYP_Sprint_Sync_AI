<?php

declare(strict_types=1);

namespace App\Modules\TimeTracking\Actions;

use App\Modules\People\Models\Person;
use App\Modules\Tasks\Models\Task;
use App\Modules\TimeTracking\Data\PlanItemStatus;
use App\Modules\TimeTracking\Events\TeamTimerChanged;
use App\Modules\TimeTracking\Exceptions\TimeTrackingException;
use App\Modules\TimeTracking\Models\DailyPlan;
use App\Modules\TimeTracking\Models\DailyPlanItem;
use App\Modules\TimeTracking\Support\Schedules;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final class ManageDailyPlanAction
{
    public const int MAX_ITEMS = 30;

    public function __construct(private readonly Schedules $schedules) {}

    public function find(Person $person): ?DailyPlan
    {
        return DailyPlan::query()->where('person_id', $person->id)->whereDate('work_date', $this->workDate($person))->first();
    }

    public function today(Person $person): DailyPlan
    {
        $date = $this->workDate($person);
        $find = fn () => DailyPlan::query()->where('person_id', $person->id)->whereDate('work_date', $date)->first();

        try {
            return $find() ?? DailyPlan::query()->forceCreate(['workspace_id' => $person->workspace_id, 'person_id' => $person->id, 'work_date' => $date]);
        } catch (UniqueConstraintViolationException) {
            return $find();
        }
    }

    public function addTask(Person $person, Task $task): DailyPlanItem
    {
        $plan = $this->today($person);
        $existing = DailyPlanItem::query()->where('daily_plan_id', $plan->id)->where('task_id', $task->id)->first();

        if ($existing !== null) {
            return $existing;
        }

        try {
            return $this->add($plan, ['task_id' => $task->id, 'project_id' => $task->project_id, 'title' => $task->title, 'project_name' => $task->project->name]);
        } catch (UniqueConstraintViolationException) {
            return DailyPlanItem::query()->where('daily_plan_id', $plan->id)->where('task_id', $task->id)->firstOrFail();
        }
    }

    public function addCustom(Person $person, string $title): DailyPlanItem
    {
        return $this->add($this->today($person), ['title' => $title]);
    }

    public function start(DailyPlanItem $item): DailyPlanItem
    {
        $this->assertToday($item);

        if ($item->status === PlanItemStatus::Done) {
            throw TimeTrackingException::wrongState('This item is done. Reopen it to keep working on it.');
        }

        return $this->transition($item, PlanItemStatus::Planned, ['status' => PlanItemStatus::InProgress->value, 'started_at' => now()]);
    }

    public function complete(DailyPlanItem $item): DailyPlanItem
    {
        $this->assertToday($item);

        if ($item->status === PlanItemStatus::Done) {
            return $item;
        }

        return $this->transition($item, $item->status, ['status' => PlanItemStatus::Done->value, 'started_at' => $item->started_at ?? now(), 'completed_at' => now()]);
    }

    public function reopen(DailyPlanItem $item): DailyPlanItem
    {
        $this->assertToday($item);

        return $this->transition($item, PlanItemStatus::Done, ['status' => PlanItemStatus::InProgress->value, 'completed_at' => null]);
    }

    public function remove(DailyPlanItem $item): void
    {
        $this->assertToday($item);

        if ($item->status !== PlanItemStatus::Planned) {
            throw TimeTrackingException::invalid('Started items stay on your plan, so the day keeps an accurate record.');
        }

        if (DailyPlanItem::query()->whereKey($item->getKey())->where('status', PlanItemStatus::Planned->value)->delete() === 1) {
            $this->changed($item->workspace_id, $item->person_id);
        }
    }

    public function saveBlockers(Person $person, ?string $blockers): DailyPlan
    {
        $plan = $this->today($person);
        $plan->forceFill(['blockers' => $blockers === null || trim($blockers) === '' ? null : trim($blockers)])->save();
        $this->changed($person->workspace_id, $person->id);

        return $plan;
    }

    public function carryOver(Person $person): int
    {
        $plan = $this->today($person);
        $previous = DailyPlan::query()->where('person_id', $person->id)->whereDate('work_date', '<', $plan->work_date->toDateString())->orderByDesc('work_date')->first();

        if ($previous === null) {
            return 0;
        }

        return DB::transaction(function () use ($plan, $previous) {
            $existing = DailyPlanItem::query()->where('daily_plan_id', $plan->id)->get(['task_id', 'title']);
            $added = 0;

            $unfinished = DailyPlanItem::query()->where('daily_plan_id', $previous->id)->where('status', '!=', PlanItemStatus::Done->value)->orderBy('position')->get();

            foreach ($unfinished as $item) {
                $duplicate = $item->task_id !== null ? $existing->contains('task_id', $item->task_id) : $existing->whereNull('task_id')->contains('title', $item->title);

                if ($duplicate || $this->count($plan) >= self::MAX_ITEMS) {
                    continue;
                }

                $this->add($plan, $item->only(['task_id', 'project_id', 'title', 'project_name']), notify: false);
                $added++;
            }

            if ($added > 0) {
                $this->changed($plan->workspace_id, $plan->person_id);
            }

            return $added;
        });
    }

    public function workDate(Person $person): string
    {
        return $this->schedules->currentWorkday($person);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function add(DailyPlan $plan, array $attributes, bool $notify = true): DailyPlanItem
    {
        if ($this->count($plan) >= self::MAX_ITEMS) {
            throw TimeTrackingException::invalid('A day can hold up to '.self::MAX_ITEMS.' items. Finish or remove some first.');
        }

        $item = DailyPlanItem::query()->forceCreate([
            'daily_plan_id' => $plan->id,
            'workspace_id' => $plan->workspace_id,
            'person_id' => $plan->person_id,
            'status' => PlanItemStatus::Planned,
            'position' => (int) DailyPlanItem::query()->where('daily_plan_id', $plan->id)->max('position') + 1,
            ...$attributes,
        ]);

        if ($notify) {
            $this->changed($plan->workspace_id, $plan->person_id);
        }

        return $item;
    }

    private function count(DailyPlan $plan): int
    {
        return DailyPlanItem::query()->where('daily_plan_id', $plan->id)->count();
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function transition(DailyPlanItem $item, PlanItemStatus $from, array $changes): DailyPlanItem
    {
        $updated = DailyPlanItem::query()->whereKey($item->getKey())->where('status', $from->value)->update([...$changes, 'updated_at' => now()]);

        if ($updated === 1) {
            $this->changed($item->workspace_id, $item->person_id);
        }

        return $item->refresh();
    }

    private function assertToday(DailyPlanItem $item): void
    {
        $plan = $item->plan;

        if ($plan->work_date->toDateString() !== $this->workDate($plan->person)) {
            throw TimeTrackingException::invalid("Past days can't be changed. Carry unfinished items over to today instead.");
        }
    }

    private function changed(int $workspaceId, int $personId): void
    {
        $person = Person::query()->find($personId, ['id', 'public_id']);

        if ($person !== null) {
            TeamTimerChanged::dispatch($workspaceId, $person->public_id);
        }
    }
}
