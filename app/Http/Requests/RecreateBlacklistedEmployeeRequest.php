<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RecreateBlacklistedEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('access-developer-settings') ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }
}
