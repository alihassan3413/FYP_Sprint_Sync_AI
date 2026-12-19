<?php

declare(strict_types=1);

namespace App\Modules\TimeTracking\Http\Controllers;

use App\Modules\People\Models\Person;
use App\Modules\TimeTracking\Http\Requests\TeamPulseRequest;
use App\Modules\TimeTracking\Models\TimeEntry;
use App\Modules\TimeTracking\Services\TeamPulse;
use App\Modules\TimeTracking\Support\TimeAccess;
use App\Modules\TimeTracking\Support\Timezones;
use App\Modules\Workspace\Models\Workspace;
use Inertia\Inertia;
use Inertia\Response;

final class TeamPulseController
{
    public function __invoke(TeamPulseRequest $request, Workspace $workspace, TeamPulse $pulse, TimeAccess $access): Response
    {
        $user = $request->user();
        abort_unless($user->can('viewTeam', [TimeEntry::class, $workspace]), 403);

        $filters = $request->filters();
        $team = $pulse->team($workspace, $user, $filters['status'], $filters['search'], $filters['department']);

        return Inertia::render('time/pulse', [
            'summary' => $team['summary'],
            'people' => $team['people'],
            'groups' => $team['groups'],
            'departments' => $team['departments'],
            'canOrganize' => $user->can('organize', [Person::class, $workspace]),
            'filters' => $filters,
            'selected' => fn () => $request->filled('person')
                ? $pulse->person($workspace, $user, $access->person($workspace, $request->string('person')->toString()) ?? abort(404))
                : null,
            'channel' => "time.{$workspace->id}",
            'serverTime' => now()->toIso8601String(),
            'timezone' => $workspace->timezone,
            'timezoneLabel' => Timezones::label($workspace->timezone),
        ]);
    }
}
