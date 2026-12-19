<?php

declare(strict_types=1);

namespace App\Modules\TimeTracking\Services;

use App\Models\User;
use App\Modules\People\Models\Person;
use App\Modules\Tasks\Models\Task;
use App\Modules\TimeTracking\Contracts\TimeTotals;
use App\Modules\TimeTracking\Data\PlanItemStatus;
use App\Modules\TimeTracking\Data\TimeEntrySource;
use App\Modules\TimeTracking\Data\TimeQuery;
use App\Modules\TimeTracking\Data\TimerState;
use App\Modules\TimeTracking\Models\DailyPlan;
use App\Modules\TimeTracking\Models\DailyPlanItem;
use App\Modules\TimeTracking\Models\TimeEntry;
use App\Modules\TimeTracking\Models\TimeIdlePeriod;
use App\Modules\TimeTracking\Models\TimeReview;
use App\Modules\TimeTracking\Models\TimeSession;
use App\Modules\TimeTracking\Models\WorkSchedule;
use App\Modules\TimeTracking\Support\Schedules;
use App\Modules\TimeTracking\Support\TimePolicies;
use App\Modules\Workspace\Models\Workspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class TeamPulse
{
    public const array FILTERS = ['all', 'working', 'idle', 'lunch', 'paused', 'offline', 'review', 'blocked'];

    private const string RESTRICTED = 'Restricted project';

    private CarbonImmutable $now;

    private CarbonImmutable $today;

    private CarbonImmutable $dayStart;

    private CarbonImmutable $dayEnd;

    /** @var array<int, true> */
    private array $visibleProjects = [];

    /** @var Collection<int, TimeSession> */
    private Collection $sessions;

    /** @var Collection<int, WorkSchedule> */
    private Collection $versions;

    private string $timezone;

    /** @var array<int, string> */
    private array $workdays = [];

    private int $cap = 0;

    /** @var Collection<int, Collection<int, object>> */
    private Collection $segments;

    /** @var array<int, true> */
    private array $overlongPeople = [];

    public function __construct(
        private readonly TimeTotals $totals,
        private readonly Schedules $schedules,
        private readonly TimePolicies $policies,
    ) {}

    /**
     * @return array{summary: array<string, int>, people: list<array<string, mixed>>}
     */
    public function team(Workspace $workspace, User $viewer, string $filter, ?string $search, ?string $department = null): array
    {
        $this->prepare($workspace, $viewer);

        $allIds = $workspace->people()->pluck('people.id')->all();
        $allWorkdays = collect($allIds)->mapWithKeys(fn (int $id) => [$id => $this->workdayOf($id)]);
        [$searchFrom, $searchTo] = [CarbonImmutable::parse($allWorkdays->min() ?? $this->today->toDateString()), CarbonImmutable::parse($allWorkdays->max() ?? $this->today->toDateString())];
        $peopleIds = $workspace->people()
            ->when($department === 'none', fn (Builder $query) => $query->whereNull('people.department_id'))
            ->when($department !== null && $department !== 'none', fn (Builder $query) => $query->whereIn('people.department_id', $workspace->departments()->select('id')->where('public_id', $department)))
            ->when($search !== null, fn (Builder $query) => $this->search($query, $workspace, (string) $search, $searchFrom, $searchTo))
            ->pluck('people.id')->all();
        $sessions = $this->sessions->only($peopleIds);
        $byStatus = $sessions->groupBy(fn (TimeSession $session) => self::status($session), preserveKeys: true)->map->keys();
        $workdays = collect($peopleIds)->mapWithKeys(fn (int $id) => [$id => $this->workdayOf($id)]);
        [$from, $to] = [CarbonImmutable::parse($workdays->min() ?? $this->today->toDateString()), CarbonImmutable::parse($workdays->max() ?? $this->today->toDateString())];
        $this->overlongPeople = array_fill_keys($this->overlongEntries($workspace->id, $from, $to)->filter(fn (TimeEntry $entry) => ($workdays[$entry->person_id] ?? null) === $entry->period_start->toDateString())->pluck('person_id')->all(), true);
        $attention = collect($peopleIds)->filter(fn (int $id) => $this->needsAttention($id))->values()->all();
        $todayRows = collect($this->totals->grouped(new TimeQuery($workspace->id, from: $from, to: $to), ['person_id', 'task_id', 'period_start']))
            ->filter(fn (array $row) => ($workdays[$row['person_id']] ?? null) === $row['period_start']);
        $trackedByPerson = $todayRows->groupBy('person_id')->map->sum('seconds');
        $tasksByPerson = $todayRows->whereNotNull('task_id')->groupBy('person_id')->map(fn (Collection $rows) => $rows->pluck('task_id')->all());
        $openReviews = TimeReview::query()->open()->where('workspace_id', $workspace->id)
            ->selectRaw('person_id, count(*) as open_reviews')->groupBy('person_id')->pluck('open_reviews', 'person_id')->map(fn ($count) => (int) $count);
        $estimates = $this->estimates($workspace, $sessions->pluck('task_id')->filter()->unique()->values()->all());
        $plans = $this->planSummaries($workspace, $workdays->all());
        $blocked = collect($plans)->filter(fn (array $plan) => $plan['blocked'])->keys()->all();

        $people = $workspace->people()->orderBy('name')->whereIn('people.id', $peopleIds ?: [0])->with('department:id,public_id,name')
            ->when(in_array($filter, ['working', 'idle', 'lunch', 'paused'], true), fn (Builder $query) => $query->whereIn('people.id', ($byStatus[$filter] ?? collect())->all() ?: [0]))
            ->when($filter === 'offline', fn (Builder $query) => $query->whereNotIn('people.id', $byStatus->except('offline')->flatten()->all() ?: [0]))
            ->when($filter === 'review', fn (Builder $query) => $query->whereIn('people.id', array_unique([...$openReviews->filter()->keys()->all(), ...$attention]) ?: [0]))
            ->when($filter === 'blocked', fn (Builder $query) => $query->whereIn('people.id', $blocked ?: [0]))
            ->get(['people.id', 'people.public_id', 'people.name', 'people.title', 'people.user_id', 'people.department_id']);

        $rows = $people->map(function (Person $person) use ($trackedByPerson, $tasksByPerson, $openReviews, $estimates, $plans) {
            $session = $this->sessions->get($person->id);
            $taskIds = array_unique(array_filter([...($tasksByPerson[$person->id] ?? []), $session?->task_id]));

            $planItem = $plans[$person->id]['current_item'] ?? null;

            return [
                'public_id' => $person->public_id,
                'name' => $person->name,
                'title' => $person->title,
                'department' => $person->department === null ? null : ['public_id' => $person->department->public_id, 'name' => $person->department->name],
                'plan_item' => $session?->task_id === null ? $planItem : null,
                'status' => self::status($session),
                'current' => $this->current($session),
                'live' => $session?->state === TimerState::Running,
                'tracked_today_seconds' => (int) ($trackedByPerson[$person->id] ?? 0) + $this->todaySessionSeconds($session, $this->workdayOf($person->id)),
                'tasks_today' => count($taskIds),
                'estimate' => $session?->task_id !== null && $this->visible($session->project_id) ? ($estimates[$session->task_id] ?? null) : null,
                'finish' => $this->finish($session, $estimates),
                'open_reviews' => $openReviews[$person->id] ?? 0,
                'attention' => $this->needsAttention($person->id),
                'plan' => $plans[$person->id] ?? null,
            ];
        })->values()->all();

        $tracked = collect($peopleIds)->sum(fn (int $id) => (int) ($trackedByPerson[$id] ?? 0) + $this->todaySessionSeconds($sessions->get($id), $this->workdayOf($id)));

        return [
            'summary' => [
                'working' => count($byStatus['working'] ?? []),
                'idle' => count($byStatus['idle'] ?? []),
                'lunch' => count($byStatus['lunch'] ?? []),
                'paused' => count($byStatus['paused'] ?? []),
                'offline' => count($peopleIds) - $byStatus->except('offline')->sum(fn (Collection $ids) => $ids->count()),
                'tracked_seconds' => $tracked,
                'completed_today' => $this->completedTasks($workspace)->whereIn('assigned_to', $workspace->people()->whereNotNull('user_id')->select('user_id'))->count(),
                'needs_review' => count(array_intersect(array_unique([...$openReviews->filter()->keys()->all(), ...$attention]), $peopleIds)),
                'checked_in' => count(array_intersect(array_keys($plans), $peopleIds)),
                'blocked' => count(array_intersect($blocked, $peopleIds)),
            ],
            'people' => $rows,
            'groups' => $this->groups($rows),
            'departments' => $this->departments($workspace),
        ];
    }

    public function person(Workspace $workspace, User $viewer, Person $person): array
    {
        $this->prepare($workspace, $viewer);
        $session = $this->sessions->get($person->id);
        $workday = $this->workdayOf($person->id);
        $this->overlongPeople = array_fill_keys($this->overlongEntries($workspace->id, CarbonImmutable::parse($workday), CarbonImmutable::parse($workday))->where('person_id', $person->id)->pluck('person_id')->all(), true);

        $entries = TimeEntry::query()->active()->where('person_id', $person->id)
            ->whereIn('source', TimeEntrySource::WORK)
            ->whereDate('period_start', $workday)
            ->get(['project_id', 'task_id', 'project_name', 'task_title', 'duration_seconds']);

        $worked = $entries->groupBy(fn (TimeEntry $entry) => "{$entry->project_id}:{$entry->task_id}")
            ->map(fn (Collection $group) => ['project_id' => $group->first()->project_id, 'task_id' => $group->first()->task_id, 'project' => $group->first()->project_name, 'task' => $group->first()->task_title, 'seconds' => (int) $group->sum(fn (TimeEntry $entry) => min($entry->duration_seconds, $this->cap))]);

        if ($session !== null) {
            $key = "{$session->project_id}:{$session->task_id}";
            $worked[$key] = [
                'project_id' => $session->project_id,
                'task_id' => $session->task_id,
                'project' => $session->project_name,
                'task' => $session->task_title,
                'seconds' => ($worked->get($key)['seconds'] ?? 0) + $this->todaySessionSeconds($session, $this->workdayOf($person->id)),
            ];
        }

        $taskIds = $worked->pluck('task_id')->filter()->unique()->values()->all();
        $tasks = Task::query()->whereIn('id', $taskIds ?: [0])->where('workspace_id', $workspace->id)->get(['id', 'estimate_minutes', 'completed_at'])->keyBy('id');
        $estimates = $this->estimates($workspace, $taskIds, $tasks);
        $timeline = $this->timeline($person, $session, $workday);

        return [
            'public_id' => $person->public_id,
            'name' => $person->name,
            'title' => $person->title,
            'department' => $person->department === null ? null : ['public_id' => $person->department->public_id, 'name' => $person->department->name],
            'workday' => $workday,
            'attention' => $this->needsAttention($person->id),
            'status' => self::status($session),
            'current' => $this->current($session),
            'estimate' => $session?->task_id !== null && $this->visible($session->project_id) ? ($estimates[$session->task_id] ?? null) : null,
            'today' => [
                'tracked_seconds' => $this->totals->seconds(new TimeQuery($workspace->id, personId: $person->id, from: CarbonImmutable::parse($workday), to: CarbonImmutable::parse($workday))) + $this->todaySessionSeconds($session, $workday),
                'expected_seconds' => $this->expectedSeconds($person, $workday),
                'idle_seconds' => $this->sumOf($timeline, 'idle'),
                'lunch_seconds' => $this->sumOf($timeline, 'lunch'),
                'tasks_worked' => count($taskIds),
                'tasks_completed' => $person->user_id === null ? 0 : $this->completedTasks($workspace)->where('assigned_to', $person->user_id)->count(),
            ],
            'worked_on' => $worked->sortByDesc('seconds')->values()->map(function (array $item) use ($tasks, $estimates) {
                $visible = $this->visible($item['project_id']);
                $task = $item['task_id'] === null ? null : $tasks->get($item['task_id']);

                return [
                    'project' => $visible ? $item['project'] : self::RESTRICTED,
                    'task' => $visible ? $item['task'] : null,
                    'seconds_today' => $item['seconds'],
                    'estimate_seconds' => $visible ? ($estimates[$item['task_id']]['estimate_seconds'] ?? null) : null,
                    'total_seconds' => $visible && $item['task_id'] !== null ? ($estimates[$item['task_id']]['actual_seconds'] ?? null) : null,
                    'completed' => $task?->completed_at !== null,
                ];
            })->all(),
            'plan' => $this->plan($person, $worked, $workday),
            'timeline' => array_map(fn (array $item) => [
                'kind' => $item['kind'],
                'started_at' => $item['started_at']->toIso8601String(),
                'ended_at' => $item['ended_at']?->toIso8601String(),
                'label' => $item['label'],
            ], $timeline),
        ];
    }

    /**
     * @param  array<int, string>  $workdays
     * @return array<int, array{total: int, done: int, in_progress: int, blocked: bool, current_item: array<string, mixed>|null}>
     */
    private function planSummaries(Workspace $workspace, array $workdays): array
    {
        $plans = DailyPlan::query()->where('workspace_id', $workspace->id)
            ->whereDate('work_date', '>=', min($workdays ?: [$this->today->toDateString()]))
            ->whereDate('work_date', '<=', max($workdays ?: [$this->today->toDateString()]))
            ->get(['id', 'person_id', 'work_date', 'blockers'])
            ->filter(fn (DailyPlan $plan) => ($workdays[$plan->person_id] ?? null) === $plan->work_date->toDateString());
        $counts = DailyPlanItem::query()->whereIn('daily_plan_id', $plans->pluck('id')->all() ?: [0])
            ->selectRaw('daily_plan_id, status, count(*) as items')->groupBy('daily_plan_id', 'status')->toBase()->get()->groupBy('daily_plan_id');
        $started = DailyPlanItem::query()->whereIn('daily_plan_id', $plans->pluck('id')->all() ?: [0])->where('status', PlanItemStatus::InProgress->value)
            ->orderBy('started_at')->get(['daily_plan_id', 'task_id', 'project_id', 'title', 'project_name', 'started_at'])->keyBy('daily_plan_id');
        $planEstimates = Task::query()->whereIn('id', $started->pluck('task_id')->filter()->all() ?: [0])->pluck('estimate_minutes', 'id');

        $summaries = [];

        foreach ($plans as $plan) {
            $byStatus = ($counts[$plan->id] ?? collect())->pluck('items', 'status')->map(fn ($count) => (int) $count);

            if ($byStatus->isEmpty() && $plan->blockers === null) {
                continue;
            }

            $summaries[$plan->person_id] = [
                'total' => $byStatus->sum(),
                'done' => $byStatus[PlanItemStatus::Done->value] ?? 0,
                'in_progress' => $byStatus[PlanItemStatus::InProgress->value] ?? 0,
                'blocked' => $plan->blockers !== null,
                'current_item' => ($item = $started->get($plan->id)) === null ? null : $this->planItemRow($item, $planEstimates),
            ];
        }

        return $summaries;
    }

    /**
     * @param  Collection<string, array{project_id: int|null, task_id: int|null, seconds: int}>  $worked
     * @return array<string, mixed>|null
     */
    private function plan(Person $person, Collection $worked, string $workday): ?array
    {
        $plan = DailyPlan::query()->where('person_id', $person->id)->whereDate('work_date', $workday)->with('items')->first();

        if ($plan === null || ($plan->items->isEmpty() && $plan->blockers === null)) {
            return null;
        }

        $trackedByTask = $worked->whereNotNull('task_id')->groupBy('task_id')->map->sum('seconds');

        return [
            'blockers' => $plan->blockers,
            'items' => $plan->items->map(function (DailyPlanItem $item) use ($trackedByTask) {
                $restricted = $item->task_id !== null && ! $this->visible($item->project_id);

                return [
                    'public_id' => $item->public_id,
                    'title' => $restricted ? null : $item->title,
                    'project' => $restricted ? self::RESTRICTED : $item->project_name,
                    'is_task' => $item->task_id !== null,
                    'status' => $item->status->value,
                    'started_at' => $item->started_at?->toIso8601String(),
                    'completed_at' => $item->completed_at?->toIso8601String(),
                    'tracked_seconds' => $item->task_id === null || $restricted ? null : (int) ($trackedByTask[$item->task_id] ?? 0),
                ];
            })->values()->all(),
        ];
    }

    /**
     * @param  Collection<int|string, int|null>  $estimates
     * @return array<string, mixed>
     */
    private function planItemRow(DailyPlanItem $item, Collection $estimates): array
    {
        $restricted = $item->task_id !== null && ! $this->visible($item->project_id);
        $minutes = $restricted || $item->task_id === null ? null : ($estimates[$item->task_id] ?? null);

        return [
            'title' => $restricted ? null : $item->title,
            'project' => $restricted ? self::RESTRICTED : $item->project_name,
            'is_task' => $item->task_id !== null,
            'started_at' => $item->started_at?->toIso8601String(),
            'estimate_seconds' => $minutes === null ? null : (int) $minutes * 60,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function groups(array $rows): array
    {
        return collect($rows)->groupBy(fn (array $row) => $row['department']['public_id'] ?? 'none')
            ->map(fn (Collection $members, string $key) => [
                'key' => $key,
                'name' => $members->first()['department']['name'] ?? 'No department',
                'people' => $members->count(),
                'counts' => collect(['working', 'idle', 'lunch', 'paused', 'offline'])->mapWithKeys(fn (string $status) => [$status => $members->where('status', $status)->count()])->all(),
                'blocked' => $members->filter(fn (array $row) => $row['plan']['blocked'] ?? false)->count(),
                'needs_review' => $members->filter(fn (array $row) => $row['open_reviews'] > 0 || $row['attention'])->count(),
                'tracked_seconds' => $members->sum('tracked_today_seconds'),
                'live' => $members->where('live', true)->count(),
                'members' => $members->pluck('public_id')->all(),
            ])
            ->sortBy(fn (array $group) => [$group['key'] === 'none' ? 1 : 0, mb_strtolower($group['name'])])
            ->values()->all();
    }

    /**
     * @return list<array{public_id: string, name: string, people: int}>
     */
    private function departments(Workspace $workspace): array
    {
        return $workspace->departments()->withCount(['people' => fn (Builder $query) => $query->whereNull('removed_at')])->orderBy('name')->get(['id', 'public_id', 'name'])
            ->map(fn ($department) => ['public_id' => $department->public_id, 'name' => $department->name, 'people' => (int) $department->people_count])->values()->all();
    }

    private function prepare(Workspace $workspace, User $viewer): void
    {
        $this->now = CarbonImmutable::now();
        $this->today = $this->now->setTimezone($workspace->timezone)->startOfDay();
        $this->dayStart = $this->today->utc();
        $this->dayEnd = $this->today->addDay()->utc();
        $this->visibleProjects = array_fill_keys($workspace->accessibleProjectsFor($viewer)->pluck('id')->all(), true);
        $this->sessions = TimeSession::query()->where('workspace_id', $workspace->id)->whereNotNull('active_person_id')->get()->keyBy('person_id')->toBase();
        $this->versions = $this->schedules->versions($workspace->id);
        $this->cap = $this->policies->at($workspace->id)->maxTimerSeconds;
        $this->segments = DB::table('time_session_segments')->whereIn('time_session_id', $this->sessions->pluck('id')->all() ?: [0])
            ->get(['time_session_id', 'started_at', 'ended_at'])->groupBy('time_session_id');
        $this->overlongPeople = [];
        $this->timezone = $workspace->timezone;
        $this->workdays = [];
    }

    private function workdayOf(int $personId): string
    {
        return $this->workdays[$personId] ??= $this->schedules->currentWorkdayUsing($this->versions, $personId, $this->sessions->get($personId), $this->timezone);
    }

    public static function status(?TimeSession $session): string
    {
        return match (true) {
            $session === null => 'offline',
            $session->state === TimerState::Running => 'working',
            $session->state === TimerState::Lunch => 'lunch',
            $session->state === TimerState::Paused && $session->pause_reason === 'idle' => 'idle',
            $session->state === TimerState::Paused => 'paused',
            default => 'offline',
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    private function current(?TimeSession $session): ?array
    {
        if ($session === null) {
            return null;
        }

        $visible = $this->visible($session->project_id);

        return [
            'state' => $session->state->value,
            'project' => $visible ? $session->project_name : self::RESTRICTED,
            'task' => $visible ? $session->task_title : null,
            'started_at' => $session->started_at->toIso8601String(),
            'state_changed_at' => ($session->state_changed_at ?? $session->started_at)->toIso8601String(),
            'elapsed_seconds' => min($session->elapsedSeconds($this->now), $this->cap),
            'stale' => $this->isStale($session),
        ];
    }

    private function visible(?int $projectId): bool
    {
        return $projectId !== null && isset($this->visibleProjects[$projectId]);
    }

    private function todaySessionSeconds(?TimeSession $session, string $workday): int
    {
        if ($session === null) {
            return 0;
        }

        $from = CarbonImmutable::parse($workday, $this->timezone)->utc();
        $overlap = fn (CarbonInterface $start, CarbonInterface $end) => max(0, $end->getTimestamp() - max($start->getTimestamp(), $from->getTimestamp()));
        $seconds = ($this->segments->get($session->id) ?? collect())->sum(fn (object $segment) => $overlap(CarbonImmutable::parse($segment->started_at, 'UTC'), CarbonImmutable::parse($segment->ended_at, 'UTC')));

        if ($session->state === TimerState::Running && $session->segment_started_at !== null) {
            $seconds += $overlap($session->segment_started_at, $this->now);
        }

        return min($seconds, $this->cap);
    }

    /**
     * @param  array<int, array{estimate_seconds: int|null, actual_seconds: int}>  $estimates
     * @return array{estimate_seconds: int|null, remaining_seconds: int|null, ends_at: string|null, progressing: bool}|null
     */
    private function finish(?TimeSession $session, array $estimates): ?array
    {
        if ($session === null || $session->task_id === null || ! $this->visible($session->project_id)) {
            return null;
        }

        $estimate = $estimates[$session->task_id]['estimate_seconds'] ?? null;
        $progressing = $session->state === TimerState::Running && ! $this->isStale($session);

        if ($estimate === null) {
            return ['estimate_seconds' => null, 'remaining_seconds' => null, 'ends_at' => null, 'progressing' => $progressing];
        }

        $remaining = $estimate - min($session->elapsedSeconds($this->now), $this->cap);

        return [
            'estimate_seconds' => $estimate,
            'remaining_seconds' => $remaining,
            'ends_at' => $progressing && $remaining > 0 ? $this->now->addSeconds($remaining)->toIso8601String() : null,
            'progressing' => $progressing,
        ];
    }

    private function isStale(TimeSession $session): bool
    {
        return $session->started_at->lessThan($this->now->subSeconds($this->cap)) || $session->elapsedSeconds($this->now) > $this->cap;
    }

    private function needsAttention(int $personId): bool
    {
        $session = $this->sessions->get($personId);

        return ($session !== null && $this->isStale($session)) || isset($this->overlongPeople[$personId]);
    }

    /**
     * @return Collection<int, TimeEntry>
     */
    private function overlongEntries(int $workspaceId, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return TimeEntry::query()->active()->where('workspace_id', $workspaceId)->where('source', TimeEntrySource::Tracked->value)
            ->where('duration_seconds', '>', $this->cap)
            ->whereDate('period_start', '>=', $from->toDateString())->whereDate('period_start', '<=', $to->toDateString())
            ->whereDoesntHave('adjustments', fn (Builder $q) => $q->whereNull('voided_at'))
            ->get(['id', 'person_id', 'period_start']);
    }

    /**
     * @param  list<int>  $taskIds
     * @param  Collection<int, Task>|null  $tasks
     * @return array<int, array{estimate_seconds: int|null, actual_seconds: int}>
     */
    private function estimates(Workspace $workspace, array $taskIds, ?Collection $tasks = null): array
    {
        if ($taskIds === []) {
            return [];
        }

        $tasks ??= Task::query()->whereIn('id', $taskIds)->where('workspace_id', $workspace->id)->get(['id', 'estimate_minutes', 'completed_at'])->keyBy('id');
        $recorded = collect($this->totals->grouped(new TimeQuery($workspace->id, taskIds: $taskIds), ['task_id']))->pluck('seconds', 'task_id');
        $running = $this->sessions->whereIn('task_id', $taskIds)->groupBy('task_id')->map(fn (Collection $group) => $group->sum(fn (TimeSession $session) => $session->elapsedSeconds($this->now)));

        $estimates = [];

        foreach ($taskIds as $taskId) {
            $estimates[$taskId] = [
                'estimate_seconds' => $tasks->get($taskId)?->estimate_minutes === null ? null : $tasks->get($taskId)->estimate_minutes * 60,
                'actual_seconds' => (int) ($recorded[$taskId] ?? 0) + (int) ($running[$taskId] ?? 0),
            ];
        }

        return $estimates;
    }

    /**
     * @return Builder<Task>
     */
    private function completedTasks(Workspace $workspace): Builder
    {
        return Task::query()->where('workspace_id', $workspace->id)
            ->whereIn('project_id', array_keys($this->visibleProjects) ?: [0])
            ->where('completed_at', '>=', $this->dayStart)
            ->where('completed_at', '<', $this->dayEnd);
    }

    private function search(Builder $query, Workspace $workspace, string $search, CarbonImmutable $from, CarbonImmutable $to): void
    {
        $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
        $visible = array_keys($this->visibleProjects) ?: [0];
        $matches = fn (Builder $q) => $q->where('project_name', 'like', $term)->orWhere('task_title', 'like', $term);

        $query->where(fn (Builder $q) => $q
            ->where('people.name', 'like', $term)
            ->orWhereIn('people.id', TimeSession::query()->select('person_id')->where('workspace_id', $workspace->id)->whereNotNull('active_person_id')->whereIn('project_id', $visible)->where($matches))
            ->orWhereIn('people.id', TimeEntry::query()->select('person_id')->active()->where('workspace_id', $workspace->id)->whereDate('period_start', '>=', $from->toDateString())->whereDate('period_start', '<=', $to->toDateString())->whereIn('project_id', $visible)->where($matches))
            ->orWhereIn('people.id', DailyPlanItem::query()->select('person_id')->where('workspace_id', $workspace->id)
                ->whereHas('plan', fn (Builder $plan) => $plan->whereDate('work_date', '>=', $from->toDateString())->whereDate('work_date', '<=', $to->toDateString()))
                ->where(fn (Builder $item) => $item->whereNull('task_id')->orWhereIn('project_id', $visible))
                ->where(fn (Builder $item) => $item->where('title', 'like', $term)->orWhere('project_name', 'like', $term))));
    }

    /**
     * @return list<array{kind: string, started_at: CarbonImmutable, ended_at: CarbonImmutable|null, label: string|null}>
     */
    private function timeline(Person $person, ?TimeSession $session, string $workday): array
    {
        $items = [];
        $dayStart = CarbonImmutable::parse($workday, $this->timezone)->utc();
        $add = function (string $kind, CarbonInterface $from, ?CarbonInterface $to, ?string $label) use (&$items, $dayStart) {
            $to = $to === null ? null : CarbonImmutable::instance($to)->utc();

            if ($to !== null && $to->lessThanOrEqualTo($dayStart)) {
                return;
            }

            $items[] = ['kind' => $kind, 'started_at' => CarbonImmutable::instance($from)->utc()->max($dayStart), 'ended_at' => $to, 'label' => $label];
        };
        $label = fn (?int $projectId, ?string $project, ?string $task) => $this->visible($projectId) ? ($task ?? $project) : self::RESTRICTED;

        $sessionIds = TimeSession::query()->where('person_id', $person->id)
            ->where('started_at', '>=', $dayStart->subDay())->where('started_at', '<', $dayStart->addDays(2))
            ->get(['id', 'person_id', 'started_at', 'timezone'])
            ->filter(fn (TimeSession $candidate) => $this->schedules->workdayFor($this->schedules->pick($this->versions, $person->id, $candidate->started_at), $candidate->started_at, $candidate->timezone) === $workday)
            ->pluck('id')->all();

        DB::table('time_session_segments')
            ->join('time_sessions', 'time_sessions.id', '=', 'time_session_segments.time_session_id')
            ->whereIn('time_session_segments.time_session_id', $sessionIds ?: [0])
            ->get(['time_session_segments.started_at', 'time_session_segments.ended_at', 'time_sessions.project_id', 'time_sessions.project_name', 'time_sessions.task_title'])
            ->each(fn (object $row) => $add('work', CarbonImmutable::parse($row->started_at, 'UTC'), CarbonImmutable::parse($row->ended_at, 'UTC'), $label($row->project_id === null ? null : (int) $row->project_id, $row->project_name, $row->task_title)));

        if ($session?->state === TimerState::Running && $session->segment_started_at !== null) {
            $add('work', $session->segment_started_at, null, $label($session->project_id, $session->project_name, $session->task_title));
        }

        TimeIdlePeriod::query()->whereIn('time_session_id', $sessionIds ?: [0])
            ->get(['started_at', 'ended_at'])
            ->each(fn (TimeIdlePeriod $period) => $add('idle', $period->started_at, $period->ended_at, null));

        TimeEntry::query()->active()->where('person_id', $person->id)->where('source', TimeEntrySource::Lunch->value)->whereNull('adjusts_entry_id')
            ->whereDate('period_start', $workday)->whereNotNull('started_at')->whereNotNull('ended_at')
            ->get(['started_at', 'ended_at'])
            ->each(fn (TimeEntry $entry) => $add('lunch', $entry->started_at, $entry->ended_at, null));

        if ($session?->state === TimerState::Lunch && $session->lunch_started_at !== null) {
            $add('lunch', $session->lunch_started_at, null, null);
        }

        usort($items, fn (array $a, array $b) => $a['started_at'] <=> $b['started_at']);

        return $items;
    }

    /**
     * @param  list<array{kind: string, started_at: CarbonImmutable, ended_at: CarbonImmutable|null}>  $timeline
     */
    private function sumOf(array $timeline, string $kind): int
    {
        return array_sum(array_map(
            fn (array $item) => $item['kind'] === $kind ? max(0, ($item['ended_at'] ?? $this->now)->getTimestamp() - $item['started_at']->getTimestamp()) : 0,
            $timeline,
        ));
    }

    private function expectedSeconds(Person $person, string $workday): ?int
    {
        $schedule = $this->schedules->pick($this->versions, $person->id, $this->now);

        if ($schedule === null || ! in_array(CarbonImmutable::parse($workday)->dayOfWeekIso, $schedule->days ?? [], true)) {
            return null;
        }

        [$startHour, $startMinute] = array_map('intval', explode(':', (string) $schedule->start_time));
        [$endHour, $endMinute] = array_map('intval', explode(':', (string) $schedule->end_time));
        $minutes = ($endHour * 60 + $endMinute) - ($startHour * 60 + $startMinute);

        return ($minutes <= 0 ? $minutes + 1440 : $minutes) * 60;
    }
}
