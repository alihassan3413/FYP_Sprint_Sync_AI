<?php

declare(strict_types=1);

namespace Tests\Feature\TimeTracking;

use App\Modules\TimeTracking\Actions\ApplyReviewTolerancesAction;
use App\Modules\TimeTracking\Data\ReviewKind;
use App\Modules\TimeTracking\Data\TimeEntrySource;
use App\Modules\TimeTracking\Models\TimeEntry;
use App\Modules\TimeTracking\Models\TimeReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\TimeTracking\Concerns\BuildsTimeTeam;
use Tests\Feature\TimeTracking\Concerns\ConfiguresTimePolicy;
use Tests\TestCase;

final class ReviewTolerancesTest extends TestCase
{
    use BuildsTimeTeam, ConfiguresTimePolicy, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-12 09:00:00');
        $this->setUpTimeTeam();
    }

    private function lunch(string $start, string $end): void
    {
        $this->travelTo("2026-10-12 {$start}");
        $this->timer('lunch-start')->assertOk();
        $this->travelTo("2026-10-12 {$end}");
        $this->timer('lunch-end')->assertOk();
    }

    private function countedLunchSeconds(): int
    {
        return (int) TimeEntry::query()->active()->where('source', TimeEntrySource::Lunch->value)->sum('paid_seconds');
    }

    public function test_tolerances_are_off_by_default(): void
    {
        $this->policy(['lunch_enabled' => true, 'lunch_allowance_seconds' => 3600]);
        $this->startTimer()->assertOk();
        $this->lunch('12:00:00', '13:05:00');

        $this->assertSame('open', TimeReview::query()->sole()->status);
    }

    public function test_a_lunch_overrun_within_the_tolerance_is_counted_by_rule_and_can_be_reopened(): void
    {
        $this->policy(['lunch_enabled' => true, 'lunch_allowance_seconds' => 3600, 'lunch_tolerance_seconds' => 600]);
        $this->startTimer()->assertOk();
        $this->lunch('12:00:00', '13:05:00');

        $review = TimeReview::query()->sole();
        $this->assertSame('resolved', $review->status);
        $this->assertSame('counted', $review->decision);
        $this->assertSame(ApplyReviewTolerancesAction::LUNCH_RULE, $review->decided_by_rule);
        $this->assertNull($review->resolved_by);
        $this->assertSame(3600 + 300, $this->countedLunchSeconds());

        $this->actingAs($this->owner)->post(route('workspace.time.reviews.reopen', [$this->workspace, $review->public_id]))->assertSessionHasNoErrors();

        $this->assertSame('open', $review->refresh()->status);
        $this->assertNull($review->decided_by_rule);
        $this->assertSame(3600, $this->countedLunchSeconds(), 'reopening undoes the automatic count');
    }

    public function test_an_overrun_past_the_tolerance_stays_open(): void
    {
        $this->policy(['lunch_enabled' => true, 'lunch_allowance_seconds' => 3600, 'lunch_tolerance_seconds' => 600]);
        $this->startTimer()->assertOk();
        $this->lunch('12:00:00', '13:20:00');

        $this->assertSame('open', TimeReview::query()->sole()->status);
    }

    public function test_existing_open_reviews_are_only_decided_by_an_explicit_bulk_action(): void
    {
        $this->policy(['lunch_enabled' => true, 'lunch_allowance_seconds' => 3600]);
        $this->startTimer()->assertOk();
        $this->lunch('12:00:00', '13:05:00');
        $this->lunch('15:00:00', '15:40:00');

        $this->policy(['lunch_enabled' => true, 'lunch_allowance_seconds' => 3600, 'lunch_tolerance_seconds' => 600]);
        $this->assertSame(2, TimeReview::query()->open()->count(), 'saving the tolerance decides nothing retroactively');

        $this->actingAs($this->owner)->get(route('workspace.time.settings.edit', $this->workspace))
            ->assertInertia(fn ($page) => $page->where('tolerancePreview', ['lunch' => 1, 'idle' => 0]));

        $this->actingAs($this->owner)->post(route('workspace.time.reviews.apply-tolerances', $this->workspace))->assertSessionHas('success', 'Decided 1 open review by the tolerances.');

        $this->assertSame(1, TimeReview::query()->open()->count());
        $this->assertSame(1, TimeReview::query()->where('decided_by_rule', ApplyReviewTolerancesAction::LUNCH_RULE)->count());
    }

    public function test_only_the_owner_bulk_applies_and_only_rule_decisions_reopen(): void
    {
        $this->actingAs($this->member)->post(route('workspace.time.reviews.apply-tolerances', $this->workspace))->assertForbidden();

        $manual = TimeReview::query()->forceCreate(['workspace_id' => $this->workspace->id, 'person_id' => $this->usman()->id, 'kind' => ReviewKind::Activity, 'severity' => 'review',
            'work_date' => '2026-10-12', 'subject_key' => 'manual', 'summary' => 'Look', 'status' => 'resolved', 'decision' => 'no_concern', 'resolved_by' => $this->owner->id]);

        $this->actingAs($this->owner)->postJson(route('workspace.time.reviews.reopen', [$this->workspace, $manual->public_id]))->assertUnprocessable();
    }

    public function test_settings_save_the_limit_silence_and_tolerances(): void
    {
        $this->actingAs($this->owner)->put(route('workspace.time.settings.policy', $this->workspace), [
            'idle_enabled' => false, 'lunch_enabled' => false, 'overtime_mode' => 'track_only', 'integrity_enabled' => false,
            'max_timer_hours' => 12, 'silent_timer_minutes' => 90, 'lunch_tolerance_minutes' => 10, 'idle_auto_accept_minutes' => 15,
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->owner)->get(route('workspace.time.settings.edit', $this->workspace))
            ->assertInertia(fn ($page) => $page
                ->where('policy.max_timer_seconds', 12 * 3600)
                ->where('policy.silent_timer_minutes', 90)
                ->where('policy.lunch_tolerance_minutes', 10)
                ->where('policy.idle_auto_accept_minutes', 15));

        $this->actingAs($this->owner)->put(route('workspace.time.settings.policy', $this->workspace), [
            'idle_enabled' => false, 'lunch_enabled' => false, 'overtime_mode' => 'track_only', 'integrity_enabled' => false, 'max_timer_hours' => 30,
        ])->assertSessionHasErrors('max_timer_hours');
    }
}
