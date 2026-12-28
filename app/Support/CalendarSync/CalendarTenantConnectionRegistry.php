<?php

namespace App\Support\CalendarSync;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class CalendarTenantConnectionRegistry
{
    /**
     * @return array<string, string>
     */
    public function options(): array
    {
        $currentTenant = $this->currentTenantCode();

        return collect((array) config('employee_migrations.destinations', []))
            ->except($currentTenant)
            ->mapWithKeys(fn (array $profile, string $tenant): array => [
                $tenant => (string) $profile['label'],
            ])
            ->all();
    }

    public function currentTenantCode(): string
    {
        return trim((string) config('payroll.tenant_code', 'factoryv2'));
    }

    public function assertTarget(string $tenantCode): void
    {
        if ($tenantCode === $this->currentTenantCode()) {
            throw new InvalidArgumentException('Tenant tujuan tidak boleh sama dengan tenant aktif.');
        }

        if (! array_key_exists($tenantCode, (array) config('employee_migrations.destinations', []))) {
            throw new InvalidArgumentException('Tenant tujuan tidak dikenali.');
        }
    }

    public function connectionName(string $tenantCode): string
    {
        return 'calendar_sync_'.$tenantCode;
    }

    public function connection(string $tenantCode): Connection
    {
        $this->assertTarget($tenantCode);
        $name = $this->connectionName($tenantCode);
        $profile = (array) config(
            "employee_migrations.destinations.{$tenantCode}.connection",
            [],
        );

        config()->set("database.connections.{$name}", $profile);
        DB::purge($name);

        return DB::connection($name);
    }
}
