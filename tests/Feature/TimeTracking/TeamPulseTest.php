<?php

declare(strict_types=1);

namespace Tests\Feature\TimeTracking;

use App\Models\User;
use App\Modules\People\Models\Person;
use App\Modules\Projects\Models\Project;
use App\Modules\Tasks\Models\Task;
use App\Modules\TimeTracking\Actions\SaveWorkScheduleAction;
use App\Modules\TimeTracking\Data\ReviewKind;
use App\Modules\TimeTracking\Data\TimeEntrySource;
use App\Modules\TimeTracking\Data\TimerState;
use App\Modules\TimeTracking\Events\TeamTimerChanged;
use App\Modules\TimeTracking\Models\TimeEntry;
use App\Modules\TimeTracking\Models\TimeReview;
use App\Modules\TimeTracking\Models\TimeSession;
use App\Modules\Workspace\Models\WorkspaceRole;
use App\ProjectRole;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Feature\TimeTracking\Concerns\BuildsTimeTeam;
use Tests\Feature\TimeTracking\Concerns\ConfiguresTimePolicy;
use Tests\TestCase;

final class TeamPulseTest extends TestCase
{
    use BuildsTimeTeam, ConfiguresTimePolicy, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-12 09:00:00');
        $this->setUpTimeTeam();
    }

    /**
     * @param  array<string, string>  $query
     */
    private function pulse(array $query = [], ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->owner)->get(route('workspace.team-pulse.index', ['workspace' => $this->workspace, ...$query]));
    }

    /**
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     */
    private function props(array $query = [], ?User $as = null): array
    {
        return $this->pulse($query, $as)->assertOk()->inertiaProps();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $name, array $query = [], ?User $as = null): array
    {
        return collect($this->props($query, $as)['people'])->firstWhere('name', $name);
    }

    /**
     * @return array<string, mixed>
     */
    private function drawer(Person $person, ?User $as = null): array
    {
        return $this->props(['person' => $person->public_id], $as)['selected'];
    }

    private function at(string $time): void
    {
        $this->travelTo("2026-10-12 {$time}");
    }

    private function iso(string $time): string
    {
        return CarbonImmutable::parse("2026-10-12 {$time}")->toIso8601String();
    }

    private function tracked(string $from, string $to, array $data = [], ?User $as = null): void
    {
        $this->at($from);
        $this->startTimer($data, $as);
        $this->at($to);
        $this->timer('stop', [], $as);
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function delegate(array $permissions): User
    {
        $role = WorkspaceRole::factory()->create(['workspace_id' => $this->workspace->id, 'permissions' => array_fill_keys($permissions, true)]);
        $user = User::factory()->create();
        $this->workspace->users()->attach($user->id, ['role' => UserRole::MEMBER->value, 'workspace_role_id' => $role->id]);
        $this->project->members()->attach($user->id, ['role' => ProjectRole::MEMBER->value]);

        return $user;
    }

    private function seedActivity(Person $person): void
    {
        TimeEntry::query()->forceCreate([
            'workspace_id' => $this->workspace->id, 'person_id' => $person->id, 'project_id' => $this->project->id, 'task_id' => $this->task->id,
            'project_name' => $this->project->name, 'task_title' => $this->task->title, 'source' => TimeEntrySource::Tracked,
            'started_at' => now()->subHours(2), 'ended_at' => now()->subHour(), 'duration_seconds' => 3600,
            'period_start' => '2026-10-12', 'period_end' => '2026-10-12', 'timezone' => 'UTC', 'billable' => true,
        ]);
        TimeSession::query()->forceCreate([
            'workspace_id' => $this->workspace->id, 'person_id' => $person->id, 'project_id' => $this->project->id, 'task_id' => $this->task->id,
            'project_name' => $this->project->name, 'task_title' => $this->task->title, 'state' => TimerState::Running, 'active_person_id' => $person->id,
            'started_at' => now(), 'state_changed_at' => now(), 'segment_started_at' => now(), 'accumulated_seconds' => 0, 'longest_segment_seconds' => 0,
            'timezone' => 'UTC', 'billable' => true,
        ]);
        TimeReview::query()->forceCreate([
            'workspace_id' => $this->workspace->id, 'person_id' => $person->id, 'kind' => ReviewKind::Activity, 'severity' => 'review',
            'work_date' => '2026-10-12', 'subject_key' => "seed:{$person->id}", 'summary' => 'Look at this.', 'status' => 'open',
        ]);
    }

    public function test_a_working_person_shows_their_task_project_and_running_duration(): void
    {
        $this->startTimer(['task' => $this->task->public_id]);
        $this->at('09:25:00');

        $props = $this->props();
        $row = collect($props['people'])->firstWhere('name', 'Muhammad Usman Ghani');

        $this->assertSame('working', $row['status']);
        $this->assertSame('RocketFlood CSR', $row['current']['project']);
        $this->assertSame('Flood Quote Workflow', $row['current']['task']);
        $this->assertSame('running', $row['current']['state']);
        $this->assertSame(CarbonImmutable::parse('2026-10-12 09:00:00')->toIso8601String(), $row['current']['started_at']);
        $this->assertSame(1500, $row['current']['elapsed_seconds']);
        $this->assertSame(1500, $row['tracked_today_seconds']);
        $this->assertSame(1, $row['tasks_today']);
        $this->assertTrue($row['live']);
        $this->assertSame(['working' => 1, 'idle' => 0, 'lunch' => 0, 'paused' => 0, 'offline' => 5, 'tracked_seconds' => 1500, 'completed_today' => 0, 'needs_review' => 0, 'checked_in' => 0, 'blocked' => 0], $props['summary']);
    }

    public function test_a_project_only_timer_has_no_task(): void
    {
        $this->startTimer();
        $this->at('09:10:00');

        $row = $this->row('Muhammad Usman Ghani');

        $this->assertSame('working', $row['status']);
        $this->assertSame('RocketFlood CSR', $row['current']['project']);
        $this->assertNull($row['current']['task']);
        $this->assertSame(0, $row['tasks_today']);
        $this->assertNull($row['estimate']);
    }

    public function test_an_idle_paused_person_is_idle_and_the_timeline_shows_the_idle_period(): void
    {
        $this->policy(['idle_enabled' => true, 'idle_seconds' => 300]);
        $session = $this->startDesktopTimer()->json('timer.public_id');
        $this->at('09:30:00');
        $this->timer('idle-pause', ['session' => $session, 'idle_since' => $this->iso('09:20:00'), 'occurred_at' => $this->iso('09:30:00')])->assertOk();
        $this->at('09:40:00');

        $props = $this->props(['person' => $this->usman()->public_id]);
        $drawer = $props['selected'];

        $this->assertSame(1, $props['summary']['idle']);
        $this->assertSame('idle', $drawer['status']);
        $this->assertSame(1200, $drawer['current']['elapsed_seconds'], 'idle time is not worked time');
        $this->assertSame(1200, $drawer['today']['idle_seconds']);
        $this->assertSame([
            ['kind' => 'work', 'started_at' => $this->iso('09:00:00'), 'ended_at' => $this->iso('09:20:00'), 'label' => 'RocketFlood CSR'],
            ['kind' => 'idle', 'started_at' => $this->iso('09:20:00'), 'ended_at' => null, 'label' => null],
        ], $drawer['timeline']);
    }

    public function test_a_person_on_lunch_is_on_lunch_and_the_day_shows_lunch_work_and_expected_hours(): void
    {
        $this->policy(['lunch_enabled' => true, 'lunch_allowance_seconds' => 3600]);
        app(SaveWorkScheduleAction::class)->handle($this->workspace, $this->usman(), [1, 2, 3, 4, 5], '09:00', '17:00', null, $this->owner);
        $this->startTimer(['task' => $this->task->public_id]);
        $this->at('12:00:00');
        $this->timer('lunch-start')->assertOk();
        $this->at('12:30:00');

        $this->assertSame('lunch', $this->row('Muhammad Usman Ghani')['status']);
        $this->assertSame(1, $this->props()['summary']['lunch']);

        $this->at('12:40:00');
        $this->timer('lunch-end')->assertOk();
        $this->at('13:00:00');

        $drawer = $this->drawer($this->usman());

        $this->assertSame('working', $drawer['status']);
        $this->assertSame(2400, $drawer['today']['lunch_seconds']);
        $this->assertSame(12000, $drawer['today']['tracked_seconds'], '3h before lunch and 20m after; lunch is not worked time');
        $this->assertSame(28800, $drawer['today']['expected_seconds']);
        $this->assertSame(['work', 'lunch', 'work'], array_column($drawer['timeline'], 'kind'));
        $this->assertSame($this->iso('12:40:00'), $drawer['timeline'][2]['started_at']);
        $this->assertNull($drawer['timeline'][2]['ended_at']);
        $this->assertSame('Flood Quote Workflow', $drawer['timeline'][0]['label']);
    }

    public function test_people_without_an_active_timer_are_offline(): void
    {
        $props = $this->props();
        $faheem = collect($props['people'])->firstWhere('name', 'Faheem');

        $this->assertSame('offline', $faheem['status']);
        $this->assertNull($faheem['current']);
        $this->assertSame(0, $faheem['tracked_today_seconds']);
        $this->assertSame(6, $props['summary']['offline']);
        $this->assertSame(0, $props['summary']['paused']);
    }

    public function test_a_manual_pause_is_paused_through_working_paused_resumed_and_stopped(): void
    {
        $counts = fn () => array_intersect_key($this->props()['summary'], array_flip(['working', 'idle', 'lunch', 'paused', 'offline']));

        $this->startTimer(['task' => $this->task->public_id]);
        $this->at('09:30:00');
        $this->assertSame('working', $this->row('Muhammad Usman Ghani')['status']);
        $this->assertSame(['working' => 1, 'idle' => 0, 'lunch' => 0, 'paused' => 0, 'offline' => 5], $counts());

        $this->timer('pause')->assertOk();
        $this->at('09:45:00');
        $row = $this->row('Muhammad Usman Ghani');
        $this->assertSame('paused', $row['status']);
        $this->assertSame('paused', $row['current']['state']);
        $this->assertFalse($row['live']);
        $this->assertSame(1800, $row['current']['elapsed_seconds']);
        $this->assertSame(['working' => 0, 'idle' => 0, 'lunch' => 0, 'paused' => 1, 'offline' => 5], $counts());
        $this->assertSame(['Muhammad Usman Ghani'], array_column($this->props(['status' => 'paused'])['people'], 'name'));
        $this->assertNotContains('Muhammad Usman Ghani', array_column($this->props(['status' => 'offline'])['people'], 'name'));
        $this->assertNotContains('Muhammad Usman Ghani', array_column($this->props(['status' => 'working'])['people'], 'name'));
        $this->assertSame('paused', $this->drawer($this->usman())['status']);

        $this->timer('resume')->assertOk();
        $this->assertSame('working', $this->row('Muhammad Usman Ghani')['status']);
        $this->assertSame(['working' => 1, 'idle' => 0, 'lunch' => 0, 'paused' => 0, 'offline' => 5], $counts());

        $this->at('10:00:00');
        $this->timer('stop')->assertOk();
        $this->assertSame('offline', $this->row('Muhammad Usman Ghani')['status']);
        $this->assertSame(['working' => 0, 'idle' => 0, 'lunch' => 0, 'paused' => 0, 'offline' => 6], $counts());
    }

    public function test_an_idle_pause_is_idle_not_paused(): void
    {
        $this->policy(['idle_enabled' => true, 'idle_seconds' => 300]);
        $session = $this->startDesktopTimer()->json('timer.public_id');
        $this->at('09:30:00');
        $this->timer('idle-pause', ['session' => $session, 'idle_since' => $this->iso('09:20:00'), 'occurred_at' => $this->iso('09:30:00')])->assertOk();

        $summary = $this->props()['summary'];
        $this->assertSame(1, $summary['idle']);
        $this->assertSame(0, $summary['paused']);
    }

    public function test_estimate_vs_actual_counts_all_recorded_work_and_the_running_timer(): void
    {
        $this->task->forceFill(['estimate_minutes' => 120])->save();
        $this->tracked('07:00:00', '08:00:00', ['task' => $this->task->public_id]);
        $this->at('09:00:00');
        $this->startTimer(['task' => $this->task->public_id]);
        $this->at('09:25:00');

        $row = $this->row('Muhammad Usman Ghani');
        $drawer = $this->drawer($this->usman());

        $this->assertSame(['estimate_seconds' => 7200, 'actual_seconds' => 5100], $row['estimate']);
        $this->assertSame(['estimate_seconds' => 7200, 'actual_seconds' => 5100], $drawer['estimate']);
        $this->assertSame([[
            'project' => 'RocketFlood CSR',
            'task' => 'Flood Quote Workflow',
            'seconds_today' => 5100,
            'estimate_seconds' => 7200,
            'total_seconds' => 5100,
            'completed' => false,
        ]], $drawer['worked_on']);
    }

    public function test_tasks_without_an_estimate_report_actual_only(): void
    {
        $this->startTimer(['task' => $this->task->public_id]);
        $this->at('09:30:00');

        $this->assertSame(['estimate_seconds' => null, 'actual_seconds' => 1800], $this->row('Muhammad Usman Ghani')['estimate']);
    }

    public function test_today_follows_the_workspace_timezone(): void
    {
        $this->workspace->forceFill(['timezone' => 'Asia/Karachi'])->save();

        $this->travelTo('2026-10-12 17:00:00');
        $this->startTimer();
        $this->travelTo('2026-10-12 18:00:00');
        $this->timer('stop');

        $this->travelTo('2026-10-12 19:30:00');
        $this->startTimer();
        $this->travelTo('2026-10-12 20:00:00');
        $this->timer('stop');

        $this->travelTo('2026-10-12 20:10:00');
        $this->startTimer();
        $this->travelTo('2026-10-12 20:30:00');

        $row = $this->row('Muhammad Usman Ghani');

        $this->assertSame(1800 + 1200, $row['tracked_today_seconds'], '22:00–23:00 Karachi was yesterday; 00:30 onwards is today');
        $this->assertSame('Asia/Karachi', $this->props()['timezone']);
    }

    public function test_totals_add_every_entry_once(): void
    {
        $this->task->forceFill(['estimate_minutes' => 60])->save();
        $this->tracked('06:00:00', '06:30:00', ['task' => $this->task->public_id]);
        $this->tracked('07:00:00', '07:15:00', ['task' => $this->task->public_id]);
        $this->tracked('07:30:00', '08:00:00');
        $this->at('09:00:00');
        $this->startTimer(['task' => $this->task->public_id]);
        $this->at('09:10:00');

        $props = $this->props(['person' => $this->usman()->public_id]);
        $row = collect($props['people'])->firstWhere('name', 'Muhammad Usman Ghani');

        $this->assertSame(1800 + 900 + 1800 + 600, $row['tracked_today_seconds']);
        $this->assertSame($row['tracked_today_seconds'], $props['summary']['tracked_seconds']);
        $this->assertSame($row['tracked_today_seconds'], $props['selected']['today']['tracked_seconds']);
        $this->assertSame(1, $row['tasks_today']);
        $this->assertSame(1800 + 900 + 600, $row['estimate']['actual_seconds']);
        $this->assertEqualsCanonicalizing([3300, 1800], array_column($props['selected']['worked_on'], 'seconds_today'));
    }

    public function test_open_reviews_are_counted_and_filterable(): void
    {
        foreach (['a' => 'open', 'b' => 'open', 'c' => 'resolved'] as $key => $status) {
            TimeReview::query()->forceCreate([
                'workspace_id' => $this->workspace->id, 'person_id' => $this->usman()->id, 'kind' => ReviewKind::Activity, 'severity' => 'review',
                'work_date' => '2026-10-12', 'subject_key' => "test:{$key}", 'summary' => 'Look at this.', 'status' => $status,
            ]);
        }

        $props = $this->props(['status' => 'review']);

        $this->assertSame(1, $props['summary']['needs_review']);
        $this->assertSame(['Muhammad Usman Ghani'], array_column($props['people'], 'name'));
        $this->assertSame(2, $props['people'][0]['open_reviews']);
    }

    public function test_status_filters_and_search_run_on_the_server(): void
    {
        $this->startTimer(['task' => $this->task->public_id]);
        $this->at('09:05:00');

        $this->assertSame(['Muhammad Usman Ghani'], array_column($this->props(['status' => 'working'])['people'], 'name'));
        $this->assertSame([], $this->props(['status' => 'lunch'])['people']);
        $this->assertNotContains('Muhammad Usman Ghani', array_column($this->props(['status' => 'offline'])['people'], 'name'));
        $this->assertCount(5, $this->props(['status' => 'offline'])['people']);
        $this->assertSame(['Faheem'], array_column($this->props(['search' => 'fahe'])['people'], 'name'));
        $this->assertSame(['Muhammad Usman Ghani'], array_column($this->props(['search' => 'Flood Quote'])['people'], 'name'));
        $this->assertSame(['Muhammad Usman Ghani'], array_column($this->props(['search' => 'RocketFlood'])['people'], 'name'));
        $this->assertSame(1, $this->props(['search' => 'fahe'])['summary']['offline'] + $this->props(['search' => 'fahe'])['summary']['working'], 'chip counts follow the search, so they agree with the rows');
        $this->pulse(['status' => 'everyone'])->assertSessionHasErrors('status');
    }

    public function test_the_owner_and_delegated_viewers_can_open_it_and_others_cannot(): void
    {
        $this->pulse()->assertOk()->assertInertia(fn ($page) => $page->component('time/pulse')->where('navigation.teamPulse', true));
        $this->pulse([], $this->delegate(['time.view']))->assertOk();
        $this->pulse([], $this->delegate(['time.approve']))->assertOk();

        $this->pulse([], $this->member)->assertForbidden();
        $this->actingAs($this->member)->get(route('workspace.time.index', $this->workspace))
            ->assertInertia(fn ($page) => $page->where('navigation.teamPulse', false));

        $guest = User::factory()->create();
        $this->workspace->users()->attach($guest->id, ['role' => UserRole::CLIENT->value]);
        $this->pulse([], $guest)->assertForbidden();

        $outsider = User::factory()->create();
        $this->pulse([], $outsider)->assertNotFound();
    }

    public function test_a_person_from_another_workspace_or_a_removed_person_is_not_found(): void
    {
        $this->team['Faheem']->forceFill(['removed_at' => now()])->save();

        $this->pulse(['person' => $this->team['Faheem']->public_id])->assertNotFound();
        $this->assertNotContains('Faheem', array_column($this->props()['people'], 'name'));
        $this->assertSame(5, $this->props()['summary']['offline']);
    }

    public function test_projects_the_viewer_cannot_open_are_never_named_or_searchable(): void
    {
        $secret = Project::factory()->forWorkspace($this->workspace)->create(['name' => 'Secret Launch']);
        $secretTask = Task::factory()->forProject($secret)->create(['title' => 'Stealth pricing', 'estimate_minutes' => 60]);
        $ali = $this->team['Ali Hassan'];

        $this->actingAs($this->owner)->postJson(route('workspace.time.timer.start', $this->workspace), ['operation_key' => $this->key(), 'project' => $secret->public_id, 'task' => $secretTask->public_id])->assertOk();
        $this->at('09:30:00');

        $viewer = $this->delegate(['time.view']);
        $row = $this->row('Ali Hassan', [], $viewer);
        $drawer = $this->drawer($ali, $viewer);

        $this->assertSame('working', $row['status']);
        $this->assertSame('Restricted project', $row['current']['project']);
        $this->assertNull($row['current']['task']);
        $this->assertNull($row['estimate']);
        $this->assertSame(1800, $row['tracked_today_seconds'], 'the time still counts');
        $this->assertSame([], $this->props(['search' => 'Secret'], $viewer)['people']);
        $this->assertSame([], $this->props(['search' => 'Stealth'], $viewer)['people']);
        $this->assertSame('Restricted project', $drawer['timeline'][0]['label']);
        $this->assertSame([['project' => 'Restricted project', 'task' => null, 'seconds_today' => 1800, 'estimate_seconds' => null, 'total_seconds' => null, 'completed' => false]], $drawer['worked_on']);
        $this->assertStringNotContainsString('Secret', json_encode($this->props(['person' => $ali->public_id], $viewer)));

        $this->assertSame('Secret Launch', $this->row('Ali Hassan')['current']['project']);
        $this->assertSame(['Ali Hassan'], array_column($this->props(['search' => 'Stealth'])['people'], 'name'));
    }

    public function test_tasks_completed_today_are_counted(): void
    {
        $this->startTimer(['task' => $this->task->public_id]);
        $this->at('09:30:00');
        $this->task->forceFill(['assigned_to' => $this->member->id, 'completed_at' => now()])->save();
        Task::factory()->forProject($this->project)->create(['assigned_to' => $this->member->id, 'completed_at' => '2026-10-11 16:00:00']);

        $props = $this->props(['person' => $this->usman()->public_id]);

        $this->assertSame(1, $props['summary']['completed_today']);
        $this->assertSame(1, $props['selected']['today']['tasks_completed']);
        $this->assertTrue($props['selected']['worked_on'][0]['completed']);
    }

    public function test_the_page_uses_the_same_number_of_queries_for_a_bigger_team(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->props();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->seedActivity($this->team['Abdul Wahab']);
        $this->props();
        $small = $count();

        foreach (range(1, 12) as $i) {
            $person = (new Person)->forceFill(['workspace_id' => $this->workspace->id, 'name' => "CSR {$i}", 'title' => 'CSR']);
            $person->save();
            $this->seedActivity($person);
        }

        $this->assertSame($small, $count());
        $this->assertSame(13, $this->props()['summary']['working']);
    }

    public function test_timer_changes_are_broadcast_to_the_workspace_time_channel(): void
    {
        Event::fake([TeamTimerChanged::class]);

        $this->startTimer();
        $this->timer('pause');

        Event::assertDispatchedTimes(TeamTimerChanged::class, 2);
        Event::assertDispatched(TeamTimerChanged::class, fn (TeamTimerChanged $event) => $event->workspaceId === $this->workspace->id
            && $event->personPublicId === $this->usman()->public_id
            && $event->broadcastOn()->name === "private-time.{$this->workspace->id}");
    }

    public function test_a_task_estimate_is_saved_and_cleared_through_the_task_form(): void
    {
        $update = fn (mixed $estimate) => $this->actingAs($this->owner)->put(route('workspace.projects.tasks.update', [$this->workspace, $this->project, $this->task]), [
            'title' => $this->task->title,
            'estimate_minutes' => $estimate,
        ]);

        $update(90)->assertSessionHasNoErrors();
        $this->assertSame(90, $this->task->refresh()->estimate_minutes);

        $update(0)->assertSessionHasErrors('estimate_minutes');

        $update(null)->assertSessionHasNoErrors();
        $this->assertNull($this->task->refresh()->estimate_minutes);
    }
}
