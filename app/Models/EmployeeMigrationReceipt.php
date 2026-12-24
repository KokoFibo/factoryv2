<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmployeeMigrationReceipt extends Model
{
    protected $fillable = [
        'operation_id',
        'source_tenant_code',
        'target_tenant_code',
        'source_karyawan_uuid',
        'source_nip',
        'target_karyawan_id',
        'target_nip',
        'data_fingerprint',
        'file_manifest',
        'status',
        'rolled_back_at',
    ];

    protected function casts(): array
    {
        return [
            'file_manifest' => 'array',
            'rolled_back_at' => 'datetime',
        ];
    }
}
