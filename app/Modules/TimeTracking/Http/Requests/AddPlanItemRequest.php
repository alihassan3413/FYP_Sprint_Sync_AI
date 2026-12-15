<?php

declare(strict_types=1);

namespace App\Modules\TimeTracking\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class AddPlanItemRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'task' => ['nullable', 'string', 'ulid', 'required_without:title'],
            'title' => ['nullable', 'string', 'min:2', 'max:200', 'required_without:task'],
        ];
    }

    public function messages(): array
    {
        return [
            'task.required_without' => 'Pick a task or write what you will work on.',
            'title.required_without' => 'Pick a task or write what you will work on.',
        ];
    }
}
