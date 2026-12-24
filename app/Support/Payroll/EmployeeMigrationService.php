<?php

namespace App\Support\Payroll;

use App\Models\EmployeeMigrationOperation;
use App\Models\Karyawan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Throwable;

class EmployeeMigrationService
{
    private const CopiedTables = [
        'salary_adjustment_histories',
        'payroll_adjustment_applications',
        'payroll_adjustments',
        'attendance_records',
        'payroll_attendance_exemptions',
        'leave_request_approvals',
        'leave_request_leave_usages',
        'leave_balance_adjustments',
        'leave_requests',
        'employee_leave_balances',
        'karyawan_employment_events',
    ];

    public function __construct(
        private readonly EmployeeMigrationDestinationRegistry $destinations,
        private readonly PresensiEmployeeMigrationClient $presensi,
        private readonly EmployeeMigrationObjectCopier $objects,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function preflight(Karyawan $employee, string $targetTenant, array $options = []): array
    {
        $targetTenant = $this->normalizeTenant($targetTenant);
        $this->destinations->assertDestination($targetTenant);
        $target = $this->destinations->connection($targetTenant);
        $blockers = [];
        $warnings = [];

        foreach (['karyawans', 'payroll_variables', 'payroll_periods', 'annual_leave_policies'] as $table) {
            if (! Schema::connection($target->getName())->hasTable($table)) {
                $blockers[] = "Tabel tujuan {$table} belum tersedia.";
            }
        }

        $employee->loadMissing(['company', 'directorate', 'department', 'jabatan', 'jobGrade', 'etnis']);
        $mapping = $this->resolveMapping($employee, $target);
        $employee->refresh();
        $candidateNip = $this->previewNextNip($target);
        $counts = $this->sourceCounts($employee);
        $this->assertNoApproverDependencies($employee, $blockers);

        if ($target->table('karyawans')->where('uuid', $employee->uuid)->exists()) {
            $blockers[] = 'UUID karyawan sudah ada pada database tujuan.';
        }

        if (filled($employee->email) && $target->table('karyawans')->where('email', $employee->email)->exists()) {
            $blockers[] = 'Email karyawan sudah digunakan karyawan tujuan.';
        }

        if (
            filled($employee->nomor_rekening_hash)
            && $target->table('karyawans')->where('nomor_rekening_hash', $employee->nomor_rekening_hash)->exists()
        ) {
            $blockers[] = 'Nomor rekening sudah digunakan karyawan tujuan.';
        }

        foreach ($mapping['unmatched'] as $field) {
            $warnings[] = ucfirst($field).' tidak ditemukan di tujuan dan akan dikosongkan.';
        }

        $targetCompanyId = $this->targetIdByName($target, 'companies', null, $targetTenant, 'code');

        if ($mapping['ids']['company_id'] === null || $mapping['ids']['company_id'] !== $targetCompanyId) {
            $warnings[] = 'Company hasil pemetaan bukan company tenant tujuan; karyawan dapat tersembunyi oleh TenantScope.';
        }

        $this->assertSupportingReferences($employee, $target, $blockers);

        $presensi = [
            'eligible' => false,
            'blockers' => ['Presensi belum diperiksa.'],
        ];

        try {
            $presensi = $this->presensi->preflight($this->presensiPayload(
                operationId: (string) ($options['operation_id'] ?? Str::uuid()),
                employee: $employee,
                targetTenant: $targetTenant,
                targetNip: $candidateNip,
                companyName: $mapping['names']['company'],
            ));

            foreach ((array) ($presensi['blockers'] ?? []) as $presensiBlocker) {
                $blockers[] = (string) $presensiBlocker;
            }
        } catch (Throwable $exception) {
            $blockers[] = 'PresensiDB belum dapat diverifikasi: '.$exception->getMessage();
        }

        return [
            'eligible' => $blockers === [],
            'target_tenant_code' => $targetTenant,
            'target_label' => (string) config("employee_migrations.destinations.{$targetTenant}.label"),
            'candidate_target_nip' => $candidateNip,
            'mapping' => $mapping,
            'counts' => $counts,
            'blockers' => array_values(array_unique($blockers)),
            'warnings' => array_values(array_unique($warnings)),
            'presensi' => $presensi,
            'target_approvers' => $target->table('karyawans')
                ->whereNull('archived_at')
                ->orderBy('nama')
                ->limit(200)
                ->get(['nip', 'nama'])
                ->map(fn (object $row): array => [
                    'nip' => (int) $row->nip,
                    'nama' => (string) $row->nama,
                ])
                ->all(),
        ];
    }

    /**
     * @param  array{supervisor_nip?: int|null, manager_nip?: int|null}  $approvers
     */
    public function start(
        Karyawan $employee,
        string $targetTenant,
        array $approvers,
        User $actor,
    ): EmployeeMigrationOperation {
        $targetTenant = $this->normalizeTenant($targetTenant);
        $this->destinations->assertDestination($targetTenant);

        return DB::transaction(function () use ($employee, $targetTenant, $approvers, $actor): EmployeeMigrationOperation {
            $source = Karyawan::withoutGlobalScopes()
                ->whereKey($employee->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($source->archived_at !== null) {
                throw ValidationException::withMessages([
                    'employee' => 'Karyawan sudah berada dalam arsip migrasi.',
                ]);
            }

            if ($this->activeOperationExists($source->id)) {
                throw ValidationException::withMessages([
                    'employee' => 'Karyawan masih memiliki operasi migrasi aktif.',
                ]);
            }

            $source->load(['company', 'directorate', 'department', 'jabatan', 'jobGrade', 'etnis']);
            $target = $this->destinations->connection($targetTenant);
            $operationId = (string) Str::uuid();
            $preflight = $this->preflight($source, $targetTenant, ['operation_id' => $operationId]);

            if (! $preflight['eligible']) {
                throw ValidationException::withMessages([
                    'migration' => implode(' ', $preflight['blockers']),
                ]);
            }

            $sourceActive = ! in_array($source->status_karyawan?->value, ['Resigned', 'Blacklist'], true);

            if ($sourceActive && $source->leave_supervisor_nip !== null && ! filled($approvers['supervisor_nip'] ?? null)) {
                throw ValidationException::withMessages([
                    'supervisor_nip' => 'Supervisor tujuan wajib dipilih untuk karyawan aktif.',
                ]);
            }

            if ($sourceActive && $source->leave_manager_nip !== null && ! filled($approvers['manager_nip'] ?? null)) {
                throw ValidationException::withMessages([
                    'manager_nip' => 'Manager tujuan wajib dipilih untuk karyawan aktif.',
                ]);
            }

            foreach (['supervisor_nip', 'manager_nip'] as $field) {
                $nip = $approvers[$field] ?? null;

                if ($nip !== null && ! $target->table('karyawans')->where('nip', $nip)->whereNull('archived_at')->exists()) {
                    throw ValidationException::withMessages([
                        $field => 'Approver tujuan tidak ditemukan atau sudah diarsipkan.',
                    ]);
                }
            }

            return EmployeeMigrationOperation::query()->create([
                'operation_id' => $operationId,
                'source_tenant_code' => $this->destinations->currentTenantCode(),
                'target_tenant_code' => $targetTenant,
                'actor_user_id' => $actor->id,
                'source_karyawan_uuid' => $source->uuid,
                'source_karyawan_id' => $source->id,
                'source_nip' => $source->nip,
                'status' => 'preparing',
                'snapshot_hash' => hash('sha256', json_encode($source->getAttributes(), JSON_THROW_ON_ERROR)),
                'target_approvers' => [
                    'supervisor_nip' => $approvers['supervisor_nip'] ?? null,
                    'manager_nip' => $approvers['manager_nip'] ?? null,
                ],
                'counts' => $preflight['counts'],
            ]);
        });
    }

    public function run(EmployeeMigrationOperation $operation): EmployeeMigrationOperation
    {
        if (in_array($operation->status, ['completed', 'rolled_back'], true)) {
            return $operation;
        }

        $targetTenant = $operation->target_tenant_code;
        $this->destinations->assertDestination($targetTenant);
        $target = $this->destinations->connection($targetTenant);
        $targetDisk = $this->destinations->storage($targetTenant);
        $employee = Karyawan::withoutGlobalScopes()->findOrFail($operation->source_karyawan_id);
        $manifest = (array) ($operation->file_manifest ?? []);
        $receipt = $target->table('employee_migration_receipts')
            ->where('operation_id', $operation->operation_id)
            ->first();
        $reserved = false;
        $committed = $operation->presensi_committed_at !== null;

        try {
            if ($receipt !== null) {
                $targetId = (int) $receipt->target_karyawan_id;
                $targetNip = (int) $receipt->target_nip;
                $counts = (array) ($operation->counts ?? []);
                $fingerprint = (string) $receipt->data_fingerprint;
            } else {
                $targetNip = karyawan_next_nip($target->getName());
                $operation->update(['target_nip' => $targetNip]);
                $employee->load(['company', 'directorate', 'department', 'jabatan', 'jobGrade', 'etnis']);
                $mapping = $this->resolveMapping($employee, $target);

                if (! $committed) {
                    $presensiCheck = $this->presensi->preflight($this->presensiPayload(
                        operationId: $operation->operation_id,
                        employee: $employee,
                        targetTenant: $targetTenant,
                        targetNip: $targetNip,
                        companyName: $mapping['names']['company'],
                    ));

                    if (! ($presensiCheck['eligible'] ?? false)) {
                        throw new RuntimeException(implode(' ', (array) ($presensiCheck['blockers'] ?? [])));
                    }
                }

                $copied = $this->objects->copy($employee, $targetTenant, $targetDisk);
                $manifest = $copied['manifest'];
                $operation->update(['file_manifest' => $manifest]);

                [$targetId, $counts, $fingerprint] = $target->transaction(function () use (
                    $operation,
                    $employee,
                    $target,
                    $targetNip,
                    $mapping,
                    $manifest,
                    $targetTenant,
                ): array {
                    $existing = $target->table('employee_migration_receipts')
                        ->where('operation_id', $operation->operation_id)
                        ->lockForUpdate()
                        ->first();

                    if ($existing !== null) {
                        return [
                            (int) $existing->target_karyawan_id,
                            (array) ($operation->counts ?? []),
                            (string) $existing->data_fingerprint,
                        ];
                    }

                    [$targetId, $counts] = $this->copyToTarget(
                        operation: $operation,
                        employee: $employee,
                        target: $target,
                        targetNip: $targetNip,
                        mapping: $mapping,
                    );
                    $fingerprint = $this->targetFingerprint($target, $targetId, $counts);
                    $target->table('employee_migration_receipts')->insert([
                        'operation_id' => $operation->operation_id,
                        'source_tenant_code' => $operation->source_tenant_code,
                        'target_tenant_code' => $targetTenant,
                        'source_karyawan_uuid' => $operation->source_karyawan_uuid,
                        'source_nip' => $operation->source_nip,
                        'target_karyawan_id' => $targetId,
                        'target_nip' => $targetNip,
                        'data_fingerprint' => $fingerprint,
                        'file_manifest' => json_encode($manifest, JSON_THROW_ON_ERROR),
                        'status' => 'committed',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    return [$targetId, $counts, $fingerprint];
                });
            }

            $operation->update([
                'target_karyawan_id' => $targetId,
                'target_nip' => $targetNip,
                'counts' => $counts,
                'target_data_fingerprint' => $fingerprint,
                'target_committed_at' => $operation->target_committed_at ?? now(),
                'status' => 'target_data_copied',
                'file_manifest' => $manifest,
            ]);

            if (! $committed) {
                $employee->load(['company', 'directorate', 'department', 'jabatan', 'jobGrade', 'etnis']);
                $mapping = $this->resolveMapping($employee, $target);
                $payload = $this->presensiPayload(
                    operationId: $operation->operation_id,
                    employee: $employee,
                    targetTenant: $targetTenant,
                    targetNip: $targetNip,
                    companyName: $mapping['names']['company'],
                );
                $prepared = $this->presensi->prepare($payload);
                $reserved = true;
                $operation->update([
                    'presensi_user_id' => $prepared['user_id'] ?? null,
                    'status' => 'presensi_reserved',
                ]);
                $committedResult = $this->presensi->commit($operation->operation_id);
                $committed = true;
                $operation->update([
                    'presensi_user_id' => $committedResult['user_id'] ?? $prepared['user_id'] ?? null,
                    'committed_hash' => $committedResult['committed_hash'] ?? null,
                    'presensi_committed_at' => now(),
                    'status' => 'presensi_committed',
                ]);
            }

            $archiveDate = now();
            DB::transaction(function () use ($operation, $employee, $archiveDate): void {
                DB::table('karyawans')->where('id', $employee->id)->update([
                    'archived_at' => $archiveDate,
                    'archive_reason' => 'migrated_out',
                    'migration_operation_id' => $operation->operation_id,
                    'updated_at' => $archiveDate,
                ]);
                $operation->update([
                    'verified_at' => $archiveDate,
                    'purge_after_at' => $archiveDate->copy()->addDays(
                        max(1, (int) config('employee_migrations.archive_days', 7)),
                    ),
                    'status' => 'completed',
                    'error_stage' => null,
                    'error_message' => null,
                ]);
            });

            return $operation->refresh();
        } catch (Throwable $exception) {
            if ($reserved && ! $committed) {
                try {
                    $status = $this->presensi->status($operation->operation_id);
                    $committed = ($status['status'] ?? null) === 'committed';

                    if ($committed) {
                        $operation->update([
                            'presensi_user_id' => $status['user_id'] ?? $operation->presensi_user_id,
                            'committed_hash' => $status['committed_hash'] ?? null,
                            'presensi_committed_at' => now(),
                            'status' => 'presensi_committed',
                        ]);
                    } else {
                        $this->presensi->cancel($operation->operation_id);
                    }
                } catch (Throwable) {
                    //
                }
            }

            if (! $committed) {

                try {
                    $this->cleanupTarget($operation, $target, $targetDisk, $manifest);
                } catch (Throwable $cleanupException) {
                    report($cleanupException);
                }

                $operation->update([
                    'status' => 'failed',
                    'error_stage' => $operation->presensi_committed_at ? 'post_commit' : 'transfer',
                    'error_message' => Str::limit($exception->getMessage(), 2000),
                ]);
            } else {
                $operation->update([
                    'status' => 'needs_attention',
                    'error_stage' => 'post_commit',
                    'error_message' => Str::limit($exception->getMessage(), 2000),
                ]);
            }

            return $operation->refresh();
        }
    }

    public function rollback(EmployeeMigrationOperation $operation): EmployeeMigrationOperation
    {
        if ($operation->status !== 'completed') {
            throw ValidationException::withMessages([
                'migration' => 'Hanya migrasi berstatus completed yang dapat dibatalkan.',
            ]);
        }

        $targetTenant = $operation->target_tenant_code;
        $target = $this->destinations->connection($targetTenant);
        $receipt = $target->table('employee_migration_receipts')
            ->where('operation_id', $operation->operation_id)
            ->where('status', 'committed')
            ->first();

        if ($receipt === null) {
            throw ValidationException::withMessages([
                'migration' => 'Receipt migrasi tujuan tidak ditemukan.',
            ]);
        }

        $currentFingerprint = $this->targetFingerprint(
            $target,
            (int) $receipt->target_karyawan_id,
            (array) $operation->counts,
        );

        if ($currentFingerprint !== $receipt->data_fingerprint) {
            throw ValidationException::withMessages([
                'migration' => 'Data tujuan sudah berubah. Rollback otomatis tidak diizinkan.',
            ]);
        }

        $operation->update([
            'rollback_started_at' => now(),
            'status' => 'rollback_pending',
        ]);

        $target->table('karyawans')
            ->where('id', $receipt->target_karyawan_id)
            ->update([
                'archived_at' => now(),
                'archive_reason' => 'rollback_pending',
                'migration_operation_id' => $operation->operation_id,
                'updated_at' => now(),
            ]);

        try {
            $this->presensi->rollback(
                $operation->operation_id,
                (string) $operation->committed_hash,
            );
        } catch (Throwable $exception) {
            $target->table('karyawans')
                ->where('id', $receipt->target_karyawan_id)
                ->update([
                    'archived_at' => null,
                    'archive_reason' => null,
                    'migration_operation_id' => null,
                ]);
            $operation->update([
                'status' => 'completed',
                'error_stage' => 'rollback',
                'error_message' => Str::limit($exception->getMessage(), 2000),
            ]);

            throw $exception;
        }

        DB::transaction(function () use ($operation, $receipt, $targetTenant): void {
            DB::table('karyawans')
                ->where('id', $operation->source_karyawan_id)
                ->update([
                    'archived_at' => null,
                    'archive_reason' => null,
                    'migration_operation_id' => null,
                    'updated_at' => now(),
                ]);
            $operation->update([
                'rollback_completed_at' => now(),
                'purge_after_at' => null,
                'status' => 'rolled_back',
                'error_stage' => null,
                'error_message' => null,
            ]);
        });

        $this->destinations->connection($targetTenant)
            ->table('employee_migration_receipts')
            ->where('operation_id', $operation->operation_id)
            ->update([
                'status' => 'rolled_back',
                'rolled_back_at' => now(),
                'updated_at' => now(),
            ]);

        return $operation->refresh();
    }

    /**
     * @return array{0: int, 1: array<string, int>}
     */
    private function copyToTarget(
        EmployeeMigrationOperation $operation,
        Karyawan $employee,
        Connection $target,
        int $targetNip,
        array $mapping,
    ): array {
        $source = DB::table('karyawans')->where('id', $employee->id)->first();

        if ($source === null) {
            throw new RuntimeException('Data karyawan sumber tidak ditemukan.');
        }

        $row = (array) $source;
        unset($row['id'], $row['nip'], $row['source_applicant_id']);
        $row['nip'] = $targetNip;
        $row['company_id'] = $mapping['ids']['company_id'];
        $row['directorate_id'] = $mapping['ids']['directorate_id'];
        $row['department_id'] = $mapping['ids']['department_id'];
        $row['jabatan_id'] = $mapping['ids']['jabatan_id'];
        $row['job_grade_id'] = $mapping['ids']['job_grade_id'];
        $row['etnis_id'] = $mapping['ids']['etnis_id'];
        $row['leave_supervisor_nip'] = $operation->target_approvers['supervisor_nip'] ?? null;
        $row['leave_manager_nip'] = $operation->target_approvers['manager_nip'] ?? null;
        $row['nomor_rekening_hash'] = karyawan_blind_index($row['nomor_rekening'] ?? null);
        $row['no_identitas_hash'] = karyawan_blind_index($row['no_identitas'] ?? null);
        $row['archived_at'] = null;
        $row['archive_reason'] = null;
        $row['migration_operation_id'] = null;

        $targetColumns = Schema::connection($target->getName())->getColumnListing('karyawans');
        $row = array_intersect_key($row, array_flip($targetColumns));

        if (array_key_exists('placement_id', $row)) {
            $row['placement_id'] = null;
        }

        $targetId = $target->table('karyawans')->insertGetId($row);
        $counts = [];

        $variableMap = [];
        $counts['payroll_adjustments'] = 0;

        foreach (DB::table('payroll_adjustments')->where('karyawan_id', $employee->id)->orderBy('id')->get() as $item) {
            $sourceVariable = DB::table('payroll_variables')->find($item->payroll_variable_id);
            $variableId = $this->resolvePayrollVariable($target, $sourceVariable);
            $copy = (array) $item;
            unset($copy['id']);
            $copy['karyawan_id'] = $targetId;
            $copy['payroll_variable_id'] = $variableId;
            $copy['created_by'] = null;
            $copy['updated_by'] = null;

            if ((int) ($copy['source_id'] ?? 0) === $employee->id) {
                $copy['source_id'] = $targetId;
            }

            $variableMap[(int) $item->id] = $target->table('payroll_adjustments')
                ->insertGetId($this->filterColumns($target, 'payroll_adjustments', $copy));
            $counts['payroll_adjustments']++;
        }

        $counts['payroll_adjustment_applications'] = 0;

        foreach (DB::table('payroll_adjustment_applications')->where('karyawan_id', $employee->id)->orderBy('id')->get() as $item) {
            $copy = (array) $item;
            unset($copy['id']);
            $copy['karyawan_id'] = $targetId;
            $copy['payroll_adjustment_id'] = $variableMap[(int) $item->payroll_adjustment_id] ?? null;
            $copy['payroll_period_id'] = $this->resolvePayrollPeriod($target, (int) $item->payroll_period_id);

            if ($copy['payroll_adjustment_id'] === null || $copy['payroll_period_id'] === null) {
                throw new RuntimeException('Referensi adjustment atau periode tujuan tidak ditemukan.');
            }

            $target->table('payroll_adjustment_applications')
                ->insert($this->filterColumns($target, 'payroll_adjustment_applications', $copy));
            $counts['payroll_adjustment_applications']++;
        }

        $counts['salary_adjustment_histories'] = 0;

        foreach (DB::table('salary_adjustment_histories')->where('karyawan_id', $employee->id)->orderBy('id')->get() as $item) {
            $copy = (array) $item;
            unset($copy['id']);
            $copy['karyawan_id'] = $targetId;
            $copy['payroll_adjustment_id'] = $item->payroll_adjustment_id === null
                ? null
                : ($variableMap[(int) $item->payroll_adjustment_id] ?? null);
            $copy['salary_adjustment_batch_id'] = null;
            $copy['created_by'] = null;
            $target->table('salary_adjustment_histories')
                ->insert($this->filterColumns($target, 'salary_adjustment_histories', $copy));
            $counts['salary_adjustment_histories']++;
        }

        $balanceMap = [];
        $counts['employee_leave_balances'] = 0;

        foreach (DB::table('employee_leave_balances')->where('karyawan_id', $employee->id)->orderBy('id')->get() as $item) {
            $policyId = $this->resolveLeavePolicy($target, (int) $item->annual_leave_policy_id);

            if ($policyId === null) {
                throw new RuntimeException('Kebijakan cuti tujuan tidak ditemukan.');
            }

            $copy = (array) $item;
            unset($copy['id']);
            $copy['karyawan_id'] = $targetId;
            $copy['annual_leave_policy_id'] = $policyId;
            $balanceMap[(int) $item->id] = $target->table('employee_leave_balances')
                ->insertGetId($this->filterColumns($target, 'employee_leave_balances', $copy));
            $counts['employee_leave_balances']++;
        }

        $leaveMap = [];
        $counts['leave_requests'] = 0;

        foreach (DB::table('leave_requests')->where('karyawan_id', $employee->id)->orderBy('id')->get() as $item) {
            $copy = (array) $item;
            unset($copy['id']);
            $copy['karyawan_id'] = $targetId;

            foreach (['requested_by_nip', 'rejected_by_nip'] as $field) {
                if ((int) ($copy[$field] ?? 0) === (int) $employee->nip) {
                    $copy[$field] = $targetNip;
                }
            }

            $copy['created_by'] = null;
            $copy['updated_by'] = null;
            $leaveMap[(int) $item->id] = $target->table('leave_requests')
                ->insertGetId($this->filterColumns($target, 'leave_requests', $copy));
            $counts['leave_requests']++;
        }

        $counts['leave_request_approvals'] = 0;

        foreach ($this->rowsForEmployeeChildren('leave_request_approvals', 'leave_request_id', array_keys($leaveMap)) as $item) {
            $copy = (array) $item;
            unset($copy['id']);
            $copy['leave_request_id'] = $leaveMap[(int) $item->leave_request_id];

            if ((int) ($copy['actor_nip'] ?? 0) === (int) $employee->nip) {
                $copy['actor_nip'] = $targetNip;
            }

            $copy['actor_user_id'] = null;
            $target->table('leave_request_approvals')
                ->insert($this->filterColumns($target, 'leave_request_approvals', $copy));
            $counts['leave_request_approvals']++;
        }

        $counts['leave_balance_adjustments'] = 0;

        foreach ($this->rowsForEmployeeChildren('leave_balance_adjustments', 'employee_leave_balance_id', array_keys($balanceMap)) as $item) {
            $copy = (array) $item;
            unset($copy['id']);
            $copy['employee_leave_balance_id'] = $balanceMap[(int) $item->employee_leave_balance_id];
            $copy['created_by'] = null;
            $target->table('leave_balance_adjustments')
                ->insert($this->filterColumns($target, 'leave_balance_adjustments', $copy));
            $counts['leave_balance_adjustments']++;
        }

        $counts['leave_request_leave_usages'] = 0;

        foreach ($this->rowsForEmployeeChildren('leave_request_leave_usages', 'leave_request_id', array_keys($leaveMap)) as $item) {
            $copy = (array) $item;
            unset($copy['id']);
            $copy['leave_request_id'] = $leaveMap[(int) $item->leave_request_id];
            $copy['employee_leave_balance_id'] = $balanceMap[(int) $item->employee_leave_balance_id] ?? null;

            if ($copy['employee_leave_balance_id'] === null) {
                throw new RuntimeException('Saldo cuti tujuan untuk usage tidak ditemukan.');
            }

            $target->table('leave_request_leave_usages')
                ->insert($this->filterColumns($target, 'leave_request_leave_usages', $copy));
            $counts['leave_request_leave_usages']++;
        }

        $counts['attendance_records'] = 0;

        foreach (DB::table('attendance_records')->where('karyawan_id', $employee->id)->orderBy('id')->get() as $item) {
            $copy = (array) $item;
            unset($copy['id']);
            $copy['karyawan_id'] = $targetId;
            $copy['attendance_import_id'] = null;
            $copy['calendar_override_id'] = null;
            $copy['leave_request_id'] = $item->leave_request_id === null
                ? null
                : ($leaveMap[(int) $item->leave_request_id] ?? null);
            $copy['review_resolved_by'] = null;
            $copy['recorded_by'] = null;
            $target->table('attendance_records')
                ->insert($this->filterColumns($target, 'attendance_records', $copy));
            $counts['attendance_records']++;
        }

        $counts['payroll_attendance_exemptions'] = 0;

        foreach (DB::table('payroll_attendance_exemptions')->where('karyawan_id', $employee->id)->orderBy('id')->get() as $item) {
            $copy = (array) $item;
            unset($copy['id']);
            $copy['karyawan_id'] = $targetId;
            $copy['created_by'] = null;
            $copy['updated_by'] = null;
            $target->table('payroll_attendance_exemptions')
                ->insert($this->filterColumns($target, 'payroll_attendance_exemptions', $copy));
            $counts['payroll_attendance_exemptions']++;
        }

        $counts['karyawan_employment_events'] = 0;

        foreach (DB::table('karyawan_employment_events')->where('karyawan_id', $employee->id)->orderBy('id')->get() as $item) {
            $copy = (array) $item;
            unset($copy['id']);
            $copy['karyawan_id'] = $targetId;
            $copy['operation_id'] = Uuid::uuid5(
                Uuid::NAMESPACE_URL,
                "employee-migration:{$operation->operation_id}:employment-event:{$item->id}",
            )->toString();
            $copy['changed_by'] = null;
            $copy['undone_by'] = null;
            $target->table('karyawan_employment_events')
                ->insert($this->filterColumns($target, 'karyawan_employment_events', $copy));
            $counts['karyawan_employment_events']++;
        }

        return [$targetId, $counts];
    }

    private function cleanupTarget(
        EmployeeMigrationOperation $operation,
        Connection $target,
        \Illuminate\Contracts\Filesystem\Filesystem $targetDisk,
        array $manifest,
    ): void {
        $receipt = $target->table('employee_migration_receipts')
            ->where('operation_id', $operation->operation_id)
            ->first();

        if ($receipt !== null) {
            $targetId = (int) $receipt->target_karyawan_id;
            $target->transaction(function () use ($target, $receipt, $targetId): void {
                foreach (self::CopiedTables as $table) {
                    if (Schema::connection($target->getName())->hasColumn($table, 'karyawan_id')) {
                        $target->table($table)->where('karyawan_id', $targetId)->delete();
                    }
                }

                $target->table('employee_migration_receipts')->where('id', $receipt->id)->delete();
                $target->table('karyawans')->where('id', $targetId)->delete();
            });
        }

        $this->objects->cleanupCreatedFiles($manifest, $targetDisk);
    }

    private function assertNoApproverDependencies(Karyawan $employee, array &$blockers): void
    {
        $assignments = DB::table('karyawans')
            ->where('id', '!=', $employee->id)
            ->where(function ($query) use ($employee): void {
                $query->where('leave_supervisor_nip', $employee->nip)
                    ->orWhere('leave_manager_nip', $employee->nip);
            })
            ->count();

        if ($assignments > 0) {
            $blockers[] = "Karyawan masih menjadi supervisor/manager untuk {$assignments} karyawan sumber.";
        }

        $pendingAsApprover = DB::table('leave_requests')
            ->where(function ($query) use ($employee): void {
                $query->where(function ($query) use ($employee): void {
                    $query->where('status', 'pending_supervisor')->where('supervisor_nip', $employee->nip);
                })->orWhere(function ($query) use ($employee): void {
                    $query->where('status', 'pending_manager')->where('manager_nip', $employee->nip);
                });
            })
            ->count();

        if ($pendingAsApprover > 0) {
            $blockers[] = "Masih ada {$pendingAsApprover} cuti pending yang menunggu approval karyawan ini.";
        }

        $ownPending = DB::table('leave_requests')
            ->where('karyawan_id', $employee->id)
            ->whereIn('status', ['pending_supervisor', 'pending_manager', 'pending_hr'])
            ->count();

        if ($ownPending > 0) {
            $blockers[] = "Karyawan masih memiliki {$ownPending} pengajuan cuti pending.";
        }
    }

    private function assertSupportingReferences(Karyawan $employee, Connection $target, array &$blockers): void
    {
        $periodIds = DB::table('payroll_adjustment_applications')
            ->where('karyawan_id', $employee->id)
            ->distinct()
            ->pluck('payroll_period_id');

        foreach ($periodIds as $periodId) {
            if ($this->resolvePayrollPeriod($target, (int) $periodId) === null) {
                $blockers[] = 'Periode payroll untuk aplikasi bonus/potongan belum tersedia di tujuan.';
                break;
            }
        }

        $policyIds = DB::table('employee_leave_balances')
            ->where('karyawan_id', $employee->id)
            ->distinct()
            ->pluck('annual_leave_policy_id');

        foreach ($policyIds as $policyId) {
            if ($this->resolveLeavePolicy($target, (int) $policyId) === null) {
                $blockers[] = 'Kebijakan cuti untuk saldo karyawan belum tersedia di tujuan.';
                break;
            }
        }
    }

    /**
     * @return array{ids: array<string, int|null>, names: array<string, string|null>, unmatched: list<string>}
     */
    private function resolveMapping(Karyawan $employee, Connection $target): array
    {
        $ids = [];
        $names = [];
        $unmatched = [];
        $relations = [
            'company_id' => ['table' => 'companies', 'name' => $employee->company?->name, 'column' => 'name'],
            'directorate_id' => ['table' => 'directorates', 'name' => $employee->directorate?->name, 'column' => 'name'],
            'department_id' => ['table' => 'departments', 'name' => $employee->department?->name, 'column' => 'name'],
            'jabatan_id' => ['table' => 'jabatans', 'name' => $employee->jabatan?->name, 'column' => 'name'],
            'etnis_id' => ['table' => 'etnis', 'name' => $employee->etnis?->name, 'column' => 'name'],
        ];

        foreach ($relations as $key => $config) {
            $sourceName = filled($config['name']) ? trim((string) $config['name']) : null;
            $ids[$key] = $sourceName === null
                ? null
                : $this->targetIdByName($target, $config['table'], $sourceName, $config['column']);
            $names[str_replace('_id', '', $key)] = $ids[$key] === null ? null : $sourceName;

            if ($sourceName !== null && $ids[$key] === null) {
                $unmatched[] = str_replace('_id', '', $key);
            }
        }

        $gradeName = $employee->jobGrade?->grade;
        $gradeId = null;

        if (filled($gradeName)) {
            $grade = $target->table('job_grades')->get()->first(
                fn (object $row): bool => mb_strtolower(trim((string) $row->grade)) === mb_strtolower(trim((string) $gradeName)),
            );
            $gradeId = $grade?->id;
        }

        $ids['job_grade_id'] = $gradeId === null ? null : (int) $gradeId;

        if (filled($gradeName) && $gradeId === null) {
            $unmatched[] = 'job_grade';
        }

        return ['ids' => $ids, 'names' => $names, 'unmatched' => $unmatched];
    }

    private function targetIdByName(
        Connection $target,
        string $table,
        ?string $name = null,
        ?string $columnValue = null,
        string $column = 'name',
    ): ?int {
        $rows = $target->table($table)->get(['id', $column]);
        $search = mb_strtolower(trim((string) ($name ?? $columnValue)));
        $row = $rows->first(fn (object $item): bool => mb_strtolower(trim((string) $item->{$column})) === $search);

        return $row === null ? null : (int) $row->id;
    }

    private function previewNextNip(Connection $target): int
    {
        $max = (int) $target->table('karyawans')->max('nip');
        $sequence = $target->table('nip_sequences')->where('name', 'karyawans')->value('next_nip');

        return max($max + 1, (int) ($sequence ?? 0));
    }

    private function resolvePayrollVariable(Connection $target, ?object $sourceVariable): int
    {
        if ($sourceVariable === null) {
            throw new RuntimeException('Variabel payroll sumber tidak ditemukan.');
        }

        $existing = $target->table('payroll_variables')
            ->where('type', $sourceVariable->type)
            ->where('name', $sourceVariable->name)
            ->first();

        if ($existing !== null) {
            return (int) $existing->id;
        }

        return (int) $target->table('payroll_variables')->insertGetId([
            'type' => $sourceVariable->type,
            'name' => $sourceVariable->name,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function resolvePayrollPeriod(Connection $target, int $sourcePeriodId): ?int
    {
        $period = DB::table('payroll_periods')->find($sourcePeriodId);

        if ($period === null) {
            return null;
        }

        $row = $target->table('payroll_periods')
            ->when($period->period_month, fn ($query) => $query->where('period_month', $period->period_month))
            ->when(! $period->period_month, fn ($query) => $query->where('name', $period->name))
            ->first();

        return $row === null ? null : (int) $row->id;
    }

    private function resolveLeavePolicy(Connection $target, int $sourcePolicyId): ?int
    {
        $policy = DB::table('annual_leave_policies')->find($sourcePolicyId);

        if ($policy === null) {
            return null;
        }

        $id = $target->table('annual_leave_policies')->where('year', $policy->year)->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * @return list<object>
     */
    private function rowsForEmployeeChildren(string $table, string $foreignKey, array $ids): array
    {
        return $ids === []
            ? []
            : DB::table($table)->whereIn($foreignKey, $ids)->orderBy('id')->get()->all();
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function filterColumns(Connection $connection, string $table, array $row): array
    {
        $columns = Schema::connection($connection->getName())->getColumnListing($table);

        return array_intersect_key($row, array_flip($columns));
    }

    /**
     * @return array<string, int>
     */
    private function sourceCounts(Karyawan $employee): array
    {
        $counts = [];

        foreach (array_merge(
            ['karyawans' => 1],
            array_combine(self::CopiedTables, array_fill(0, count(self::CopiedTables), 0)),
        ) as $table => $default) {
            if ($table === 'karyawans') {
                $counts[$table] = 1;
                continue;
            }

            if (! Schema::hasTable($table)) {
                $counts[$table] = 0;
                continue;
            }

            if (Schema::hasColumn($table, 'karyawan_id')) {
                $counts[$table] = DB::table($table)->where('karyawan_id', $employee->id)->count();
                continue;
            }

            if ($table === 'leave_request_approvals') {
                $counts[$table] = DB::table($table)
                    ->whereIn('leave_request_id', DB::table('leave_requests')->where('karyawan_id', $employee->id)->select('id'))
                    ->count();
                continue;
            }

            if ($table === 'leave_balance_adjustments') {
                $counts[$table] = DB::table($table)
                    ->whereIn('employee_leave_balance_id', DB::table('employee_leave_balances')->where('karyawan_id', $employee->id)->select('id'))
                    ->count();
                continue;
            }

            if ($table === 'leave_request_leave_usages') {
                $counts[$table] = DB::table($table)
                    ->whereIn('leave_request_id', DB::table('leave_requests')->where('karyawan_id', $employee->id)->select('id'))
                    ->count();
            }
        }

        return $counts;
    }

    private function targetFingerprint(Connection $target, int $targetId, array $counts): string
    {
        $employee = $target->table('karyawans')->where('id', $targetId)->first();

        if ($employee === null) {
            throw new RuntimeException('Karyawan tujuan tidak ditemukan saat verifikasi.');
        }

        $state = [
            'employee' => [
                $employee->uuid,
                $employee->nip,
                $employee->updated_at,
                $employee->archived_at,
            ],
        ];

        foreach (self::CopiedTables as $table) {
            if (Schema::connection($target->getName())->hasColumn($table, 'karyawan_id')) {
                $query = $target->table($table)->where('karyawan_id', $targetId);
                $state[$table] = [
                    'count' => (clone $query)->count(),
                    'latest' => Schema::connection($target->getName())->hasColumn($table, 'updated_at')
                        ? (clone $query)->max('updated_at')
                        : null,
                ];
            }
        }

        return hash('sha256', json_encode($state, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function presensiPayload(
        string $operationId,
        Karyawan $employee,
        string $targetTenant,
        int $targetNip,
        ?string $companyName,
    ): array {
        return [
            'operation_id' => $operationId,
            'source_db_code' => $this->destinations->currentTenantCode(),
            'target_db_code' => $targetTenant,
            'source_nip' => (int) $employee->nip,
            'target_nip' => $targetNip,
            'email' => (string) $employee->email,
            'name' => (string) $employee->nama,
            'company_name' => $companyName,
            'outsource' => $employee->outsource?->value === 'OS' ? 1 : 0,
        ];
    }

    private function activeOperationExists(int $employeeId): bool
    {
        return EmployeeMigrationOperation::query()
            ->where('source_karyawan_id', $employeeId)
            ->whereIn('status', [
                'preparing',
                'target_data_copied',
                'presensi_reserved',
                'presensi_committed',
                'needs_attention',
                'rollback_pending',
            ])
            ->exists();
    }

    private function normalizeTenant(string $tenant): string
    {
        $normalized = strtolower(trim($tenant));
        $aliases = [
            'factory' => 'factoryv2',
            'payroll' => 'factoryv2',
            'office' => 'officev2',
            'salary' => 'officev2',
            'sti' => 'stiv2',
            'bai' => 'baiv2',
        ];

        return $aliases[$normalized] ?? $normalized;
    }
}
