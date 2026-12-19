<?php

declare(strict_types=1);

namespace App\Modules\People\Http\Controllers;

use App\Modules\People\Actions\ManageDepartmentsAction;
use App\Modules\People\Actions\PlacePeopleAction;
use App\Modules\People\Actions\ResolveDepartmentAction;
use App\Modules\People\Http\Requests\PlacePeopleRequest;
use App\Modules\People\Models\Department;
use App\Modules\People\Models\Person;
use App\Modules\Workspace\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class DepartmentController
{
    public function place(PlacePeopleRequest $request, Workspace $workspace, PlacePeopleAction $place, ResolveDepartmentAction $resolve): RedirectResponse
    {
        $people = $workspace->people()->whereIn('people.public_id', $request->validated('people'))->with('department')->get();
        $changes = [];

        if ($request->boolean('set_department')) {
            $changes['department'] = match (true) {
                $request->filled('new_department') => $resolve->handle($workspace, $request->validated('new_department'), $request->user()),
                $request->filled('department') => $this->department($workspace, $request->validated('department')),
                default => null,
            };
        }

        if ($request->boolean('set_title')) {
            $changes['title'] = $request->validated('title');
        }

        $changed = $place->handle($workspace, $people, $changes, $request->user());

        return back()->with('success', $changed === 0 ? 'Nothing changed.' : "Updated {$changed} ".($changed === 1 ? 'person.' : 'people.'));
    }

    public function rename(Request $request, Workspace $workspace, string $department, ManageDepartmentsAction $action): RedirectResponse
    {
        abort_unless($request->user()->can('organize', [Person::class, $workspace]), 403);
        $validated = $request->validate(['name' => ['required', 'string', 'min:2', 'max:80']]);
        $action->rename($this->department($workspace, $department), $validated['name'], $request->user());

        return back()->with('success', 'Department renamed.');
    }

    public function merge(Request $request, Workspace $workspace, string $department, ManageDepartmentsAction $action): RedirectResponse
    {
        abort_unless($request->user()->can('organize', [Person::class, $workspace]), 403);
        $validated = $request->validate(['into' => ['required', 'string', 'ulid']]);
        $moved = $action->merge($this->department($workspace, $department), $this->department($workspace, $validated['into']), $request->user());

        return back()->with('success', "Merged. {$moved} ".($moved === 1 ? 'person' : 'people').' moved.');
    }

    private function department(Workspace $workspace, string $publicId): Department
    {
        return $workspace->departments()->where('public_id', $publicId)->first()
            ?? throw ValidationException::withMessages(['department' => 'Choose a department in this workspace.']);
    }
}
