<?php

use App\Enums\KaryawanStatus;
use App\Enums\PayrollMethod;
use App\Models\Company;
use App\Models\Department;
use App\Models\Directorate;
use App\Models\Etnis;
use App\Models\Jabatan;
use App\Models\JobGrade;
use App\Models\Karyawan;
use App\Models\KaryawanEmploymentEvent;
use App\Models\SalaryAdjustmentHistory;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config([
        'services.presensi_internal.base_url' => 'https://presensi.test/api/v1',
        'services.presensi_internal.token' => 'service-token',
    ]);
    Http::preventStrayRequests();
    Http::fake(function ($request) {
        if (($request['new_email'] ?? null) === 'used.employee@example.com') {
            return Http::response([
                'message' => 'Email sudah digunakan oleh akun presensi lain.',
            ], 422);
        }

        if (($request['new_email'] ?? null) === 'no-account.employee@example.com') {
            return Http::response([
                'message' => 'Karyawan tidak memiliki akun presensi.',
                'user_found' => false,
            ]);
        }

        return Http::response([
            'message' => 'Email akun presensi berhasil disinkronkan.',
            'user_found' => true,
        ]);
    });
});

test('employee detail exposes education fields', function () {
    $admin = User::factory()->create(['role' => 6]);
    $employee = Karyawan::factory()->create([
        'pendidikan' => 'S1',
        'jurusan' => 'Akuntansi',
        'nama_kampus' => 'Universitas Indonesia',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);

    $this->actingAs($admin)
        ->get(route('admin.employees.show', $employee))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Employees/Show')
            ->where('employee.pendidikan', 'S1')
            ->where('employee.jurusan', 'Akuntansi')
            ->where('employee.nama_kampus', 'Universitas Indonesia'));
});

test('employee list exposes active employees with missing base salary regardless of filters', function () {
    $developer = User::factory()->create(['role' => 8]);
    Karyawan::factory()->create(['nama' => 'Gaji Kosong', 'status_karyawan' => KaryawanStatus::Pkwt->value, 'gaji_pokok' => null]);
    Karyawan::factory()->create(['nama' => 'Gaji Nol', 'status_karyawan' => KaryawanStatus::Pkwtt->value, 'gaji_pokok' => 0]);
    Karyawan::factory()->create(['nama' => 'Gaji Valid', 'status_karyawan' => KaryawanStatus::Pkwt->value, 'gaji_pokok' => 1_000_000]);
    Karyawan::factory()->create(['nama' => 'Dirumahkan', 'status_karyawan' => KaryawanStatus::Dirumahkan->value, 'gaji_pokok' => 0]);
    Karyawan::factory()->create(['nama' => 'Resigned', 'status_karyawan' => KaryawanStatus::Resigned->value, 'gaji_pokok' => 0]);

    $response = $this->actingAs($developer)
        ->get(route('admin.employees.index', ['search' => 'tidak-ada', 'status' => 'resigned']));

    $response->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Employees/Index')
            ->has('salaryMissingEmployees', 2));

    $names = collect($response->viewData('page')['props']['salaryMissingEmployees'])->pluck('nama')->all();

    expect($names)->toEqualCanonicalizing(['Gaji Kosong', 'Gaji Nol']);
});

function validEmployeePayload(array $overrides = []): array
{
    $jobGrade = JobGrade::factory()->create([
        'grade' => 'M5-'.Str::upper(Str::random(6)),
        'grade_name' => 'Manager',
    ]);

    return array_merge([
        'nama' => 'Budi Santoso',
        'email' => 'budi@example.com',
        'hp' => '081234567890',
        'telepon' => '021555000',
        'tempat_lahir' => 'Jakarta',
        'tanggal_lahir' => '1995-05-05',
        'gender' => 'Laki-laki',
        'status_pernikahan' => 'Menikah',
        'golongan_darah' => 'O',
        'agama' => 'Islam',
        'etnis_id' => Etnis::factory()->create(['name' => 'Jawa'])->id,
        'jenis_identitas' => 'KTP',
        'no_identitas' => '3273010505950001',
        'alamat_identitas' => 'Jl. Merdeka No. 1',
        'alamat_tinggal_sekarang' => 'Jl. Sudirman No. 10',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'tanggal_bergabung' => '2024-01-10',
        'tanggal_resigned' => null,
        'tanggal_blacklist' => null,
        'company_id' => Company::factory()->create(['name' => 'PT Contoh'])->id,
        'directorate_id' => Directorate::factory()->create(['name' => 'Finance Center'])->id,
        'department_id' => Department::factory()->create(['name' => 'Payroll'])->id,
        'jabatan_id' => Jabatan::factory()->create(['name' => 'Payroll Officer'])->id,
        'job_grade_id' => $jobGrade->id,
        'nama_bank' => 'BCA',
        'nomor_rekening' => '1234567890',
        'metode_penggajian' => PayrollMethod::Monthly->value,
        'gaji_pokok' => 5_000_000,
        'gaji_tetap' => 750_000,
        'gaji_overtime' => 500_000,
        'gaji_shift_malam_satpam' => 0,
        'tunjangan_jabatan' => 0,
        'tunjangan_bahasa' => 0,
        'tunjangan_skill' => 0,
        'tunjangan_lembur_sabtu' => 0,
        'tunjangan_lama_kerja' => 0,
        'tunjangan_housing' => 400_000,
        'gaji_bpjs' => 250_000,
        'potongan_jht' => true,
        'potongan_jp' => true,
        'potongan_jkk' => false,
        'potongan_jkm' => false,
        'potongan_kesehatan' => true,
        'no_npwp' => '0123456789012345',
        'ptkp' => 'K1',
        'nama_contact_darurat' => 'Ibu Budi',
        'nama_contact_darurat_2' => 'Saudara Budi',
        'contact_darurat_1' => '081111111111',
        'contact_darurat_2' => '082222222222',
        'hubungan_1' => 'Orang tua',
        'hubungan_2' => 'Saudara',
        'tanggungan' => 1,
        'pendidikan' => 'S1',
        'jurusan' => 'Akuntansi',
        'nama_kampus' => 'Universitas Indonesia',
    ], $overrides);
}

test('renders the employee table for an admin', function () {
    $admin = User::factory()->create(['role' => 5]);
    Karyawan::factory()->create([
        'nama' => 'Special Employee',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'gaji_pokok' => 4_500_000,
    ]);

    $this->actingAs($admin)
        ->get('/admin/employees')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Employees/Index')
            ->has('karyawans.data', 1)
            ->where('karyawans.data.0.nama', 'Special Employee')
            ->where('karyawans.data.0.metode_penggajian_label', 'Monthly')
            ->where('filters.status', 'active'));
});

test('employee list filters by payroll method', function () {
    $admin = User::factory()->create(['role' => 5]);
    Karyawan::factory()->create([
        'nama' => 'Monthly Employee',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'metode_penggajian' => PayrollMethod::Monthly->value,
    ]);
    Karyawan::factory()->create([
        'nama' => 'Hourly Employee',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $this->actingAs($admin)
        ->get('/admin/employees?status=active&payrollMethod=hourly')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.payrollMethod', PayrollMethod::Hourly->value)
            ->has('karyawans.data', 1)
            ->where('karyawans.data.0.nama', 'Hourly Employee'));
});

test('employee list flags incomplete records and exposes their nip', function () {
    $admin = User::factory()->create(['role' => 6]);
    $employee = Karyawan::factory()->create([
        'nip' => 987654,
        'nama' => 'Incomplete Employee',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'department_id' => null,
    ]);

    $this->actingAs($admin)
        ->get('/admin/employees')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('karyawans.data.0.is_incomplete', true)
            ->where('incompleteEmployees.0.nip', $employee->nip)
            ->where('incompleteEmployees.0.uuid', $employee->uuid));
});

test('employee pages reject users below admin', function () {
    $user = User::factory()->create(['role' => 4]);

    $this->actingAs($user)->get('/admin/employees')->assertForbidden();
});

test('employee routes resolve by public uuid instead of primary id', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create([
        'gaji_pokok' => 4_500_000,
        'status_pernikahan' => 'Kawin',
    ]);

    $this->actingAs($admin)
        ->get('/admin/employees/'.$employee->id.'/edit')
        ->assertNotFound();

    $this->actingAs($admin)
        ->get('/admin/employees/'.$employee->uuid.'/edit')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Employees/Form')
            ->where('employee.id', $employee->id)
            ->where('employee.uuid', $employee->uuid)
            ->where('employee.status_pernikahan', 'Kawin')
            ->where('employee.metode_penggajian', PayrollMethod::Monthly->value)
            ->where('options.maritalStatuses.3.value', 'Kawin')
            ->where('options.payrollMethods.0.value', PayrollMethod::Hourly->value)
            ->where('options.payrollMethods.0.label', 'Hourly')
            ->where('options.payrollMethods.1.value', PayrollMethod::Monthly->value)
            ->where('options.payrollMethods.1.label', 'Monthly'));
});

test('employee creation requires payroll method base salary and overtime', function () {
    $admin = User::factory()->create(['role' => 5]);
    $payload = validEmployeePayload();
    unset($payload['metode_penggajian'], $payload['gaji_pokok'], $payload['gaji_overtime']);

    $this->actingAs($admin)
        ->post('/admin/employees', $payload)
        ->assertSessionHasErrors([
            'metode_penggajian',
            'gaji_pokok',
            'gaji_overtime',
        ]);

    expect(Karyawan::withoutGlobalScopes()->count())->toBe(0);
});

test('an admin can create and update an employee', function () {
    $admin = User::factory()->create(['role' => 6]);
    $payload = validEmployeePayload();

    $this->actingAs($admin)
        ->post('/admin/employees', $payload)
        ->assertRedirect(route('admin.employees.index'));

    $karyawan = Karyawan::query()->firstOrFail();

    expect($karyawan->nip)->toBe(1)
        ->and(Str::isUuid($karyawan->uuid))->toBeTrue()
        ->and($karyawan->outsource->value)->toBe('OS')
        ->and($karyawan->metode_penggajian)->toBe(PayrollMethod::Monthly)
        ->and($karyawan->gaji_pokok)->toBe(5_000_000)
        ->and($karyawan->tunjangan_housing)->toBe(400_000);

    expect($karyawan->only([
        'alamat_tinggal_sekarang',
        'nama_contact_darurat',
        'nama_contact_darurat_2',
        'contact_darurat_1',
        'contact_darurat_2',
        'hubungan_1',
        'hubungan_2',
    ]))->toBe([
        'alamat_tinggal_sekarang' => 'Jl. Sudirman No. 10',
        'nama_contact_darurat' => 'Ibu Budi',
        'nama_contact_darurat_2' => 'Saudara Budi',
        'contact_darurat_1' => '081111111111',
        'contact_darurat_2' => '082222222222',
        'hubungan_1' => 'Orang tua',
        'hubungan_2' => 'Saudara',
    ]);

    $rawKaryawan = DB::table('karyawans')->where('id', $karyawan->id)->first();

    expect($rawKaryawan->no_identitas)->toBe('3273010505950001')
        ->and($rawKaryawan->nomor_rekening)->toBe('1234567890')
        ->and($rawKaryawan->no_npwp)->toBe('0123456789012345')
        ->and($rawKaryawan->no_identitas_hash)->toBe(karyawan_blind_index('3273010505950001'))
        ->and($rawKaryawan->nomor_rekening_hash)->toBe(karyawan_blind_index('1234567890'));

    expect((int) $rawKaryawan->nip)->toBe(1)
        ->and((string) $rawKaryawan->nip)->toBe('1');

    expect($karyawan->getRouteKeyName())->toBe('uuid')
        ->and(route('admin.employees.edit', $karyawan))
        ->toContain($karyawan->uuid);

    $payload['nama'] = 'Budi Santoso Updated';
    $payload['gaji_pokok'] = 6_000_000;
    $payload['status_pernikahan'] = 'Kawin';
    $payload['metode_penggajian'] = PayrollMethod::Hourly->value;
    $payload['no_npwp'] = '1123456789012345';

    $this->actingAs($admin)
        ->put(route('admin.employees.update', $karyawan), $payload)
        ->assertRedirect(route('admin.employees.index'));

    expect($karyawan->refresh()->nama)->toBe('Budi Santoso Updated')
        ->and($karyawan->gaji_pokok)->toBe(6_000_000)
        ->and($karyawan->metode_penggajian)->toBe(PayrollMethod::Hourly)
        ->and($karyawan->status_pernikahan)->toBe('Kawin')
        ->and($karyawan->no_npwp)->toBe('1123456789012345');
});

test('an admin can delete an employee', function () {
    $admin = User::factory()->create(['role' => 6]);
    $karyawan = Karyawan::factory()->create();

    $this->actingAs($admin)
        ->from(route('admin.employees.index'))
        ->delete(route('admin.employees.destroy', $karyawan))
        ->assertRedirect(route('admin.employees.index'));

    $this->assertModelMissing($karyawan);
});

test('employee export downloads the filtered rows', function () {
    $admin = User::factory()->create(['role' => 6]);
    Karyawan::factory()->create(['nama' => 'Filtered Export Employee']);

    $response = $this->actingAs($admin)
        ->get(route('admin.employees.export', ['search' => 'Filtered Export']));

    $response->assertOk();
    expect($response->headers->get('content-type'))
        ->toContain('spreadsheetml.sheet');
});

test('employee export writes readable payroll method labels', function () {
    $admin = User::factory()->create(['role' => 6]);
    Karyawan::factory()->create([
        'nama' => 'Hourly Export Employee',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $response = $this->actingAs($admin)
        ->get(route('admin.employees.export', ['search' => 'Hourly Export']));

    $response->assertOk();

    $path = $response->baseResponse->getFile()->getPathname();
    $archive = new ZipArchive;

    expect($archive->open($path))->toBeTrue();

    $worksheet = $archive->getFromName('xl/worksheets/sheet1.xml');
    $archive->close();
    File::delete($path);

    expect($worksheet)
        ->toContain('Hourly Export Employee')
        ->toContain('Hourly');
});

test('employee validation rejects unavailable reference values', function () {
    $admin = User::factory()->create(['role' => 5]);
    $payload = validEmployeePayload([
        'etnis_id' => 999999,
        'pendidikan' => 'SMA',
        'ptkp' => 'INVALID',
        'metode_penggajian' => 'Perbulan',
    ]);

    $this->actingAs($admin)
        ->from(route('admin.employees.create'))
        ->post('/admin/employees', $payload)
        ->assertSessionHasErrors(['etnis_id', 'pendidikan', 'ptkp', 'metode_penggajian']);
});

test('employee KTP must contain exactly sixteen digits on create', function (string $identityNumber) {
    $admin = User::factory()->create(['role' => 5]);

    $this->actingAs($admin)
        ->from(route('admin.employees.create'))
        ->post('/admin/employees', validEmployeePayload([
            'jenis_identitas' => 'KTP',
            'no_identitas' => $identityNumber,
        ]))
        ->assertSessionHasErrors([
            'no_identitas' => 'Nomor KTP harus tepat 16 digit angka.',
        ]);

    expect(Karyawan::withoutGlobalScopes()->count())->toBe(0);
})->with([
    'fifteen digits' => ['327301050595000'],
    'seventeen digits' => ['32730105059500012'],
    'non numeric' => ['327301050595000A'],
]);

test('employee KTP must contain exactly sixteen digits on update', function () {
    $admin = User::factory()->create(['role' => 5]);
    $karyawan = Karyawan::factory()->create([
        'jenis_identitas' => 'KTP',
        'no_identitas' => '3273010505950001',
    ]);

    $this->actingAs($admin)
        ->from(route('admin.employees.edit', $karyawan))
        ->put(route('admin.employees.update', $karyawan), validEmployeePayload([
            'jenis_identitas' => 'KTP',
            'no_identitas' => '327301050595000',
        ]))
        ->assertSessionHasErrors([
            'no_identitas' => 'Nomor KTP harus tepat 16 digit angka.',
        ]);

    expect($karyawan->refresh()->no_identitas)->toBe('3273010505950001');
});

test('employee passport number remains alphanumeric', function () {
    $admin = User::factory()->create(['role' => 5]);

    $this->actingAs($admin)
        ->post('/admin/employees', validEmployeePayload([
            'jenis_identitas' => 'Paspor',
            'no_identitas' => 'A1234567',
        ]))
        ->assertRedirect(route('admin.employees.index'))
        ->assertSessionHasNoErrors();

    expect(Karyawan::withoutGlobalScopes()->value('no_identitas'))->toBe('A1234567');
});

test('employee NPWP must contain exactly sixteen digits on create', function (string $npwp) {
    $admin = User::factory()->create(['role' => 5]);

    $this->actingAs($admin)
        ->from(route('admin.employees.create'))
        ->post('/admin/employees', validEmployeePayload([
            'no_npwp' => $npwp,
        ]))
        ->assertSessionHasErrors([
            'no_npwp' => 'Nomor NPWP harus tepat 16 digit angka.',
        ]);

    expect(Karyawan::withoutGlobalScopes()->count())->toBe(0);
})->with([
    'fifteen digits' => ['123456789012345'],
    'seventeen digits' => ['12345678901234567'],
    'non numeric' => ['12345678901234AB'],
]);

test('employee NPWP remains optional on create', function () {
    $admin = User::factory()->create(['role' => 5]);

    $this->actingAs($admin)
        ->post('/admin/employees', validEmployeePayload([
            'no_npwp' => null,
        ]))
        ->assertRedirect(route('admin.employees.index'))
        ->assertSessionHasNoErrors();

    expect(Karyawan::withoutGlobalScopes()->value('no_npwp'))->toBeNull();
});

test('employee NPWP must contain exactly sixteen digits on update', function () {
    $admin = User::factory()->create(['role' => 5]);
    $karyawan = Karyawan::factory()->create([
        'no_npwp' => '0123456789012345',
    ]);

    $this->actingAs($admin)
        ->from(route('admin.employees.edit', $karyawan))
        ->put(route('admin.employees.update', $karyawan), validEmployeePayload([
            'no_npwp' => '123456789012345',
        ]))
        ->assertSessionHasErrors([
            'no_npwp' => 'Nomor NPWP harus tepat 16 digit angka.',
        ]);

    expect($karyawan->refresh()->no_npwp)->toBe('0123456789012345');
});

test('employee bank account must remain unique through the blind index', function () {
    $admin = User::factory()->create(['role' => 5]);
    Karyawan::factory()->create(['nomor_rekening' => '1234567890']);

    $this->actingAs($admin)
        ->from(route('admin.employees.create'))
        ->post('/admin/employees', validEmployeePayload([
            'email' => 'different@example.com',
            'nomor_rekening' => '1234567890',
        ]))
        ->assertSessionHasErrors('nomor_rekening');
});

test('employee BRI account must contain exactly fifteen digits', function (string $account) {
    $admin = User::factory()->create(['role' => 5]);

    $this->actingAs($admin)
        ->from(route('admin.employees.create'))
        ->post('/admin/employees', validEmployeePayload([
            'nama_bank' => 'BRI',
            'nomor_rekening' => $account,
        ]))
        ->assertSessionHasErrors([
            'nomor_rekening' => 'Nomor rekening BRI harus tepat 15 digit angka.',
        ]);

    expect(Karyawan::withoutGlobalScopes()->count())->toBe(0);
})->with([
    'fourteen digits' => ['12345678901234'],
    'sixteen digits' => ['1234567890123456'],
    'non numeric' => ['1234567890123AB'],
]);

test('employee BRI account accepts exactly fifteen digits and remains optional', function (?string $account) {
    $admin = User::factory()->create(['role' => 5]);

    $this->actingAs($admin)
        ->post('/admin/employees', validEmployeePayload([
            'nama_bank' => 'BRI',
            'nomor_rekening' => $account,
        ]))
        ->assertRedirect(route('admin.employees.index'))
        ->assertSessionHasNoErrors();

    expect(Karyawan::withoutGlobalScopes()->value('nomor_rekening'))->toBe($account);
})->with([
    'fifteen digits' => ['001234567890123'],
    'empty' => [null],
]);

test('employee edit records salary overtime and THR history', function () {
    $admin = User::factory()->create(['role' => 6]);
    $employee = Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'gaji_pokok' => 5_000_000,
        'gaji_overtime' => 500_000,
        'thr_amount' => 1_000_000,
        'thr_period' => '2026-12',
    ]);

    $this->actingAs($admin)
        ->put(route('admin.employees.update', $employee), validEmployeePayload([
            'gaji_pokok' => 5_500_000,
            'gaji_overtime' => 650_000,
            'thr_amount' => 2_000_000,
            'thr_period' => '2027-01',
        ]))
        ->assertRedirect(route('admin.employees.index'))
        ->assertSessionHasNoErrors();

    $history = SalaryAdjustmentHistory::query()->latest('id')->firstOrFail();

    expect($history)
        ->source->toBe('employee_edit')
        ->old_base_salary->toBe(5_000_000)
        ->new_base_salary->toBe(5_500_000)
        ->base_salary_delta->toBe(500_000)
        ->old_overtime_salary->toBe(500_000)
        ->new_overtime_salary->toBe(650_000)
        ->overtime_salary_delta->toBe(150_000)
        ->old_thr_amount->toBe(1_000_000)
        ->new_thr_amount->toBe(2_000_000)
        ->old_thr_period->toBe('2026-12')
        ->new_thr_period->toBe('2027-01');
});

test('employee edit form keeps the selected date when terminating an employee', function () {
    $admin = User::factory()->create(['role' => 6]);
    $employee = Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'tanggal_bergabung' => '2024-01-10',
        'tanggal_resigned' => null,
        'tanggal_blacklist' => null,
        'email' => 'form.resigned@example.com',
    ]);
    $payload = validEmployeePayload([
        'email' => $employee->email,
        'status_karyawan' => KaryawanStatus::Resigned->value,
        'tanggal_bergabung' => '2024-01-10',
        'tanggal_resigned' => '2026-12-05',
        'tanggal_blacklist' => null,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.employees.update', $employee), $payload)
        ->assertRedirect(route('admin.employees.index'))
        ->assertSessionHasNoErrors();

    $employee->refresh();
    $event = KaryawanEmploymentEvent::query()->latest('id')->firstOrFail();

    expect($employee->status_karyawan)->toBe(KaryawanStatus::Resigned)
        ->and($employee->tanggal_resigned->toDateString())->toBe('2026-12-05')
        ->and($event->event_type)->toBe('status_changed')
        ->and($event->effective_at->toDateString())->toBe('2026-12-05')
        ->and($event->reason)->toBe('Perubahan status melalui form karyawan')
        ->and($event->integration_status)->toBe('completed');
});

test('employee email cannot collide with an application user', function () {
    $admin = User::factory()->create(['role' => 5]);
    User::factory()->create(['email' => 'application@example.com']);

    $this->actingAs($admin)
        ->from(route('admin.employees.create'))
        ->post('/admin/employees', validEmployeePayload([
            'email' => 'application@example.com',
        ]))
        ->assertSessionHasErrors('email');
});

test('active employee email changes are synchronized using company code and nip', function () {
    $admin = User::factory()->create(['role' => 6]);
    $employee = Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'email' => 'old.employee@example.com',
        'nip' => 7001,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.employees.update', $employee), validEmployeePayload([
            'email' => 'new.employee@example.com',
            'status_karyawan' => KaryawanStatus::Pkwt->value,
        ]))
        ->assertRedirect(route('admin.employees.index'))
        ->assertSessionHasNoErrors();

    expect($employee->refresh()->email)->toBe('new.employee@example.com');
    Http::assertSent(fn ($request): bool => $request->url() === 'https://presensi.test/api/v1/internal/employees/update-email'
        && $request['db_code'] === 'factoryv2'
        && $request['nip'] === 7001
        && $request['old_email'] === 'old.employee@example.com'
        && $request['new_email'] === 'new.employee@example.com');
});

test('email changes are rejected for resigned and blacklisted employees', function (string $status, ?string $dateField) {
    $admin = User::factory()->create(['role' => 6]);
    $employee = Karyawan::factory()->create([
        'status_karyawan' => $status,
        'tanggal_resigned' => $status === KaryawanStatus::Resigned->value ? '2026-11-30' : null,
        'tanggal_blacklist' => $status === KaryawanStatus::Blacklist->value ? '2026-11-30' : null,
        'email' => 'old.employee@example.com',
    ]);

    $this->actingAs($admin)
        ->put(route('admin.employees.update', $employee), validEmployeePayload([
            'email' => 'new.employee@example.com',
            'status_karyawan' => $status,
            'tanggal_resigned' => $employee->tanggal_resigned?->toDateString(),
            'tanggal_blacklist' => $employee->tanggal_blacklist?->toDateString(),
        ]))
        ->assertSessionHasErrors([
            'email' => 'Email hanya dapat diubah untuk karyawan PKWT, PKWTT, atau Dirumahkan.',
        ]);

    expect($employee->refresh()->email)->toBe('old.employee@example.com');
    Http::assertNothingSent();
})->with([
    'resigned' => [KaryawanStatus::Resigned->value, 'tanggal_resigned'],
    'blacklisted' => [KaryawanStatus::Blacklist->value, 'tanggal_blacklist'],
]);

test('payroll rolls back an employee email change when presensi rejects it', function () {
    $admin = User::factory()->create(['role' => 6]);
    $employee = Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'email' => 'old.employee@example.com',
    ]);
    $this->actingAs($admin)
        ->put(route('admin.employees.update', $employee), validEmployeePayload([
            'email' => 'used.employee@example.com',
            'status_karyawan' => KaryawanStatus::Pkwt->value,
        ]))
        ->assertSessionHasErrors([
            'email' => 'Email sudah digunakan oleh akun presensi lain.',
        ]);

    expect($employee->refresh()->email)->toBe('old.employee@example.com');
});

test('payroll email change proceeds with a warning when no presensi account exists', function () {
    $admin = User::factory()->create(['role' => 6]);
    $employee = Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'email' => 'old.employee@example.com',
    ]);

    $this->actingAs($admin)
        ->put(route('admin.employees.update', $employee), validEmployeePayload([
            'email' => 'no-account.employee@example.com',
            'status_karyawan' => KaryawanStatus::Pkwt->value,
        ]))
        ->assertRedirect(route('admin.employees.index'))
        ->assertSessionHas('toast', fn (array $toast): bool => $toast['type'] === 'warning'
            && str_contains($toast['message'], 'akun Presensi tidak ditemukan'));

    expect($employee->refresh()->email)->toBe('no-account.employee@example.com');
});
