<?php

namespace App\Support\Payroll;

use App\Models\Setting;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

class EmployeeMigrationDestinationRegistry
{
    public function enabled(): bool
    {
        $value = Setting::query()
            ->where('group', 'general')
            ->where('key', 'employee_migration_enabled')
            ->value('value');

        if ($value === null) {
            return (bool) config('employee_migrations.enabled', false);
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @return array<string, array{label: string}>
     */
    public function options(): array
    {
        $current = $this->currentTenantCode();

        return collect((array) config('employee_migrations.destinations', []))
            ->except($current)
            ->map(fn (array $profile): array => ['label' => (string) $profile['label']])
            ->all();
    }

    public function assertEnabled(): void
    {
        if (! $this->enabled()) {
            throw new InvalidArgumentException('Fitur migrasi karyawan belum diaktifkan.');
        }
    }

    public function assertDestination(string $tenantCode): void
    {
        $this->assertEnabled();

        if ($tenantCode === $this->currentTenantCode()) {
            throw new InvalidArgumentException('Database tujuan tidak boleh sama dengan tenant aktif.');
        }

        if (! array_key_exists($tenantCode, (array) config('employee_migrations.destinations', []))) {
            throw new InvalidArgumentException('Database tujuan tidak dikenali.');
        }
    }

    public function connectionName(string $tenantCode): string
    {
        return 'employee_migration_'.$tenantCode;
    }

    public function connection(string $tenantCode): Connection
    {
        $this->assertDestination($tenantCode);
        $name = $this->connectionName($tenantCode);
        $profile = $this->profile($tenantCode);

        config()->set("database.connections.{$name}", $profile['connection']);
        DB::purge($name);

        return DB::connection($name);
    }

    public function storage(string $tenantCode): Filesystem
    {
        $this->assertDestination($tenantCode);

        return Storage::build($this->profile($tenantCode)['storage']);
    }

    public function currentTenantCode(): string
    {
        return trim((string) config('payroll.tenant_code'));
    }

    /**
     * @return array<string, mixed>
     */
    private function profile(string $tenantCode): array
    {
        return (array) config("employee_migrations.destinations.{$tenantCode}");
    }
}
