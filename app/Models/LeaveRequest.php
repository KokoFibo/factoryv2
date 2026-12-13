<?php

namespace App\Models;

use App\Support\PayrollEmployeeScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'karyawan_id',
    'external_request_id',
    'source',
    'status',
    'type',
    'starts_on',
    'ends_on',
    'total_days',
    'reason',
    'notes',
    'attachment_path',
    'attachment_name',
    'requested_by_nip',
    'supervisor_nip',
    'manager_nip',
    'rejected_by_role',
    'rejected_by_nip',
    'rejection_note',
    'approved_at',
    'rejected_at',
    'created_by',
    'updated_by',
    'use_annual_leave',
    'annual_leave_days',
    'unpaid_absence_days',
    'payroll_status',
    'balance_year',
])]
class LeaveRequest extends Model
{
    public const TYPES = [
        'leave' => 'Cuti',
        'sick' => 'Sakit',
        'permission' => 'Izin',
    ];

    public const STATUSES = [
        'pending_supervisor' => 'Menunggu Supervisor',
        'pending_manager' => 'Menunggu Manager',
        'pending_hr' => 'Menunggu HR',
        'approved' => 'Disetujui',
        'rejected' => 'Ditolak',
        'cancelled' => 'Dibatalkan',
    ];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'total_days' => 'integer',
            'use_annual_leave' => 'boolean',
            'annual_leave_days' => 'decimal:1',
            'unpaid_absence_days' => 'decimal:1',
            'balance_year' => 'integer',
            'requested_by_nip' => 'integer',
            'supervisor_nip' => 'integer',
            'manager_nip' => 'integer',
            'rejected_by_nip' => 'integer',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new PayrollEmployeeScope);
    }

    public function karyawan(): BelongsTo
    {
        return $this->belongsTo(Karyawan::class);
    }

    public function attendanceRecords(): HasMany
    {
        return $this->hasMany(AttendanceRecord::class);
    }

    public function leaveUsages(): HasMany
    {
        return $this->hasMany(LeaveRequestLeaveUsage::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(LeaveRequestApproval::class)->orderBy('created_at');
    }
}
