<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'legacy_payroll_batch_id',
    'source_row_number',
    'legacy_employee_id',
    'employee_name',
    'bank_name',
    'bank_account_number',
    'position_name',
    'company_name',
    'directorate_name',
    'department_name',
    'payroll_method',
    'employment_status',
    'ptkp',
    'ter',
    'rate_percent',
    'taxable_income',
    'source_pph21',
    'summary_pph21',
    'calculated_pph21',
    'pph21_difference',
    'net_total',
    'validation_status',
    'validation_notes',
    'nik',
    'npwp',
    'payload',
])]
class LegacyPayrollRecord extends Model
{
    /** @use HasFactory<\Database\Factories\LegacyPayrollRecordFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'source_row_number' => 'integer',
            'rate_percent' => 'decimal:4',
            'taxable_income' => 'decimal:4',
            'source_pph21' => 'integer',
            'summary_pph21' => 'integer',
            'calculated_pph21' => 'integer',
            'pph21_difference' => 'integer',
            'net_total' => 'decimal:4',
            'bank_account_number' => 'encrypted',
            'nik' => 'encrypted',
            'npwp' => 'encrypted',
            'payload' => 'array',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(LegacyPayrollBatch::class, 'legacy_payroll_batch_id');
    }
}
