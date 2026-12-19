<?php

namespace App\Support;

use App\Models\Company;
use LogicException;

class TenantContext
{
    private ?Company $company = null;

    private bool $resolved = false;

    public function tenantCode(): ?string
    {
        $code = trim((string) config('payroll.tenant_code'));

        return $code === '' ? null : $code;
    }

    public function company(): ?Company
    {
        if ($this->resolved) {
            return $this->company;
        }

        $this->resolved = true;
        $code = $this->tenantCode();

        if ($code === null) {
            return null;
        }

        $this->company = Company::query()->where('code', $code)->first();

        return $this->company;
    }

    public function companyId(): ?int
    {
        return $this->company()?->id;
    }

    public function requireCompany(): Company
    {
        return $this->company()
            ?? throw new LogicException(
                'Kode tenant "'.($this->tenantCode() ?? '').'" belum terhubung ke company yang ada.',
            );
    }
}
