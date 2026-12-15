<?php

declare(strict_types=1);

namespace App\Modules\TimeTracking\Http\Controllers;

use App\Models\User;
use App\Modules\People\Models\Person;
use App\Modules\Projects\Models\Project;
use App\Modules\Tasks\Models\Task;
use App\Modules\TimeTracking\Actions\ManageDailyPlanAction;
use App\Modules\TimeTracking\Contracts\TimeTotals;
use App\Modules\TimeTracking\Data\TimeQuery;
use App\Modules\TimeTracking\Exceptions\TimeTrackingException;
use App\Modules\TimeTracking\Http\Requests\AddPlanItemRequest;
use App\Modules\TimeTracking\Http\Requests\PlanBlockersRequest;
use App\Modules\TimeTracking\Models\DailyPlan;
use App\Modules\TimeTracking\Models\DailyPlanItem;
use App\Modules\TimeTracking\Models\TimeEntry;
use App\Modules\TimeTracking\Support\TimeAccess;
use App\Modules\TimeTracking\Support\Timezones;
use App\Modules\Workspace\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class DailyPlanController
{
    private const int TASK_OPTIONS = 300;

    public function __construct(
        private readonly TimeAccess $access,
        private readonly ManageDailyPlanAction $plans,
    ) {}

    public function show(Request $request, Workspace $workspace, TimeTotals $totals): Response
    {
        $person = $this->me($request, $workspace);
        $plan = $this->plans->find($person)?->load('items')
            ?? (new DailyPlan)->forceFill(['person_id' => $person->id, 'work_date' => $this->plans->workDate($person)])->setRelation('items', collect());
        $today = CarbonImmutable::parse($plan->work_date->toDateString(), $workspace->timezone);
        $tracked = collect($totals->grouped(new TimeQuery($workspace->id, personId: $person->id, from: $today, to: $today), ['task_id']))->pluck('seconds', 'task_id');
        $previous = DailyPlan::query()->where('person_id', $person->id)->whereDate('work_date', '<', $today->toDateString())
            ->orderByDesc('work_date')->limit(7)->with('items')->get();

        return Inertia::render('time/plan', [
            'plan' => self::plan($plan, $tracked->all()),
            'history' => $previous->map(fn (DailyPlan $day) => self::plan($day, []))->values(),
            'carryOver' => $previous->first()?->items->where('status', '!=', 'done')->count() ?? 0,
            'taskOptions' => $this->taskOptions($request->user(), $workspace, $plan),
            'maxItems' => ManageDailyPlanAction::MAX_ITEMS,
            'timezone' => $workspace->timezone,
            'timezoneLabel' => Timezones::label($workspace->timezone),
        ]);
    }

    public function store(AddPlanItemRequest $request, Workspace $workspace): RedirectResponse
    {
        $person = $this->me($request, $workspace);

        if ($request->filled('task')) {
            $task = Task::query()->where('workspace_id', $workspace->id)->where('public_id', $request->string('task')->toString())->with('project')->first();

            if ($task === null || ! $request->user()->can('view', $task->project)) {
                throw TimeTrackingException::invalid("That task isn't in a project you can open.");
            }

            $this->plans->addTask($person, $task);
        } else {
            $this->plans->addCustom($person, trim($request->string('title')->toString()));
        }

        return back()->with('success', 'Added to your day.');
    }

    public function start(Request $request, Workspace $workspace, string $item): RedirectResponse
    {
        $this->plans->start($this->item($request, $workspace, $item));

        return back();
    }

    public function complete(Request $request, Workspace $workspace, string $item): RedirectResponse
    {
        $this->plans->complete($this->item($request, $workspace, $item));

        return back();
    }

    public function reopen(Request $request, Workspace $workspace, string $item): RedirectResponse
    {
        $this->plans->reopen($this->item($request, $workspace, $item));

        return back();
    }

    public function destroy(Request $request, Workspace $workspace, string $item): RedirectResponse
    {
        $this->plans->remove($this->item($request, $workspace, $item));

        return back();
    }

    public function blockers(PlanBlockersRequest $request, Workspace $workspace): RedirectResponse
    {
        $this->plans->saveBlockers($this->me($request, $workspace), $request->validated('blockers'));

        return back()->with('success', 'Blockers saved.');
    }

    public function carryOver(Request $request, Workspace $workspace): RedirectResponse
    {
        $added = $this->plans->carryOver($this->me($request, $workspace));

        return back()->with('success', $added === 0 ? 'Nothing left to carry over.' : "Carried over {$added} unfinished ".($added === 1 ? 'item.' : 'items.'));
    }

    /**
     * @param  array<int|string, int>  $tracked
     * @return array<string, mixed>
     */
    public static function plan(DailyPlan $plan, array $tracked): array
    {
        return [
            'date' => $plan->work_date->toDateString(),
            'blockers' => $plan->blockers,
            'items' => $plan->items->map(fn (DailyPlanItem $item) => [
                'public_id' => $item->public_id,
                'title' => $item->title,
                'project' => $item->project_name,
                'is_task' => $item->task_id !== null,
                'status' => $item->status->value,
                'started_at' => $item->started_at?->toIso8601String(),
                'completed_at' => $item->completed_at?->toIso8601String(),
                'tracked_seconds' => $item->task_id === null ? null : (int) ($tracked[$item->task_id] ?? 0),
            ])->values()->all(),
        ];
    }

    /**
     * @return list<array{value: string, label: string, meta: string, group: string}>
     */
    private function taskOptions(User $user, Workspace $workspace, DailyPlan $plan): array
    {
        $projects = $workspace->accessibleProjectsFor($user)->get(['id', 'name', 'workspace_id'])
            ->each->setRelation('workspace', $workspace)
            ->filter(fn (Project $project) => $user->can('view', $project))
            ->keyBy('id');
        $planned = $plan->items->pluck('task_id')->filter()->all();

        return Task::query()->where('workspace_id', $workspace->id)->open()
            ->whereIn('project_id', $projects->keys()->all() ?: [0])
            ->whereNotIn('id', $planned ?: [0])
            ->orderByRaw('CASE WHEN assigned_to = ? THEN 0 ELSE 1 END', [$user->id])
            ->orderBy('due_date')->orderBy('title')
            ->limit(self::TASK_OPTIONS)
            ->get(['id', 'public_id', 'title', 'project_id', 'assigned_to'])
            ->map(fn (Task $task) => [
                'value' => $task->public_id,
                'label' => $task->title,
                'meta' => $projects[$task->project_id]->name,
                'group' => $task->assigned_to === $user->id ? 'Assigned to you' : 'Other open tasks',
            ])->values()->all();
    }

    private function me(Request $request, Workspace $workspace): Person
    {
        abort_unless($request->user()->can('track', [TimeEntry::class, $workspace]), 403);

        return $this->access->personFor($request->user(), $workspace) ?? throw TimeTrackingException::noProfile();
    }

    private function item(Request $request, Workspace $workspace, string $publicId): DailyPlanItem
    {
        $person = $this->me($request, $workspace);

        return DailyPlanItem::query()->where('person_id', $person->id)->where('public_id', $publicId)->with('plan.person.workspace')->first() ?? abort(404);
    }
}
