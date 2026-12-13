<?php

namespace App\Http\Requests;

use App\Enums\KaryawanStatus;
use App\Models\Karyawan;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReinstateEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $employee = $this->route('karyawan');
        $user = $this->user();

        return $employee instanceof Karyawan
            && $user instanceof User
            && $user->can('update', $employee)
            && (int) $user->role >= 5;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        /** @var Karyawan $employee */
        $employee = $this->route('karyawan');
        $activeFromRules = ['required', 'date'];
        $earliestActiveDate = $employee->tanggal_resigned ?? $employee->tanggal_blacklist;

        if ($earliestActiveDate !== null) {
            $activeFromRules[] = 'after_or_equal:'.$earliestActiveDate->toDateString();
        }

        return [
            'new_email' => [
                'required',
                'email',
                'max:255',
                Rule::unique('karyawans', 'email')->ignore($employee->id),
                function (string $attribute, mixed $value, Closure $fail): void {
                    $exists = User::query()
                        ->whereRaw('LOWER(email) = ?', [mb_strtolower(trim((string) $value))])
                        ->exists();

                    if ($exists) {
                        $fail('Email sudah digunakan oleh user aplikasi payroll.');
                    }
                },
            ],
            'target_status' => [
                'required',
                Rule::in([KaryawanStatus::Pkwt->value, KaryawanStatus::Pkwtt->value]),
            ],
            'active_from' => $activeFromRules,
            'reason' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
