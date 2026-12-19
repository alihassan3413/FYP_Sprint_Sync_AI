<?php

declare(strict_types=1);

namespace App\Modules\TimeTracking\Http\Controllers;

use App\Modules\People\Models\Person;
use App\Modules\TimeTracking\Actions\ApplyReviewTolerancesAction;
use App\Modules\TimeTracking\Actions\DecideIdleTimeAction;
use App\Modules\TimeTracking\Actions\RecordActivitySignalAction;
use App\Modules\TimeTracking\Actions\ResolveTimeReviewAction;
use App\Modules\TimeTracking\Exceptions\TimeTrackingException;
use App\Modules\TimeTracking\Http\Requests\ActivitySignalRequest;
use App\Modules\TimeTracking\Models\TimeEntry;
use App\Modules\TimeTracking\Models\TimeIdlePeriod;
use App\Modules\TimeTracking\Models\TimeReview;
use App\Modules\TimeTracking\Support\TimeAccess;
use App\Modules\TimeTracking\Support\TimerHeartbeat;
use App\Modules\Workspace\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Idle decisions (the person, about their own idle time), reviews (the owner
 * or anyone whose role can approve team time) and
 * activity signals from SprintSync Desktop.
 */
final class TimeReviewController
{
    public function __construct(private readonly TimeAccess $access) {}

    public function keepIdle(Request $request, Workspace $workspace, string $idlePeriod, DecideIdleTimeAction $action): JsonResponse|RedirectResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']], ['reason.required' => 'Say what you were doing, for example "Client phone call".']);
        $period = $action->keep($this->me($request, $workspace), $this->idlePeriod($workspace, $idlePeriod), $validated['reason'], $request->user());

        return $request->wantsJson() ? response()->json(['decision' => $period->decision]) : back()->with('success', 'Idle time kept as work.');
    }

    public function dropIdle(Request $request, Workspace $workspace, string $idlePeriod, DecideIdleTimeAction $action): JsonResponse|RedirectResponse
    {
        $period = $action->drop($this->me($request, $workspace), $this->idlePeriod($workspace, $idlePeriod));

        return $request->wantsJson() ? response()->json(['decision' => $period->decision]) : back()->with('success', "Idle time won't be counted.");
    }

    public function resolve(Request $request, Workspace $workspace, string $review, ResolveTimeReviewAction $action): RedirectResponse
    {
        abort_unless($request->user()->can('approveTeam', [TimeEntry::class, $workspace]), 403);
        $model = TimeReview::query()->where('workspace_id', $workspace->id)->where('public_id', $review)->firstOrFail();
        $validated = $request->validate([
            'decision' => ['required', Rule::in($model->kind->decisions())],
            'note' => ['nullable', 'string', 'max:500'],
        ], ['note.max' => 'Notes can be up to 500 characters. Shorten the note and confirm again.']);

        $action->handle($model, $validated['decision'], $validated['note'] ?? null, $request->user());

        return back()->with('success', 'Decision saved.');
    }

    public function reopen(Request $request, Workspace $workspace, string $review, ApplyReviewTolerancesAction $action): RedirectResponse
    {
        abort_unless($request->user()->can('approveTeam', [TimeEntry::class, $workspace]), 403);
        $action->reopen(TimeReview::query()->where('workspace_id', $workspace->id)->where('public_id', $review)->firstOrFail(), $request->user());

        return back()->with('success', 'Reopened. Decide it again on the Time page.');
    }

    public function applyTolerances(Request $request, Workspace $workspace, ApplyReviewTolerancesAction $action): RedirectResponse
    {
        abort_unless($request->user()->can('configure', [TimeEntry::class, $workspace]), 403);
        $decided = $action->applyToOpen($workspace, $request->user());

        return back()->with('success', $decided === 0 ? 'No open reviews fall within the tolerances.' : "Decided {$decided} open ".($decided === 1 ? 'review' : 'reviews').' by the tolerances.');
    }

    public function activity(ActivitySignalRequest $request, Workspace $workspace, RecordActivitySignalAction $action): JsonResponse
    {
        $person = $this->me($request, $workspace);
        TimerHeartbeat::record($person->id);
        $action->handle($person, $request->window());

        /* The result isn't returned: the app doesn't need to know, and nothing changes for the person. */
        return response()->json(['received' => true]);
    }

    private function me(Request $request, Workspace $workspace): Person
    {
        abort_unless($request->user()->can('track', [TimeEntry::class, $workspace]), 403);

        return $this->access->personFor($request->user(), $workspace) ?? throw TimeTrackingException::noProfile();
    }

    private function idlePeriod(Workspace $workspace, string $publicId): TimeIdlePeriod
    {
        return TimeIdlePeriod::query()->where('workspace_id', $workspace->id)->where('public_id', $publicId)->firstOrFail();
    }
}
