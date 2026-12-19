<?php

declare(strict_types=1);

namespace App\Modules\People\Http\Requests;

use App\Modules\People\Models\Person;
use Illuminate\Foundation\Http\FormRequest;

final class PlacePeopleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('organize', [Person::class, $this->route('workspace')]) ?? false;
    }

    public function rules(): array
    {
        return [
            'people' => ['required', 'array', 'min:1', 'max:200'],
            'people.*' => ['string', 'ulid'],
            'set_department' => ['required', 'boolean'],
            'department' => ['nullable', 'string', 'ulid'],
            'new_department' => ['nullable', 'string', 'min:2', 'max:80'],
            'set_title' => ['required', 'boolean'],
            'title' => ['nullable', 'string', 'max:120'],
        ];
    }

    protected function prepareForValidation(): void
    {
        foreach (['department', 'new_department', 'title'] as $field) {
            if (is_string($this->input($field)) && trim($this->input($field)) === '') {
                $this->merge([$field => null]);
            }
        }
    }
}
