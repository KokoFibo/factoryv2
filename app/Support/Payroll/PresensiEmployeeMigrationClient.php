<?php

namespace App\Support\Payroll;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class PresensiEmployeeMigrationClient
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function preflight(array $payload): array
    {
        return $this->post('/internal/employee-migrations/preflight', $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function prepare(array $payload): array
    {
        return $this->post('/internal/employee-migrations/prepare', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function commit(string $operationId): array
    {
        return $this->post('/internal/employee-migrations/commit', ['operation_id' => $operationId]);
    }

    /**
     * @return array<string, mixed>
     */
    public function cancel(string $operationId): array
    {
        return $this->post('/internal/employee-migrations/cancel', ['operation_id' => $operationId]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rollback(string $operationId, string $expectedCommittedHash): array
    {
        return $this->post('/internal/employee-migrations/rollback', [
            'operation_id' => $operationId,
            'expected_committed_hash' => $expectedCommittedHash,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function status(string $operationId): array
    {
        return $this->client()->get('/internal/employee-migrations/'.$operationId)->throw()->json();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function post(string $path, array $payload): array
    {
        return $this->client()->post($path, $payload)->throw()->json();
    }

    private function client(): PendingRequest
    {
        $token = trim((string) config('services.presensi_migration.token', ''));

        if ($token === '') {
            throw new RuntimeException('PRESENSI_MIGRATION_TOKEN belum dikonfigurasi.');
        }

        return Http::baseUrl(rtrim((string) config('services.presensi_internal.base_url'), '/'))
            ->withHeader('X-Presensi-Migration-Token', $token)
            ->acceptJson()
            ->connectTimeout(3)
            ->timeout((int) config('services.presensi_internal.timeout', 30));
    }
}
