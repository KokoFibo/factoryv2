<?php

namespace App\Support\Payroll;

use App\Enums\KaryawanStatus;
use App\Models\ApplicantAcceptanceEvent;
use App\Models\ApplicantData;
use App\Models\Karyawan;
use App\Models\KaryawanEmploymentEvent;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Throwable;

class KaryawanEmploymentService
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly PayrollService $payrollService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function snapshot(Karyawan $employee): array
    {
        $employee->loadMissing(['company', 'directorate', 'department', 'jabatan', 'jobGrade']);

        return [
            'nip' => $employee->nip,
            'name' => $employee->nama,
            'email' => $employee->email,
            'hp' => $employee->hp,
            'telepon' => $employee->telepon,
            'status' => $employee->status_karyawan?->value,
            'join_date' => $employee->tanggal_bergabung?->toDateString(),
            'resigned_at' => $employee->tanggal_resigned?->toDateString(),
            'blacklisted_at' => $employee->tanggal_blacklist?->toDateString(),
            'organization' => [
                'company' => $employee->company?->name,
                'directorate' => $employee->directorate?->name,
                'department' => $employee->department?->name,
                'jabatan' => $employee->jabatan?->name,
                'job_grade' => $employee->jobGrade?->grade,
            ],
            'employment' => [
                'outsource' => $employee->outsource?->value,
                'payroll_method' => $employee->metode_penggajian?->value,
            ],
            'compensation' => [
                'gaji_pokok' => $employee->gaji_pokok,
                'gaji_tetap' => $employee->gaji_tetap,
                'gaji_overtime' => $employee->gaji_overtime,
                'gaji_shift_malam_satpam' => $employee->gaji_shift_malam_satpam,
                'tunjangan_jabatan' => $employee->tunjangan_jabatan,
                'tunjangan_bahasa' => $employee->tunjangan_bahasa,
                'tunjangan_skill' => $employee->tunjangan_skill,
                'tunjangan_lembur_sabtu' => $employee->tunjangan_lembur_sabtu,
                'tunjangan_lama_kerja' => $employee->tunjangan_lama_kerja,
                'tunjangan_housing' => $employee->tunjangan_housing,
                'gaji_bpjs' => $employee->gaji_bpjs,
            ],
        ];
    }

    public function assertStatusTransitionAllowed(
        Karyawan $employee,
        KaryawanStatus $newStatus,
    ): void {
        $previousStatus = $employee->status_karyawan;

        if ($previousStatus === null) {
            throw ValidationException::withMessages([
                'status_karyawan' => 'Status karyawan saat ini tidak valid.',
            ]);
        }

        if ($previousStatus === $newStatus) {
            return;
        }

        if ($previousStatus === KaryawanStatus::Blacklist) {
            throw ValidationException::withMessages([
                'status_karyawan' => 'Blacklist hanya dapat dikoreksi melalui undo maksimal 6 jam.',
            ]);
        }

        if (
            $previousStatus === KaryawanStatus::Resigned
            && ! in_array($newStatus, [KaryawanStatus::Resigned, KaryawanStatus::Blacklist], true)
        ) {
            throw ValidationException::withMessages([
                'status_karyawan' => 'Karyawan Resigned harus diproses melalui fitur reinstate.',
            ]);
        }

        if (in_array($newStatus, [KaryawanStatus::Resigned, KaryawanStatus::Blacklist], true)) {
            if ($employee->tanggal_bergabung === null) {
                throw ValidationException::withMessages([
                    'tanggal_bergabung' => 'Tanggal bergabung wajib tersedia sebelum mengubah status.',
                ]);
            }

            $this->assertNoLeaveApproverAssignments($employee);
        }
    }

    public function terminateActiveEmployee(
        Karyawan $employee,
        KaryawanStatus $targetStatus,
        CarbonImmutable $effectiveDate,
        User $actor,
        string $reason,
    ): KaryawanEmploymentEvent {
        if (! in_array($targetStatus, [KaryawanStatus::Resigned, KaryawanStatus::Blacklist], true)) {
            throw new RuntimeException('Status penonaktifan karyawan tidak valid.');
        }

        return DB::transaction(function () use (
            $employee,
            $targetStatus,
            $effectiveDate,
            $actor,
            $reason,
        ): KaryawanEmploymentEvent {
            $employee = Karyawan::query()
                ->whereKey($employee->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (
                ! in_array(
                    $employee->status_karyawan?->value,
                    KaryawanStatus::valuesForFilter('active'),
                    true,
                )
            ) {
                throw ValidationException::withMessages([
                    'status_karyawan' => 'Hanya karyawan aktif yang dapat diproses dari dashboard.',
                ]);
            }

            $this->assertStatusTransitionAllowed($employee, $targetStatus);
            $previousStatus = $employee->status_karyawan;
            $previousJoinDate = $employee->tanggal_bergabung?->toImmutable();

            if ($previousStatus === null || $previousJoinDate === null) {
                throw ValidationException::withMessages([
                    'status_karyawan' => 'Data status atau tanggal bergabung karyawan belum lengkap.',
                ]);
            }

            $previousResignedAt = $employee->tanggal_resigned?->toImmutable();
            $previousBlacklistedAt = $employee->tanggal_blacklist?->toImmutable();
            $previousEmail = $employee->email;
            $snapshot = $this->snapshot($employee);
            $dateField = $targetStatus === KaryawanStatus::Blacklist
                ? 'tanggal_blacklist'
                : 'tanggal_resigned';

            $employee->update([
                'status_karyawan' => $targetStatus->value,
                $dateField => $effectiveDate->toDateString(),
                'tanggal_update' => now()->toDateString(),
            ]);

            return $this->recordStatusChange(
                employee: $employee->refresh(),
                previousStatus: $previousStatus,
                previousJoinDate: $previousJoinDate,
                previousResignedAt: $previousResignedAt,
                previousBlacklistedAt: $previousBlacklistedAt,
                previousEmail: $previousEmail,
                actor: $actor,
                snapshot: $snapshot,
                reason: $reason,
            );
        });
    }

    public function recordStatusChange(
        Karyawan $employee,
        KaryawanStatus $previousStatus,
        CarbonImmutable $previousJoinDate,
        ?CarbonImmutable $previousResignedAt,
        ?CarbonImmutable $previousBlacklistedAt,
        ?string $previousEmail,
        User $actor,
        array $snapshot,
        string $reason = 'Perubahan status melalui form karyawan',
    ): KaryawanEmploymentEvent {
        $this->assertNoLeaveApproverAssignments($employee);
        $currentStatus = $employee->status_karyawan;

        if (! in_array($currentStatus, [KaryawanStatus::Resigned, KaryawanStatus::Blacklist], true)) {
            throw new RuntimeException('Status perubahan employment tidak valid.');
        }

        $changedAt = now();
        $event = KaryawanEmploymentEvent::query()->create([
            'karyawan_id' => $employee->id,
            'operation_id' => (string) Str::uuid(),
            'event_type' => 'status_changed',
            'from_status' => $previousStatus->value,
            'to_status' => $currentStatus->value,
            'previous_join_date' => $previousJoinDate->toDateString(),
            'previous_resigned_at' => $previousResignedAt?->toDateString(),
            'previous_blacklisted_at' => $previousBlacklistedAt?->toDateString(),
            'effective_at' => ($currentStatus === KaryawanStatus::Blacklist
                ? $employee->tanggal_blacklist
                : $employee->tanggal_resigned)->toDateString(),
            'snapshot' => $snapshot,
            'reason' => $reason,
            'changed_by' => $actor->id,
            'changed_at' => $changedAt,
            'undo_deadline_at' => null,
            'integration_status' => 'pending',
        ]);

        try {
            $response = $this->client()->post('/internal/employees/deactivate', [
                'operation_id' => $event->operation_id,
                'tenant_code' => $this->tenantCode(),
                'db_code' => $this->tenantCode(),
                'nip' => $employee->nip,
                'old_email' => $previousEmail,
                'email' => $employee->email,
                'status' => $currentStatus === KaryawanStatus::Blacklist ? 'blacklist' : 'resigned',
                'date' => ($currentStatus === KaryawanStatus::Blacklist
                    ? $employee->tanggal_blacklist
                    : $employee->tanggal_resigned)?->toDateString(),
            ])->throw()->json();
        } catch (RequestException $exception) {
            throw ValidationException::withMessages([
                'status_karyawan' => (string) (
                    $exception->response->json('message')
                    ?? 'Layanan PresensiDB menolak penonaktifan akun.'
                ),
            ]);
        } catch (ConnectionException) {
            throw ValidationException::withMessages([
                'status_karyawan' => 'Layanan PresensiDB tidak dapat dihubungi. Perubahan status dibatalkan.',
            ]);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages([
                'status_karyawan' => $exception->getMessage(),
            ]);
        }

        $event->update([
            'integration_status' => 'completed',
            'integration_response' => $response,
        ]);

        return $event->refresh();
    }

    /**
     * @return array<string, mixed>
     */
    public function syncEmailChange(
        Karyawan $employee,
        ?string $oldEmail,
        string $newEmail,
    ): array {
        try {
            return $this->client()->post('/internal/employees/update-email', [
                'operation_id' => (string) Str::uuid(),
                'db_code' => $this->tenantCode(),
                'nip' => $employee->nip,
                'old_email' => $oldEmail,
                'new_email' => $newEmail,
            ])->throw()->json();
        } catch (RequestException $exception) {
            throw ValidationException::withMessages([
                'email' => (string) (
                    $exception->response->json('message')
                    ?? 'Layanan PresensiDB menolak perubahan email.'
                ),
            ]);
        } catch (ConnectionException) {
            throw ValidationException::withMessages([
                'email' => 'Layanan PresensiDB tidak dapat dihubungi. Perubahan email dibatalkan.',
            ]);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages([
                'email' => $exception->getMessage(),
            ]);
        }
    }

    public function syncLeaveApproverRoles(
        Karyawan $employee,
        ?int $previousSupervisorNip,
        ?int $previousManagerNip,
    ): void {
        $dbCode = $this->tenantCode();

        if ($employee->leave_supervisor_nip !== null) {
            $this->syncPresensiRole($dbCode, $employee->leave_supervisor_nip, 3);
        }

        if ($employee->leave_manager_nip !== null) {
            $this->syncPresensiRole($dbCode, $employee->leave_manager_nip, 4);
        }

        $managerNips = Karyawan::query()->whereNotNull('leave_manager_nip')->pluck('leave_manager_nip');
        $supervisorNips = Karyawan::query()->whereNotNull('leave_supervisor_nip')->pluck('leave_supervisor_nip');

        if (
            $previousSupervisorNip !== null
            && $previousSupervisorNip !== $employee->leave_supervisor_nip
            && ! $supervisorNips->contains($previousSupervisorNip)
            && ! $managerNips->contains($previousSupervisorNip)
        ) {
            $this->syncPresensiRole($dbCode, $previousSupervisorNip, 1);
        }

        if (
            $previousManagerNip !== null
            && $previousManagerNip !== $employee->leave_manager_nip
            && ! $managerNips->contains($previousManagerNip)
            && ! $supervisorNips->contains($previousManagerNip)
        ) {
            $this->syncPresensiRole($dbCode, $previousManagerNip, 1);
        }
    }

    /**
     * @param  list<array{nip: int, role: int}>  $roles
     */
    public function syncBulkLeaveApproverRoles(array $roles): void
    {
        if ($roles === []) {
            return;
        }

        $this->postToPresensi(
            '/internal/users/workflow-roles/bulk',
            [
                'db_code' => $this->tenantCode(),
                'roles' => $roles,
            ],
            'leave_bulk_assignment',
            'Role approval cuti pada akun Presensi gagal diperbarui.',
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function provisionAcceptedApplicant(
        ApplicantData $applicant,
        Karyawan $employee,
        string $operationId,
        bool $allowExistingAccount = false,
    ): array {
        return $this->postToPresensi(
            '/internal/applicant-provisioning',
            [
                'operation_id' => $operationId,
                'allow_existing_account' => $allowExistingAccount,
                'db_code' => $this->tenantCode(),
                'nip' => $employee->nip,
                'name' => $employee->nama,
                'email' => $employee->email,
                'company_name' => $employee->company?->name
                    ?? $this->tenant->company()?->name
                    ?? $applicant->company?->name,
                'role' => 1,
                'language' => 'Id',
                'outsource' => $employee->outsource?->value === 'OS' ? 1 : 0,
            ],
            'status',
            'Pembuatan akun Presensi untuk applicant gagal.',
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function removeProvisionedApplicant(ApplicantAcceptanceEvent $event): array
    {
        return $this->postToPresensi(
            '/internal/applicant-provisioning/remove',
            [
                'operation_id' => $event->operation_id,
                'db_code' => $this->tenantCode(),
                'nip' => $event->employee_nip,
                'user_id' => $event->presensi_user_id,
            ],
            'status',
            'Penghapusan akun Presensi applicant gagal.',
        );
    }

    /**
     * @param  array{target_status: string, active_from: string, new_email: string, reason?: string|null}  $data
     */
    public function reinstate(Karyawan $employee, array $data, User $actor): KaryawanEmploymentEvent
    {
        if ($employee->status_karyawan !== KaryawanStatus::Resigned) {
            throw ValidationException::withMessages([
                'status_karyawan' => 'Reinstate hanya berlaku untuk karyawan Resigned.',
            ]);
        }

        $oldNip = (int) $employee->nip;
        $oldEmail = filled($employee->email) ? (string) $employee->email : null;
        $snapshot = $this->snapshot($employee);
        $event = DB::transaction(function () use ($employee, $data, $actor, $oldNip, $oldEmail, $snapshot): KaryawanEmploymentEvent {
            $event = KaryawanEmploymentEvent::query()->create([
                'karyawan_id' => $employee->id,
                'operation_id' => (string) Str::uuid(),
                'event_type' => 'reinstatement',
                'from_status' => KaryawanStatus::Resigned->value,
                'to_status' => $data['target_status'],
                'previous_join_date' => $employee->tanggal_bergabung?->toDateString(),
                'previous_resigned_at' => $employee->tanggal_resigned?->toDateString(),
                'previous_blacklisted_at' => $employee->tanggal_blacklist?->toDateString(),
                'effective_at' => $data['active_from'],
                'snapshot' => $snapshot,
                'reason' => $data['reason'] ?? null,
                'changed_by' => $actor->id,
                'changed_at' => now(),
                'integration_status' => 'pending',
            ]);
            try {
                $response = $this->client()->post('/internal/reinstatements', [
                    'operation_id' => $event->operation_id,
                    'db_code' => $this->tenantCode(),
                    'nip' => $oldNip,
                    'old_email' => $oldEmail,
                    'new_email' => $data['new_email'],
                    'name' => $employee->nama,
                    'company_name' => $employee->company?->name ?? $this->tenant->company()?->name ?? 'Payroll',
                    'role' => 1,
                    'language' => 'Id',
                    'outsource' => $employee->outsource?->value === 'OS' ? 1 : 0,
                ])->throw()->json();
            } catch (RequestException $exception) {
                throw ValidationException::withMessages([
                    'reinstate' => (string) (
                        $exception->response->json('message')
                        ?? 'Layanan PresensiDB menolak proses reinstate.'
                    ),
                ]);
            } catch (ConnectionException) {
                throw ValidationException::withMessages([
                    'reinstate' => 'Layanan PresensiDB tidak dapat dihubungi. Perubahan payroll dibatalkan.',
                ]);
            } catch (RuntimeException $exception) {
                throw ValidationException::withMessages([
                    'reinstate' => $exception->getMessage(),
                ]);
            }
            $employee->update([
                'nip' => $response['resolved_nip'],
                'email' => $data['new_email'],
                'status_karyawan' => $data['target_status'],
                'tanggal_bergabung' => $data['active_from'],
                'tanggal_resigned' => null,
                'tanggal_blacklist' => null,
                'tanggal_update' => now()->toDateString(),
            ]);
            $event->update([
                'integration_status' => 'completed',
                'integration_response' => $response,
            ]);

            return $event;
        });

        $this->payrollService->refreshDraftPeriods();

        return $event->refresh();
    }

    /**
     * @param  array{
     *     previous_status: string,
     *     email: string,
     *     role: int,
     *     language: string,
     *     outsource: int,
     *     company_name: string|null,
     *     reason: string
     * }  $data
     */
    public function recreateBlacklisted(
        Karyawan $employee,
        KaryawanEmploymentEvent $blacklistEvent,
        array $data,
        User $actor,
    ): KaryawanEmploymentEvent {
        $targetStatus = KaryawanStatus::tryFrom($data['previous_status']);

        if (
            $targetStatus === null
            || ! in_array($targetStatus, [
                KaryawanStatus::Pkwt,
                KaryawanStatus::Pkwtt,
                KaryawanStatus::Dirumahkan,
            ], true)
        ) {
            throw ValidationException::withMessages([
                'recovery' => 'Status sebelum Blacklist tidak dapat dipulihkan sebagai akun aktif.',
            ]);
        }

        $operationId = Uuid::uuid5(
            Uuid::NAMESPACE_URL,
            "blacklist-recovery:{$employee->uuid}:{$blacklistEvent->id}",
        )->toString();
        $event = DB::transaction(function () use (
            $employee,
            $data,
            $actor,
            $targetStatus,
            $operationId,
        ): KaryawanEmploymentEvent {
            $employee = Karyawan::query()
                ->whereKey($employee->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($employee->status_karyawan !== KaryawanStatus::Blacklist) {
                throw ValidationException::withMessages([
                    'recovery' => 'Karyawan tidak lagi berstatus Blacklist.',
                ]);
            }

            $snapshot = $this->snapshot($employee);
            $oldNip = (int) $employee->nip;
            $event = KaryawanEmploymentEvent::query()->create([
                'karyawan_id' => $employee->id,
                'operation_id' => $operationId,
                'event_type' => 'blacklist_recreation',
                'from_status' => KaryawanStatus::Blacklist->value,
                'to_status' => $targetStatus->value,
                'previous_join_date' => $employee->tanggal_bergabung?->toDateString(),
                'previous_resigned_at' => $employee->tanggal_resigned?->toDateString(),
                'previous_blacklisted_at' => $employee->tanggal_blacklist?->toDateString(),
                'effective_at' => now()->toDateString(),
                'snapshot' => $snapshot,
                'reason' => $data['reason'],
                'changed_by' => $actor->id,
                'changed_at' => now(),
                'integration_status' => 'pending',
            ]);

            try {
                $response = $this->client()->post('/internal/employees/recreate-blacklisted', [
                    'operation_id' => $operationId,
                    'db_code' => $this->tenantCode(),
                    'nip' => $oldNip,
                    'name' => $employee->nama,
                    'email' => $data['email'],
                    'company_name' => $data['company_name']
                        ?? $employee->company?->name
                        ?? $this->tenant->company()?->name,
                    'role' => $data['role'],
                    'language' => $data['language'],
                    'outsource' => $data['outsource'],
                ])->throw()->json();
            } catch (RequestException $exception) {
                throw ValidationException::withMessages([
                    'recovery' => (string) (
                        $exception->response->json('message')
                        ?? 'Layanan PresensiDB menolak pembuatan ulang akun.'
                    ),
                ]);
            } catch (ConnectionException) {
                throw ValidationException::withMessages([
                    'recovery' => 'Layanan PresensiDB tidak dapat dihubungi. Perubahan payroll dibatalkan.',
                ]);
            } catch (RuntimeException $exception) {
                throw ValidationException::withMessages([
                    'recovery' => $exception->getMessage(),
                ]);
            }

            $employee->update([
                'nip' => $response['resolved_nip'] ?? $oldNip,
                'email' => $response['email'] ?? $data['email'],
                'status_karyawan' => $targetStatus->value,
                'tanggal_resigned' => null,
                'tanggal_blacklist' => null,
                'tanggal_update' => now()->toDateString(),
            ]);
            $event->update([
                'integration_status' => 'completed',
                'integration_response' => $response,
            ]);

            return $event;
        });

        $this->payrollService->refreshDraftPeriods();

        return $event->refresh();
    }

    public function assertNoLeaveApproverAssignments(Karyawan $employee): void
    {
        $nip = $employee->nip;
        $hasEmployeeAssignment = Karyawan::query()
            ->where(function ($query) use ($nip): void {
                $query
                    ->where('leave_manager_nip', $nip)
                    ->orWhere('leave_supervisor_nip', $nip);
            })
            ->exists();
        $hasPendingAssignment = LeaveRequest::query()
            ->where(function ($query) use ($nip): void {
                $query
                    ->where(function ($query) use ($nip): void {
                        $query
                            ->where('status', 'pending_supervisor')
                            ->where('supervisor_nip', $nip);
                    })
                    ->orWhere(function ($query) use ($nip): void {
                        $query
                            ->where('status', 'pending_manager')
                            ->where('manager_nip', $nip);
                    });
            })
            ->exists();

        if ($hasEmployeeAssignment || $hasPendingAssignment) {
            throw ValidationException::withMessages([
                'status_karyawan' => 'Karyawan masih menjadi Manager atau Supervisor pada data karyawan atau pengajuan cuti pending. Pindahkan assignment melalui Developer Settings → Pengaturan Cuti terlebih dahulu.',
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function reassignLeaveApprover(
        Karyawan $oldApprover,
        string $roleType,
        int $replacementNip,
        User $actor,
        ?string $reason = null,
    ): array {
        if (! in_array($roleType, ['manager', 'supervisor'], true)) {
            throw ValidationException::withMessages([
                'role_type' => 'Jenis approver tidak valid.',
            ]);
        }

        if ($replacementNip === (int) $oldApprover->nip) {
            throw ValidationException::withMessages([
                'replacement_nip' => 'NIP pengganti harus berbeda dari approver lama.',
            ]);
        }

        $assignmentField = $roleType === 'manager' ? 'leave_manager_nip' : 'leave_supervisor_nip';
        $requestField = $roleType === 'manager' ? 'manager_nip' : 'supervisor_nip';
        $pendingStatus = $roleType === 'manager' ? 'pending_manager' : 'pending_supervisor';
        $replacementRole = $roleType === 'manager' ? 4 : 3;
        $replacement = Karyawan::query()
            ->where('nip', $replacementNip)
            ->whereIn('status_karyawan', KaryawanStatus::valuesForFilter('active'))
            ->first();

        if ($replacement === null) {
            throw ValidationException::withMessages([
                'replacement_nip' => 'NIP pengganti tidak ditemukan sebagai karyawan aktif pada tenant ini.',
            ]);
        }

        $assignedCount = Karyawan::query()
            ->where($assignmentField, $oldApprover->nip)
            ->count();
        $pendingCount = LeaveRequest::query()
            ->where('status', $pendingStatus)
            ->where($requestField, $oldApprover->nip)
            ->count();

        if ($assignedCount === 0 && $pendingCount === 0) {
            throw ValidationException::withMessages([
                'role_type' => 'Approver lama tidak memiliki assignment yang perlu dipindahkan.',
            ]);
        }

        return DB::transaction(function () use (
            $oldApprover,
            $replacement,
            $actor,
            $roleType,
            $assignmentField,
            $requestField,
            $pendingStatus,
            $replacementRole,
            $assignedCount,
            $pendingCount,
            $reason,
        ): array {
            Karyawan::query()
                ->where($assignmentField, $oldApprover->nip)
                ->update([$assignmentField => $replacement->nip]);
            Karyawan::query()
                ->whereKey($replacement->id)
                ->update([$assignmentField => null]);
            LeaveRequest::query()
                ->where('status', $pendingStatus)
                ->where($requestField, $oldApprover->nip)
                ->update([$requestField => $replacement->nip]);

            $oldStillManager = Karyawan::query()
                ->where('leave_manager_nip', $oldApprover->nip)
                ->exists();
            $oldStillSupervisor = Karyawan::query()
                ->where('leave_supervisor_nip', $oldApprover->nip)
                ->exists();
            $oldRole = $oldStillManager ? 4 : ($oldStillSupervisor ? 3 : 1);
            $event = KaryawanEmploymentEvent::query()->create([
                'karyawan_id' => $oldApprover->id,
                'operation_id' => (string) Str::uuid(),
                'event_type' => 'leave_approver_reassigned',
                'from_status' => $oldApprover->status_karyawan?->value,
                'to_status' => $oldApprover->status_karyawan?->value,
                'effective_at' => now()->toDateString(),
                'snapshot' => [
                    'role_type' => $roleType,
                    'old_nip' => (int) $oldApprover->nip,
                    'replacement_nip' => (int) $replacement->nip,
                    'assigned_employee_count' => $assignedCount,
                    'pending_request_count' => $pendingCount,
                    'old_role' => $oldRole,
                    'replacement_role' => $replacementRole,
                ],
                'reason' => $reason ?: ucfirst($roleType).' cuti dipindahkan ke NIP '.$replacement->nip.'.',
                'changed_by' => $actor->id,
                'changed_at' => now(),
                'integration_status' => 'pending',
            ]);

            try {
                $this->syncBulkLeaveApproverRoles([
                    ['nip' => (int) $replacement->nip, 'role' => $replacementRole],
                    ['nip' => (int) $oldApprover->nip, 'role' => $oldRole],
                ]);
            } catch (Throwable $exception) {
                $event->update([
                    'integration_status' => 'failed',
                    'integration_error' => $exception->getMessage(),
                ]);

                throw $exception;
            }

            $event->update([
                'integration_status' => 'completed',
                'integration_response' => [
                    'replacement_nip' => (int) $replacement->nip,
                    'replacement_role' => $replacementRole,
                    'old_role' => $oldRole,
                ],
            ]);

            return [
                'role_type' => $roleType,
                'old_nip' => (int) $oldApprover->nip,
                'replacement_nip' => (int) $replacement->nip,
                'assigned_employee_count' => $assignedCount,
                'pending_request_count' => $pendingCount,
                'old_role' => $oldRole,
                'replacement_role' => $replacementRole,
            ];
        });
    }

    public function tenantCode(): string
    {
        $code = $this->tenant->tenantCode();

        if ($code === null) {
            throw new RuntimeException('TENANT_CODE belum dikonfigurasi.');
        }

        return $code;
    }

    private function client(): PendingRequest
    {
        $token = trim((string) config('services.presensi_internal.token', ''));

        if ($token === '') {
            throw new RuntimeException('PRESENSI_INTERNAL_TOKEN belum dikonfigurasi.');
        }

        return Http::baseUrl(rtrim((string) config('services.presensi_internal.base_url'), '/'))
            ->withHeader('X-Presensi-Service-Token', $token)
            ->acceptJson()
            ->connectTimeout(3)
            ->timeout((int) config('services.presensi_internal.timeout', 30));
    }

    private function syncPresensiRole(string $dbCode, int $nip, int $role): void
    {
        $this->postToPresensi(
            '/internal/users/workflow-role',
            [
                'db_code' => $dbCode,
                'nip' => $nip,
                'role' => $role,
            ],
            $role === 3 ? 'leave_supervisor_nip' : ($role === 4 ? 'leave_manager_nip' : 'leave_manager_nip'),
            'Role approval cuti pada akun Presensi gagal diperbarui.',
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function postToPresensi(
        string $path,
        array $payload,
        string $errorKey,
        string $fallbackMessage,
    ): array {
        try {
            return $this->client()->post($path, $payload)->throw()->json();
        } catch (RequestException $exception) {
            throw ValidationException::withMessages([
                $errorKey => (string) (
                    $exception->response->json('message')
                    ?? $fallbackMessage
                ),
            ]);
        } catch (ConnectionException) {
            throw ValidationException::withMessages([
                $errorKey => 'Layanan PresensiDB tidak dapat dihubungi. Perubahan dibatalkan.',
            ]);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages([
                $errorKey => $exception->getMessage(),
            ]);
        }
    }
}
