<?php

declare(strict_types=1);

namespace Tests\Feature\TimeTracking;

use App\Modules\TimeTracking\Actions\ResolveTimeReviewAction;
use App\Modules\TimeTracking\Actions\SaveWorkScheduleAction;
use App\Modules\TimeTracking\Contracts\TimeTotals;
use App\Modules\TimeTracking\Data\ReviewKind;
use App\Modules\TimeTracking\Data\TimeEntrySource;
use App\Modules\TimeTracking\Data\TimeQuery;
use App\Modules\TimeTracking\Data\TimerState;
use App\Modules\TimeTracking\Data\TimerStopReason;
use App\Modules\TimeTracking\Models\TimeEntry;
use App\Modules\TimeTracking\Models\TimeIdlePeriod;
use App\Modules\TimeTracking\Models\TimeReview;
use App\Modules\TimeTracking\Models\TimeSession;
use App\Notifications\TimerStillRunningNotification;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\TimeTracking\Concerns\BuildsTimeTeam;
use Tests\Feature\TimeTracking\Concerns\ConfiguresTimePolicy;
use Tests\TestCase;

final class TimerSafeguardsTest extends TestCase
{
    use BuildsTimeTeam, ConfiguresTimePolicy, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-12 09:00:00');
        $this->setUpTimeTeam();
    }

    private function at(string $time): void
    {
        $this->travelTo($time);
    }

    private function sweep(): void
    {
        $this->artisan('time:stop-abandoned-timers')->assertSuccessful();
    }

    private function timerRun(): TimeSession
    {
        return TimeSession::query()->where('person_id', $this->usman()->id)->latest('id')->firstOrFail();
    }

    private function heartbeat(): void
    {
        $this->actingAs($this->member)->post(route('workspace.time.timer.heartbeat', $this->workspace))->assertNoContent();
    }

    public function test_without_a_schedule_a_timer_stops_at_the_limit_and_records_only_the_limit(): void
    {
        $this->policy(['max_timer_seconds' => 8 * 3600]);
        $this->startTimer()->assertOk();

        $this->at('2026-10-14 10:00:00');
        $this->heartbeat();
        $this->sweep();

        $session = $this->timerRun();
        $this->assertSame(TimerState::Stopped, $session->state);
        $this->assertSame(TimerStopReason::MaxDuration, $session->stop_reason);
        $this->assertSame('2026-10-12 17:00:00', $session->stopped_at->toDateTimeString());
        $this->assertSame(8 * 3600, TimeEntry::query()->sole()->duration_seconds);

        $review = TimeReview::query()->sole();
        $this->assertSame(ReviewKind::AutoStopped, $review->kind);
        $this->assertSame(CarbonImmutable::parse('2026-10-12 09:00:00')->toIso8601String(), $review->details['started_at']);
        $this->assertSame(8 * 3600, $review->details['recorded_seconds']);

        $this->sweep();
        $this->assertSame(1, TimeEntry::query()->count(), 'a second run changes nothing');
        $this->assertSame(1, TimeReview::query()->count());
    }

    public function test_with_a_schedule_the_shift_end_wins_when_it_comes_first(): void
    {
        $this->policy(['auto_stop_after_shift_seconds' => 3600, 'max_timer_seconds' => 16 * 3600]);
        app(SaveWorkScheduleAction::class)->handle($this->workspace, $this->usman(), [1, 2, 3, 4, 5], '09:00', '17:00', null, $this->owner);
        $this->startTimer()->assertOk();

        $this->at('2026-10-12 18:30:00');
        $this->heartbeat();
        $this->sweep();

        $session = $this->timerRun();
        $this->assertSame(TimerStopReason::ShiftEnded, $session->stop_reason);
        $this->assertSame('2026-10-12 18:00:00', $session->stopped_at->toDateTimeString());
        $this->assertSame(9 * 3600, TimeEntry::query()->sole()->duration_seconds);
    }

    public function test_an_unprotected_workspace_gets_the_default_sixteen_hour_ceiling(): void
    {
        $this->startTimer()->assertOk();
        $this->at('2026-11-10 09:00:00');
        $this->sweep();

        $this->assertSame('2026-10-13 01:00:00', $this->timerRun()->stopped_at->toDateTimeString());
        $this->assertSame(16 * 3600, TimeEntry::query()->sole()->duration_seconds);
    }

    public function test_stopping_a_hundred_hour_timer_records_the_limit_and_sends_the_rest_to_review(): void
    {
        $this->startTimer()->assertOk();
        $this->timerRun()->forceFill(['started_at' => now()->subHours(100), 'segment_started_at' => now()->subHours(100), 'state_changed_at' => now()->subHours(100)])->save();

        $this->timer('stop')->assertOk();

        $entry = TimeEntry::query()->sole();
        $this->assertSame(16 * 3600, $entry->duration_seconds);
        $review = TimeReview::query()->sole();
        $this->assertSame(ReviewKind::Overlong, $review->kind);
        $this->assertSame((100 - 16) * 3600, $review->seconds);
        $this->assertSame(100 * 3600, $review->details['tracked_seconds']);
        $this->assertSame($entry->public_id, $review->details['entry']);

        app(ResolveTimeReviewAction::class)->handle($review, 'counted', 'Really worked', $this->owner);
        $adjustment = TimeEntry::query()->where('source', TimeEntrySource::Adjustment->value)->sole();
        $this->assertSame((100 - 16) * 3600, $adjustment->duration_seconds);
        $this->assertSame($entry->id, $adjustment->adjusts_entry_id);
    }

    public function test_manual_time_longer_than_the_limit_is_refused(): void
    {
        $this->policy(['max_timer_seconds' => 10 * 3600]);

        $this->actingAs($this->member)->postJson(route('workspace.time.entries.store', $this->workspace), [
            'project' => $this->project->public_id, 'date' => '2026-10-11', 'hours' => '11', 'idempotency_key' => $this->key(),
        ])->assertUnprocessable()->assertJsonPath('error.message', fn (string $message) => str_contains($message, 'at most 10 hours'));

        $this->assertSame(0, TimeEntry::query()->count());
    }

    public function test_a_silent_timer_is_warned_then_paused_from_the_last_activity(): void
    {
        Notification::fake();
        $this->policy(['silent_timer_seconds' => 3600]);
        $this->startTimer(['task' => $this->task->public_id])->assertOk();

        $this->at('2026-10-12 09:30:00');
        $this->heartbeat();

        $this->at('2026-10-12 10:20:00');
        $this->sweep();
        Notification::assertNothingSent();

        $this->at('2026-10-12 10:31:00');
        $this->sweep();
        $this->sweep();
        Notification::assertSentToTimes($this->member, TimerStillRunningNotification::class, 1);
        $this->assertSame('silent', $this->actingAs($this->member)->getJson(route('workspace.time.timer.current', $this->workspace))->json('timer.attention'));

        $this->at('2026-10-12 10:45:00');
        $this->sweep();
        $this->assertSame(TimerState::Running, $this->timerRun()->state, 'paused 15 minutes after the warning, not before');

        $this->at('2026-10-12 10:47:00');
        $this->sweep();
        $session = $this->timerRun();
        $this->assertSame(TimerState::Paused, $session->state);
        $this->assertSame('idle', $session->pause_reason);
        $this->assertSame(1800, $session->accumulated_seconds, 'work counts only until the last sign of activity');
        $this->assertSame('2026-10-12 09:30:00', TimeIdlePeriod::query()->sole()->started_at->toDateTimeString());
    }

    public function test_activity_signals_reset_the_silence_clock(): void
    {
        Notification::fake();
        $this->policy(['silent_timer_seconds' => 3600]);
        $this->startTimer()->assertOk();

        foreach (['09:50', '10:40', '11:30'] as $time) {
            $this->at("2026-10-12 {$time}:00");
            $this->heartbeat();
            $this->sweep();
        }

        $this->actingAs($this->member)->postJson(route('workspace.time.timer.pause', $this->workspace), ['operation_key' => $this->key()])->assertOk();
        $this->actingAs($this->member)->postJson(route('workspace.time.timer.resume', $this->workspace), ['operation_key' => $this->key()])->assertOk();

        $this->assertSame(TimerState::Running, $this->timerRun()->state);
        Notification::assertNothingSent();
    }

    public function test_the_person_sees_a_long_running_flag(): void
    {
        $this->startTimer()->assertOk();
        $this->at('2026-10-12 19:30:00');
        $this->heartbeat();

        $this->assertSame('long_running', $this->actingAs($this->member)->getJson(route('workspace.time.timer.current', $this->workspace))->json('timer.attention'));
    }

    public function test_totals_cap_an_uncorrected_over_long_entry_without_double_counting_a_correction(): void
    {
        $long = TimeEntry::query()->forceCreate([
            'workspace_id' => $this->workspace->id, 'person_id' => $this->usman()->id, 'project_id' => $this->project->id, 'project_name' => $this->project->name,
            'source' => TimeEntrySource::Tracked, 'started_at' => now()->subDays(30), 'ended_at' => now(), 'duration_seconds' => 700 * 3600,
            'period_start' => '2026-10-12', 'period_end' => '2026-10-12', 'timezone' => 'UTC', 'billable' => true,
        ]);
        $query = new TimeQuery($this->workspace->id, personId: $this->usman()->id, from: CarbonImmutable::parse('2026-10-12'), to: CarbonImmutable::parse('2026-10-12'));

        $this->assertSame(16 * 3600, app(TimeTotals::class)->seconds($query));

        TimeEntry::query()->forceCreate([
            'workspace_id' => $this->workspace->id, 'person_id' => $this->usman()->id, 'project_id' => $this->project->id, 'project_name' => $this->project->name,
            'source' => TimeEntrySource::Adjustment, 'adjusts_entry_id' => $long->id, 'duration_seconds' => -(700 - 16) * 3600,
            'period_start' => '2026-10-12', 'period_end' => '2026-10-12', 'timezone' => 'UTC', 'billable' => true,
        ]);

        $this->assertSame(16 * 3600, app(TimeTotals::class)->seconds($query));
    }
}
