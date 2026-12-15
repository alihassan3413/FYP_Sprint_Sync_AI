<?php

declare(strict_types=1);

namespace App\Modules\TimeTracking\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class PlanBlockersRequest extends FormRequest
{
    public function rules(): array
    {
        return ['blockers' => ['nullable', 'string', 'max:1000']];
    }
}
