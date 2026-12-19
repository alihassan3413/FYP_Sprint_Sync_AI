<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Models\User;
use App\Modules\Audit\Actions\RecordAuditLogAction;
use App\Modules\Audit\Data\AuditAction;
use App\Modules\People\Models\Department;
use App\Modules\People\Models\Person;
use App\Modules\Workspace\Models\Workspace;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class PlacePeopleAction
{
    public function __construct(private readonly RecordAuditLogAction $auditLogger) {}

    /**
     * @param  Collection<int, Person>  $people
     * @param  array{department?: Department|null, title?: string|null}  $changes
     */
    public function handle(Workspace $workspace, Collection $people, array $changes, User $actor): int
    {
        $changed = 0;

        DB::transaction(function () use ($workspace, $people, $changes, $actor, &$changed) {
            foreach ($people as $person) {
                if ($person->workspace_id !== $workspace->id) {
                    continue;
                }

                $before = ['department' => $person->department?->name, 'title' => $person->title];

                if (array_key_exists('department', $changes)) {
                    $person->department()->associate($changes['department']);
                }

                if (array_key_exists('title', $changes)) {
                    $person->title = $changes['title'];
                }

                if (! $person->isDirty()) {
                    continue;
                }

                $person->save();
                $after = ['department' => $person->department?->name, 'title' => $person->title];
                $changed++;

                $this->auditLogger->handle($workspace, null, $actor, AuditAction::PERSON_PLACED,
                    "{$actor->name} set {$person->name}'s department to ".($after['department'] ?? 'none').' and title to '.($after['title'] ?? 'none').'.',
                    $person, ['before' => $before, 'after' => $after]);
            }
        });

        return $changed;
    }
}
