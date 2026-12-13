<?php

namespace App\Http\Requests;

use App\Enums\KaryawanStatus;
use App\Enums\OutsourceType;
use App\Enums\PayrollMethod;
use App\Models\Karyawan;
use App\Models\User;
use App\Support\AdminSalaryVisibility;
use App\Support\KaryawanOptions;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveKaryawanRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (blank($this->input('outsource'))) {
            $this->merge(['outsource' => OutsourceType::Os->value]);
        }
    }

    public function authorize(): bool
    {
        /** @var User|null $user */
        $user = $this->user();
        $karyawan = $this->route('karyawan');

        if ($karyawan instanceof Karyawan) {
            return $user?->can('update', $karyawan) ?? false;
        }

        return $user?->can('create', Karyawan::class) ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $karyawan = $this->route('karyawan');
        $karyawanId = $karyawan instanceof Karyawan ? $karyawan->getKey() : null;
        $salaryRestricted = $karyawan instanceof Karyawan
            && $this->user() instanceof User
            && app(AdminSalaryVisibility::class)->shouldMaskSalary($karyawan, $this->user());

        return [
            'nama' => ['required', 'string', 'max:255'],
            'email' => [
                'nullable',
                'email',
                'max:255',
                Rule::unique('karyawans', 'email')->ignore($karyawanId),
                function (string $attribute, mixed $value, Closure $fail) use ($karyawan): void {
                    if ($value === null) {
                        return;
                    }

                    if (
                        $karyawan instanceof Karyawan
                        && strcasecmp(trim((string) $karyawan->email), trim((string) $value)) === 0
                    ) {
                        return;
                    }

                    $isApplicationUser = User::query()
                        ->whereRaw('LOWER(email) = ?', [mb_strtolower(trim((string) $value))])
                        ->exists();

                    if ($isApplicationUser) {
                        $fail('Email ini terdaftar sebagai user aplikasi, bukan karyawan.');
                    }
                },
            ],
            'hp' => ['nullable', 'string', 'max:30'],
            'telepon' => ['nullable', 'string', 'max:30'],
            'tempat_lahir' => ['nullable', 'string', 'max:255'],
            'tanggal_lahir' => ['nullable', 'date', 'before:today'],
            'gender' => ['nullable', Rule::in(['Laki-laki', 'Perempuan'])],
            'status_pernikahan' => ['nullable', Rule::in(KaryawanOptions::MARITAL_STATUSES)],
            'golongan_darah' => ['nullable', Rule::in(['A', 'B', 'AB', 'O'])],
            'agama' => ['nullable', Rule::in(KaryawanOptions::AGAMA)],
            'etnis_id' => ['nullable', 'integer', 'exists:etnis,id'],
            'jenis_identitas' => ['nullable', Rule::in(['KTP', 'SIM', 'Paspor'])],
            'no_identitas' => Rule::when(
                $this->input('jenis_identitas') === 'KTP',
                ['required', 'string', 'digits:16'],
                ['nullable', 'string', 'max:50'],
            ),
            'alamat_identitas' => ['nullable', 'string', 'max:255'],
            'alamat_tinggal_sekarang' => ['nullable', 'string', 'max:255'],
            'status_karyawan' => ['required', Rule::enum(KaryawanStatus::class)],
            'tanggal_bergabung' => ['nullable', 'date'],
            'tanggal_resigned' => [
                'nullable',
                'date',
                Rule::requiredIf($this->input('status_karyawan') === KaryawanStatus::Resigned->value),
            ],
            'tanggal_blacklist' => [
                'nullable',
                'date',
                Rule::requiredIf($this->input('status_karyawan') === KaryawanStatus::Blacklist->value),
            ],
            'company_id' => ['required', 'integer', 'exists:companies,id'],
            'directorate_id' => ['nullable', 'integer', 'exists:directorates,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'jabatan_id' => ['nullable', 'integer', 'exists:jabatans,id'],
            'job_grade_id' => ['nullable', 'integer', 'exists:job_grades,id'],
            'outsource' => ['required', Rule::enum(OutsourceType::class)],
            'leave_supervisor_nip' => [
                'nullable',
                'integer',
                'min:1',
                Rule::exists('karyawans', 'nip')->whereIn(
                    'status_karyawan',
                    KaryawanStatus::valuesForFilter('active'),
                ),
                Rule::notIn([$karyawan instanceof Karyawan ? $karyawan->nip : null]),
            ],
            'leave_manager_nip' => [
                'nullable',
                'integer',
                'min:1',
                Rule::exists('karyawans', 'nip')->whereIn(
                    'status_karyawan',
                    KaryawanStatus::valuesForFilter('active'),
                ),
                Rule::notIn([$karyawan instanceof Karyawan ? $karyawan->nip : null]),
                Rule::notIn([(int) $this->input('leave_supervisor_nip')]),
            ],
            'nama_bank' => ['nullable', Rule::in(KaryawanOptions::BANKS)],
            'nomor_rekening' => [
                'nullable',
                'string',
                Rule::when(
                    $this->input('nama_bank') === 'BRI',
                    ['digits:15'],
                    ['max:30'],
                ),
                function (string $attribute, mixed $value, Closure $fail) use ($karyawan): void {
                    $hash = karyawan_blind_index($value);

                    if ($hash === null) {
                        return;
                    }

                    $duplicateExists = Karyawan::query()
                        ->where('nomor_rekening_hash', $hash)
                        ->when(
                            $karyawan instanceof Karyawan,
                            fn ($query) => $query->where('id', '!=', $karyawan->id),
                        )
                        ->exists();

                    if ($duplicateExists) {
                        $fail('Nomor rekening sudah digunakan.');
                    }
                },
            ],
            'metode_penggajian' => ['required', Rule::enum(PayrollMethod::class)],
            'gaji_pokok' => [$salaryRestricted ? 'nullable' : 'required', 'integer', 'min:0'],
            'gaji_tetap' => ['nullable', 'integer', 'min:0'],
            'gaji_overtime' => ['required', 'integer', 'min:0'],
            'gaji_shift_malam_satpam' => ['nullable', 'integer', 'min:0'],
            'bonus' => ['nullable', 'integer', 'min:0'],
            'thr_amount' => ['nullable', 'integer', 'min:0'],
            'thr_period' => ['nullable', 'date_format:Y-m', 'required_with:thr_amount'],
            'tunjangan_jabatan' => ['nullable', 'integer', 'min:0'],
            'tunjangan_bahasa' => ['nullable', 'integer', 'min:0'],
            'tunjangan_skill' => ['nullable', 'integer', 'min:0'],
            'tunjangan_lembur_sabtu' => ['nullable', 'integer', 'min:0'],
            'tunjangan_lama_kerja' => ['nullable', 'integer', 'min:0'],
            'tunjangan_housing' => ['nullable', 'integer', 'min:0'],
            'iuran_air' => ['nullable', 'integer', 'min:0'],
            'denda' => ['nullable', 'integer', 'min:0'],
            'iuran_locker' => ['nullable', 'integer', 'min:0'],
            'gaji_bpjs' => ['nullable', 'integer', 'min:0'],
            'potongan_jht' => ['boolean'],
            'potongan_jp' => ['boolean'],
            'potongan_jkk' => ['boolean'],
            'potongan_jkm' => ['boolean'],
            'potongan_kesehatan' => ['boolean'],
            'no_npwp' => ['nullable', 'string', 'digits:16'],
            'ptkp' => ['nullable', Rule::in(array_keys(KaryawanOptions::PTKP))],
            'nama_contact_darurat' => ['nullable', 'string', 'max:255'],
            'nama_contact_darurat_2' => ['nullable', 'string', 'max:255'],
            'contact_darurat_1' => ['nullable', 'string', 'max:30'],
            'contact_darurat_2' => ['nullable', 'string', 'max:30'],
            'hubungan_1' => ['nullable', 'string', 'max:50'],
            'hubungan_2' => ['nullable', 'string', 'max:50'],
            'tanggungan' => ['nullable', 'integer', 'min:0'],
            'pendidikan' => ['nullable', Rule::in(KaryawanOptions::PENDIDIKAN)],
            'jurusan' => ['nullable', 'string', 'max:100'],
            'nama_kampus' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $employee = $this->route('karyawan');

                if (! $employee instanceof Karyawan || $validator->errors()->hasAny(['email', 'status_karyawan'])) {
                    return;
                }

                $oldEmail = mb_strtolower(trim((string) $employee->email));
                $newEmail = mb_strtolower(trim((string) $this->input('email')));
                $targetStatus = KaryawanStatus::tryFrom((string) $this->input('status_karyawan'));

                if (
                    $oldEmail !== $newEmail
                    && (
                        ! $employee->status_karyawan?->supportsEmailChange()
                        || ! $targetStatus?->supportsEmailChange()
                    )
                ) {
                    $validator->errors()->add(
                        'email',
                        'Email hanya dapat diubah untuk karyawan PKWT, PKWTT, atau Dirumahkan.',
                    );
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'nomor_rekening.digits' => 'Nomor rekening BRI harus tepat 15 digit angka.',
            'no_npwp.digits' => 'Nomor NPWP harus tepat 16 digit angka.',
            'no_identitas.digits' => 'Nomor KTP harus tepat 16 digit angka.',
        ];
    }
}
