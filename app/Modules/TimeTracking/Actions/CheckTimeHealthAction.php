<?php

declare(strict_types=1);

namespace App\Modules\TimeTracking\Actions;

use App\Modules\TimeTracking\Data\ReviewKind;
use App\Modules\TimeTracking\Data\TimeEntrySource;
use App\Modules\TimeTracking\Models\TimeEntry;
use App\Modules\TimeTracking\Models\TimeReview;
use App\Modules\TimeTracking\Models\TimeSession;
use App\Modules\TimeTracking\Support\Durations;
use App\Modules\TimeTracking\Support\TimePolicies;
use App\Modules\Workspace\Models\Workspace;
use App\Notifications\TimeReviewBacklogNotification;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;

final class CheckTimeHealthAction
{
    public const int STALE_SESSION_SECONDS = 86400;

    public const int BACKLOG_THRESHOLD = 50;

    public function __construct(private readonly TimePolicies $policies) {}

    /**
     * @return array{stale: int, overlong: int, resolved: int, backlog_alert: bool}
     */
    public function handle(Workspace $workspace): array
    {
        $cap = $this->policies->at($workspace->id)->maxTimerSeconds;
        $staleBefore = now()->subSeconds(self::STALE_SESSION_SECONDS);
        $opened = ['stale' => 0, 'overlong' => 0];

        $stale = TimeSession::query()->where('workspace_id', $workspace->id)->whereNotNull('active_person_id')->where('started_at', '<', $staleBefore)->get();

        foreach ($stale as $session) {
            $opened['stale'] += (int) $this->open($workspace, $session->person_id, ReviewKind::StaleTimer, "stale_timer:{$session->id}", CarbonImmutable::instance($session->started_at)->setTimezone($session->timezone)->toDateString(), null,
                "Timer on {$session->project_name} has been active since {$session->started_at->setTimezone($session->timezone)->format('M j, g:i A')}. Stop it, or run the repair.",
                ['session' => $session->public_id, 'started_at' => $session->started_at->toIso8601String(), 'state' => $session->state->value]);
        }

        $overlong = $this->overlongEntries($workspace->id, $cap)->get();

        foreach ($overlong as $entry) {
            $opened['overlong'] += (int) $this->open($workspace, $entry->person_id, ReviewKind::OverlongEntry, "overlong_entry:{$entry->id}", $entry->period_start->toDateString(), $entry->duration_seconds - $cap,
                "An entry on {$entry->project_name} records ".Durations::short($entry->duration_seconds).', more than the '.Durations::short($cap).' limit. Totals count '.Durations::short($cap).' until it is corrected.',
                ['entry' => $entry->public_id, 'duration_seconds' => $entry->duration_seconds, 'cap_seconds' => $cap]);
        }

        $resolved = $this->resolveFixed($workspace, $stale->pluck('id')->all(), $overlong->pluck('id')->all());

        return [...$opened, 'resolved' => $resolved, 'backlog_alert' => $this->alertBacklog($workspace)];
    }

    /**
     * @return Builder<TimeEntry>
     */
    public function overlongEntries(int $workspaceId, int $cap): Builder
    {
        return TimeEntry::query()->active()->where('workspace_id', $workspaceId)->where('source', TimeEntrySource::Tracked->value)
            ->where('duration_seconds', '>', $cap)
            ->whereDoesntHave('adjustments', fn (Builder $q) => $q->whereNull('voided_at'));
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function open(Workspace $workspace, int $personId, ReviewKind $kind, string $subjectKey, string $workDate, ?int $seconds, string $summary, array $details): bool
    {
        if (TimeReview::query()->where('workspace_id', $workspace->id)->where('subject_key', $subjectKey)->exists()) {
            return false;
        }

        try {
            TimeReview::query()->forceCreate([
                'workspace_id' => $workspace->id,
                'person_id' => $personId,
                'kind' => $kind,
                'severity' => 'review',
                'work_date' => $workDate,
                'subject_key' => $subjectKey,
                'seconds' => $seconds,
                'summary' => $summary,
                'details' => $details,
            ]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /**
     * @param  list<int>  $staleIds
     * @param  list<int>  $overlongIds
     */
    private function resolveFixed(Workspace $workspace, array $staleIds, array $overlongIds): int
    {
        $stillBroken = [
            ...array_map(fn (int $id) => "stale_timer:{$id}", $staleIds),
            ...array_map(fn (int $id) => "overlong_entry:{$id}", $overlongIds),
        ];

        return TimeReview::query()->open()->where('workspace_id', $workspace->id)
            ->whereIn('kind', [ReviewKind::StaleTimer->value, ReviewKind::OverlongEntry->value])
            ->whereNotIn('subject_key', $stillBroken ?: [''])
            ->update(['status' => 'resolved', 'decision' => 'no_concern', 'note' => 'Fixed: no longer found by the health check.', 'decided_by_rule' => 'health_check_fixed', 'resolved_at' => now(), 'updated_at' => now()]);
    }

    private function alertBacklog(Workspace $workspace): bool
    {
        $open = TimeReview::query()->open()->where('workspace_id', $workspace->id)->count();

        if ($open < self::BACKLOG_THRESHOLD || $workspace->owner === null) {
            return false;
        }

        if (! Cache::add("time-review-backlog:{$workspace->id}:".now()->toDateString(), true, now()->addDay())) {
            return false;
        }

        $workspace->owner->notify(new TimeReviewBacklogNotification($open, route('workspace.time.index', $workspace->slug)));

        return true;
    }
}
