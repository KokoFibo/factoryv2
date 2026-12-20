<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Company model from the separate applicant database.
 */
#[Fillable(['code', 'name', 'is_active'])]
class ApplicantCompany extends Model
{
    protected $connection = 'applicant';

    protected $table = 'tenants';

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function applicants(): HasMany
    {
        return $this->hasMany(ApplicantData::class, 'company_id');
    }
}
