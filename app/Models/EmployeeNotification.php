<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'notification_campaign_id',
    'karyawan_id',
    'read_at',
    'push_status',
    'pushed_at',
    'push_error',
])]
class EmployeeNotification extends Model
{
    public const PUSH_PENDING = 'pending';

    public const PUSH_SENT = 'sent';

    public const PUSH_FAILED = 'failed';

    public const PUSH_SKIPPED = 'skipped';

    protected function casts(): array
    {
        return [
            'read_at' => 'datetime',
            'pushed_at' => 'datetime',
        ];
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(NotificationCampaign::class, 'notification_campaign_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Karyawan::class, 'karyawan_id');
    }
}
