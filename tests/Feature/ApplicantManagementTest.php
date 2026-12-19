<?php

use App\Enums\ApplicantStatus;
use App\Enums\KaryawanStatus;
use App\Models\ApplicantAcceptanceEvent;
use App\Models\ApplicantCompany;
use App\Models\ApplicantData;
use App\Models\Company;
use App\Models\Karyawan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['payroll.tenant_code' => 'factory']);
    config([
        'services.presensi_internal.base_url' => 'https://presensi.test/api/v1',
        'services.presensi_internal.token' => 'service-token',
    ]);
    Storage::fake('applicant_s3');
    Storage::fake('payroll_s3');
    Storage::fake('tenant_s3');
    Http::preventStrayRequests();
    Http::fake(function ($request) {
        if (str_ends_with($request->url(), '/internal/applicant-provisioning/remove')) {
            return Http::response([
                'message' => 'Akun applicant dihapus permanen.',
                'user_found' => true,
            ]);
        }

        if ($request['email'] === 'failed-account@example.com') {
            return Http::response([
                'message' => 'Email applicant sudah digunakan oleh akun presensi lain.',
            ], 422);
        }

        return Http::response([
            'user_id' => 501,
            'email' => $request['email'],
            'nip' => $request['nip'],
            'account_created' => true,
            'email_sent' => true,
        ]);
    });

    prepareApplicantDatabase();
});

test('employee file metadata table is not part of the application schema', function () {
    expect(Schema::hasTable('employee_files'))->toBeFalse();
});

test('applicant list only contains records from the configured company', function () {
    $factory = createApplicantCompany('factory', 'Yifang Factory');
    $office = createApplicantCompany('office', 'Yifang Office');
    createApplicant($factory, ['nama' => 'Factory Candidate']);
    createApplicant($office, ['nama' => 'Office Candidate']);

    $this->actingAs(User::factory()->create(['role' => 6]))
        ->get(route('admin.applicants.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('ApplicantIndex')
            ->where('applicants.total', 1)
            ->where('applicants.data.0.nama', 'Factory Candidate'));
});

test('applicant status can be changed without creating an employee', function () {
    $company = createApplicantCompany('factory', 'Yifang Factory');
    $applicant = createApplicant($company);

    $this->actingAs(User::factory()->create(['role' => 6]))
        ->patch(route('admin.applicants.status.update', $applicant->id), [
            'status' => ApplicantStatus::Interview->value,
        ])
        ->assertRedirect();

    expect($applicant->fresh()->recruitment_status)->toBe(ApplicantStatus::Interview)
        ->and(Karyawan::withoutGlobalScopes()->count())->toBe(0);
});

test('accepting applicant creates employee without company and copies files', function () {
    $this->travelTo('2026-11-28 10:00:00');
    $company = createApplicantCompany('factory', 'Yifang Factory');
    $applicant = createApplicant($company, [
        'nama' => 'Accepted Candidate',
        'email' => 'accepted@example.com',
        'jenis_identitas' => 'Passport',
        'no_identitas' => 'A1234567',
        'etnis' => 'Jawa',
        'no_npwp' => '0123456789012345',
        'nama_bank' => 'BRI',
        'nomor_rekening' => '001234567890123',
    ]);

    Storage::disk('applicant_s3')->put(
        "Applicants/factory/{$applicant->applicant_id}/ktp-file.webp",
        'source-image',
    );
    $applicant->files()->create([
        'type' => 'ktp',
        'originalName' => 'ktp.webp',
        'filename' => "Applicants/factory/{$applicant->applicant_id}/ktp-file.webp",
    ]);

    $this->actingAs(User::factory()->create(['role' => 6]))
        ->patch(route('admin.applicants.status.update', $applicant->id), [
            'status' => ApplicantStatus::Accepted->value,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $employee = Karyawan::withoutGlobalScopes()
        ->where('source_applicant_id', $applicant->id)
        ->firstOrFail();
    $acceptance = ApplicantAcceptanceEvent::query()->latest('id')->firstOrFail();
    $bucketFiles = Storage::disk('tenant_s3')
        ->allFiles("employees/factory/{$applicant->applicant_id}");

    expect($employee->nama)->toBe('Accepted Candidate')
        ->and($employee->email)->toBe('accepted@example.com')
        ->and($employee->no_npwp)->toBe('0123456789012345')
        ->and($employee->nama_bank)->toBe('BRI')
        ->and($employee->nomor_rekening)->toBe('001234567890123')
        ->and($employee->id_file_karyawan)->toBe($applicant->applicant_id)
        ->and($employee->tanggal_bergabung?->toDateString())->toBe('2026-11-28')
        ->and($employee->jenis_identitas)->toBe('Paspor')
        ->and($employee->etnis?->name)->toBe('Jawa')
        ->and($employee->company_id)->toBeNull()
        ->and($employee->directorate_id)->toBeNull()
        ->and($employee->department_id)->toBeNull()
        ->and($employee->jabatan_id)->toBeNull()
        ->and($employee->gaji_pokok)->toBeNull()
        ->and($applicant->fresh()->recruitment_status)->toBe(ApplicantStatus::Accepted)
        ->and(Company::query()->count())->toBe(0)
        ->and($bucketFiles)->toHaveCount(1)
        ->and($bucketFiles[0])->toStartWith("employees/factory/{$applicant->applicant_id}/")
        ->and($acceptance->integration_status)->toBe('completed')
        ->and($acceptance->employee_nip)->toBe($employee->nip)
        ->and($acceptance->presensi_user_id)->toBe(501)
        ->and($acceptance->undo_deadline_at->toDateTimeString())->toBe('2026-11-28 16:00:00');

    Http::assertSent(fn ($request): bool => $request->url() === 'https://presensi.test/api/v1/internal/applicant-provisioning'
        && $request['db_code'] === 'factory'
        && $request['nip'] === $employee->nip
        && $request['email'] === 'accepted@example.com'
        && $request['role'] === 1);

    $rawApplicant = DB::connection('applicant')->table('applicantdatas')->where('id', $applicant->id)->first();
    $rawEmployee = DB::table('karyawans')->where('id', $employee->id)->first();

    expect($rawApplicant->no_identitas)->toBe('A1234567')
        ->and($rawApplicant->no_npwp)->toBe('0123456789012345')
        ->and($rawApplicant->nama_bank)->toBe('BRI')
        ->and($rawApplicant->nomor_rekening)->toBe('001234567890123');

    expect($rawEmployee->nama_bank)->toBe('BRI')
        ->and($rawEmployee->nomor_rekening)->toBe('001234567890123')
        ->and($rawEmployee->nomor_rekening_hash)->toBe(karyawan_blind_index('001234567890123'))
        ->and($rawEmployee->no_npwp)->toBe('0123456789012345')
        ->and($rawEmployee->no_identitas_hash)->toBe(karyawan_blind_index('A1234567'));

    $this->actingAs(User::factory()->create(['role' => 6]))
        ->patch(route('admin.applicants.status.update', $applicant->id), [
            'status' => ApplicantStatus::Accepted->value,
        ])
        ->assertRedirect();

    expect(Karyawan::withoutGlobalScopes()->where('source_applicant_id', $applicant->id)->count())->toBe(1)
        ->and(Storage::disk('tenant_s3')->allFiles("employees/factory/{$applicant->applicant_id}"))
        ->toHaveCount(1)
        ->and(ApplicantAcceptanceEvent::query()->count())->toBe(1);
});

test('accepting applicant rejects a NIK with a prior resigned or blacklist record', function (
    KaryawanStatus $status,
) {
    $company = createPayrollCompany('factory', 'Yifang Factory');
    $applicantCompany = createApplicantCompany('factory', 'Yifang Factory');
    $employee = createEmployee($company, [
        'nama' => 'Former Employee',
        'no_identitas' => '3273010505950001',
        'status_karyawan' => $status->value,
        'tanggal_resigned' => $status === KaryawanStatus::Resigned ? '2025-01-10' : null,
        'tanggal_blacklist' => $status === KaryawanStatus::Blacklist ? '2025-02-11' : null,
    ]);
    $applicant = createApplicant($applicantCompany, [
        'nama' => 'Returning Candidate',
        'email' => 'returning@example.com',
        'no_identitas' => '3273010505950001',
    ]);

    $this->actingAs(User::factory()->create(['role' => 6]))
        ->patch(route('admin.applicants.status.update', $applicant->id), [
            'status' => ApplicantStatus::Accepted->value,
        ])
        ->assertRedirect()
        ->assertSessionHasErrors('status');

    expect(session('errors')->first('status'))
        ->toContain('Former Employee')
        ->toContain($employee->status_karyawan->value);
    expect($applicant->fresh()->recruitment_status)->toBe(ApplicantStatus::Applied);
    expect(Karyawan::withoutGlobalScopes()->where('source_applicant_id', $applicant->id)->exists())->toBeFalse();
})->with([
    'resigned' => [KaryawanStatus::Resigned],
    'blacklist' => [KaryawanStatus::Blacklist],
]);

test('accepting applicant rejects a missing identity number', function () {
    $company = createApplicantCompany('factory', 'Yifang Factory');
    $applicant = createApplicant($company, [
        'no_identitas' => null,
    ]);

    $this->actingAs(User::factory()->create(['role' => 6]))
        ->patch(route('admin.applicants.status.update', $applicant->id), [
            'status' => ApplicantStatus::Accepted->value,
        ])
        ->assertRedirect()
        ->assertSessionHasErrors([
            'status' => 'NIK applicant wajib diisi sebelum status diterima.',
        ]);

    expect(Karyawan::withoutGlobalScopes()->where('source_applicant_id', $applicant->id)->exists())->toBeFalse();
});

test('accepted applicant status is locked and must use undo', function () {
    $company = createApplicantCompany('factory', 'Yifang Factory');
    $applicant = createApplicant($company, [
        'email' => 'accepted@example.com',
    ]);
    $admin = User::factory()->create(['role' => 6]);

    $this->actingAs($admin)
        ->patch(route('admin.applicants.status.update', $applicant->id), [
            'status' => ApplicantStatus::Accepted->value,
        ])
        ->assertSessionHasNoErrors();

    $this->actingAs($admin)
        ->patch(route('admin.applicants.status.update', $applicant->id), [
            'status' => ApplicantStatus::Interview->value,
        ])
        ->assertSessionHasErrors([
            'status' => 'Applicant yang sudah diterima harus dibatalkan melalui fitur undo.',
        ]);

    expect($applicant->fresh()->recruitment_status)->toBe(ApplicantStatus::Accepted);
});

test('acceptance can be undone within six hours and removes employee and presensi account', function () {
    $this->travelTo('2026-11-28 10:00:00');
    $company = createApplicantCompany('factory', 'Yifang Factory');
    $applicant = createApplicant($company, [
        'nama' => 'Undo Candidate',
        'email' => 'undo-candidate@example.com',
    ]);
    Storage::disk('applicant_s3')->put(
        "Applicants/factory/{$applicant->applicant_id}/ktp.webp",
        'source-image',
    );
    $applicant->files()->create([
        'type' => 'ktp',
        'originalName' => 'ktp.webp',
        'filename' => "Applicants/factory/{$applicant->applicant_id}/ktp.webp",
    ]);
    $admin = User::factory()->create(['role' => 6]);

    $this->actingAs($admin)
        ->patch(route('admin.applicants.status.update', $applicant->id), [
            'status' => ApplicantStatus::Accepted->value,
        ])
        ->assertSessionHasNoErrors();

    $employee = Karyawan::withoutGlobalScopes()
        ->where('source_applicant_id', $applicant->id)
        ->firstOrFail();
    $event = ApplicantAcceptanceEvent::query()->firstOrFail();

    $this->actingAs($admin)
        ->post(route('admin.applicants.undo-acceptance', $applicant->id))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $this->assertModelMissing($employee);
    expect($applicant->refresh()->recruitment_status)->toBe(ApplicantStatus::Applied)
        ->and(Storage::disk('tenant_s3')->allFiles("employees/factory/{$applicant->applicant_id}"))->toBe([]);
    expect($event->refresh())
        ->undone_at->not->toBeNull()
        ->undone_by->toBe($admin->id);

    Http::assertSent(fn ($request): bool => $request->url() === 'https://presensi.test/api/v1/internal/applicant-provisioning/remove'
        && $request['operation_id'] === $event->operation_id
        && $request['user_id'] === 501
        && $request['nip'] === $employee->nip);
});

test('acceptance undo is rejected after six hours', function () {
    $this->travelTo('2026-11-28 10:00:00');
    $company = createApplicantCompany('factory', 'Yifang Factory');
    $applicant = createApplicant($company, ['email' => 'expired-undo@example.com']);
    $admin = User::factory()->create(['role' => 6]);

    $this->actingAs($admin)
        ->patch(route('admin.applicants.status.update', $applicant->id), [
            'status' => ApplicantStatus::Accepted->value,
        ])
        ->assertSessionHasNoErrors();

    $employee = Karyawan::withoutGlobalScopes()
        ->where('source_applicant_id', $applicant->id)
        ->firstOrFail();
    $this->travelTo(now()->addHours(7));

    $this->actingAs($admin)
        ->post(route('admin.applicants.undo-acceptance', $applicant->id))
        ->assertSessionHasErrors('undo');

    $this->assertModelExists($employee);
    expect($applicant->refresh()->recruitment_status)->toBe(ApplicantStatus::Accepted);
});

test('failed presensi account provisioning rolls back applicant acceptance', function () {
    $company = createApplicantCompany('factory', 'Yifang Factory');
    $applicant = createApplicant($company, [
        'email' => 'failed-account@example.com',
    ]);
    Storage::disk('applicant_s3')->put(
        "Applicants/factory/{$applicant->applicant_id}/ktp.webp",
        'source-image',
    );
    $applicant->files()->create([
        'type' => 'ktp',
        'originalName' => 'ktp.webp',
        'filename' => "Applicants/factory/{$applicant->applicant_id}/ktp.webp",
    ]);

    $this->actingAs(User::factory()->create(['role' => 6]))
        ->patch(route('admin.applicants.status.update', $applicant->id), [
            'status' => ApplicantStatus::Accepted->value,
        ])
        ->assertSessionHasErrors('status');

    expect($applicant->fresh()->recruitment_status)->toBe(ApplicantStatus::Applied)
        ->and(Karyawan::withoutGlobalScopes()->where('source_applicant_id', $applicant->id)->exists())->toBeFalse()
        ->and(Storage::disk('tenant_s3')->allFiles("employees/factory/{$applicant->applicant_id}"))->toBe([]);
    expect(ApplicantAcceptanceEvent::query()->latest('id')->firstOrFail())
        ->integration_status->toBe('failed');
});

test('admin can upload a pdf employee document directly to the tenant bucket', function () {
    $company = createPayrollCompany('factory', 'Yifang Factory');
    $employee = createEmployee($company, ['id_file_karyawan' => 'APDOCUMENT1']);
    $admin = User::factory()->create(['role' => 6]);
    $uploadPath = storage_path('app/testing/cv-baru.pdf');
    File::ensureDirectoryExists(dirname($uploadPath));
    File::put($uploadPath, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");

    $this->actingAs($admin)
        ->post(route('admin.employees.files.store', $employee->uuid), [
            'type' => 'cv',
            'file' => new UploadedFile($uploadPath, 'CV baru.pdf', 'application/pdf', null, true),
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(Storage::disk('tenant_s3')->exists('employees/factory/APDOCUMENT1/cv-01.pdf'))->toBeTrue()
        ->and(Storage::disk('tenant_s3')->exists('Applicants/APDOCUMENT1/cv-01.pdf'))->toBeFalse()
        ->and(Storage::disk('payroll_s3')->exists('employees/factory/APDOCUMENT1/cv-01.pdf'))->toBeFalse();
    File::delete($uploadPath);
});

test('employee document upload cannot exceed the applicant folder limit', function () {
    $company = createPayrollCompany('factory', 'Yifang Factory');
    $employee = createEmployee($company, ['id_file_karyawan' => 'APDOCUMENT3']);

    Storage::disk('payroll_s3')->put('Applicants/APDOCUMENT3/ktp-01.webp', 'first');
    Storage::disk('payroll_s3')->put('Applicants/APDOCUMENT3/ktp-02.webp', 'second');
    $uploadPath = storage_path('app/testing/third.pdf');
    File::ensureDirectoryExists(dirname($uploadPath));
    File::put($uploadPath, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");

    $this->actingAs(User::factory()->create(['role' => 6]))
        ->post(route('admin.employees.files.store', $employee->uuid), [
            'type' => 'ktp',
            'file' => new UploadedFile($uploadPath, 'third.pdf', 'application/pdf', null, true),
        ])
        ->assertSessionHasErrors('file');

    expect(Storage::disk('payroll_s3')->allFiles('Applicants/APDOCUMENT3'))->toHaveCount(2);
    File::delete($uploadPath);
});

test('deleting applicant permanently removes database rows and source bucket files', function () {
    $company = createApplicantCompany('factory', 'Yifang Factory');
    $applicant = createApplicant($company);
    $path = "Applicants/factory/{$applicant->applicant_id}/ktp-file.webp";
    $orphanPath = "Applicants/factory/{$applicant->applicant_id}/orphan-file.webp";

    Storage::disk('applicant_s3')->put($path, 'source-image');
    Storage::disk('applicant_s3')->put($orphanPath, 'orphan-image');
    $applicant->files()->create([
        'type' => 'ktp',
        'originalName' => 'ktp.webp',
        'filename' => $path,
    ]);

    $user = User::factory()->create(['role' => 7]);

    expect($user->can('delete-applicants'))->toBeTrue();

    $this->actingAs($user)
        ->delete(route('admin.applicants.destroy', $applicant->id))
        ->assertRedirect(route('admin.applicants.index'));

    expect(ApplicantData::query()->find($applicant->id))->toBeNull()
        ->and(Storage::disk('applicant_s3')->exists($path))->toBeFalse()
        ->and(Storage::disk('applicant_s3')->exists($orphanPath))->toBeFalse();
});

test('employee list is scoped to configured company and detail includes copied files', function () {
    $factory = createApplicantCompany('factory', 'Yifang Factory');
    $factoryPayroll = createPayrollCompany('factory', 'Yifang Factory');
    $officePayroll = createPayrollCompany('office', 'Yifang Office');
    $factoryEmployee = createEmployee($factoryPayroll, [
        'nama' => 'Factory Employee',
        'hp' => '081234567890',
        'id_file_karyawan' => 'DETAIL-001',
    ]);
    createEmployee($officePayroll, ['nama' => 'Office Employee']);
    Storage::disk('payroll_s3')->put('Applicants/DETAIL-001/ktp-01.webp', 'legacy-content');

    $user = User::factory()->create(['role' => 6]);

    $this->actingAs($user)
        ->get(route('admin.employees.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('karyawans.total', 1)
            ->where('karyawans.data.0.nama', 'Factory Employee')
            ->where('karyawans.data.0.hp', '081234567890'));

    $this->actingAs($user)
        ->get(route('admin.employees.show', $factoryEmployee->uuid))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Employees/Show')
            ->where('employee.uuid', $factoryEmployee->uuid)
            ->where('employee.nama', 'Factory Employee')
            ->has('files', 1)
            ->where('files.0.type', 'ktp'));
});

test('employee detail resolves legacy bucket files through the employee reference', function () {
    config(['payroll.files.visibility' => 'public']);
    $company = createPayrollCompany('factory', 'Yifang Factory');
    $employee = createEmployee($company, ['id_file_karyawan' => 'LEGACY-DOC-001']);
    Storage::disk('payroll_s3')->put(
        'Applicants/LEGACY-DOC-001/ktp-01.webp',
        'legacy-content',
    );

    $this->actingAs(User::factory()->create(['role' => 6]))
        ->get(route('admin.employees.show', $employee->uuid))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Employees/Show')
            ->has('files', 1)
            ->where('files.0.id', 'Applicants/LEGACY-DOC-001/ktp-01.webp')
            ->where('files.0.type', 'ktp')
            ->where('files.0.editable', false));
});

test('admin cannot permanently delete applicant', function () {
    $company = createApplicantCompany('factory', 'Yifang Factory');
    $applicant = createApplicant($company);

    $this->actingAs(User::factory()->create(['role' => 6]))
        ->delete(route('admin.applicants.destroy', $applicant->id))
        ->assertForbidden();

    expect(ApplicantData::query()->find($applicant->id))->not->toBeNull();
});

function prepareApplicantDatabase(): void
{
    $connection = DB::connection('applicant');

    if (
        $connection->getDatabaseName() !== 'payroll_test'
        || $connection->getTablePrefix() !== 'test_applicant_'
    ) {
        throw new RuntimeException(
            'Applicant test tables must use payroll_test with the test_applicant_ prefix.',
        );
    }

    Schema::connection('applicant')->dropIfExists('applicant_password_resets');
    Schema::connection('applicant')->dropIfExists('applicantfiles');
    Schema::connection('applicant')->dropIfExists('applicantdatas');
    Schema::connection('applicant')->dropIfExists('companies');

    Schema::connection('applicant')->create('companies', function ($table): void {
        $table->id();
        $table->string('code', 30)->unique();
        $table->string('name');
        $table->boolean('is_active')->default(true);
        $table->timestamps();
    });

    Schema::connection('applicant')->create('applicantdatas', function ($table): void {
        $table->id();
        $table->foreignId('company_id')->nullable();
        $table->string('applicant_id');
        $table->string('email');
        $table->timestamp('email_verified_at')->nullable();
        $table->string('password');
        foreach ([
            'nama', 'hp', 'telp', 'tempat_lahir', 'gender', 'status_pernikahan',
            'golongan_darah', 'agama', 'etnis', 'nama_contact_darurat',
            'contact_darurat_1', 'hubungan_1', 'nama_contact_darurat_2',
            'contact_darurat_2', 'hubungan_2', 'jenis_identitas',
            'alamat_identitas', 'alamat_tinggal_sekarang',
        ] as $column) {
            $table->string($column)->nullable();
        }
        $table->text('no_identitas')->nullable();
        $table->string('nama_bank')->nullable();
        $table->text('nomor_rekening')->nullable();
        $table->date('tgl_lahir')->nullable();
        $table->string('ptkp')->nullable();
        $table->string('no_npwp', 16)->nullable();
        $table->integer('status')->default(0);
        $table->string('recruitment_status', 30)->default('applied')->index();
        $table->string('pendidikan')->nullable();
        $table->string('jurusan')->nullable();
        $table->string('nama_kampus')->nullable();
        $table->rememberToken();
        $table->timestamps();
    });

    Schema::connection('applicant')->create('applicantfiles', function ($table): void {
        $table->id();
        $table->string('id_karyawan');
        $table->string('type', 30)->nullable();
        $table->string('originalName');
        $table->string('filename');
        $table->timestamps();
    });

    Schema::connection('applicant')->create('applicant_password_resets', function ($table): void {
        $table->unsignedBigInteger('applicant_data_id')->primary();
        $table->char('token_hash', 64);
        $table->timestamp('created_at')->nullable();
    });
}

function createApplicantCompany(string $code, string $name): ApplicantCompany
{
    return ApplicantCompany::query()->create([
        'code' => $code,
        'name' => $name,
        'is_active' => true,
    ]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function createApplicant(ApplicantCompany $company, array $attributes = []): ApplicantData
{
    $applicant = new ApplicantData;
    $applicant->fill([
        'company_id' => $company->id,
        'applicant_id' => 'AP'.fake()->unique()->numerify('##########'),
        'email' => fake()->unique()->safeEmail(),
        'nama' => 'Candidate',
        'no_identitas' => fake()->unique()->numerify('################'),
        'nomor_rekening' => null,
        'status' => 1,
        'recruitment_status' => ApplicantStatus::Applied,
        ...$attributes,
    ]);
    $applicant->forceFill(['password' => bcrypt('password')])->save();

    return $applicant;
}

function createPayrollCompany(string $code, string $name): Company
{
    return Company::factory()->create([
        'code' => $code,
        'name' => $name,
    ]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function createEmployee(Company $company, array $attributes = []): Karyawan
{
    return Karyawan::withoutGlobalScopes()->create([
        'nip' => fake()->unique()->numberBetween(1, 999999),
        'nama' => 'Employee',
        'email' => fake()->unique()->safeEmail(),
        'status_karyawan' => 'PKWT',
        'company_id' => $company->id,
        'outsource' => 'OS',
        'tanggal_update' => now()->toDateString(),
        ...$attributes,
    ]);
}
