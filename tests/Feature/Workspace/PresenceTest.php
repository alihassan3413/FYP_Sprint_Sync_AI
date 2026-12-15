<?php

declare(strict_types=1);

namespace Tests\Feature\Workspace;

use App\Models\User;
use App\Modules\Desktop\Support\DesktopTokens;
use App\Modules\TimeTracking\Data\TimerState;
use App\Modules\TimeTracking\Models\TimeSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\TimeTracking\Concerns\BuildsTimeTeam;
use Tests\TestCase;

final class PresenceTest extends TestCase
{
    use BuildsTimeTeam, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-12 09:00:00');
        $this->setUpTimeTeam();
    }

    private function seen(User $user, string $at): void
    {
        DB::table('users')->where('id', $user->id)->update(['last_seen_at' => $at]);
    }

    /**
     * @return array<string, mixed>
     */
    private function memberRow(User $user): array
    {
        return collect($this->actingAs($this->owner)->get(route('dashboard', $this->workspace))->assertOk()->inertiaProps('members'))->firstWhere('id', $user->id);
    }

    public function test_someone_seen_a_minute_ago_is_online_and_ten_minutes_ago_is_not(): void
    {
        $this->seen($this->member, '2026-10-12 08:59:00');
        $row = $this->memberRow($this->member);
        $this->assertTrue($row['online']);
        $this->assertSame(Carbon::parse('2026-10-12 08:59:00')->toIso8601String(), $row['last_active_at']);
        $this->assertSame('active', $row['status'], 'status still means has access');

        $this->seen($this->member, '2026-10-12 08:50:00');
        $this->assertFalse($this->memberRow($this->member)['online']);

        $this->seen($this->member, '2026-10-12 08:55:00');
        $this->assertTrue($this->memberRow($this->member)['online'], 'exactly five minutes still counts');
    }

    public function test_someone_never_seen_is_offline(): void
    {
        $row = $this->memberRow($this->member);

        $this->assertFalse($row['online']);
        $this->assertNull($row['last_active_at']);
    }

    public function test_the_viewer_is_online_because_their_own_request_counts(): void
    {
        $this->assertTrue($this->memberRow($this->owner)['online']);
    }

    public function test_web_requests_record_last_seen_at_most_once_a_minute(): void
    {
        $writes = 0;
        DB::listen(function ($query) use (&$writes) {
            if (str_contains($query->sql, 'update') && str_contains($query->sql, 'last_seen_at')) {
                $writes++;
            }
        });

        $this->actingAs($this->member)->get(route('workspace.time.index', $this->workspace))->assertOk();
        $this->assertSame('2026-10-12 09:00:00', $this->member->fresh()->last_seen_at->toDateTimeString());

        $this->travelTo('2026-10-12 09:00:30');
        $this->actingAs($this->member->fresh())->get(route('workspace.time.index', $this->workspace))->assertOk();
        $this->assertSame('2026-10-12 09:00:00', $this->member->fresh()->last_seen_at->toDateTimeString());

        $this->travelTo('2026-10-12 09:01:30');
        $this->actingAs($this->member->fresh())->get(route('workspace.time.index', $this->workspace))->assertOk();
        $this->assertSame('2026-10-12 09:01:30', $this->member->fresh()->last_seen_at->toDateTimeString());

        $this->assertSame(2, $writes);
    }

    public function test_desktop_requests_count_as_being_seen(): void
    {
        [, $token] = app(DesktopTokens::class)->issue($this->member, 'Mac', 'macos');

        $this->withToken($token)->getJson(route('desktop.me'))->assertOk();

        $this->assertSame('2026-10-12 09:00:00', $this->member->fresh()->last_seen_at->toDateTimeString());
    }

    public function test_team_pulse_status_ignores_presence(): void
    {
        $this->seen($this->member, '2026-10-12 08:59:30');
        $this->seen($this->owner, '2026-10-01 08:00:00');
        TimeSession::query()->forceCreate([
            'workspace_id' => $this->workspace->id, 'person_id' => $this->team['Abdul Wahab']->id, 'project_id' => $this->project->id, 'project_name' => $this->project->name,
            'state' => TimerState::Running, 'active_person_id' => $this->team['Abdul Wahab']->id, 'started_at' => now()->subHour(), 'state_changed_at' => now()->subHour(),
            'segment_started_at' => now()->subHour(), 'accumulated_seconds' => 0, 'longest_segment_seconds' => 0, 'timezone' => 'UTC', 'billable' => true,
        ]);

        $people = collect($this->actingAs($this->owner)->get(route('workspace.team-pulse.index', $this->workspace))->assertOk()->inertiaProps('people'));

        $this->assertSame('offline', $people->firstWhere('name', 'Muhammad Usman Ghani')['status'], 'online without a timer is still offline in Pulse');
        $this->assertSame('working', $people->firstWhere('name', 'Abdul Wahab')['status'], 'a running timer is working whatever presence says');
    }
}
