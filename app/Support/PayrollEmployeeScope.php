<?php

namespace App\Support;

use App\Models\Karyawan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class PayrollEmployeeScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (app(TenantContext::class)->companyId() === null) {
            return;
        }

        $builder->whereIn(
            $model->qualifyColumn('karyawan_id'),
            Karyawan::query()->select('id'),
        );
    }
}
