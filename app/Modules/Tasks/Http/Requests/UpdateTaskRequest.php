<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

use App\Models\User;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Models\Sprint;
use App\Modules\Tasks\Data\StoreTaskData;
use App\Modules\Tasks\Models\Task;
use App\UserRole;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->task()) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'min:2', 'max:150'],
            'description' => ['nullable', 'string', 'max:5000'],
            'assigned_to' => ['nullable', 'integer'],
            'due_date' => ['nullable', 'date'],
            'estimate_minutes' => ['nullable', 'integer', 'min:1', 'max:60000'],
            'sprint_id' => ['nullable', 'integer'],
        ];
    }

    public function withValidator(mixed $validator): void
    {
        $validator->after(function ($validator) {
            $sprintId = $this->input('sprint_id');

            if ($sprintId !== null && ! Sprint::query()
                ->whereKey((int) $sprintId)
                ->where('project_id', $this->project()->id)
                ->exists()) {
                $validator->errors()->add('sprint_id', 'That sprint does not belong to this project.');
            }

            $assignedTo = $this->input('assigned_to');

            if ($assignedTo === null) {
                return;
            }

            $assignee = User::find($assignedTo);
            $project = $this->task()->project;

            $isAssignable = $assignee !== null
                && ($project->workspace->userHasAtLeast($assignee, UserRole::ADMIN) || $project->hasMember($assignee));

            if (! $isAssignable) {
                $validator->errors()->add('assigned_to', 'The assignee must be a member of this project.');
            }
        });
    }

    public function task(): Task
    {
        return $this->route('task');
    }

    public function project(): Project
    {
        return $this->route('project');
    }

    public function toDTO(): StoreTaskData
    {
        return StoreTaskData::from($this->validated());
    }
}
