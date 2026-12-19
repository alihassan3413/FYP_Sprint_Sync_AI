<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Models\User;
use App\Modules\Audit\Actions\RecordAuditLogAction;
use App\Modules\Audit\Data\AuditAction;
use App\Modules\People\Models\Department;
use App\Modules\People\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ManageDepartmentsAction
{
    public function __construct(private readonly RecordAuditLogAction $auditLogger) {}

    public function rename(Department $department, string $name, User $actor): Department
    {
        $name = Str::squish($name);
        $clash = Department::query()->where('workspace_id', $department->workspace_id)->where('name_key', Department::keyFor($name))->whereKeyNot($department->getKey())->first();

        if ($clash !== null) {
            throw ValidationException::withMessages(['name' => "\"{$clash->name}\" already exists. Merge into it instead, so nobody ends up in two departments with one name."]);
        }

        $before = $department->name;
        $department->forceFill(['name' => $name])->save();

        if ($before !== $department->name) {
            $this->auditLogger->handle($department->workspace, null, $actor, AuditAction::DEPARTMENT_RENAMED,
                "{$actor->name} renamed the department \"{$before}\" to \"{$department->name}\".", $department, ['before' => $before, 'after' => $department->name]);
        }

        return $department;
    }

    public function merge(Department $source, Department $target, User $actor): int
    {
        if ($source->is($target) || $source->workspace_id !== $target->workspace_id) {
            throw ValidationException::withMessages(['into' => 'Choose a different department in this workspace.']);
        }

        return DB::transaction(function () use ($source, $target, $actor) {
            $moved = Person::query()->where('department_id', $source->id)->update(['department_id' => $target->id, 'updated_at' => now()]);
            $name = $source->name;
            $source->delete();

            $this->auditLogger->handle($target->workspace, null, $actor, AuditAction::DEPARTMENT_MERGED,
                "{$actor->name} merged \"{$name}\" into \"{$target->name}\" ({$moved} ".($moved === 1 ? 'person' : 'people').' moved).', $target, ['merged' => $name, 'into' => $target->name, 'people' => $moved]);

            return $moved;
        });
    }
}
