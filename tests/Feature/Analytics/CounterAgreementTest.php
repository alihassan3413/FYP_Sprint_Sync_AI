<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Models\User;
use App\Modules\Analytics\Actions\EvaluateProjectHealth;
use App\Modules\People\Models\Person;
use App\Modules\Projects\Models\Project;
use App\Modules\Tasks\Models\BoardColumn;
use App\Modules\Tasks\Models\Task;
use App\Modules\TimeTracking\Data\TimeEntrySource;
use App\Modules\TimeTracking\Models\TimeEntry;
use App\Modules\TimeTracking\Models\TimeIdlePeriod;
use App\Modules\TimeTracking\Models\TimeSession;
use App\Modules\Workspace\Models\Workspace;
use App\ProjectRole;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

final class CounterAgreementTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $member;

    private Workspace $workspace;

    private Project $shared;

    private Project $restricted;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(CarbonImmutable::parse('2026-10-13 02:30', 'Asia/Karachi')->utc());

        $this->owner = User::factory()->create();
        $this->workspace = Workspace::factory()->ownedBy($this->owner)->create(['timezone' => 'Asia/Karachi']);
        $this->member = User::factory()->create();
        $this->workspace->users()->attach($this->member->id, ['role' => UserRole::MEMBER->value]);

        $this->shared = Project::factory()->forWorkspace($this->workspace)->create(['name' => 'Shared']);
        $this->shared->members()->attach($this->member->id, ['role' => ProjectRole::MEMBER->value]);
        $this->restricted = Project::factory()->forWorkspace($this->workspace)->create(['name' => 'Restricted']);

        foreach ([$this->shared, $this->restricted] as $project) {
            $this->seedTasks($project);
        }
    }

    private function column(Project $project, bool $done): BoardColumn
    {
        return $project->boardColumns()->where('is_done', $done)->orderBy('position')->firstOrFail();
    }

    private function seedTasks(Project $project): void
    {
        $open = $this->column($project, false);
        $done = $this->column($project, true);
        $task = fn (BoardColumn $column, ?string $due, ?User $assignee = null) => Task::factory()->forProject($project)->forColumn($column)
            ->create(['due_date' => $due, 'assigned_to' => $assignee?->id]);

        $task($open, null, $this->member);
        $task($open, '2026-10-12', $this->member);
        $task($open, '2026-10-11');
        $task($open, '2026-10-13', $this->member);
        $task($open, '2026-10-15');
        $task($done, '2026-10-12', $this->member);
        $task($done, null);
        $task($done, '2026-10-01');
    }

    /**
     * @return array<string, int>
     */
    private function dashboard(User $user): array
    {
        $progress = $this->actingAs($user)->get(route('dashboard', $this->workspace))->assertOk()->inertiaProps('taskProgress');

        return ['total' => $progress['total'], 'completed' => $progress['completed'], 'open' => $progress['open'], 'overdue' => $progress['overdue']];
    }

    /**
     * @return array<string, int>
     */
    private function analytics(User $user): array
    {
        $analytics = $this->actingAs($user)->get(route('workspace.analytics.index', $this->workspace))->assertOk()->inertiaProps('analytics');

        return ['total' => $analytics['total_tasks'], 'completed' => $analytics['completed_tasks'], 'open' => $analytics['open_tasks'], 'overdue' => $analytics['overdue_tasks']];
    }

    /**
     * @param  array<string, string>  $filters
     */
    private function myWork(User $user, array $filters): int
    {
        return $this->actingAs($user)->get(route('workspace.my-work.index', ['workspace' => $this->workspace, ...$filters]))->assertOk()->inertiaProps('tasks.total');
    }

    public function test_dashboard_analytics_my_work_and_project_health_agree_for_the_team(): void
    {
        $expected = ['total' => 16, 'completed' => 6, 'open' => 10, 'overdue' => 4];

        $this->assertSame($expected, $this->dashboard($this->owner));
        $this->assertSame($expected, $this->analytics($this->owner));

        $this->assertSame(10, $this->myWork($this->owner, ['scope' => 'all', 'status' => 'open']));
        $this->assertSame(6, $this->myWork($this->owner, ['scope' => 'all', 'status' => 'done']));
        $this->assertSame(16, $this->myWork($this->owner, ['scope' => 'all', 'status' => 'all']));
        $this->assertSame(4, $this->myWork($this->owner, ['scope' => 'all', 'status' => 'all', 'due' => 'overdue']));
        $this->assertSame(2, $this->myWork($this->owner, ['scope' => 'all', 'status' => 'open', 'due' => 'today']));
        $this->assertSame(4, $this->myWork($this->owner, ['scope' => 'all', 'status' => 'open', 'due' => 'week']));

        $health = collect([$this->shared, $this->restricted])->map(fn (Project $project) => app(EvaluateProjectHealth::class)->handle($project));
        $this->assertSame(10, $health->sum('open_tasks'));
        $this->assertSame(6, $health->sum('completed_tasks'));
        $this->assertSame(4, $health->sum('overdue_tasks'));
    }

    public function test_overdue_uses_the_workspace_day_not_utc(): void
    {
        $this->assertSame('2026-10-12', now()->utc()->toDateString(), 'it is still the 12th in UTC');
        $this->assertSame(4, $this->analytics($this->owner)['overdue'], 'tasks due on the 12th are overdue on the 13th in Karachi');
    }

    public function test_a_restricted_viewer_only_counts_what_they_can_see(): void
    {
        $expected = ['total' => 4, 'completed' => 1, 'open' => 3, 'overdue' => 1];

        $this->assertSame($expected, $this->dashboard($this->member));
        $this->assertSame($expected, $this->analytics($this->member));
        $this->assertSame(3, $this->myWork($this->member, ['status' => 'open']));
        $this->assertSame(1, $this->myWork($this->member, ['status' => 'done']));
        $this->assertSame(1, $this->myWork($this->member, ['status' => 'all', 'due' => 'overdue']));
    }

    public function test_done_tasks_built_by_the_factory_carry_a_completion_time(): void
    {
        $this->assertSame(0, Task::query()->completed()->whereNull('completed_at')->count());
        $this->assertSame(0, Task::query()->open()->whereNotNull('completed_at')->count());
    }

    public function test_time_and_team_pulse_count_tracked_hours_the_same_way(): void
    {
        $person = (new Person)->forceFill(['workspace_id' => $this->workspace->id, 'name' => 'Owner', 'user_id' => $this->owner->id]);
        $person->save();
        $entry = fn (TimeEntrySource $source, int $seconds, array $extra = []) => TimeEntry::query()->forceCreate([
            'workspace_id' => $this->workspace->id, 'person_id' => $person->id, 'project_id' => $this->shared->id, 'project_name' => 'Shared',
            'source' => $source, 'duration_seconds' => $seconds, 'period_start' => '2026-10-13', 'period_end' => '2026-10-13', 'timezone' => 'Asia/Karachi', 'billable' => true, ...$extra,
        ]);

        $tracked = $entry(TimeEntrySource::Tracked, 7200);
        $entry(TimeEntrySource::Manual, 3600);
        $entry(TimeEntrySource::Adjustment, -1800, ['adjusts_entry_id' => $tracked->id]);
        $entry(TimeEntrySource::IdleKept, 1200);
        $entry(TimeEntrySource::Lunch, 3600, ['paid_seconds' => 3600]);
        $entry(TimeEntrySource::Tracked, 10800, ['voided_at' => now()]);
        $session = TimeSession::query()->forceCreate([
            'workspace_id' => $this->workspace->id, 'person_id' => $person->id, 'project_id' => $this->shared->id, 'project_name' => 'Shared', 'state' => 'stopped',
            'started_at' => now()->subHours(2), 'stopped_at' => now()->subHour(), 'accumulated_seconds' => 0, 'longest_segment_seconds' => 0, 'timezone' => 'Asia/Karachi', 'billable' => true,
        ]);
        TimeIdlePeriod::query()->forceCreate(['workspace_id' => $this->workspace->id, 'person_id' => $person->id, 'time_session_id' => $session->id, 'started_at' => now()->subMinutes(90), 'detected_at' => now()->subMinutes(85), 'ended_at' => now()->subHour(), 'threshold_seconds' => 300, 'decision' => 'discarded']);

        $worked = 7200 + 3600 - 1800 + 1200;

        $this->assertSame($worked, $this->actingAs($this->owner)->get(route('workspace.time.index', $this->workspace))->assertOk()->inertiaProps('totals.today'));
        $pulse = $this->actingAs($this->owner)->get(route('workspace.team-pulse.index', ['workspace' => $this->workspace, 'person' => $person->public_id]))->assertOk()->inertiaProps();
        $this->assertSame($worked, collect($pulse['people'])->firstWhere('name', 'Owner')['tracked_today_seconds']);
        $this->assertSame($worked, $pulse['selected']['today']['tracked_seconds']);
        $this->assertSame($worked, $pulse['summary']['tracked_seconds']);
    }
}
