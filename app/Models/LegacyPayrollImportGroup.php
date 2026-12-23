<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'imported_by',
    'total_files',
    'processed_files',
    'completed_files',
    'failed_files',
    'progress_percent',
    'status',
    'current_filename',
    'progress_message',
    'error_message',
    'started_at',
    'completed_at',
])]
class LegacyPayrollImportGroup extends Model
{
    /** @use HasFactory<\Database\Factories\LegacyPayrollImportGroupFactory> */
    use HasFactory;

    public const STATUS_QUEUED = 'queued';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_FAILED = 'failed';

    public const STATUS_LABELS = [
        self::STATUS_QUEUED => 'Menunggu antrean',
        self::STATUS_PROCESSING => 'Diproses',
        self::STATUS_COMPLETED => 'Selesai',
        self::STATUS_PARTIAL => 'Selesai dengan kegagalan',
        self::STATUS_FAILED => 'Gagal',
    ];

    protected function casts(): array
    {
        return [
            'total_files' => 'integer',
            'processed_files' => 'integer',
            'completed_files' => 'integer',
            'failed_files' => 'integer',
            'progress_percent' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function importer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }

    public function batches(): HasMany
    {
        return $this->hasMany(LegacyPayrollBatch::class, 'legacy_payroll_import_group_id');
    }
}
