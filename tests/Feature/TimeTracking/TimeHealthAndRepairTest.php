<?php

declare(strict_types=1);

namespace Tests\Feature\TimeTracking;

use App\Models\User;
use App\Modules\Audit\Data\AuditAction;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\People\Models\Person;
use App\Modules\Projects\Models\Project;
use App\Modules\TimeTracking\Data\ReviewKind;
use App\Modules\TimeTracking\Data\TimeEntrySource;
use App\Modules\TimeTracking\Data\TimerState;
use App\Modules\TimeTracking\Models\TimeEntry;
use App\Modules\TimeTracking\Models\TimeReview;
use App\Modules\TimeTracking\Models\TimeSession;
use App\Modules\Workspace\Models\Workspace;
use App\Notifications\TimeReviewBacklogNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\TimeTracking\Concerns\BuildsTimeTeam;
use Tests\TestCase;

final class TimeHealthAndRepairTest extends TestCase
{
    use BuildsTimeTeam, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-15 09:00:00');
        $this->setUpTimeTeam();
    }

    private function staleSession(Person $person, string $startedAt, TimerState $state = TimerState::Running, ?Workspace $workspace = null, ?Project $project = null): TimeSession
    {
        $workspace ??= $this->workspace;
        $project ??= $this->project;

        return TimeSession::query()->forceCreate([
            'workspace_id' => $workspace->id, 'person_id' => $person->id, 'project_id' => $project->id, 'project_name' => $project->name,
            'state' => $state, 'active_person_id' => $person->id, 'started_at' => $startedAt, 'state_changed_at' => $state === TimerState::Running ? $startedAt : '2026-11-17 12:00:00',
            'segment_started_at' => $state === TimerState::Running ? $startedAt : null, 'accumulated_seconds' => $state === TimerState::Running ? 0 : 3 * 3600,
            'longest_segment_seconds' => 0, 'timezone' => 'UTC', 'billable' => true,
        ]);
    }

    private function longEntry(Person $person, int $hours): TimeEntry
    {
        return TimeEntry::query()->forceCreate([
            'workspace_id' => $this->workspace->id, 'person_id' => $person->id, 'project_id' => $this->project->id, 'project_name' => $this->project->name,
            'source' => TimeEntrySource::Tracked, 'started_at' => now()->subHours($hours), 'ended_at' => now(), 'duration_seconds' => $hours * 3600,
            'period_start' => '2026-12-10', 'period_end' => '2026-12-10', 'timezone' => 'UTC', 'billable' => true,
        ]);
    }

    public function test_the_health_check_flags_stale_timers_and_long_entries_once_and_resolves_them_when_fixed(): void
    {
        $session = $this->staleSession($this->usman(), '2026-11-10 09:00:00');
        $entry = $this->longEntry($this->team['Faheem'], 300);

        $this->artisan('time:health-check')->assertSuccessful();
        $this->artisan('time:health-check')->assertSuccessful();

        $this->assertSame(1, TimeReview::query()->where('kind', ReviewKind::StaleTimer->value)->where('subject_key', "stale_timer:{$session->id}")->count());
        $this->assertSame(1, TimeReview::query()->where('kind', ReviewKind::OverlongEntry->value)->where('subject_key', "overlong_entry:{$entry->id}")->count());

        $this->artisan('time:repair-stale-timers', ['workspace' => $this->workspace->slug, '--apply' => true])->assertSuccessful();
        $this->artisan('time:health-check')->assertSuccessful();

        $this->assertSame(0, TimeReview::query()->open()->whereIn('kind', [ReviewKind::StaleTimer->value, ReviewKind::OverlongEntry->value])->count());
        $this->assertSame(2, TimeReview::query()->where('decided_by_rule', 'health_check_fixed')->count());
    }

    public function test_a_review_backlog_alerts_the_owner_once_a_day(): void
    {
        Notification::fake();

        foreach (range(1, 50) as $i) {
            TimeReview::query()->forceCreate(['workspace_id' => $this->workspace->id, 'person_id' => $this->usman()->id, 'kind' => ReviewKind::LunchExcess, 'severity' => 'info',
                'work_date' => '2026-12-10', 'subject_key' => "seed:{$i}", 'seconds' => 300, 'summary' => 'Lunch ran over.']);
        }

        $this->artisan('time:health-check')->assertSuccessful();
        $this->artisan('time:health-check')->assertSuccessful();

        Notification::assertSentToTimes($this->owner, TimeReviewBacklogNotification::class, 1);
        Notification::assertNotSentTo($this->member, TimeReviewBacklogNotification::class);
    }

    public function test_the_repair_dry_run_reports_and_changes_nothing(): void
    {
        $this->staleSession($this->usman(), '2026-11-10 09:00:00');
        $this->staleSession($this->team['Faheem'], '2026-11-10 09:00:00', TimerState::Paused);
        $this->longEntry($this->team['Abdul Wahab'], 838);

        $this->artisan('time:repair-stale-timers', ['workspace' => $this->workspace->slug])
            ->expectsOutputToContain('Muhammad Usman Ghani')
            ->expectsOutputToContain('Abdul Wahab')
            ->expectsOutputToContain('Dry run: nothing was changed.')
            ->assertSuccessful();

        $this->assertSame(2, TimeSession::query()->whereNotNull('active_person_id')->count());
        $this->assertSame(1, TimeEntry::query()->count());
    }

    public function test_apply_stops_stale_timers_at_the_limit_corrects_long_entries_and_a_second_run_is_a_no_op(): void
    {
        $running = $this->staleSession($this->usman(), '2026-11-10 09:00:00');
        $paused = $this->staleSession($this->team['Faheem'], '2026-11-17 09:00:00', TimerState::Paused);
        $long = $this->longEntry($this->team['Abdul Wahab'], 838);

        $this->artisan('time:repair-stale-timers', ['workspace' => $this->workspace->slug, '--apply' => true])->assertSuccessful();

        $running->refresh();
        $this->assertSame(TimerState::Stopped, $running->state);
        $this->assertSame('2026-11-11 01:00:00', $running->stopped_at->toDateTimeString());
        $this->assertSame(16 * 3600, TimeEntry::query()->where('time_session_id', $running->id)->sole()->duration_seconds);
        $this->assertSame('2026-11-18 01:00:00', $paused->refresh()->stopped_at->toDateTimeString(), 'a paused timer stops at its limit and adds nothing while paused');
        $this->assertSame(3 * 3600, TimeEntry::query()->where('time_session_id', $paused->id)->sole()->duration_seconds);

        $this->assertSame(838 * 3600, $long->refresh()->duration_seconds, 'the original is never edited');
        $this->assertNull($long->voided_at);
        $adjustment = TimeEntry::query()->where('adjusts_entry_id', $long->id)->sole();
        $this->assertSame(-(838 - 16) * 3600, $adjustment->duration_seconds);
        $this->assertTrue(AuditLog::query()->where('action', AuditAction::TIME_ADJUSTMENT_ADDED->value)->exists());
        $this->assertSame(2, AuditLog::query()->where('action', AuditAction::TIME_TIMER_AUTO_STOPPED->value)->count());

        $entries = TimeEntry::query()->count();
        $this->artisan('time:repair-stale-timers', ['workspace' => $this->workspace->slug, '--apply' => true])->expectsOutputToContain('Nothing to repair.')->assertSuccessful();
        $this->assertSame($entries, TimeEntry::query()->count());
    }

    public function test_the_repair_needs_a_workspace_and_stays_inside_it(): void
    {
        $this->artisan('time:repair-stale-timers')->expectsOutputToContain('Name a workspace slug, or pass --all.')->assertFailed();

        $otherOwner = User::factory()->create();
        $other = Workspace::factory()->ownedBy($otherOwner)->create();
        $otherProject = Project::factory()->forWorkspace($other)->create();
        $outsider = (new Person)->forceFill(['workspace_id' => $other->id, 'name' => 'Outsider']);
        $outsider->save();
        $foreign = $this->staleSession($outsider, '2026-11-10 09:00:00', TimerState::Running, $other, $otherProject);
        $this->staleSession($this->usman(), '2026-11-10 09:00:00');

        $this->artisan('time:repair-stale-timers', ['workspace' => $this->workspace->slug, '--apply' => true])->assertSuccessful();

        $this->assertSame(TimerState::Running, $foreign->refresh()->state, 'another workspace is untouched');
    }

    public function test_production_refuses_a_non_interactive_apply(): void
    {
        $this->staleSession($this->usman(), '2026-11-10 09:00:00');
        $this->app->detectEnvironment(fn () => 'production');

        $this->artisan('time:repair-stale-timers', ['workspace' => $this->workspace->slug, '--apply' => true, '--no-interaction' => true])->assertFailed();

        $this->assertSame(1, TimeSession::query()->whereNotNull('active_person_id')->count());
    }

    public function test_production_applies_after_the_slug_is_typed(): void
    {
        $this->staleSession($this->usman(), '2026-11-10 09:00:00');
        $this->app->detectEnvironment(fn () => 'production');

        $this->artisan('time:repair-stale-timers', ['workspace' => $this->workspace->slug, '--apply' => true])
            ->expectsQuestion("This changes production time data. Type \"{$this->workspace->slug}\" to continue", $this->workspace->slug)
            ->assertSuccessful();

        $this->assertSame(0, TimeSession::query()->whereNotNull('active_person_id')->count());
    }
}
