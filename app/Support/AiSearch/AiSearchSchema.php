<?php

namespace App\Support\AiSearch;

use App\Models\User;

class AiSearchSchema
{
    public const Employee = 'employee';

    public const Attendance = 'attendance';

    /**
     * @return array<string, array<string, mixed>>
     */
    public function fields(string $scope, User $user): array
    {
        return match ($scope) {
            self::Employee => $this->employeeFields($user),
            self::Attendance => $this->attendanceFields(),
            default => throw new \InvalidArgumentException('Scope AI search tidak dikenal.'),
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function aiFields(string $scope, User $user): array
    {
        return collect($this->fields($scope, $user))
            ->map(fn (array $field, string $key): array => [
                'key' => $key,
                'label' => $field['label'],
                'type' => $field['type'],
                'filterable' => $field['filterable'],
                'sortable' => $field['sortable'],
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    public function defaultSelect(string $scope): array
    {
        return $scope === self::Employee
            ? ['nip', 'nama', 'company_name', 'department_name', 'jabatan_name', 'status_karyawan', 'pendidikan', 'jurusan', 'nama_kampus']
            : $this->attendanceTableSelect();
    }

    /**
     * @return list<string>
     */
    public function attendanceTableSelect(): array
    {
        return [
            'attendance_date',
            'employee_nip',
            'employee_name',
            'employee_status',
            'department_name',
            'jabatan_name',
            'status',
            'status_label',
            'shift',
            'shift_label',
            'schedule_label',
            'schedule_profile',
            'expected_check_in',
            'expected_check_out',
            'is_holiday_pay',
            'calendar_override_name',
            'first_in',
            'first_out',
            'first_out_day_offset',
            'second_in',
            'second_out',
            'second_in_day_offset',
            'second_out_day_offset',
            'overtime_in',
            'overtime_out',
            'overtime_in_day_offset',
            'overtime_out_day_offset',
            'raw_punch_count',
            'effective_punch_count',
            'duplicate_punch_count',
            'ignored_punch_count',
            'has_missing_punch',
            'has_duplicate_punch',
            'monthly_review_count',
            'late_minutes',
            'late_penalty_hours',
            'early_leave_minutes',
            'worked_hours',
            'overtime_hours',
            'night_shift_allowance',
            'holiday_worked_hours',
            'holiday_overtime_hours',
            'comparison_notes',
            'notes',
            'requires_review',
            'review_resolved_at',
            'review_resolved_by_name',
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function employeeFields(User $user): array
    {
        $salaryRule = (int) $user->role === 5;

        return [
            'nip' => $this->field('NIP', 'karyawans.nip', 'identifier', true, true),
            'nama' => $this->field('Nama', 'karyawans.nama', 'text', true, true),
            'email' => $this->field('Email', 'karyawans.email', 'text', true, true),
            'hp' => $this->field('No. HP', 'karyawans.hp', 'text', true, false),
            'telepon' => $this->field('Telepon', 'karyawans.telepon', 'text', true, false),
            'tempat_lahir' => $this->field('Tempat Lahir', 'karyawans.tempat_lahir', 'text', true, false),
            'tanggal_lahir' => $this->field('Tanggal Lahir', 'karyawans.tanggal_lahir', 'date', true, true),
            'gender' => $this->field('Gender', 'karyawans.gender', 'text', true, true),
            'status_pernikahan' => $this->field('Status Pernikahan', 'karyawans.status_pernikahan', 'text', true, true),
            'golongan_darah' => $this->field('Golongan Darah', 'karyawans.golongan_darah', 'text', true, false),
            'agama' => $this->field('Agama', 'karyawans.agama', 'text', true, true),
            'jenis_identitas' => $this->field('Jenis Identitas', 'karyawans.jenis_identitas', 'text', true, false),
            'alamat_identitas' => $this->field('Alamat Identitas', 'karyawans.alamat_identitas', 'text', true, false),
            'alamat_tinggal_sekarang' => $this->field('Alamat Tinggal', 'karyawans.alamat_tinggal_sekarang', 'text', true, false),
            'status_karyawan' => $this->field('Status Karyawan', 'karyawans.status_karyawan', 'karyawan_status', true, true),
            'tanggal_bergabung' => $this->field('Tanggal Bergabung', 'karyawans.tanggal_bergabung', 'date', true, true),
            'tanggal_resigned' => $this->field('Tanggal Resigned', 'karyawans.tanggal_resigned', 'date', true, true),
            'tanggal_blacklist' => $this->field('Tanggal Blacklist', 'karyawans.tanggal_blacklist', 'date', true, true),
            'outsource' => $this->field('Outsource', 'karyawans.outsource', 'text', true, true),
            'metode_penggajian' => $this->field('Metode Penggajian', 'karyawans.metode_penggajian', 'text', true, true),
            'gaji_pokok' => $this->field('Gaji Pokok', 'karyawans.gaji_pokok', 'currency', true, true, $salaryRule),
            'gaji_tetap' => $this->field('Gaji Tetap', 'karyawans.gaji_tetap', 'currency', true, true, $salaryRule),
            'gaji_overtime' => $this->field('Gaji Overtime', 'karyawans.gaji_overtime', 'currency', true, true),
            'gaji_shift_malam_satpam' => $this->field('Gaji Shift Malam', 'karyawans.gaji_shift_malam_satpam', 'currency', true, true),
            'tunjangan_jabatan' => $this->field('Tunjangan Jabatan', 'karyawans.tunjangan_jabatan', 'currency', true, true),
            'tunjangan_bahasa' => $this->field('Tunjangan Bahasa', 'karyawans.tunjangan_bahasa', 'currency', true, true),
            'tunjangan_skill' => $this->field('Tunjangan Skill', 'karyawans.tunjangan_skill', 'currency', true, true),
            'tunjangan_housing' => $this->field('Tunjangan Housing', 'karyawans.tunjangan_housing', 'currency', true, true),
            'gaji_bpjs' => $this->field('Gaji BPJS', 'karyawans.gaji_bpjs', 'currency', true, true),
            'ptkp' => $this->field('PTKP', 'karyawans.ptkp', 'text', true, true),
            'tanggungan' => $this->field('Tanggungan', 'karyawans.tanggungan', 'integer', true, true),
            'pendidikan' => $this->field('Pendidikan', 'karyawans.pendidikan', 'text', true, true),
            'jurusan' => $this->field('Jurusan', 'karyawans.jurusan', 'text', true, true),
            'nama_kampus' => $this->field('Nama Sekolah/Kampus', 'karyawans.nama_kampus', 'text', true, true),
            'company_name' => $this->field('Company', 'ai_company.name', 'text', true, true),
            'company_code' => $this->field('Kode Company', 'ai_company.code', 'text', true, true),
            'directorate_name' => $this->field('Directorate', 'ai_directorate.name', 'text', true, true),
            'department_name' => $this->field('Department', 'ai_department.name', 'text', true, true),
            'jabatan_name' => $this->field('Jabatan', 'ai_jabatan.name', 'text', true, true),
            'job_grade' => $this->field('Job Grade', 'ai_job_grade.grade', 'text', true, true),
            'job_grade_name' => $this->field('Nama Job Grade', 'ai_job_grade.grade_name', 'text', true, true),
            'etnis_name' => $this->field('Etnis', 'ai_etnis.name', 'text', true, true),
            'attendance_count' => $this->field('Jumlah Attendance', '(SELECT COUNT(*) FROM attendance_records ai_attendance WHERE ai_attendance.karyawan_id = karyawans.id)', 'integer', true, true),
            'payroll_item_count' => $this->field('Jumlah Item Payroll', '(SELECT COUNT(*) FROM payroll_items ai_payroll WHERE ai_payroll.karyawan_id = karyawans.id)', 'integer', true, true),
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function attendanceFields(): array
    {
        return [
            'attendance_date' => $this->field('Tanggal', 'attendance_records.attendance_date', 'date', true, true),
            'status' => $this->field('Status', 'attendance_records.status', 'attendance_status', true, true),
            'status_label' => $this->field('Status', 'attendance_records.status', 'attendance_status', true, true),
            'shift' => $this->field('Shift', 'attendance_records.shift', 'attendance_shift', true, true),
            'shift_label' => $this->field('Shift', 'attendance_records.shift', 'attendance_shift', true, true),
            'schedule_profile' => $this->field('Profile Jadwal', 'attendance_records.schedule_profile', 'text', true, true),
            'schedule_label' => $this->field('Jadwal', 'attendance_records.schedule_profile', 'attendance_schedule', true, true),
            'first_in' => $this->field('First In', 'attendance_records.first_in', 'time', true, true),
            'first_out' => $this->field('First Out', 'attendance_records.first_out', 'time', true, true),
            'first_out_day_offset' => $this->field('First Out Day Offset', 'attendance_records.first_out_day_offset', 'integer', true, false),
            'second_in' => $this->field('Second In', 'attendance_records.second_in', 'time', true, true),
            'second_out' => $this->field('Second Out', 'attendance_records.second_out', 'time', true, true),
            'second_in_day_offset' => $this->field('Second In Day Offset', 'attendance_records.second_in_day_offset', 'integer', true, false),
            'second_out_day_offset' => $this->field('Second Out Day Offset', 'attendance_records.second_out_day_offset', 'integer', true, false),
            'overtime_in' => $this->field('Overtime In', 'attendance_records.overtime_in', 'time', true, true),
            'overtime_out' => $this->field('Overtime Out', 'attendance_records.overtime_out', 'time', true, true),
            'overtime_in_day_offset' => $this->field('Overtime In Day Offset', 'attendance_records.overtime_in_day_offset', 'integer', true, false),
            'overtime_out_day_offset' => $this->field('Overtime Out Day Offset', 'attendance_records.overtime_out_day_offset', 'integer', true, false),
            'expected_check_in' => $this->field('Jadwal Masuk', 'attendance_records.expected_check_in', 'time', true, true),
            'expected_check_out' => $this->field('Jadwal Keluar', 'attendance_records.expected_check_out', 'time', true, true),
            'is_holiday_pay' => $this->field('Libur x2', 'attendance_records.is_holiday_pay', 'boolean', true, true),
            'last_out' => $this->field('Keluar Terakhir', 'COALESCE(attendance_records.overtime_out, attendance_records.second_out, attendance_records.first_out)', 'time', true, true),
            'worked_hours' => $this->field('Jam Kerja', 'attendance_records.worked_hours', 'decimal', true, true),
            'worked_days' => $this->field('Hari Kerja', 'attendance_records.worked_days', 'decimal', true, true),
            'overtime_hours' => $this->field('Jam Lembur', 'attendance_records.overtime_hours', 'decimal', true, true),
            'holiday_worked_hours' => $this->field('Jam Kerja Libur', 'attendance_records.holiday_worked_hours', 'decimal', true, true),
            'holiday_overtime_hours' => $this->field('Jam Lembur Libur', 'attendance_records.holiday_overtime_hours', 'decimal', true, true),
            'night_shift_allowance' => $this->field('Allowance Shift Malam', 'attendance_records.night_shift_allowance', 'decimal', true, true),
            'late_minutes' => $this->field('Menit Terlambat', 'attendance_records.late_minutes', 'integer', true, true),
            'late_penalty_hours' => $this->field('Potongan Terlambat', 'attendance_records.late_penalty_hours', 'decimal', true, true),
            'early_leave_minutes' => $this->field('Menit Pulang Awal', 'attendance_records.early_leave_minutes', 'integer', true, true),
            'raw_punch_count' => $this->field('Jumlah Punch', 'attendance_records.raw_punch_count', 'integer', true, true),
            'effective_punch_count' => $this->field('Punch Efektif', 'attendance_records.effective_punch_count', 'integer', true, true),
            'duplicate_punch_count' => $this->field('Punch Ganda', 'attendance_records.duplicate_punch_count', 'integer', true, true),
            'ignored_punch_count' => $this->field('Punch Diabaikan', 'attendance_records.ignored_punch_count', 'integer', true, true),
            'has_missing_punch' => $this->field('Punch Tidak Lengkap', 'attendance_records.has_missing_punch', 'boolean', true, true),
            'has_duplicate_punch' => $this->field('Punch Ganda', 'attendance_records.has_duplicate_punch', 'boolean', true, true),
            'requires_review' => $this->field('Perlu Review', 'attendance_records.requires_review', 'boolean', true, true),
            'monthly_review_count' => $this->field(
                'Review bulan ini',
                '(SELECT COUNT(*) FROM attendance_records monthly_reviews WHERE monthly_reviews.karyawan_id = attendance_records.karyawan_id AND (monthly_reviews.requires_review = 1 OR monthly_reviews.review_resolved_at IS NOT NULL) AND YEAR(monthly_reviews.attendance_date) = YEAR(attendance_records.attendance_date) AND MONTH(monthly_reviews.attendance_date) = MONTH(attendance_records.attendance_date))',
                'integer',
                true,
                true,
            ),
            'comparison_notes' => $this->field('Catatan Perbandingan', 'attendance_records.comparison_notes', 'text', true, false),
            'notes' => $this->field('Catatan', 'attendance_records.notes', 'text', true, false),
            'review_resolved_at' => $this->field('Review Selesai', 'attendance_records.review_resolved_at', 'datetime', true, true),
            'employee_status' => $this->field('Status Karyawan', 'employees.status_karyawan', 'karyawan_status', true, true),
            'employee_nip' => $this->field('NIP', 'employees.nip', 'identifier', true, true),
            'employee_name' => $this->field('Karyawan', 'employees.nama', 'text', true, true),
            'company_name' => $this->field('Company', 'ai_company.name', 'text', true, true),
            'directorate_name' => $this->field('Directorate', 'ai_directorate.name', 'text', true, true),
            'department_name' => $this->field('Department', 'ai_department.name', 'text', true, true),
            'jabatan_name' => $this->field('Jabatan', 'ai_jabatan.name', 'text', true, true),
            'import_filename' => $this->field('File Import', 'ai_import.original_filename', 'text', true, true),
            'import_date' => $this->field('Tanggal Import', 'ai_import.attendance_date', 'date', true, true),
            'calendar_override_name' => $this->field('Nama Pengecualian Kalender', 'ai_calendar.name', 'text', true, true),
            'recorded_by_name' => $this->field('Dicatat Oleh', 'ai_recorder.name', 'text', true, true),
            'review_resolved_by_name' => $this->field('Review Oleh', 'ai_reviewer.name', 'text', true, true),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function field(
        string $label,
        string $expression,
        string $type,
        bool $filterable,
        bool $sortable,
        bool $restricted = false,
    ): array {
        return compact('label', 'expression', 'type', 'filterable', 'sortable', 'restricted');
    }
}
