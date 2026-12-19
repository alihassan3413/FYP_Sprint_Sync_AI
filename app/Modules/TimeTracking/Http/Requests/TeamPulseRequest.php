<?php

declare(strict_types=1);

namespace App\Modules\TimeTracking\Http\Requests;

use App\Modules\TimeTracking\Services\TeamPulse;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class TeamPulseRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'status' => ['nullable', Rule::in(TeamPulse::FILTERS)],
            'search' => ['nullable', 'string', 'max:100'],
            'person' => ['nullable', 'string', 'ulid'],
            'department' => ['nullable', 'string', 'regex:/^(none|[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26})$/'],
            'view' => ['nullable', 'in:list,departments'],
        ];
    }

    /**
     * @return array{status: string, search: string|null, department: string|null, view: string}
     */
    public function filters(): array
    {
        return [
            'status' => $this->validated('status') ?? 'all',
            'search' => trim((string) $this->validated('search')) ?: null,
            'department' => $this->validated('department'),
            'view' => $this->validated('view') ?? 'list',
        ];
    }
}
