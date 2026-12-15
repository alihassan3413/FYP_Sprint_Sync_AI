<?php

declare(strict_types=1);

namespace App\Modules\TimeTracking\Actions;

use App\Modules\Audit\Actions\RecordAuditLogAction;
use App\Modules\Audit\Data\AuditAction;
use App\Modules\Audit\Data\SystemActor;
use App\Modules\People\Models\Person;
use App\Modules\TimeTracking\Data\ActivityWindow;
use App\Modules\TimeTracking\Data\ReviewKind;
use App\Modules\TimeTracking\Models\TimeActivityStreak;
use App\Modules\TimeTracking\Models\TimeReview;
use App\Modules\TimeTracking\Models\TimeSession;
use App\Modules\TimeTracking\Support\ActivityPattern;
use App\Modules\TimeTracking\Support\Schedules;
use App\Modules\TimeTracking\Support\TimePolicies;
use Illuminate\Support\Facades\DB;

/**
 * Receives one window of activity-pattern numbers from SprintSync Desktop.
 * Only when the workspace has activity integrity on (when the window ended),
 * the window really was 10 minutes of a timer, and ActivityPattern finds it
 * repetitive, is anything kept: a streak of consecutive repetitive windows
 * with the same beat. A single window stays evidence only. Once the streak
 * reaches medium confidence, one review covers the whole period and grows
 * with it while it is still open; a decided review is never changed. An
 * ordinary window ends the streak and is forgotten. Hours never change.
 */
final class RecordActivitySignalAction
{
    public const MIN_WINDOW_SECONDS = 9 * 60;

    public const MAX_WINDOW_SECONDS = 12 * 60;

    public const MAX_STEP_SECONDS = 120;

    public function __construct(
        private readonly TimePolicies $policies,
        private readonly RecordAuditLogAction $auditLogger,
        private readonly Schedules $schedules,
    ) {}

    public function handle(Person $person, ActivityWindow $window): ?TimeReview
    {
        if (! $this->policies->at($person->workspace_id, $window->end)->integrityEnabled) {
            return null;
        }

        if ($window->seconds() < self::MIN_WINDOW_SECONDS || $window->seconds() > self::MAX_WINDOW_SECONDS) {
            return null;
        }

        $session = $this->sessionDuring($person, $window);

        if ($session === null) {
            return null;
        }

        return DB::transaction(function () use ($person, $window, $session): ?TimeReview {
            $streak = TimeActivityStreak::query()->where('person_id', $person->id)->lockForUpdate()->first();

            if ($streak !== null && $window->end->lessThanOrEqualTo($streak->ended_at)) {
                return $streak->time_review_id === null ? null : TimeReview::query()->find($streak->time_review_id);
            }

            if (! ActivityPattern::isRepetitive($window->gaps, $window->p10GapMs, $window->medianGapMs, $window->p90GapMs)) {
                $streak?->delete();

                return null;
            }

            if ($streak === null || ! $this->continues($streak, $window)) {
                $streak?->delete();
                $streak = new TimeActivityStreak([
                    'workspace_id' => $person->workspace_id,
                    'person_id' => $person->id,
                    'started_at' => $window->start,
                    'windows' => 0,
                    'gaps' => 0,
                    'resets' => 0,
                    'median_gap_ms' => $window->medianGapMs,
                ]);
            }

            $streak->fill([
                'ended_at' => $window->end,
                'windows' => $streak->windows + 1,
                'gaps' => $streak->gaps + $window->gaps,
                'resets' => $streak->resets + $window->resets,
            ])->save();

            $confidence = ActivityPattern::confidence($streak->windows, $streak->gaps);

            if ($confidence === 'low') {
                return null;
            }

            $review = $this->review($person, $streak, $confidence, $session);
            $streak->forceFill(['time_review_id' => $review->id])->save();

            return $review;
        });
    }

    private function continues(TimeActivityStreak $streak, ActivityWindow $window): bool
    {
        return abs($window->start->getTimestamp() - $streak->ended_at->getTimestamp()) <= self::MAX_STEP_SECONDS
            && ActivityPattern::sameBeat($streak->median_gap_ms, $window->medianGapMs);
    }

    private function review(Person $person, TimeActivityStreak $streak, string $confidence, TimeSession $session): TimeReview
    {
        $details = [
            'window_start' => $streak->started_at->toIso8601String(),
            'window_end' => $streak->ended_at->toIso8601String(),
            'windows' => $streak->windows,
            'resets' => $streak->resets,
            'mean_gap_seconds' => round($streak->median_gap_ms / 1000, 1),
            'confidence' => $confidence,
        ];
        $seconds = max(0, $streak->ended_at->getTimestamp() - $streak->started_at->getTimestamp());
        $existing = $streak->time_review_id === null ? null : TimeReview::query()->find($streak->time_review_id);

        if ($existing !== null) {
            if ($existing->status === 'open') {
                $existing->forceFill(['details' => $details, 'seconds' => $seconds])->save();
            }

            return $existing;
        }

        $review = TimeReview::query()->firstOrCreate(
            ['workspace_id' => $person->workspace_id, 'subject_key' => "activity:{$person->id}:{$streak->started_at->utc()->format('YmdHi')}"],
            [
                'person_id' => $person->id,
                'kind' => ReviewKind::Activity,
                'severity' => 'review',
                'work_date' => $this->schedules->workdayOf($session),
                'seconds' => $seconds,
                'summary' => ActivityPattern::SUMMARY,
                'details' => $details,
            ],
        );

        if ($review->wasRecentlyCreated) {
            $this->auditLogger->handle(
                $person->workspace,
                null,
                new SystemActor,
                AuditAction::TIME_ACTIVITY_FLAGGED,
                "Activity for {$person->name} was unusually repetitive for a period. Review recommended.",
                $review,
                ['person' => $person->name, 'confidence' => $confidence],
            );
        }

        return $review;
    }

    private function sessionDuring(Person $person, ActivityWindow $window): ?TimeSession
    {
        return TimeSession::query()
            ->where('person_id', $person->id)
            ->where('started_at', '<=', $window->start->addSeconds(self::MAX_STEP_SECONDS))
            ->where(fn ($query) => $query->whereNull('stopped_at')->orWhere('stopped_at', '>=', $window->end->subSeconds(self::MAX_STEP_SECONDS)))
            ->latest('started_at')
            ->first();
    }
}
