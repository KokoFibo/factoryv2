<?php

namespace App\Http\Requests;

use App\Enums\KaryawanStatus;
use App\Models\Karyawan;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BulkEmployeeStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var User|null $user */
        $user = $this->user();

        return $user?->can('viewAny', Karyawan::class) ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'employee_ids' => ['required', 'array', 'min:1'],
            'employee_ids.*' => ['required', 'string', 'uuid', 'distinct'],
            'status' => [
                'required',
                Rule::in([
                    KaryawanStatus::Resigned->value,
                    KaryawanStatus::Blacklist->value,
                ]),
            ],
        ];
    }
}
