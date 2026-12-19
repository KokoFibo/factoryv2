<?php

namespace App\Support\Payroll;

use App\Enums\ApplicantStatus;
use App\Models\ApplicantData;
use App\Models\Karyawan;
use App\Models\User;
use App\Support\PayrollAuditService;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ApplicantLifecycleService
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ApplicantAcceptanceService $acceptance,
        private readonly ApplicantFileStorage $files,
        private readonly PayrollAuditService $audit,
    ) {}

    public function updateStatus(ApplicantData $applicant, ApplicantStatus $status, User $actor): Karyawan|ApplicantData
    {
        $this->assertCompany($applicant);

        if ($status === ApplicantStatus::Accepted) {
            return $this->acceptance->accept($applicant, $actor);
        }

        if ($applicant->recruitment_status === ApplicantStatus::Accepted) {
            throw ValidationException::withMessages([
                'status' => 'Applicant yang sudah diterima harus dibatalkan melalui fitur undo.',
            ]);
        }

        $oldStatus = $applicant->recruitment_status;
        $applicant->forceFill(['recruitment_status' => $status])->save();

        $this->audit->record(
            eventType: 'applicant_status_updated',
            subjectType: 'applicant',
            subjectId: $applicant->id,
            subjectLabel: "{$applicant->applicant_id} - {$applicant->nama}",
            changes: [[
                'field' => 'recruitment_status',
                'label' => 'Status rekrutmen',
                'old' => $oldStatus?->value,
                'new' => $status->value,
            ]],
            actor: $actor,
        );

        return $applicant;
    }

    public function delete(ApplicantData $applicant, User $actor): void
    {
        $this->assertCompany($applicant);
        $companyCode = (string) $this->tenant->tenantCode();
        $applicantId = $applicant->id;
        $applicantLabel = "{$applicant->applicant_id} - {$applicant->nama}";

        $this->files->deleteApplicantFiles($applicant, $companyCode);

        DB::connection('applicant')->transaction(function () use ($applicant): void {
            DB::connection('applicant')
                ->table('applicant_password_resets')
                ->where('applicant_data_id', $applicant->id)
                ->delete();

            DB::connection('applicant')
                ->table('applicantfiles')
                ->where('id_karyawan', $applicant->applicant_id)
                ->delete();

            $applicant->delete();
        });

        $this->audit->record(
            eventType: 'applicant_deleted',
            subjectType: 'applicant',
            subjectId: $applicantId,
            subjectLabel: $applicantLabel,
            metadata: ['company_code' => $companyCode],
            actor: $actor,
        );
    }

    private function assertCompany(ApplicantData $applicant): void
    {
        $applicant->loadMissing('company');
        $companyCode = $this->tenant->tenantCode();

        if ($companyCode === null || $applicant->company?->code !== $companyCode) {
            throw ValidationException::withMessages([
                'status' => 'Applicant bukan milik perusahaan payroll yang aktif.',
            ]);
        }
    }
}
