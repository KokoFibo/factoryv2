<?php

use App\Enums\KaryawanStatus;
use App\Models\Company;
use App\Models\Karyawan;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

function employeeDocumentCopyTenant(): array
{
    $company = Company::factory()->create([
        'name' => 'Factory Copy',
        'code' => null,
    ]);
    $otherCompany = Company::factory()->create([
        'name' => 'Other Copy',
        'code' => null,
    ]);

    config([
        'payroll.tenant_code' => 'factory-copy',
        'payroll.files.employee_document_source_fallback' => true,
        'filesystems.disks.payroll_s3.bucket' => 'source-copy',
        'filesystems.disks.tenant_s3.bucket' => 'tenant-copy',
        'filesystems.disks.tenant_s3.root' => 'tenants/factory-copy',
    ]);
    app()->forgetScopedInstances();

    return [$company, $otherCompany];
}

test('only developers can start or inspect employee document copy', function () {
    $superAdmin = User::factory()->create(['role' => 7]);

    $this->actingAs($superAdmin)
        ->getJson(route('admin.developer-settings.employee-document-copy.status'))
        ->assertForbidden();

    $this->actingAs($superAdmin)
        ->post(route('admin.developer-settings.employee-document-copy.store'))
        ->assertForbidden();
});

test('copy rejects a missing source bucket configuration', function () {
    $developer = User::factory()->create(['role' => 8]);
    employeeDocumentCopyTenant();
    config(['filesystems.disks.payroll_s3.bucket' => '']);

    $this->actingAs($developer)
        ->from(route('admin.developer-settings.index'))
        ->post(route('admin.developer-settings.employee-document-copy.store'))
        ->assertRedirect(route('admin.developer-settings.index'))
        ->assertSessionHasErrors([
            'employee_document_copy' => 'SOURCE_AWS_BUCKET belum dikonfigurasi.',
        ]);
});

test('developer copy copies employee documents across all tenant companies without changing database rows', function () {
    $developer = User::factory()->create(['role' => 8]);
    [$company, $otherCompany] = employeeDocumentCopyTenant();
    Storage::fake('payroll_s3');
    Storage::fake('tenant_s3');

    $employee = Karyawan::factory()->create([
        'company_id' => $company->id,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'id_file_karyawan' => 'EMP-001',
    ]);
    $resigned = Karyawan::factory()->create([
        'company_id' => $company->id,
        'status_karyawan' => KaryawanStatus::Resigned->value,
        'id_file_karyawan' => 'EMP-002',
    ]);
    $withoutReference = Karyawan::factory()->create([
        'company_id' => $company->id,
        'status_karyawan' => KaryawanStatus::Blacklist->value,
        'id_file_karyawan' => null,
    ]);
    $duplicate = Karyawan::factory()->create([
        'company_id' => $company->id,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'id_file_karyawan' => 'EMP-001',
    ]);
    Karyawan::factory()->create([
        'company_id' => $otherCompany->id,
        'id_file_karyawan' => 'OTHER-001',
    ]);

    Storage::disk('payroll_s3')->put('Applicants/EMP-001/ktp-01.pdf', 'ktp-content');
    Storage::disk('payroll_s3')->put('Applicants/factory-copy/EMP-001/kk-01.pdf', 'kk-content');
    Storage::disk('payroll_s3')->put('employees/factory-copy/EMP-001/ijazah-01.pdf', 'ijazah-content');
    Storage::disk('payroll_s3')->put('Applicants/EMP-002/cv-01.pdf', 'resigned-content');
    Storage::disk('payroll_s3')->put('Applicants/OTHER-001/ktp-01.pdf', 'other-tenant');
    Storage::disk('payroll_s3')->put('Applicants/ORPHAN-001/ktp-01.pdf', 'not-an-employee');
    $before = $employee->fresh()->getAttributes();

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.employee-document-copy.store'))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(Storage::disk('tenant_s3')->exists('employees/factory-copy/EMP-001/ktp-01.pdf'))->toBeTrue()
        ->and(Storage::disk('tenant_s3')->exists('employees/factory-copy/EMP-001/kk-01.pdf'))->toBeTrue()
        ->and(Storage::disk('tenant_s3')->exists('employees/factory-copy/EMP-001/ijazah-01.pdf'))->toBeTrue()
        ->and(Storage::disk('tenant_s3')->exists('employees/factory-copy/EMP-002/cv-01.pdf'))->toBeTrue()
        ->and(Storage::disk('tenant_s3')->exists('employees/factory-copy/OTHER-001/ktp-01.pdf'))->toBeTrue()
        ->and(Storage::disk('tenant_s3')->exists('employees/factory-copy/ORPHAN-001/ktp-01.pdf'))->toBeFalse()
        ->and(Storage::disk('tenant_s3')->exists('Applicants/EMP-001/ktp-01.pdf'))->toBeFalse()
        ->and(Storage::disk('payroll_s3')->exists('Applicants/EMP-001/ktp-01.pdf'))->toBeTrue()
        ->and($employee->fresh()->getAttributes())->toBe($before);

    $this->actingAs($developer)
        ->getJson(route('admin.developer-settings.employee-document-copy.status'))
        ->assertOk()
        ->assertJson([
            'status' => 'completed',
            'total_employees' => 5,
            'eligible_employees' => 3,
            'processed_employees' => 5,
            'employees_without_reference' => 1,
            'duplicate_references' => 1,
            'employees_with_documents' => 3,
            'documents_found' => 5,
            'copied' => 5,
            'skipped' => 0,
            'conflicts' => 0,
            'failed' => 0,
            'baseline_processed_employees' => 2,
        ]);

    expect($resigned->fresh()->status_karyawan)->toBe(KaryawanStatus::Resigned)
        ->and($withoutReference->fresh()->id_file_karyawan)->toBeNull()
        ->and($duplicate->fresh()->id_file_karyawan)->toBe('EMP-001');
});

test('copy skips identical files and reports conflicts without overwriting the tenant bucket', function () {
    $developer = User::factory()->create(['role' => 8]);
    [$company] = employeeDocumentCopyTenant();
    Storage::fake('payroll_s3');
    Storage::fake('tenant_s3');
    Karyawan::factory()->create([
        'company_id' => $company->id,
        'id_file_karyawan' => 'EMP-CONFLICT',
    ]);

    Storage::disk('payroll_s3')->put('Applicants/EMP-CONFLICT/ktp-01.pdf', 'same');
    Storage::disk('tenant_s3')->put('employees/factory-copy/EMP-CONFLICT/ktp-01.pdf', 'same');
    Storage::disk('payroll_s3')->put('Applicants/EMP-CONFLICT/kk-01.pdf', 'newer');
    Storage::disk('tenant_s3')->put('employees/factory-copy/EMP-CONFLICT/kk-01.pdf', 'old');
    Storage::disk('payroll_s3')->put('Applicants/EMP-CONFLICT/cv-01.pdf', 'copy-me');

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.employee-document-copy.store'))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(Storage::disk('tenant_s3')->get('employees/factory-copy/EMP-CONFLICT/kk-01.pdf'))->toBe('old')
        ->and(Storage::disk('tenant_s3')->get('employees/factory-copy/EMP-CONFLICT/cv-01.pdf'))->toBe('copy-me')
        ->and(Storage::disk('payroll_s3')->get('Applicants/EMP-CONFLICT/kk-01.pdf'))->toBe('newer');

    $this->actingAs($developer)
        ->getJson(route('admin.developer-settings.employee-document-copy.status'))
        ->assertOk()
        ->assertJson([
            'status' => 'completed_with_errors',
            'documents_found' => 3,
            'copied' => 1,
            'skipped' => 1,
            'conflicts' => 1,
            'failed' => 0,
        ])
        ->assertJsonPath('failures.0.type', 'conflict')
        ->assertJsonPath('failures.0.path', 'employees/factory-copy/EMP-CONFLICT/kk-01.pdf');
});

test('copy reports conflicting source layouts when equal filenames have different sizes', function () {
    $developer = User::factory()->create(['role' => 8]);
    [$company] = employeeDocumentCopyTenant();
    Storage::fake('payroll_s3');
    Storage::fake('tenant_s3');
    Karyawan::factory()->create([
        'company_id' => $company->id,
        'id_file_karyawan' => 'EMP-SOURCE-CONFLICT',
    ]);

    Storage::disk('payroll_s3')->put('Applicants/EMP-SOURCE-CONFLICT/ktp-01.pdf', 'short');
    Storage::disk('payroll_s3')->put('employees/factory-copy/EMP-SOURCE-CONFLICT/ktp-01.pdf', 'longer-content');

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.employee-document-copy.store'))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(Storage::disk('tenant_s3')->exists('employees/factory-copy/EMP-SOURCE-CONFLICT/ktp-01.pdf'))
        ->toBeFalse();

    $this->actingAs($developer)
        ->getJson(route('admin.developer-settings.employee-document-copy.status'))
        ->assertOk()
        ->assertJson([
            'status' => 'completed_with_errors',
            'documents_found' => 1,
            'copied' => 0,
            'conflicts' => 1,
            'failed' => 0,
        ])
        ->assertJsonPath('failures.0.type', 'conflict')
        ->assertJsonPath('failures.0.path', 'employees/factory-copy/EMP-SOURCE-CONFLICT/ktp-01.pdf');
});

test('copy can be rerun incrementally and only copies newly discovered files', function () {
    $developer = User::factory()->create(['role' => 8]);
    [$company] = employeeDocumentCopyTenant();
    Storage::fake('payroll_s3');
    Storage::fake('tenant_s3');
    Karyawan::factory()->create([
        'company_id' => $company->id,
        'id_file_karyawan' => 'EMP-RERUN',
    ]);
    Storage::disk('payroll_s3')->put('Applicants/EMP-RERUN/ktp-01.pdf', 'first');

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.employee-document-copy.store'))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    Storage::disk('payroll_s3')->put('Applicants/EMP-RERUN/kk-01.pdf', 'second');

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.employee-document-copy.store'))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(Storage::disk('tenant_s3')->allFiles('employees/factory-copy/EMP-RERUN'))->toHaveCount(2);

    $this->actingAs($developer)
        ->getJson(route('admin.developer-settings.employee-document-copy.status'))
        ->assertOk()
        ->assertJson([
            'status' => 'completed',
            'documents_found' => 2,
            'copied' => 1,
            'skipped' => 1,
            'failed' => 0,
        ]);
});

test('manual cutover makes employee pages read only from the tenant bucket', function () {
    $admin = User::factory()->create(['role' => 5]);
    [$company] = employeeDocumentCopyTenant();
    Storage::fake('payroll_s3');
    Storage::fake('tenant_s3');
    $employee = Karyawan::factory()->create([
        'company_id' => $company->id,
        'id_file_karyawan' => 'EMP-CUTOVER',
    ]);

    Storage::disk('payroll_s3')->put('Applicants/EMP-CUTOVER/ktp-01.pdf', 'source');
    Storage::disk('payroll_s3')->put('Applicants/EMP-CUTOVER/kk-01.pdf', 'source-kk');
    Storage::disk('tenant_s3')->put('employees/factory-copy/EMP-CUTOVER/kk-01.pdf', 'tenant');
    Storage::disk('tenant_s3')->put('Applicants/EMP-CUTOVER/paklaring-01.pdf', 'legacy-tenant');

    $this->actingAs($admin)
        ->get(route('admin.employees.show', $employee))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('files.0.original_name', 'kk-01.pdf')
            ->where('files.1.original_name', 'ktp-01.pdf')
            ->where('files.2.original_name', 'paklaring-01.pdf'));

    config(['payroll.files.employee_document_source_fallback' => false]);

    $this->actingAs($admin)
        ->get(route('admin.employees.show', $employee))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('files', 2)
            ->where('files.0.original_name', 'kk-01.pdf')
            ->where('files.1.original_name', 'paklaring-01.pdf'));

    $this->actingAs($admin)
        ->delete(route('admin.employees.files.destroy', $employee), [
            'path' => 'employees/factory-copy/EMP-CUTOVER/kk-01.pdf',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(Storage::disk('tenant_s3')->exists('employees/factory-copy/EMP-CUTOVER/kk-01.pdf'))->toBeFalse()
        ->and(Storage::disk('payroll_s3')->exists('Applicants/EMP-CUTOVER/kk-01.pdf'))->toBeFalse()
        ->and(Storage::disk('tenant_s3')->exists('Applicants/EMP-CUTOVER/paklaring-01.pdf'))->toBeTrue();
});
