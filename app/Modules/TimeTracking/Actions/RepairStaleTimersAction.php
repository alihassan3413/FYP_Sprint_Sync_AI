<?php

declare(strict_types=1);

namespace App\Modules\TimeTracking\Actions;

use App\Modules\Audit\Data\SystemActor;
use App\Modules\TimeTracking\Models\TimeEntry;
use App\Modules\TimeTracking\Models\TimeSession;
use App\Modules\TimeTracking\Support\TimePolicies;
use App\Modules\Workspace\Models\Workspace;
use Carbon\CarbonImmutable;

final class RepairStaleTimersAction
{
    public function __construct(
        private readonly TimePolicies $policies,
        private readonly StopAbandonedTimerAction $stopAbandoned,
        private readonly CheckTimeHealthAction $health,
        private readonly AddTimeAdjustmentAction $adjustments,
    ) {}

    /**
     * @return array{cap: int, sessions: list<array<string, mixed>>, entries: list<array<string, mixed>>}
     */
    public function plan(Workspace $workspace): array
    {
        $cap = $this->policies->at($workspace->id)->maxTimerSeconds;
        $now = CarbonImmutable::now();

        $sessions = TimeSession::query()->where('workspace_id', $workspace->id)->whereNotNull('active_person_id')
            ->where('started_at', '<', $now->subSeconds($cap))->with('person.workspace')->orderBy('started_at')->get()
            ->map(function (TimeSession $session) use ($now, $cap) {
                $cutoff = $this->stopAbandoned->cutoff($session, $now);

                return [
                    'session' => $session,
                    'person' => $session->person->name,
                    'project' => $session->project_name,
                    'state' => $session->state->value,
                    'started_at' => $session->started_at->toIso8601String(),
                    'running_seconds' => $session->elapsedSeconds($now),
                    'stop_at' => $cutoff['at']->toIso8601String(),
                    'recorded_seconds' => min($session->elapsedSeconds($cutoff['at']), $cap),
                ];
            })->values()->all();

        $entries = $this->health->overlongEntries($workspace->id, $cap)->with('person.workspace')->orderBy('started_at')->get()
            ->map(fn (TimeEntry $entry) => [
                'entry' => $entry,
                'person' => $entry->person->name,
                'project' => $entry->project_name,
                'started_at' => $entry->started_at?->toIso8601String(),
                'duration_seconds' => $entry->duration_seconds,
                'adjustment_seconds' => $cap - $entry->duration_seconds,
            ])->values()->all();

        return ['cap' => $cap, 'sessions' => $sessions, 'entries' => $entries];
    }

    /**
     * @return array{stopped: int, adjusted: int}
     */
    public function apply(Workspace $workspace): array
    {
        $plan = $this->plan($workspace);
        $stopped = 0;
        $adjusted = 0;

        foreach ($plan['sessions'] as $row) {
            if ($this->stopAbandoned->handle($row['session']->refresh()) !== null) {
                $stopped++;
            }
        }

        foreach ($this->plan($workspace)['entries'] as $row) {
            $this->adjustments->forEntry(
                $row['entry'],
                $row['adjustment_seconds'],
                'Repair: timer left running; capped at the '.intdiv($plan['cap'], 3600).'h timer limit. Original duration kept on the entry.',
                "repair:{$row['entry']->public_id}",
                new SystemActor,
            );
            $adjusted++;
        }

        return ['stopped' => $stopped, 'adjusted' => $adjusted];
    }
}
