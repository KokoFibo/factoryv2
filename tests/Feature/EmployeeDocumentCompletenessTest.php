<?php

use App\Enums\KaryawanStatus;
use App\Jobs\ScanEmployeeDocumentCompletenessJob;
use App\Models\Company;
use App\Models\Karyawan;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

function employeeCompletenessTenant(): array
{
    $firstCompany = Company::factory()->create([
        'name' => 'Company One',
        'code' => null,
    ]);
    $secondCompany = Company::factory()->create([
        'name' => 'Company Two',
        'code' => null,
    ]);

    config([
        'payroll.tenant_code' => 'factory-complete',
        'payroll.files.employee_document_source_fallback' => true,
        'filesystems.disks.payroll_s3.bucket' => 'source-complete',
        'filesystems.disks.tenant_s3.bucket' => 'tenant-complete',
        'filesystems.disks.tenant_s3.root' => 'tenants/factory-complete',
    ]);
    app()->forgetScopedInstances();

    return [$firstCompany, $secondCompany];
}

test('document completeness scan uses six required types and only active PKWT and PKWTT employees', function () {
    [$firstCompany, $secondCompany] = employeeCompletenessTenant();
    Storage::fake('payroll_s3');
    Storage::fake('tenant_s3');
    $seniorAdmin = User::factory()->create(['role' => 6]);

    Karyawan::factory()->create([
        'company_id' => $firstCompany->id,
        'nama' => 'Complete Employee',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'id_file_karyawan' => 'COMPLETE',
        'tanggal_bergabung' => '2026-10-01',
    ]);
    $partialEmployee = Karyawan::factory()->create([
        'company_id' => $secondCompany->id,
        'nama' => 'Partial Employee',
        'status_karyawan' => KaryawanStatus::Pkwtt->value,
        'id_file_karyawan' => 'PARTIAL',
        'tanggal_bergabung' => '2026-12-05',
    ]);
    Karyawan::factory()->create([
        'company_id' => $firstCompany->id,
        'nama' => 'Empty Employee',
        'status_karyawan' => KaryawanStatus::Pkwtt->value,
        'id_file_karyawan' => 'EMPTY',
        'tanggal_bergabung' => '2026-11-20',
    ]);
    Karyawan::factory()->create([
        'company_id' => $secondCompany->id,
        'nama' => 'No Reference Employee',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'id_file_karyawan' => null,
        'tanggal_bergabung' => '2026-12-10',
    ]);
    Karyawan::factory()->create([
        'company_id' => $firstCompany->id,
        'status_karyawan' => KaryawanStatus::Resigned->value,
        'id_file_karyawan' => 'RESIGNED',
    ]);
    Karyawan::factory()->create([
        'company_id' => $firstCompany->id,
        'status_karyawan' => KaryawanStatus::Dirumahkan->value,
        'id_file_karyawan' => 'DIRUMAHKAN',
    ]);

    foreach ([
        'ktp-01.pdf',
        'kk-01.pdf',
        'ijazah-01.pdf',
        'transkrip-nilai-01.pdf',
        'cv-01.pdf',
        'pas-foto-01.pdf',
    ] as $filename) {
        Storage::disk('tenant_s3')->put(
            "employees/factory-complete/COMPLETE/{$filename}",
            'complete',
        );
    }

    Storage::disk('payroll_s3')->put('Applicants/PARTIAL/ktp-01.pdf', 'source-ktp');
    Storage::disk('payroll_s3')->put('Applicants/PARTIAL/cv-01.pdf', 'source-cv');
    Storage::disk('tenant_s3')->put(
        'Applicants/factory-complete/PARTIAL/kk-01.pdf',
        'tenant-legacy-kk',
    );
    Storage::disk('payroll_s3')->put('Applicants/RESIGNED/ktp-01.pdf', 'ignored');
    Storage::disk('payroll_s3')->put('Applicants/ORPHAN-001/ktp-01.pdf', 'orphan');

    $this->actingAs($seniorAdmin)
        ->post(route('admin.dashboard.data.employee-document-completeness.scan'))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $this->actingAs($seniorAdmin)
        ->getJson(route('admin.dashboard.data.employee-document-completeness'))
        ->assertOk()
        ->assertJsonPath('status', 'completed')
        ->assertJsonCount(6, 'requirements')
        ->assertJsonPath('requirements.0.key', 'ktp')
        ->assertJsonPath('summary.total_employees', 4)
        ->assertJsonPath('summary.complete_employees', 1)
        ->assertJsonPath('summary.partially_complete_employees', 1)
        ->assertJsonPath('summary.incomplete_employees', 3)
        ->assertJsonPath('summary.no_documents_employees', 2)
        ->assertJsonPath('summary.employees_without_reference', 1)
        ->assertJsonPath('summary.completion_percentage', 25)
        ->assertJsonPath('summary.missing_by_type.0.missing_count', 2)
        ->assertJsonPath('summary.missing_by_type.1.missing_count', 2)
        ->assertJsonPath('summary.missing_by_type.2.missing_count', 3)
        ->assertJsonPath('summary.missing_by_type.3.missing_count', 3)
        ->assertJsonPath('summary.missing_by_type.4.missing_count', 2)
        ->assertJsonPath('summary.missing_by_type.5.missing_count', 3);

    $this->actingAs($seniorAdmin)
        ->getJson(route('admin.dashboard.data.employee-document-completeness.employees'))
        ->assertOk()
        ->assertJsonPath('total', 3)
        ->assertJsonPath('data.0.nama', 'Empty Employee')
        ->assertJsonPath('data.0.present_count', 0)
        ->assertJsonPath('data.1.nama', 'No Reference Employee')
        ->assertJsonPath('data.1.has_file_reference', false)
        ->assertJsonPath('data.2.nama', 'Partial Employee')
        ->assertJsonPath('data.2.present_count', 3)
        ->assertJsonPath('data.2.missing_count', 3)
        ->assertJsonPath('data.2.status_karyawan', 'PKWTT')
        ->assertJsonPath('data.2.tanggal_bergabung', '2026-12-05');

    $this->actingAs($seniorAdmin)
        ->getJson(route('admin.dashboard.data.employee-document-completeness.employees', [
            'search' => 'PARTIAL',
            'company' => 'Company Two',
            'missing' => 'ijazah',
            'condition' => 'partial',
        ]))
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.nama', 'Partial Employee');

    $this->actingAs($seniorAdmin)
        ->getJson(route('admin.dashboard.data.employee-document-completeness.employees', [
            'condition' => 'none',
            'per_page' => 10,
            'page' => 1,
        ]))
        ->assertOk()
        ->assertJsonPath('total', 2)
        ->assertJsonPath('per_page', 10)
        ->assertJsonPath('page', 1)
        ->assertJsonPath('last_page', 1)
        ->assertJsonPath('data.0.nama', 'Empty Employee')
        ->assertJsonPath('data.1.nama', 'No Reference Employee');

    $this->actingAs($seniorAdmin)
        ->getJson(route('admin.dashboard.data.employee-document-completeness.employees', [
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-07',
        ]))
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.nama', 'Partial Employee');

    $this->actingAs($seniorAdmin)
        ->getJson(route('admin.dashboard.data.employee-document-completeness.employees', [
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-01',
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'end_date' => 'Tanggal akhir tidak boleh lebih awal dari tanggal mulai.',
        ]);

    $this->actingAs($seniorAdmin)
        ->getJson(route(
            'admin.dashboard.data.employee-document-completeness.documents',
            ['karyawan' => $partialEmployee],
        ))
        ->assertOk()
        ->assertJsonPath('employee.status_karyawan', 'PKWTT')
        ->assertJsonCount(3, 'files')
        ->assertJsonCount(12, 'documents')
        ->assertJsonPath('documents.0.key', 'ktp');
});

test('scan endpoint queues a background job and developer page access follows role rules', function () {
    employeeCompletenessTenant();
    Queue::fake([ScanEmployeeDocumentCompletenessJob::class]);
    $admin = User::factory()->create(['role' => 5]);
    $superAdmin = User::factory()->create(['role' => 7]);

    $this->actingAs($admin)
        ->getJson(route('admin.dashboard.data.employee-document-completeness'))
        ->assertOk()
        ->assertJsonPath('status', 'never');

    $this->actingAs($admin)
        ->post(route('admin.dashboard.data.employee-document-completeness.scan'))
        ->assertForbidden();

    Queue::assertNotPushed(ScanEmployeeDocumentCompletenessJob::class);

    $this->actingAs($superAdmin)
        ->post(route('admin.dashboard.data.employee-document-completeness.scan'))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    Queue::assertPushed(ScanEmployeeDocumentCompletenessJob::class, 1);

    $this->actingAs($superAdmin)
        ->getJson(route('admin.dashboard.data.employee-document-completeness'))
        ->assertOk()
        ->assertJsonPath('status', 'queued')
        ->assertJsonPath('is_scanning', true);
});

test('document completeness ignores source documents after manual cutover', function () {
    [$company] = employeeCompletenessTenant();
    config(['payroll.files.employee_document_source_fallback' => false]);
    Storage::fake('payroll_s3');
    Storage::fake('tenant_s3');
    $developer = User::factory()->create(['role' => 8]);
    Karyawan::factory()->create([
        'company_id' => $company->id,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'id_file_karyawan' => 'CUTOVER',
    ]);
    Storage::disk('payroll_s3')->put('Applicants/CUTOVER/ktp-01.pdf', 'source-only');

    $this->actingAs($developer)
        ->post(route('admin.dashboard.data.employee-document-completeness.scan'))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $this->actingAs($developer)
        ->getJson(route('admin.dashboard.data.employee-document-completeness'))
        ->assertOk()
        ->assertJsonPath('summary.total_employees', 1)
        ->assertJsonPath('summary.complete_employees', 0)
        ->assertJsonPath('summary.no_documents_employees', 1)
        ->assertJsonPath('summary.missing_by_type.0.missing_count', 1);
});
