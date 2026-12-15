<?php

declare(strict_types=1);

namespace Tests\Feature\TimeTracking;

use App\Modules\Audit\Data\AuditAction;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Desktop\Support\DesktopTokens;
use App\Modules\TimeTracking\Actions\RecordActivitySignalAction;
use App\Modules\TimeTracking\Actions\ResolveTimeReviewAction;
use App\Modules\TimeTracking\Data\ActivityWindow;
use App\Modules\TimeTracking\Data\ReviewKind;
use App\Modules\TimeTracking\Models\TimeActivityStreak;
use App\Modules\TimeTracking\Models\TimeEntry;
use App\Modules\TimeTracking\Models\TimeReview;
use App\Modules\TimeTracking\Support\ActivityPattern;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\TimeTracking\Concerns\BuildsTimeTeam;
use Tests\Feature\TimeTracking\Concerns\ConfiguresTimePolicy;
use Tests\TestCase;

/**
 * Activity integrity across consecutive 10-minute windows. The window numbers
 * are what SprintSync Desktop's ActivityMonitor produces for each pattern,
 * sampling the OS idle clock once a second (desktop/tests/activity.test.ts).
 */
final class ActivityIntegrityTest extends TestCase
{
    use BuildsTimeTeam, ConfiguresTimePolicy, RefreshDatabase;

    private const array EXACT = [20, 20, 30000, 30000, 30000];

    private const array JITTERED = [[19, 18, 29000, 31000, 32000], [20, 20, 29000, 31000, 32000], [19, 19, 30000, 31000, 31000]];

    private const array HUMAN = [[43, 42, 2000, 4000, 37000], [23, 23, 2000, 3000, 121000], [29, 29, 2000, 4000, 61000]];

    private const array FAST_TYPING = [196, 195, 2000, 3000, 5000];

    private const array AMBIGUOUS = [[19, 18, 24000, 28000, 37000], [19, 19, 22000, 33000, 42000], [18, 18, 26000, 36000, 39000]];

    private const array LONG_IDLE = [[1, 0, 0, 0, 0], [0, 0, 0, 0, 0], [1, 1, 1225000, 1225000, 1225000]];

    private const array HUMAN_PAUSES = [7, 6, 14000, 43000, 120000];

    private CarbonImmutable $clock;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-05 09:00:00');
        $this->setUpTimeTeam();
        $this->policy(['integrity_enabled' => true]);
        $this->startTimer()->assertOk();
        $this->clock = CarbonImmutable::now();
    }

    /**
     * @param  array{0: int, 1: int, 2: int, 3: int, 4: int}  $numbers  resets, gaps, p10, median, p90 (ms)
     */
    private function window(array $numbers, int $minutes = 10): ?TimeReview
    {
        $start = $this->clock;
        $this->clock = $start->addMinutes($minutes);
        $this->travelTo($this->clock);

        return app(RecordActivitySignalAction::class)->handle($this->usman(), new ActivityWindow($start, $this->clock, ...$numbers));
    }

    /**
     * @param  list<array{0: int, 1: int, 2: int, 3: int, 4: int}>  $windows
     */
    private function windows(array $windows): ?TimeReview
    {
        $review = null;
        foreach ($windows as $numbers) {
            $review = $this->window($numbers);
        }

        return $review;
    }

    private function reviews(): int
    {
        return TimeReview::query()->where('kind', ReviewKind::Activity->value)->count();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function send(array $payload): TestResponse
    {
        [, $token] = app(DesktopTokens::class)->issue($this->member, 'Mac', 'macos');
        $this->app['auth']->forgetGuards();

        $response = $this->withToken($token)->postJson(route('desktop.time.activity', $this->workspace), $payload);

        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $response;
    }

    public function test_one_repetitive_window_is_evidence_only(): void
    {
        $this->assertNull($this->window(self::EXACT));

        $this->assertSame(0, $this->reviews());
        $this->assertSame(1, TimeActivityStreak::query()->sole()->windows);
    }

    public function test_two_consecutive_windows_with_the_same_beat_open_one_medium_review(): void
    {
        $review = $this->windows([self::EXACT, self::EXACT]);

        $this->assertSame('medium', $review->details['confidence']);
        $this->assertSame(ActivityPattern::SUMMARY, $review->summary);
        $this->assertSame('Activity was unusually repetitive during this period.', $review->summary);
        $this->assertSame('review', $review->severity);
        $this->assertSame(1200, $review->seconds);
        $this->assertSame(['window_start', 'window_end', 'windows', 'resets', 'mean_gap_seconds', 'confidence'], array_keys($review->details));
        $this->assertEquals(30, $review->details['mean_gap_seconds']);
    }

    public function test_three_or_more_windows_raise_the_same_review_to_high_and_cover_the_whole_period(): void
    {
        $first = $this->windows([self::EXACT, self::EXACT]);
        $last = $this->windows([self::EXACT, self::EXACT, self::EXACT, self::EXACT]);

        $this->assertTrue($first->is($last));
        $this->assertSame(1, $this->reviews());
        $this->assertSame('high', $last->details['confidence']);
        $this->assertSame(6, $last->details['windows']);
        $this->assertSame('2026-10-05T09:00:00+00:00', $last->details['window_start']);
        $this->assertSame('2026-10-05T10:00:00+00:00', $last->details['window_end']);
        $this->assertSame(3600, $last->seconds);
        $this->assertSame(1, AuditLog::query()->where('action', AuditAction::TIME_ACTIVITY_FLAGGED->value)->count(), 'one review and one audit entry for the whole period');
    }

    public function test_a_jittered_beat_is_flagged_like_an_exact_one(): void
    {
        $this->assertNull($this->window(self::JITTERED[0]));
        $this->assertSame('medium', $this->window(self::JITTERED[1])->details['confidence']);
        $this->assertSame('high', $this->window(self::JITTERED[2])->details['confidence']);
    }

    /**
     * @return array<string, array{0: list<array{0: int, 1: int, 2: int, 3: int, 4: int}>}>
     */
    public static function ordinaryWork(): array
    {
        return [
            'irregular human work' => [[...self::HUMAN, ...self::HUMAN]],
            'fast typing bursts' => [array_fill(0, 6, self::FAST_TYPING)],
            'pauses of 8s, 43s, 1:20, 14s, 2 min, 36s' => [array_fill(0, 6, self::HUMAN_PAUSES)],
            'a roughly regular but human rhythm' => [[...self::AMBIGUOUS, ...self::AMBIGUOUS]],
            'a long idle stretch' => [self::LONG_IDLE],
            'a video or meeting with no input' => [array_fill(0, 6, [0, 0, 0, 0, 0])],
            'mixed: a beat interrupted by real work' => [[self::EXACT, self::HUMAN[0], self::EXACT, self::HUMAN[1], self::EXACT]],
            'a beat that changes speed' => [[self::EXACT, [10, 10, 60000, 60000, 60000], self::EXACT]],
        ];
    }

    /**
     * @param  list<array{0: int, 1: int, 2: int, 3: int, 4: int}>  $windows
     */
    #[DataProvider('ordinaryWork')]
    public function test_ordinary_work_is_never_flagged(array $windows): void
    {
        $this->windows($windows);

        $this->assertSame(0, $this->reviews());
    }

    public function test_a_pattern_that_stops_after_one_window_leaves_nothing_behind(): void
    {
        $this->windows([self::EXACT, self::HUMAN[0]]);

        $this->assertSame(0, $this->reviews());
        $this->assertSame(0, TimeActivityStreak::query()->count());
    }

    public function test_a_break_between_windows_starts_a_new_streak(): void
    {
        $this->window(self::EXACT);
        $this->clock = $this->clock->addMinutes(15);

        $this->assertNull($this->window(self::EXACT));
        $this->assertSame(0, $this->reviews());
    }

    public function test_a_slow_beat_needs_more_windows_before_it_counts(): void
    {
        $twoMinutes = [5, 5, 120000, 120000, 120000];

        $this->assertNull($this->windows([$twoMinutes, $twoMinutes]));
        $this->assertSame('medium', $this->window($twoMinutes)->details['confidence']);
        $this->assertSame('medium', $this->window($twoMinutes)->details['confidence']);
        $this->assertSame('high', $this->window($twoMinutes)->details['confidence']);
    }

    public function test_a_decided_review_is_never_changed_and_the_same_period_is_not_flagged_again(): void
    {
        $review = $this->windows([self::EXACT, self::EXACT]);
        app(ResolveTimeReviewAction::class)->handle($review, 'no_concern', 'Presenting slides', $this->owner);
        $decided = $review->fresh()->toArray();

        $this->windows([self::EXACT, self::EXACT, self::EXACT, self::EXACT]);

        $this->assertSame(1, $this->reviews());
        $this->assertSame($decided, $review->fresh()->toArray());
    }

    public function test_the_same_window_sent_twice_counts_once(): void
    {
        $start = $this->clock;
        $this->window(self::EXACT);
        app(RecordActivitySignalAction::class)->handle($this->usman(), new ActivityWindow($start, $this->clock, ...self::EXACT));

        $this->assertSame(1, TimeActivityStreak::query()->sole()->windows);
        $this->assertNull($this->window(self::HUMAN[0]));
    }

    public function test_windows_outside_a_timer_or_of_the_wrong_length_are_ignored(): void
    {
        $this->assertNull($this->window(self::EXACT, 3));
        $this->assertNull($this->window(self::EXACT, 30));
        $this->assertSame(0, TimeActivityStreak::query()->count());

        $this->timer('stop')->assertOk();
        $this->clock = $this->clock->addHour();
        $this->windows([self::EXACT, self::EXACT, self::EXACT]);

        $this->assertSame(0, TimeActivityStreak::query()->count());
        $this->assertSame(0, $this->reviews());
    }

    public function test_nothing_is_kept_while_integrity_is_off(): void
    {
        $this->policy(['integrity_enabled' => false]);

        $this->windows([self::EXACT, self::EXACT, self::EXACT]);

        $this->assertSame(0, TimeActivityStreak::query()->count());
        $this->assertSame(0, $this->reviews());
    }

    public function test_a_flag_never_changes_hours(): void
    {
        $this->windows([self::EXACT, self::EXACT, self::EXACT]);
        $this->timer('stop')->assertOk();

        $this->assertSame(1800, (int) TimeEntry::query()->sum('duration_seconds'));
        $this->assertSame(1, $this->reviews());
    }

    public function test_the_desktop_app_sends_percentiles_and_older_apps_still_count(): void
    {
        $start = $this->clock;
        $payload = fn (int $minutes) => ['window_start' => $start->addMinutes($minutes)->toIso8601String(), 'window_end' => $start->addMinutes($minutes + 10)->toIso8601String()];
        $this->travelTo($start->addMinutes(40));

        $this->send([...$payload(0), 'resets' => 20, 'mean_gap_ms' => 30000, 'variation_bp' => 0, 'gaps' => 20, 'p10_gap_ms' => 30000, 'median_gap_ms' => 30000, 'p90_gap_ms' => 30000])->assertOk()->assertExactJson(['received' => true]);
        $this->send([...$payload(10), 'resets' => 20, 'mean_gap_ms' => 30000, 'variation_bp' => 50])->assertOk();

        $this->assertSame('medium', TimeReview::query()->sole()->details['confidence']);

        $this->send([...$payload(20), 'resets' => 20, 'mean_gap_ms' => 30000, 'variation_bp' => 900])->assertOk();
        $this->assertSame(0, TimeActivityStreak::query()->count());

        $this->send([...$payload(30), 'resets' => 20, 'mean_gap_ms' => 30000, 'variation_bp' => 0, 'gaps' => 20, 'p10_gap_ms' => 31000, 'median_gap_ms' => 30000, 'p90_gap_ms' => 30000])->assertUnprocessable();
    }
}
