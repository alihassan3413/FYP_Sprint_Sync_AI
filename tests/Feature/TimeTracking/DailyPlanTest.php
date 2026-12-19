<?php

declare(strict_types=1);

namespace Tests\Feature\TimeTracking;

use App\Models\User;
use App\Modules\Projects\Models\Project;
use App\Modules\Tasks\Models\Task;
use App\Modules\TimeTracking\Data\PlanItemStatus;
use App\Modules\TimeTracking\Events\TeamTimerChanged;
use App\Modules\TimeTracking\Models\DailyPlan;
use App\Modules\TimeTracking\Models\DailyPlanItem;
use App\Modules\Workspace\Models\WorkspaceRole;
use App\ProjectRole;
use App\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Feature\TimeTracking\Concerns\BuildsTimeTeam;
use Tests\TestCase;

final class DailyPlanTest extends TestCase
{
    use BuildsTimeTeam, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-12 09:00:00');
        $this->setUpTimeTeam();
    }

    /**
     * @return array<string, mixed>
     */
    private function page(?User $as = null): array
    {
        return $this->actingAs($as ?? $this->member)->get(route('workspace.time.plan', $this->workspace))->assertOk()->inertiaProps();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function add(array $data, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->member)->post(route('workspace.time.plan.items.store', $this->workspace), $data);
    }

    private function act(string $action, DailyPlanItem $item, ?User $as = null): TestResponse
    {
        $route = route("workspace.time.plan.items.{$action}", [$this->workspace, $item->public_id]);

        return $action === 'destroy'
            ? $this->actingAs($as ?? $this->member)->deleteJson($route)
            : $this->actingAs($as ?? $this->member)->postJson($route);
    }

    private function item(string $title): DailyPlanItem
    {
        return DailyPlanItem::query()->where('title', $title)->latest('id')->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    private function pulse(array $query = [], ?User $as = null): array
    {
        return $this->actingAs($as ?? $this->owner)->get(route('workspace.team-pulse.index', ['workspace' => $this->workspace, ...$query]))->assertOk()->inertiaProps();
    }

    public function test_opening_the_page_does_not_create_a_plan(): void
    {
        $props = $this->page();

        $this->assertSame([], $props['plan']['items']);
        $this->assertSame('2026-10-12', $props['plan']['date']);
        $this->assertSame(0, DailyPlan::query()->count());
    }

    public function test_a_member_adds_an_assigned_task_and_a_custom_item(): void
    {
        $this->task->forceFill(['assigned_to' => $this->member->id])->save();

        $options = $this->page()['taskOptions'];
        $this->assertSame(['value' => $this->task->public_id, 'label' => 'Flood Quote Workflow', 'meta' => 'RocketFlood CSR', 'group' => 'Assigned to you'], $options[0]);

        $this->add(['task' => $this->task->public_id])->assertSessionHasNoErrors();
        $this->add(['title' => 'Call the carrier about rate limits'])->assertSessionHasNoErrors();

        $items = $this->page()['plan']['items'];
        $this->assertSame(['Flood Quote Workflow', 'Call the carrier about rate limits'], array_column($items, 'title'));
        $this->assertSame([true, false], array_column($items, 'is_task'));
        $this->assertSame(['RocketFlood CSR', null], array_column($items, 'project'));
        $this->assertSame(['planned', 'planned'], array_column($items, 'status'));
        $this->assertNotContains($this->task->public_id, array_column($this->page()['taskOptions'], 'value'), 'planned tasks leave the picker');
    }

    public function test_the_same_task_is_only_added_once(): void
    {
        $this->add(['task' => $this->task->public_id]);
        $this->add(['task' => $this->task->public_id]);

        $this->assertSame(1, DailyPlanItem::query()->count());
    }

    public function test_items_need_a_task_or_a_title(): void
    {
        $this->add([])->assertSessionHasErrors(['task', 'title']);
        $this->add(['title' => 'x'])->assertSessionHasErrors('title');
    }

    public function test_a_task_in_a_project_the_member_cannot_open_is_refused(): void
    {
        $secret = Project::factory()->forWorkspace($this->workspace)->create();
        $task = Task::factory()->forProject($secret)->create();

        $this->actingAs($this->member)->postJson(route('workspace.time.plan.items.store', $this->workspace), ['task' => $task->public_id])->assertUnprocessable();
        $this->assertSame(0, DailyPlanItem::query()->count());
        $this->assertNotContains($task->public_id, array_column($this->page()['taskOptions'], 'value'));
    }

    public function test_start_and_complete_record_server_times(): void
    {
        $this->add(['title' => 'Write the carrier mapping']);
        $item = $this->item('Write the carrier mapping');

        $this->travelTo('2026-10-12 09:15:00');
        $this->act('start', $item)->assertRedirect();
        $this->travelTo('2026-10-12 11:40:00');
        $this->act('complete', $item)->assertRedirect();

        $item->refresh();
        $this->assertSame(PlanItemStatus::Done, $item->status);
        $this->assertSame('2026-10-12 09:15:00', $item->started_at->toDateTimeString());
        $this->assertSame('2026-10-12 11:40:00', $item->completed_at->toDateTimeString());

        $this->travelTo('2026-10-12 12:00:00');
        $this->act('complete', $item);
        $this->act('start', $item)->assertConflict();
        $this->assertSame('2026-10-12 11:40:00', $item->refresh()->completed_at->toDateTimeString(), 'repeating complete changes nothing');
    }

    public function test_completing_an_unstarted_item_marks_both_times_and_reopen_keeps_the_start(): void
    {
        $this->add(['title' => 'Quick fix']);
        $item = $this->item('Quick fix');

        $this->act('complete', $item);
        $this->assertSame('2026-10-12 09:00:00', $item->refresh()->started_at->toDateTimeString());

        $this->travelTo('2026-10-12 10:00:00');
        $this->act('reopen', $item);
        $item->refresh();
        $this->assertSame(PlanItemStatus::InProgress, $item->status);
        $this->assertNull($item->completed_at);
        $this->assertSame('2026-10-12 09:00:00', $item->started_at->toDateTimeString());
    }

    public function test_only_planned_items_can_be_removed(): void
    {
        $this->add(['title' => 'Maybe later']);
        $this->add(['title' => 'Started already']);
        $this->act('start', $this->item('Started already'));

        $this->act('destroy', $this->item('Maybe later'))->assertRedirect();
        $this->act('destroy', $this->item('Started already'))->assertUnprocessable();

        $this->assertSame(['Started already'], DailyPlanItem::query()->pluck('title')->all());
    }

    public function test_past_days_are_read_only_and_unfinished_items_carry_over(): void
    {
        $this->add(['task' => $this->task->public_id]);
        $this->add(['title' => 'Finished yesterday']);
        $this->add(['title' => 'Still open']);
        $this->act('complete', $this->item('Finished yesterday'));
        $this->act('start', $this->item('Still open'));

        $this->travelTo('2026-10-13 09:00:00');
        $this->act('complete', $this->item('Still open'))->assertUnprocessable();

        $props = $this->page();
        $this->assertSame(2, $props['carryOver']);
        $this->assertSame('2026-10-12', $props['history'][0]['date']);

        $this->actingAs($this->member)->post(route('workspace.time.plan.carry-over', $this->workspace))->assertSessionHas('success', 'Carried over 2 unfinished items.');
        $this->actingAs($this->member)->post(route('workspace.time.plan.carry-over', $this->workspace))->assertSessionHas('success', 'Nothing left to carry over.');

        $today = $this->page()['plan']['items'];
        $this->assertSame(['Flood Quote Workflow', 'Still open'], array_column($today, 'title'));
        $this->assertSame(['planned', 'planned'], array_column($today, 'status'));
        $this->assertSame(PlanItemStatus::InProgress, DailyPlanItem::query()->where('title', 'Still open')->oldest('id')->firstOrFail()->status, "yesterday's record is unchanged");
    }

    public function test_the_workday_follows_the_workspace_timezone(): void
    {
        $this->workspace->forceFill(['timezone' => 'Asia/Karachi'])->save();
        $this->travelTo('2026-10-12 20:30:00');

        $this->add(['title' => 'After midnight in Karachi']);

        $this->assertSame('2026-10-13', DailyPlan::query()->sole()->work_date->toDateString());
    }

    public function test_people_only_change_their_own_items(): void
    {
        $this->add(['title' => 'Mine']);
        $other = User::factory()->create();
        $this->workspace->users()->attach($other->id, ['role' => UserRole::MEMBER->value]);
        $this->team['Faheem']->forceFill(['user_id' => $other->id])->save();

        $this->act('complete', $this->item('Mine'), $other)->assertNotFound();
        $this->act('complete', $this->item('Mine'), $this->owner)->assertNotFound();
    }

    public function test_client_guests_and_people_without_a_profile_cannot_plan(): void
    {
        $guest = User::factory()->create();
        $this->workspace->users()->attach($guest->id, ['role' => UserRole::CLIENT->value]);
        $this->actingAs($guest)->get(route('workspace.time.plan', $this->workspace))->assertForbidden();

        $noProfile = User::factory()->create();
        $this->workspace->users()->attach($noProfile->id, ['role' => UserRole::MEMBER->value]);
        $this->actingAs($noProfile)->get(route('workspace.time.plan', $this->workspace))->assertForbidden();
    }

    public function test_a_day_holds_at_most_thirty_items(): void
    {
        foreach (range(1, 30) as $i) {
            $this->add(['title' => "Item {$i}"]);
        }

        $this->actingAs($this->member)->postJson(route('workspace.time.plan.items.store', $this->workspace), ['title' => 'One too many'])->assertUnprocessable();
        $this->assertSame(30, DailyPlanItem::query()->count());
    }

    public function test_team_pulse_shows_plans_blockers_and_times(): void
    {
        $this->add(['task' => $this->task->public_id]);
        $this->add(['title' => 'Review the quote copy']);
        $this->travelTo('2026-10-12 09:10:00');
        $this->act('start', $this->item('Flood Quote Workflow'));
        $this->startTimer(['task' => $this->task->public_id]);
        $this->travelTo('2026-10-12 10:00:00');
        $this->act('complete', $this->item('Review the quote copy'));
        $this->actingAs($this->member)->put(route('workspace.time.plan.blockers', $this->workspace), ['blockers' => 'Waiting on carrier API keys'])->assertSessionHasNoErrors();

        $props = $this->pulse(['person' => $this->usman()->public_id]);
        $row = collect($props['people'])->firstWhere('name', 'Muhammad Usman Ghani');

        $this->assertSame(['total' => 2, 'done' => 1, 'in_progress' => 1, 'blocked' => true, 'current_item' => [
            'title' => 'Flood Quote Workflow', 'project' => 'RocketFlood CSR', 'is_task' => true,
            'started_at' => CarbonImmutable::parse('2026-10-12 09:10:00')->toIso8601String(), 'estimate_seconds' => null,
        ]], $row['plan']);
        $this->assertNull($row['plan_item'], 'the timer has a task, so the plan item is not shown as current work');
        $this->assertSame(1, $props['summary']['checked_in']);
        $this->assertSame(1, $props['summary']['blocked']);
        $this->assertSame('Waiting on carrier API keys', $props['selected']['plan']['blockers']);

        $items = $props['selected']['plan']['items'];
        $this->assertSame('Flood Quote Workflow', $items[0]['title']);
        $this->assertSame('in_progress', $items[0]['status']);
        $this->assertSame(CarbonImmutable::parse('2026-10-12 09:10:00')->toIso8601String(), $items[0]['started_at']);
        $this->assertSame(3000, $items[0]['tracked_seconds'], 'task items show the time tracked on that task today');
        $this->assertSame('done', $items[1]['status']);
        $this->assertSame(CarbonImmutable::parse('2026-10-12 10:00:00')->toIso8601String(), $items[1]['completed_at']);
        $this->assertNull($items[1]['tracked_seconds']);

        $this->assertSame(['Muhammad Usman Ghani'], array_column($this->pulse(['status' => 'blocked'])['people'], 'name'));
        $this->assertSame(['Muhammad Usman Ghani'], array_column($this->pulse(['search' => 'quote copy'])['people'], 'name'));
        $this->assertNull(collect($this->pulse()['people'])->firstWhere('name', 'Faheem')['plan']);
    }

    public function test_team_pulse_hides_plan_tasks_from_restricted_projects(): void
    {
        $secret = Project::factory()->forWorkspace($this->workspace)->create(['name' => 'Secret Launch']);
        $secret->members()->attach($this->member->id, ['role' => ProjectRole::MEMBER->value]);
        $task = Task::factory()->forProject($secret)->create(['title' => 'Stealth pricing']);
        $this->add(['task' => $task->public_id]);
        $this->add(['title' => 'Custom note']);

        $role = WorkspaceRole::factory()->create(['workspace_id' => $this->workspace->id, 'permissions' => ['time.view' => true]]);
        $viewer = User::factory()->create();
        $this->workspace->users()->attach($viewer->id, ['role' => UserRole::MEMBER->value, 'workspace_role_id' => $role->id]);

        $props = $this->pulse(['person' => $this->usman()->public_id], $viewer);
        $items = $props['selected']['plan']['items'];

        $this->assertSame([null, 'Custom note'], array_column($items, 'title'));
        $this->assertSame('Restricted project', $items[0]['project']);
        $this->assertStringNotContainsString('Stealth', json_encode($props));
        $this->assertSame([], $this->pulse(['search' => 'Stealth'], $viewer)['people']);
    }

    public function test_plan_changes_refresh_team_pulse(): void
    {
        Event::fake([TeamTimerChanged::class]);

        $this->add(['title' => 'Something']);
        $this->act('start', $this->item('Something'));

        Event::assertDispatchedTimes(TeamTimerChanged::class, 2);
    }
}
