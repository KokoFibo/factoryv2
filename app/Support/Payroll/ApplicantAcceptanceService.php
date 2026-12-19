<?php

namespace App\Support\Payroll;

use App\Enums\ApplicantStatus;
use App\Enums\KaryawanStatus;
use App\Models\ApplicantAcceptanceEvent;
use App\Models\ApplicantData;
use App\Models\Etnis;
use App\Models\Karyawan;
use App\Models\User;
use App\Support\PayrollAuditService;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class ApplicantAcceptanceService
{
    public const UNDO_HOURS = 6;

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ApplicantFileStorage $files,
        private readonly EmployeeDocumentStorage $documents,
        private readonly PayrollAuditService $audit,
        private readonly KaryawanEmploymentService $employment,
    ) {}

    public function accept(ApplicantData $applicant, User $actor): Karyawan
    {
        $companyCode = $this->assertCompany($applicant);
        $this->assertApplicantHasNoPriorExit($applicant);

        $email = mb_strtolower(trim((string) $applicant->email));

        if ($email === '') {
            throw ValidationException::withMessages([
                'email' => 'Email applicant wajib diisi sebelum status diterima.',
            ]);
        }

        $existing = Karyawan::withoutGlobalScopes()
            ->where('source_applicant_id', $applicant->id)
            ->first();
        $completedEvent = $this->latestEventQuery($applicant)
            ->where('integration_status', 'completed')
            ->first();

        if ($completedEvent !== null && $existing instanceof Karyawan) {
            $applicant->forceFill([
                'recruitment_status' => ApplicantStatus::Accepted,
            ])->save();

            return $existing;
        }

        if (trim((string) $applicant->nama) === '') {
            throw ValidationException::withMessages([
                'name' => 'Nama applicant wajib diisi sebelum status diterima.',
            ]);
        }

        $emailExists = Karyawan::withoutGlobalScopes()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->when(
                $existing instanceof Karyawan,
                fn ($query) => $query->where('id', '!=', $existing->id),
            )
            ->exists();

        if ($emailExists) {
            throw ValidationException::withMessages([
                'email' => 'Email applicant sudah digunakan oleh karyawan lain.',
            ]);
        }

        $operationId = (string) Str::uuid();
        $acceptedAt = now();
        $previousStatus = $applicant->recruitment_status ?? ApplicantStatus::Applied;
        $employeeCreated = ! $existing instanceof Karyawan;
        $copied = collect();
        $employee = $existing;
        $event = null;
        $provisioned = null;

        try {
            DB::transaction(function () use (
                $applicant,
                $actor,
                $acceptedAt,
                $companyCode,
                $email,
                $operationId,
                $previousStatus,
                $employeeCreated,
                &$copied,
                &$employee,
                &$event,
            ): void {
                if (! $employee instanceof Karyawan) {
                    $employee = Karyawan::withoutGlobalScopes()->create([
                        'source_applicant_id' => $applicant->id,
                        'id_file_karyawan' => $applicant->applicant_id,
                        'nip' => karyawan_next_nip(),
                        'nama' => $applicant->nama,
                        'email' => $email,
                        'hp' => $applicant->hp,
                        'telepon' => $applicant->telp,
                        'tempat_lahir' => $applicant->tempat_lahir,
                        'tanggal_lahir' => $applicant->tgl_lahir,
                        'gender' => $applicant->gender,
                        'status_pernikahan' => $applicant->status_pernikahan,
                        'golongan_darah' => $applicant->golongan_darah,
                        'agama' => $applicant->agama,
                        'etnis_id' => $this->etnisId($applicant->etnis),
                        'jenis_identitas' => $this->identityType($applicant->jenis_identitas),
                        'no_identitas' => $applicant->no_identitas,
                        'alamat_identitas' => $applicant->alamat_identitas,
                        'alamat_tinggal_sekarang' => $applicant->alamat_tinggal_sekarang,
                        'nama_bank' => $applicant->nomor_rekening ? 'BRI' : null,
                        'nomor_rekening' => $applicant->nomor_rekening,
                        'no_npwp' => $applicant->no_npwp,
                        'status_karyawan' => KaryawanStatus::Pkwt,
                        'tanggal_bergabung' => $acceptedAt->toDateString(),
                        'company_id' => null,
                        'ptkp' => $applicant->ptkp,
                        'nama_contact_darurat' => $applicant->nama_contact_darurat,
                        'contact_darurat_1' => $applicant->contact_darurat_1,
                        'hubungan_1' => $applicant->hubungan_1,
                        'nama_contact_darurat_2' => $applicant->nama_contact_darurat_2,
                        'contact_darurat_2' => $applicant->contact_darurat_2,
                        'hubungan_2' => $applicant->hubungan_2,
                        'pendidikan' => $applicant->pendidikan,
                        'jurusan' => $applicant->jurusan,
                        'nama_kampus' => $applicant->nama_kampus,
                        'tanggal_update' => now()->toDateString(),
                    ]);

                    $copied = $this->files->copyApplicantFiles($applicant, $employee, $companyCode);
                    $this->documents->forgetFor($employee);
                } else {
                    $employee->forceFill([
                        'id_file_karyawan' => $employee->id_file_karyawan ?: $applicant->applicant_id,
                        'tanggal_bergabung' => $employee->tanggal_bergabung ?: $acceptedAt->toDateString(),
                    ])->save();
                }

                $event = ApplicantAcceptanceEvent::query()->create([
                    'operation_id' => $operationId,
                    'applicant_id' => $applicant->id,
                    'applicant_label' => "{$applicant->applicant_id} - {$applicant->nama}",
                    'previous_status' => $previousStatus->value,
                    'employee_id' => $employee->id,
                    'employee_nip' => $employee->nip,
                    'employee_created' => $employeeCreated,
                    'copied_file_paths' => $copied->pluck('path')->values()->all(),
                    'integration_status' => 'pending',
                    'accepted_by' => $actor->id,
                    'accepted_at' => $acceptedAt,
                    'undo_deadline_at' => $acceptedAt->copy()->addHours(self::UNDO_HOURS),
                ]);
            });

            $provisioned = $this->employment->provisionAcceptedApplicant(
                $applicant,
                $employee,
                $operationId,
                ! $employeeCreated,
            );
            $event->forceFill([
                'presensi_user_id' => $provisioned['user_id'],
                'presensi_account_created' => (bool) ($provisioned['account_created'] ?? true),
                'integration_response' => $provisioned,
            ])->save();

            DB::transaction(function () use (
                $applicant,
                $actor,
                $employee,
                $event,
                $provisioned,
            ): void {
                $applicant->forceFill([
                    'recruitment_status' => ApplicantStatus::Accepted,
                ])->save();
                $event->forceFill([
                    'integration_status' => 'completed',
                ])->save();

                $this->audit->record(
                    eventType: 'applicant_accepted',
                    subjectType: 'applicant',
                    subjectId: $applicant->id,
                    subjectLabel: "{$applicant->applicant_id} - {$applicant->nama}",
                    metadata: [
                        'employee_id' => $employee->id,
                        'employee_nip' => $employee->nip,
                        'presensi_user_id' => $provisioned['user_id'],
                        'acceptance_operation_id' => $event->operation_id,
                    ],
                    employee: $employee,
                    actor: $actor,
                );
            });

            return $employee;
        } catch (Throwable $exception) {
            if (
                $provisioned !== null
                && ($provisioned['account_created'] ?? false)
                && $event instanceof ApplicantAcceptanceEvent
            ) {
                try {
                    $this->employment->removeProvisionedApplicant($event);
                } catch (Throwable $compensationException) {
                    report($compensationException);
                }
            }

            $this->files->deletePayrollPaths($copied->pluck('path')->all());

            if ($employeeCreated && $employee instanceof Karyawan) {
                Karyawan::withoutGlobalScopes()->whereKey($employee->id)->delete();
            }

            if ($event instanceof ApplicantAcceptanceEvent) {
                $event->forceFill([
                    'integration_status' => 'failed',
                    'integration_error' => $exception->getMessage(),
                ])->save();
            }

            throw $exception;
        }
    }

    public function undo(
        ApplicantData $applicant,
        User $actor,
    ): ApplicantAcceptanceEvent {
        $this->assertCompany($applicant);

        if ($applicant->recruitment_status !== ApplicantStatus::Accepted) {
            throw ValidationException::withMessages([
                'undo' => 'Undo hanya berlaku untuk applicant berstatus Diterima.',
            ]);
        }

        $event = $this->latestEventQuery($applicant)
            ->where('integration_status', 'completed')
            ->whereNull('undone_at')
            ->where('undo_deadline_at', '>=', now())
            ->first();

        if ($event === null) {
            throw ValidationException::withMessages([
                'undo' => 'Acceptance tidak dapat dibatalkan atau batas 6 jam telah berakhir.',
            ]);
        }

        if ($event->presensi_account_created) {
            $this->employment->removeProvisionedApplicant($event);
        }

        $this->files->deletePayrollPaths($event->copied_file_paths ?? []);

        DB::transaction(function () use ($applicant, $actor, $event): void {
            if ($event->employee_created && $event->employee_id !== null) {
                Karyawan::withoutGlobalScopes()
                    ->whereKey($event->employee_id)
                    ->delete();
            }

            $applicant->forceFill([
                'recruitment_status' => ApplicantStatus::from($event->previous_status),
            ])->save();
            $event->forceFill([
                'undone_at' => now(),
                'undone_by' => $actor->id,
            ])->save();

            $this->audit->record(
                eventType: 'applicant_acceptance_undone',
                subjectType: 'applicant',
                subjectId: $applicant->id,
                subjectLabel: "{$applicant->applicant_id} - {$applicant->nama}",
                metadata: [
                    'acceptance_operation_id' => $event->operation_id,
                    'employee_id' => $event->employee_id,
                    'employee_nip' => $event->employee_nip,
                    'presensi_user_id' => $event->presensi_user_id,
                    'restored_status' => $event->previous_status,
                ],
                actor: $actor,
            );
        });

        return $event->refresh();
    }

    public function latestUndoable(ApplicantData $applicant): ?ApplicantAcceptanceEvent
    {
        return $this->latestEventQuery($applicant)
            ->where('integration_status', 'completed')
            ->whereNull('undone_at')
            ->where('undo_deadline_at', '>=', now())
            ->first();
    }

    private function latestEventQuery(ApplicantData $applicant): Builder
    {
        return ApplicantAcceptanceEvent::query()
            ->where('applicant_id', $applicant->id)
            ->latest('accepted_at');
    }

    private function assertCompany(ApplicantData $applicant): string
    {
        $companyCode = $this->tenant->tenantCode();
        $applicant->loadMissing('company');

        if ($companyCode === null || $applicant->company?->code !== $companyCode) {
            throw ValidationException::withMessages([
                'status' => 'Applicant bukan milik perusahaan payroll yang aktif.',
            ]);
        }

        return $companyCode;
    }

    private function assertApplicantHasNoPriorExit(ApplicantData $applicant): void
    {
        $identityNumber = trim((string) $applicant->no_identitas);

        if ($identityNumber === '') {
            throw ValidationException::withMessages([
                'status' => 'NIK applicant wajib diisi sebelum status diterima.',
            ]);
        }

        $identityHash = karyawan_blind_index($identityNumber);
        $matches = Karyawan::query()
            ->where('no_identitas_hash', $identityHash)
            ->where(function ($query): void {
                $query->whereIn('status_karyawan', [
                    KaryawanStatus::Resigned->value,
                    KaryawanStatus::Blacklist->value,
                ])
                    ->orWhereNotNull('tanggal_resigned')
                    ->orWhereNotNull('tanggal_blacklist');
            })
            ->get();

        /** @var Karyawan|null $match */
        $match = $matches
            ->sortBy(fn (Karyawan $employee): int => $employee->status_karyawan === KaryawanStatus::Blacklist ? 0 : 1)
            ->first();

        if (! $match instanceof Karyawan) {
            return;
        }

        $isBlacklist = $match->status_karyawan === KaryawanStatus::Blacklist
            || $match->tanggal_blacklist !== null;
        $statusLabel = $isBlacklist ? 'Blacklist' : 'Resigned';
        $exitDate = $isBlacklist ? $match->tanggal_blacklist : $match->tanggal_resigned;

        throw ValidationException::withMessages([
            'status' => sprintf(
                'Applicant tidak dapat diterima. NIK ini tercatat pada karyawan %s (NIP %s) dengan status %s%s.',
                $match->nama,
                $match->nip,
                $statusLabel,
                $exitDate ? ' tanggal '.$exitDate->format('d-m-Y') : '',
            ),
        ]);
    }

    private function etnisId(?string $name): ?int
    {
        $name = trim((string) $name);

        if ($name === '') {
            return null;
        }

        $existing = Etnis::query()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->first();

        return ($existing ?? Etnis::query()->create(['name' => $name]))->id;
    }

    private function identityType(?string $type): ?string
    {
        return match (mb_strtolower(trim((string) $type))) {
            'ktp' => 'KTP',
            'passport', 'paspor' => 'Paspor',
            'sim' => 'SIM',
            default => $type,
        };
    }
}
