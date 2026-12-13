<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'karyawan_nip',
    'endpoint',
    'endpoint_hash',
    'public_key',
    'auth_token',
    'content_encoding',
    'last_used_at',
])]
class PushSubscription extends Model
{
    protected function casts(): array
    {
        return [
            'karyawan_nip' => 'integer',
            'last_used_at' => 'datetime',
        ];
    }
}
