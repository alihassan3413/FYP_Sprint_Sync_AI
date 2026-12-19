<?php

declare(strict_types=1);

namespace Tests\Feature\TimeTracking;

use App\Modules\TimeTracking\Actions\SaveWorkScheduleAction;
use App\Modules\TimeTracking\Data\PlanItemStatus;
use App\Modules\TimeTracking\Models\DailyPlan;
use App\Modules\TimeTracking\Models\DailyPlanItem;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Feature\TimeTracking\Concerns\BuildsTimeTeam;
use Tests\TestCase;

final class NightShiftWorkdayTest extends TestCase
{
    use BuildsTimeTeam, RefreshDatabase;

    private const string ZONE = 'Asia/Karachi';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(CarbonImmutable::parse('2026-10-10 09:00', self::ZONE)->utc());
        $this->setUpTimeTeam(self::ZONE);
        app(SaveWorkScheduleAction::class)->handle($this->workspace, $this->usman(), [1, 2, 3, 4, 5, 6, 7], '19:00', '03:00', null, $this->owner);
    }

    private function at(string $local): void
    {
        $this->travelTo(CarbonImmutable::parse($local, self::ZONE)->utc());
    }

    private function myDay(): array
    {
        return $this->actingAs($this->member)->get(route('workspace.time.plan', $this->workspace))->assertOk()->inertiaProps('plan');
    }

    private function timePage(): TestResponse
    {
        return $this->actingAs($this->member)->get(route('workspace.time.index', $this->workspace))->assertOk();
    }

    /**
     * @return array<string, mixed>
     */
    private function pulse(): array
    {
        return $this->actingAs($this->owner)->get(route('workspace.team-pulse.index', ['workspace' => $this->workspace, 'person' => $this->usman()->public_id]))->assertOk()->inertiaProps();
    }

    private function shiftWorkSoFar(): void
    {
        $this->at('2026-10-12 19:00');
        $this->startTimer(['task' => $this->task->public_id]);
        $this->actingAs($this->member)->post(route('workspace.time.plan.items.store', $this->workspace), ['task' => $this->task->public_id]);
        $this->actingAs($this->member)->put(route('workspace.time.plan.blockers', $this->workspace), ['blockers' => 'Carrier sandbox down']);
        $this->at('2026-10-12 23:30');
        $this->timer('stop');
    }

    public function test_after_midnight_pulse_my_day_and_time_agree_on_the_shifts_workday(): void
    {
        $this->shiftWorkSoFar();
        $this->at('2026-10-13 00:30');

        $plan = $this->myDay();
        $this->assertSame('2026-10-12', $plan['date']);
        $this->assertSame(['Flood Quote Workflow'], array_column($plan['items'], 'title'));

        $time = $this->timePage()->inertiaProps();
        $this->assertSame('2026-10-12', $time['workday']['date']);
        $this->assertSame(16200, $time['totals']['today']);

        $pulse = $this->pulse();
        $row = collect($pulse['people'])->firstWhere('name', 'Muhammad Usman Ghani');
        $this->assertSame(16200, $row['tracked_today_seconds']);
        $this->assertSame('2026-10-12', $pulse['selected']['workday']);
        $this->assertSame(16200, $pulse['selected']['today']['tracked_seconds']);
        $this->assertSame('Carrier sandbox down', $pulse['selected']['plan']['blockers']);
        $this->assertSame(['work'], array_column($pulse['selected']['timeline'], 'kind'));
        $this->assertSame(['total' => 1, 'done' => 0, 'in_progress' => 0, 'blocked' => true, 'current_item' => null], $row['plan']);
    }

    public function test_work_after_midnight_joins_the_same_workday_everywhere(): void
    {
        $this->shiftWorkSoFar();
        $this->at('2026-10-13 00:30');
        $this->startTimer(['task' => $this->task->public_id]);
        $this->actingAs($this->member)->post(route('workspace.time.plan.items.store', $this->workspace), ['title' => 'Close the night queue'])->assertSessionHasNoErrors();
        $this->at('2026-10-13 01:00');

        $this->assertSame(['Flood Quote Workflow', 'Close the night queue'], array_column($this->myDay()['items'], 'title'));
        $this->assertSame(1, DailyPlan::query()->count(), 'one plan for the whole shift');

        $pulse = $this->pulse();
        $this->assertSame(16200 + 1800, $pulse['selected']['today']['tracked_seconds']);
        $this->assertSame(['work', 'work'], array_column($pulse['selected']['timeline'], 'kind'));

        $this->timer('stop');
        $this->assertSame(18000, $this->timePage()->inertiaProps('totals.today'));
        $this->assertSame(18000, collect($this->pulse()['people'])->firstWhere('name', 'Muhammad Usman Ghani')['tracked_today_seconds']);
        $this->assertSame('2026-10-12', $this->pulse()['selected']['workday']);
    }

    public function test_after_the_shift_ends_a_new_workday_starts(): void
    {
        $this->shiftWorkSoFar();
        $this->at('2026-10-13 03:30');

        $this->assertSame('2026-10-13', $this->myDay()['date']);
        $this->assertSame([], $this->myDay()['items']);
        $this->assertSame('2026-10-13', $this->timePage()->inertiaProps('workday.date'));
        $this->assertSame(0, collect($this->pulse()['people'])->firstWhere('name', 'Muhammad Usman Ghani')['tracked_today_seconds']);
    }

    public function test_a_day_shift_person_keeps_the_calendar_day(): void
    {
        $this->at('2026-10-13 00:30');

        $plan = $this->actingAs($this->owner)->get(route('workspace.time.plan', $this->workspace))->inertiaProps('plan');
        $this->assertSame('2026-10-13', $plan['date']);

        $ali = $this->team['Ali Hassan'];
        $pulse = $this->actingAs($this->owner)->get(route('workspace.team-pulse.index', ['workspace' => $this->workspace, 'person' => $ali->public_id]))->inertiaProps();
        $this->assertSame('2026-10-13', $pulse['selected']['workday']);
    }

    public function test_plans_dated_by_the_old_calendar_rule_are_merged_into_their_workday(): void
    {
        $this->shiftWorkSoFar();
        $shiftPlan = DailyPlan::query()->sole();
        $shiftItem = DailyPlanItem::query()->sole();

        $this->at('2026-10-13 00:40');
        $old = DailyPlan::query()->forceCreate(['workspace_id' => $this->workspace->id, 'person_id' => $this->usman()->id, 'work_date' => '2026-10-13', 'blockers' => 'VPN flaky']);
        foreach ([['Flood Quote Workflow', $this->task->id, PlanItemStatus::Done], ['Close the night queue', null, PlanItemStatus::Planned]] as $i => [$title, $taskId, $status]) {
            DailyPlanItem::query()->forceCreate([
                'daily_plan_id' => $old->id, 'workspace_id' => $this->workspace->id, 'person_id' => $this->usman()->id, 'task_id' => $taskId,
                'project_id' => $taskId === null ? null : $this->project->id, 'title' => $title, 'status' => $status, 'position' => $i + 1,
                'started_at' => $status === PlanItemStatus::Done ? now() : null, 'completed_at' => $status === PlanItemStatus::Done ? now() : null,
            ]);
        }

        $this->artisan('time:realign-daily-plans')->expectsOutput('Moved 0 and merged 1 daily plan.')->assertSuccessful();
        $this->artisan('time:realign-daily-plans')->expectsOutput('Moved 0 and merged 0 daily plans.')->assertSuccessful();

        $this->assertSame([$shiftPlan->id], DailyPlan::query()->pluck('id')->all());
        $this->assertSame("Carrier sandbox down\nVPN flaky", $shiftPlan->refresh()->blockers);
        $items = DailyPlanItem::query()->where('daily_plan_id', $shiftPlan->id)->orderBy('position')->get();
        $this->assertSame(['Flood Quote Workflow', 'Close the night queue'], $items->pluck('title')->all());
        $this->assertSame($shiftItem->id, $items[0]->id);
        $this->assertSame(PlanItemStatus::Done, $items[0]->status, 'the more advanced status wins');
        $this->assertSame('2026-10-12', $this->myDay()['date']);
    }

    public function test_a_misdated_plan_with_no_plan_on_its_workday_is_moved(): void
    {
        $this->at('2026-10-13 00:40');
        DailyPlan::query()->forceCreate(['workspace_id' => $this->workspace->id, 'person_id' => $this->usman()->id, 'work_date' => '2026-10-13']);

        $this->artisan('time:realign-daily-plans')->expectsOutput('Moved 1 and merged 0 daily plan.')->assertSuccessful();

        $this->assertSame('2026-10-12', DailyPlan::query()->sole()->work_date->toDateString());
    }
}
