<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmployeeMigrationOperation extends Model
{
    protected $fillable = [
        'operation_id',
        'source_tenant_code',
        'target_tenant_code',
        'actor_user_id',
        'source_karyawan_uuid',
        'source_karyawan_id',
        'source_nip',
        'target_nip',
        'target_karyawan_id',
        'presensi_user_id',
        'status',
        'snapshot_hash',
        'committed_hash',
        'target_data_fingerprint',
        'target_approvers',
        'counts',
        'file_manifest',
        'error_stage',
        'error_message',
        'target_committed_at',
        'presensi_committed_at',
        'verified_at',
        'rollback_started_at',
        'rollback_completed_at',
        'purge_after_at',
    ];

    protected function casts(): array
    {
        return [
            'target_approvers' => 'array',
            'counts' => 'array',
            'file_manifest' => 'array',
            'target_committed_at' => 'datetime',
            'presensi_committed_at' => 'datetime',
            'verified_at' => 'datetime',
            'rollback_started_at' => 'datetime',
            'rollback_completed_at' => 'datetime',
            'purge_after_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'operation_id';
    }
}
