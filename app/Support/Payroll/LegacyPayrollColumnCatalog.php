<?php

namespace App\Support\Payroll;

class LegacyPayrollColumnCatalog
{
    /**
     * @var list<array{key: string, source_header: string, display_header: string, type: string, width: int}>
     */
    private const Columns = [
        ['key' => 'legacy_employee_id', 'source_header' => 'ID Karyawan', 'display_header' => 'ID Karyawan', 'type' => 'text', 'width' => 100],
        ['key' => 'employee_name', 'source_header' => 'Nama Karyawan', 'display_header' => 'Nama Karyawan', 'type' => 'text', 'width' => 220],
        ['key' => 'bank_name', 'source_header' => 'Bank', 'display_header' => 'Bank', 'type' => 'text', 'width' => 110],
        ['key' => 'bank_account_number', 'source_header' => 'No. Rekening', 'display_header' => 'No. Rekening', 'type' => 'text', 'width' => 170],
        ['key' => 'position_name', 'source_header' => 'Jabatan', 'display_header' => 'Jabatan', 'type' => 'text', 'width' => 190],
        ['key' => 'company_name', 'source_header' => 'Company', 'display_header' => 'Company', 'type' => 'text', 'width' => 100],
        ['key' => 'directorate_name', 'source_header' => 'Directorate', 'display_header' => 'Directorate', 'type' => 'text', 'width' => 220],
        ['key' => 'department_name', 'source_header' => 'Department', 'display_header' => 'Department', 'type' => 'text', 'width' => 170],
        ['key' => 'payroll_method', 'source_header' => 'Metode Penggajian', 'display_header' => 'Metode Penggajian', 'type' => 'text', 'width' => 160],
        ['key' => 'work_days', 'source_header' => 'Total Hari Kerja', 'display_header' => 'Total Hari Kerja', 'type' => 'decimal', 'width' => 130],
        ['key' => 'worked_hours', 'source_header' => 'Total Jam Kerja (Bersih)', 'display_header' => 'Total Jam Kerja (Bersih)', 'type' => 'decimal', 'width' => 180],
        ['key' => 'overtime_hours', 'source_header' => 'Total Jam Lembur', 'display_header' => 'Total Jam Lembur', 'type' => 'decimal', 'width' => 140],
        ['key' => 'holiday_work_hours', 'source_header' => 'Total Jam Kerja Libur', 'display_header' => 'Total Jam Kerja Libur', 'type' => 'decimal', 'width' => 170],
        ['key' => 'holiday_overtime_hours', 'source_header' => 'Total Jam Lembur Libur', 'display_header' => 'Total Jam Lembur Libur', 'type' => 'decimal', 'width' => 180],
        ['key' => 'late_hours', 'source_header' => 'Jumlah Jam Terlambat', 'display_header' => 'Jumlah Jam Terlambat', 'type' => 'decimal', 'width' => 170],
        ['key' => 'night_shift_units', 'source_header' => 'Tambahan Shift Malam', 'display_header' => 'Tambahan Shift Malam', 'type' => 'decimal', 'width' => 180],
        ['key' => 'base_salary', 'source_header' => 'Gaji Pokok', 'display_header' => 'Gaji Pokok', 'type' => 'money', 'width' => 150],
        ['key' => 'overtime_rate', 'source_header' => 'Gaji Lembur', 'display_header' => 'Gaji Lembur', 'type' => 'money', 'width' => 145],
        ['key' => 'holiday_salary', 'source_header' => 'Gaji Libur', 'display_header' => 'Gaji Libur', 'type' => 'money', 'width' => 140],
        ['key' => 'bonus_meal', 'source_header' => 'Bonus/U.Makan', 'display_header' => 'Bonus/U.Makan', 'type' => 'money', 'width' => 150],
        ['key' => 'thr', 'source_header' => 'THR', 'display_header' => 'THR', 'type' => 'money', 'width' => 130],
        ['key' => 'one_time_deduction', 'source_header' => 'Potongan 1X', 'display_header' => 'Potongan 1X', 'type' => 'money', 'width' => 145],
        ['key' => 'total_noscan', 'source_header' => 'Total NoScan', 'display_header' => 'Total NoScan', 'type' => 'money', 'width' => 140],
        ['key' => 'late_absence_penalty', 'source_header' => 'Denda Lupa Absen', 'display_header' => 'Denda Lupa Absen', 'type' => 'money', 'width' => 165],
        ['key' => 'resigned_penalty', 'source_header' => 'Denda Resigned', 'display_header' => 'Denda Resigned', 'type' => 'money', 'width' => 155],
        ['key' => 'dependents', 'source_header' => 'Tanggungan', 'display_header' => 'Tanggungan', 'type' => 'number', 'width' => 125],
        ['key' => 'water_fee', 'source_header' => 'Iuran Air', 'display_header' => 'Iuran Air', 'type' => 'money', 'width' => 130],
        ['key' => 'locker_fee', 'source_header' => 'Iuran Locker', 'display_header' => 'Iuran Locker', 'type' => 'money', 'width' => 140],
        ['key' => 'employment_status', 'source_header' => 'Status Karyawan', 'display_header' => 'Status Karyawan', 'type' => 'text', 'width' => 135],
        ['key' => 'bpjs_salary', 'source_header' => 'Gaji BPJS', 'display_header' => 'Gaji BPJS', 'type' => 'money', 'width' => 140],
        ['key' => 'employee_jht', 'source_header' => 'JHT', 'display_header' => 'JHT Karyawan', 'type' => 'money', 'width' => 140],
        ['key' => 'employee_jp', 'source_header' => 'JP', 'display_header' => 'JP Karyawan', 'type' => 'money', 'width' => 140],
        ['key' => 'employee_jkk_enabled', 'source_header' => 'JKK', 'display_header' => 'JKK Karyawan', 'type' => 'boolean', 'width' => 140],
        ['key' => 'employee_jkm_enabled', 'source_header' => 'JKM', 'display_header' => 'JKM Karyawan', 'type' => 'boolean', 'width' => 140],
        ['key' => 'employee_health', 'source_header' => 'Kesehatan', 'display_header' => 'Kesehatan Karyawan', 'type' => 'money', 'width' => 175],
        ['key' => 'company_jht', 'source_header' => 'JHT', 'display_header' => 'JHT Perusahaan', 'type' => 'money', 'width' => 140],
        ['key' => 'company_jp', 'source_header' => 'JP', 'display_header' => 'JP Perusahaan', 'type' => 'money', 'width' => 140],
        ['key' => 'company_jkk', 'source_header' => 'JKK', 'display_header' => 'JKK Perusahaan', 'type' => 'money', 'width' => 140],
        ['key' => 'company_jkm', 'source_header' => 'JKM', 'display_header' => 'JKM Perusahaan', 'type' => 'money', 'width' => 140],
        ['key' => 'company_health', 'source_header' => 'Kesehatan', 'display_header' => 'Kesehatan Perusahaan', 'type' => 'money', 'width' => 185],
        ['key' => 'taxable_income', 'source_header' => 'Total BPJS', 'display_header' => 'Total BPJS', 'type' => 'money', 'width' => 155],
        ['key' => 'ptkp', 'source_header' => 'PTKP', 'display_header' => 'PTKP', 'type' => 'text', 'width' => 90],
        ['key' => 'ter', 'source_header' => 'TER', 'display_header' => 'TER', 'type' => 'text', 'width' => 80],
        ['key' => 'rate_percent', 'source_header' => 'Rate', 'display_header' => 'Rate', 'type' => 'percent', 'width' => 90],
        ['key' => 'source_pph21', 'source_header' => 'Pph21', 'display_header' => 'PPh 21 Dibayar', 'type' => 'money', 'width' => 150],
        ['key' => 'net_total', 'source_header' => 'Total', 'display_header' => 'Total', 'type' => 'money', 'width' => 150],
    ];

    /**
     * @return list<array{index: int, letter: string, key: string, source_header: string, display_header: string, type: string, width: int}>
     */
    public static function columns(): array
    {
        return collect(self::Columns)
            ->values()
            ->map(fn (array $column, int $index): array => [
                'index' => $index,
                'letter' => self::columnName($index + 1),
                ...$column,
            ])
            ->all();
    }

    /**
     * @return list<string>
     */
    public static function headers(): array
    {
        return array_column(self::Columns, 'source_header');
    }

    /**
     * @return list<string>
     */
    public static function sensitiveKeys(): array
    {
        return ['bank_account_number'];
    }

    private static function columnName(int $number): string
    {
        $name = '';

        while ($number > 0) {
            $number--;
            $name = chr(65 + ($number % 26)).$name;
            $number = intdiv($number, 26);
        }

        return $name;
    }
}
