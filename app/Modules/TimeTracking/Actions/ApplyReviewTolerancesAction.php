<?php

declare(strict_types=1);

namespace App\Modules\TimeTracking\Actions;

use App\Models\User;
use App\Modules\Audit\Actions\RecordAuditLogAction;
use App\Modules\Audit\Data\AuditAction;
use App\Modules\Audit\Data\SystemActor;
use App\Modules\TimeTracking\Data\PolicySnapshot;
use App\Modules\TimeTracking\Data\ReviewKind;
use App\Modules\TimeTracking\Data\TimeEntrySource;
use App\Modules\TimeTracking\Exceptions\TimeTrackingException;
use App\Modules\TimeTracking\Models\TimeEntry;
use App\Modules\TimeTracking\Models\TimeReview;
use App\Modules\TimeTracking\Support\TimePolicies;
use App\Modules\Workspace\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;

final class ApplyReviewTolerancesAction
{
    public const string LUNCH_RULE = 'lunch_tolerance';

    public const string IDLE_RULE = 'idle_tolerance';

    public function __construct(
        private readonly TimePolicies $policies,
        private readonly ResolveTimeReviewAction $resolve,
        private readonly VoidTimeEntryAction $void,
        private readonly RecordAuditLogAction $auditLogger,
    ) {}

    public function decideNew(TimeReview $review): void
    {
        [$decision, $rule] = $this->ruleFor($review, $this->policies->at($review->workspace_id));

        if ($decision !== null) {
            $this->resolve->handle($review, $decision, $this->note($rule), new SystemActor, $rule);
        }
    }

    /**
     * @return array{lunch: int, idle: int}
     */
    public function preview(Workspace $workspace): array
    {
        $policy = $this->policies->at($workspace->id);

        return [
            'lunch' => $policy->lunchToleranceSeconds > 0 ? $this->within($workspace, ReviewKind::LunchExcess, $policy->lunchToleranceSeconds)->count() : 0,
            'idle' => $policy->idleAutoAcceptSeconds > 0 ? $this->within($workspace, ReviewKind::IdleKept, $policy->idleAutoAcceptSeconds)->count() : 0,
        ];
    }

    public function applyToOpen(Workspace $workspace, User $actor): int
    {
        $policy = $this->policies->at($workspace->id);
        $decided = 0;

        foreach ([[ReviewKind::LunchExcess, $policy->lunchToleranceSeconds], [ReviewKind::IdleKept, $policy->idleAutoAcceptSeconds]] as [$kind, $tolerance]) {
            if ($tolerance <= 0) {
                continue;
            }

            foreach ($this->within($workspace, $kind, $tolerance)->get() as $review) {
                [$decision, $rule] = $this->ruleFor($review, $policy);

                if ($decision !== null) {
                    $this->resolve->handle($review, $decision, $this->note($rule)." Applied in bulk by {$actor->name}.", new SystemActor, $rule);
                    $decided++;
                }
            }
        }

        return $decided;
    }

    public function reopen(TimeReview $review, User $actor): TimeReview
    {
        if ($review->status !== 'resolved' || ! in_array($review->decided_by_rule, [self::LUNCH_RULE, self::IDLE_RULE], true)) {
            throw TimeTrackingException::invalid('Only decisions made automatically by a tolerance can be reopened.');
        }

        if ($review->kind === ReviewKind::LunchExcess && $review->decision === 'counted') {
            $lunch = TimeEntry::query()->where('public_id', $review->details['entry'] ?? null)->first();
            $counted = $lunch === null ? null : TimeEntry::query()->active()->where('adjusts_entry_id', $lunch->id)->where('source', TimeEntrySource::Lunch->value)->whereNull('created_by')->latest('id')->first();

            if ($counted !== null) {
                $this->void->handle($counted, 'Automatic lunch tolerance decision reopened', $actor);
            }
        }

        TimeReview::query()->whereKey($review->getKey())->where('status', 'resolved')->update([
            'status' => 'open', 'decision' => null, 'note' => null, 'resolved_by' => null, 'resolved_at' => null, 'decided_by_rule' => null, 'updated_at' => now(),
        ]);

        $this->auditLogger->handle($review->person->workspace, null, $actor, AuditAction::TIME_REVIEW_RESOLVED,
            "{$actor->name} reopened the automatic decision on \"{$review->summary}\" for {$review->person->name}.", $review,
            ['kind' => $review->kind->value, 'reopened_rule' => $review->decided_by_rule]);

        return $review->refresh();
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function ruleFor(TimeReview $review, PolicySnapshot $policy): array
    {
        return match (true) {
            $review->kind === ReviewKind::LunchExcess && $policy->lunchToleranceSeconds > 0 && (int) $review->seconds <= $policy->lunchToleranceSeconds => ['counted', self::LUNCH_RULE],
            $review->kind === ReviewKind::IdleKept && $policy->idleAutoAcceptSeconds > 0 && (int) $review->seconds <= $policy->idleAutoAcceptSeconds => ['accepted', self::IDLE_RULE],
            default => [null, null],
        };
    }

    /**
     * @return Builder<TimeReview>
     */
    private function within(Workspace $workspace, ReviewKind $kind, int $tolerance): Builder
    {
        return TimeReview::query()->open()->where('workspace_id', $workspace->id)->where('kind', $kind->value)->where('seconds', '<=', $tolerance);
    }

    private function note(?string $rule): string
    {
        return $rule === self::LUNCH_RULE ? 'Decided automatically: within the lunch overrun tolerance.' : 'Decided automatically: within the idle time tolerance.';
    }
}
