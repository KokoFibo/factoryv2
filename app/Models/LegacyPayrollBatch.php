<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'legacy_payroll_import_group_id',
    'period_month',
    'original_filename',
    'stored_path',
    'file_checksum',
    'source_sheet',
    'status',
    'is_paid',
    'paid_at',
    'row_count',
    'employee_count',
    'total_salary',
    'pph21_total',
    'calculated_pph21_total',
    'progress_percent',
    'processed_rows',
    'progress_message',
    'error_message',
    'imported_by',
    'started_at',
    'completed_at',
    'superseded_at',
])]
class LegacyPayrollBatch extends Model
{
    /** @use HasFactory<\Database\Factories\LegacyPayrollBatchFactory> */
    use HasFactory;

    public const STATUS_QUEUED = 'queued';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SUPERSEDED = 'superseded';

    public const STATUS_LABELS = [
        self::STATUS_QUEUED => 'Dalam antrean',
        self::STATUS_PROCESSING => 'Diproses',
        self::STATUS_COMPLETED => 'Selesai / Dibayar',
        self::STATUS_FAILED => 'Gagal',
        self::STATUS_SUPERSEDED => 'Diganti versi baru',
    ];

    protected function casts(): array
    {
        return [
            'is_paid' => 'boolean',
            'row_count' => 'integer',
            'employee_count' => 'integer',
            'total_salary' => 'decimal:4',
            'pph21_total' => 'integer',
            'calculated_pph21_total' => 'integer',
            'progress_percent' => 'integer',
            'processed_rows' => 'integer',
            'paid_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'superseded_at' => 'datetime',
        ];
    }

    public function records(): HasMany
    {
        return $this->hasMany(LegacyPayrollRecord::class, 'legacy_payroll_batch_id');
    }

    public function importGroup(): BelongsTo
    {
        return $this->belongsTo(LegacyPayrollImportGroup::class, 'legacy_payroll_import_group_id');
    }

    public function importer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }
}
