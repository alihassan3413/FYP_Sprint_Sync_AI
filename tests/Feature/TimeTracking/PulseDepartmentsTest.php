<?php

declare(strict_types=1);

namespace Tests\Feature\TimeTracking;

use App\Models\User;
use App\Modules\Audit\Data\AuditAction;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\People\Models\Department;
use App\Modules\Projects\Models\Project;
use App\Modules\Tasks\Models\Task;
use App\Modules\TimeTracking\Data\TimerState;
use App\Modules\TimeTracking\Models\TimeIdlePeriod;
use App\Modules\TimeTracking\Models\TimeSession;
use App\Modules\Workspace\Models\WorkspaceRole;
use App\ProjectRole;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\TimeTracking\Concerns\BuildsTimeTeam;
use Tests\TestCase;

final class PulseDepartmentsTest extends TestCase
{
    use BuildsTimeTeam, RefreshDatabase;

    private Department $engineering;

    private Department $bpo;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-15 11:00:00');
        $this->setUpTimeTeam();
        $this->engineering = $this->workspace->departments()->create(['name' => 'Engineering']);
        $this->bpo = $this->workspace->departments()->create(['name' => 'BPO']);

        foreach (['Ali Hassan' => $this->engineering, 'Muhammad Usman Ghani' => $this->engineering, 'Abdul Wahab' => $this->bpo, 'Faheem' => $this->bpo] as $name => $department) {
            $this->team[$name]->department()->associate($department)->save();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function pulse(array $query = [], ?User $as = null): array
    {
        return $this->actingAs($as ?? $this->owner)->get(route('workspace.team-pulse.index', ['workspace' => $this->workspace, ...$query]))->assertOk()->inertiaProps();
    }

    private function delegate(array $permissions, UserRole $role = UserRole::MEMBER): User
    {
        $custom = WorkspaceRole::factory()->create(['workspace_id' => $this->workspace->id, 'permissions' => array_fill_keys($permissions, true)]);
        $user = User::factory()->create();
        $this->workspace->users()->attach($user->id, ['role' => $role->value, 'workspace_role_id' => $custom->id]);
        $this->project->members()->attach($user->id, ['role' => ProjectRole::MEMBER->value]);

        return $user;
    }

    private function forgottenSession(string $name, string $startedAt): TimeSession
    {
        $person = $this->team[$name];

        return TimeSession::query()->forceCreate([
            'workspace_id' => $this->workspace->id, 'person_id' => $person->id, 'project_id' => $this->project->id, 'project_name' => $this->project->name,
            'state' => TimerState::Running, 'active_person_id' => $person->id, 'started_at' => $startedAt, 'state_changed_at' => $startedAt,
            'segment_started_at' => $startedAt, 'accumulated_seconds' => 0, 'longest_segment_seconds' => 0, 'timezone' => 'UTC', 'billable' => true,
        ]);
    }

    public function test_a_timer_forgotten_thirty_days_ago_counts_only_today_and_is_flagged(): void
    {
        $session = $this->forgottenSession('Faheem', '2026-11-15 09:00:00');
        TimeIdlePeriod::query()->forceCreate(['workspace_id' => $this->workspace->id, 'person_id' => $this->team['Faheem']->id, 'time_session_id' => $session->id,
            'started_at' => '2026-11-20 09:00:00', 'detected_at' => '2026-11-20 09:05:00', 'ended_at' => '2026-11-20 10:00:00', 'threshold_seconds' => 300]);

        $props = $this->pulse(['person' => $this->team['Faheem']->public_id]);
        $row = collect($props['people'])->firstWhere('name', 'Faheem');

        $this->assertSame(11 * 3600, $row['tracked_today_seconds'], 'only today since midnight');
        $this->assertTrue($row['attention']);
        $this->assertTrue($row['current']['stale']);
        $this->assertSame(16 * 3600, $row['current']['elapsed_seconds']);
        $this->assertSame(1, $props['summary']['needs_review']);
        $this->assertContains('Faheem', array_column($this->pulse(['status' => 'review'])['people'], 'name'));
        $this->assertSame(11 * 3600, $props['summary']['tracked_seconds']);
        $this->assertSame('2026-12-15', $props['selected']['workday']);
        $this->assertSame(0, $props['selected']['today']['idle_seconds']);
        $this->assertSame(CarbonImmutable::parse('2026-12-15 00:00:00')->toIso8601String(), $props['selected']['timeline'][0]['started_at']);
        foreach ($props['people'] as $person) {
            $this->assertLessThanOrEqual(24 * 3600, $person['tracked_today_seconds']);
        }
    }

    public function test_the_department_filter_and_groups_agree_with_the_rows(): void
    {
        $this->startTimer(['task' => $this->task->public_id]);
        $this->forgottenSession('Abdul Wahab', '2026-12-15 10:00:00');

        $engineering = $this->pulse(['department' => $this->engineering->public_id]);
        $this->assertEqualsCanonicalizing(['Ali Hassan', 'Muhammad Usman Ghani'], array_column($engineering['people'], 'name'));
        $this->assertSame(1, $engineering['summary']['working']);
        $this->assertSame(1, $engineering['summary']['offline']);
        $this->assertSame(['public_id' => $this->engineering->public_id, 'name' => 'Engineering'], $engineering['people'][0]['department']);

        $grouped = $this->pulse(['view' => 'departments']);
        $groups = collect($grouped['groups'])->keyBy('name');
        $this->assertSame(['BPO', 'Engineering', 'No department'], $groups->keys()->all());
        $this->assertSame(2, $groups['No department']['people']);
        $this->assertSame(1, $groups['BPO']['counts']['working']);
        $this->assertSame(1, $groups['Engineering']['counts']['working']);
        $this->assertSame(count($grouped['people']), $groups->sum('people'));
        foreach ($groups as $group) {
            $rows = collect($grouped['people'])->whereIn('public_id', $group['members']);
            $this->assertSame($rows->sum('tracked_today_seconds'), $group['tracked_seconds']);
            $this->assertSame($rows->where('status', 'working')->count(), $group['counts']['working']);
        }

        $none = $this->pulse(['department' => 'none']);
        $this->assertEqualsCanonicalizing(['Abdul Rehman', 'Muhammad Faizan'], array_column($none['people'], 'name'));
        $this->assertSame(2, $none['summary']['offline'], 'chips count the department scope only');
        $this->assertSame(['Muhammad Faizan'], array_column($this->pulse(['department' => 'none', 'search' => 'Faizan'])['people'], 'name'));
    }

    public function test_restricted_work_does_not_leak_through_departments_or_search(): void
    {
        $secret = Project::factory()->forWorkspace($this->workspace)->create(['name' => 'Secret Launch']);
        $task = Task::factory()->forProject($secret)->create(['title' => 'Stealth pricing', 'estimate_minutes' => 60]);
        $this->actingAs($this->owner)->postJson(route('workspace.time.timer.start', $this->workspace), ['operation_key' => $this->key(), 'project' => $secret->public_id, 'task' => $task->public_id])->assertOk();
        $this->travelTo('2026-12-15 11:30:00');

        $viewer = $this->delegate(['time.view']);
        $props = $this->pulse(['view' => 'departments'], $viewer);

        $this->assertStringNotContainsString('Secret', json_encode($props));
        $this->assertStringNotContainsString('Stealth', json_encode($props));
        $this->assertSame(1800, collect($props['groups'])->firstWhere('name', 'Engineering')['tracked_seconds'], 'the time counts, the name does not show');
        $this->assertSame([], $this->pulse(['search' => 'Stealth'], $viewer)['people']);
        $this->assertNull(collect($props['people'])->firstWhere('name', 'Ali Hassan')['estimate']);
    }

    public function test_rows_carry_what_the_expected_finish_needs(): void
    {
        $this->task->forceFill(['estimate_minutes' => 120])->save();
        $this->startTimer(['task' => $this->task->public_id]);
        $this->travelTo('2026-12-15 11:40:00');

        $row = collect($this->pulse()['people'])->firstWhere('name', 'Muhammad Usman Ghani');
        $this->assertSame(7200, $row['estimate']['estimate_seconds']);
        $this->assertSame(2400, $row['current']['elapsed_seconds']);
        $this->assertSame('running', $row['current']['state']);
        $this->assertNull($row['plan_item']);
        $this->assertSame(['estimate_seconds' => 7200, 'remaining_seconds' => 4800, 'ends_at' => CarbonImmutable::parse('2026-12-15 13:00:00')->toIso8601String(), 'progressing' => true], $row['finish'], 'started 11:00 plus a two-hour estimate');

        $this->timer('pause')->assertOk();
        $this->travelTo('2026-12-15 12:30:00');
        $paused = collect($this->pulse()['people'])->firstWhere('name', 'Muhammad Usman Ghani');
        $this->assertSame(['estimate_seconds' => 7200, 'remaining_seconds' => 4800, 'ends_at' => null, 'progressing' => false], $paused['finish'], 'paused work does not slip the clock');

        $this->timer('resume')->assertOk();
        $this->travelTo('2026-12-15 14:00:00');
        $over = collect($this->pulse()['people'])->firstWhere('name', 'Muhammad Usman Ghani');
        $this->assertSame(-(5400 - 4800), $over['finish']['remaining_seconds'], 'overdue by ten minutes');
        $this->assertNull($over['finish']['ends_at']);
    }

    public function test_a_task_without_an_estimate_has_no_invented_finish(): void
    {
        $this->startTimer(['task' => $this->task->public_id]);

        $row = collect($this->pulse()['people'])->firstWhere('name', 'Muhammad Usman Ghani');
        $this->assertSame(['estimate_seconds' => null, 'remaining_seconds' => null, 'ends_at' => null, 'progressing' => true], $row['finish']);
    }

    public function test_a_started_plan_item_shows_as_plan_work_when_the_timer_has_no_task(): void
    {
        $this->task->forceFill(['estimate_minutes' => 90])->save();
        $this->actingAs($this->member)->post(route('workspace.time.plan.items.store', $this->workspace), ['task' => $this->task->public_id]);
        $item = DB::table('daily_plan_items')->first();
        $this->actingAs($this->member)->post(route('workspace.time.plan.items.start', [$this->workspace, $item->public_id]));
        $this->startTimer();

        $row = collect($this->pulse()['people'])->firstWhere('name', 'Muhammad Usman Ghani');
        $this->assertNull($row['current']['task']);
        $this->assertSame('Flood Quote Workflow', $row['plan_item']['title']);
        $this->assertTrue($row['plan_item']['is_task']);
        $this->assertSame(5400, $row['plan_item']['estimate_seconds']);
    }

    public function test_owners_and_admins_assign_departments_in_bulk_without_creating_duplicates(): void
    {
        $people = [$this->team['Abdul Rehman']->public_id, $this->team['Muhammad Faizan']->public_id];
        $place = fn (User $as, array $data) => $this->actingAs($as)->post(route('workspace.people.placement', $this->workspace), ['people' => $people, 'set_title' => false, 'set_department' => true, ...$data]);

        $place($this->member, ['department' => $this->bpo->public_id])->assertForbidden();

        $place($this->owner, ['new_department' => 'Customer Service'])->assertSessionHasNoErrors();
        $place($this->delegate([], UserRole::ADMIN), ['new_department' => '  customer   SERVICE '])->assertSessionHasNoErrors();

        $this->assertSame(1, Department::query()->where('name_key', 'customer service')->count());
        $this->assertSame('Customer Service', $this->team['Abdul Rehman']->refresh()->department->name);
        $this->assertSame(2, AuditLog::query()->where('action', AuditAction::PERSON_PLACED->value)->count());
        $log = AuditLog::query()->where('action', AuditAction::PERSON_PLACED->value)->first();
        $this->assertSame(['department' => null, 'title' => 'CSR'], $log->metadata['before']);
    }

    public function test_departments_are_renamed_without_collisions_and_merged(): void
    {
        $csr = $this->workspace->departments()->create(['name' => 'CSR']);
        $this->team['Abdul Rehman']->department()->associate($csr)->save();

        $this->actingAs($this->owner)->put(route('workspace.people.departments.rename', [$this->workspace, $csr->public_id]), ['name' => 'bpo'])->assertSessionHasErrors('name');

        $this->actingAs($this->owner)->post(route('workspace.people.departments.merge', [$this->workspace, $csr->public_id]), ['into' => $this->bpo->public_id])->assertSessionHasNoErrors();

        $this->assertNull(Department::query()->find($csr->id));
        $this->assertSame($this->bpo->id, $this->team['Abdul Rehman']->refresh()->department_id);
        $this->assertTrue(AuditLog::query()->where('action', AuditAction::DEPARTMENT_MERGED->value)->exists());

        $this->actingAs($this->owner)->put(route('workspace.people.departments.rename', [$this->workspace, $this->bpo->public_id]), ['name' => 'Customer Service'])->assertSessionHasNoErrors();
        $this->assertSame('Customer Service', $this->bpo->refresh()->name);
        $this->actingAs($this->member)->put(route('workspace.people.departments.rename', [$this->workspace, $this->bpo->public_id]), ['name' => 'X'])->assertForbidden();
    }
}
