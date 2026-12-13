<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'leave_request_id',
    'actor_type',
    'actor_nip',
    'actor_user_id',
    'action',
    'from_status',
    'to_status',
    'note',
])]
class LeaveRequestApproval extends Model
{
    protected function casts(): array
    {
        return [
            'actor_nip' => 'integer',
        ];
    }

    public function leaveRequest(): BelongsTo
    {
        return $this->belongsTo(LeaveRequest::class);
    }
}
