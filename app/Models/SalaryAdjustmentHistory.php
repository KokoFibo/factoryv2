<?php

namespace App\Models;

use App\Support\PayrollEmployeeScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'salary_adjustment_batch_id',
    'karyawan_id',
    'payroll_adjustment_id',
    'source',
    'period_month',
    'payroll_method',
    'effective_on',
    'old_base_salary',
    'new_base_salary',
    'base_salary_delta',
    'old_overtime_salary',
    'new_overtime_salary',
    'overtime_salary_delta',
    'old_thr_amount',
    'new_thr_amount',
    'old_thr_period',
    'new_thr_period',
    'bonus_amount',
    'reason',
    'notes',
    'raw_data',
    'legacy_source_table',
    'legacy_payroll_id',
    'created_by',
    'created_by_name',
])]
class SalaryAdjustmentHistory extends Model
{
    public const SOURCES = [
        'bulk_import' => 'Penyesuaian Gaji',
        'employee_created' => 'Gaji Awal',
        'employee_edit' => 'Edit Employee',
        'legacy_payroll' => 'Payroll Lama',
        'periodic_adjustment' => 'Rekomendasi Gaji',
        'periodic_undo' => 'Undo Rekomendasi Gaji',
    ];

    protected function casts(): array
    {
        return [
            'old_base_salary' => 'integer',
            'new_base_salary' => 'integer',
            'base_salary_delta' => 'integer',
            'old_overtime_salary' => 'integer',
            'new_overtime_salary' => 'integer',
            'overtime_salary_delta' => 'integer',
            'old_thr_amount' => 'integer',
            'new_thr_amount' => 'integer',
            'bonus_amount' => 'integer',
            'raw_data' => 'array',
            'effective_on' => 'date',
            'legacy_payroll_id' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new PayrollEmployeeScope);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(SalaryAdjustmentBatch::class, 'salary_adjustment_batch_id');
    }

    public function karyawan(): BelongsTo
    {
        return $this->belongsTo(Karyawan::class);
    }

    public function payrollAdjustment(): BelongsTo
    {
        return $this->belongsTo(PayrollAdjustment::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
