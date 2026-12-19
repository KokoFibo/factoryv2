<?php

use App\Enums\KaryawanStatus;
use App\Enums\OutsourceType;
use App\Enums\PayrollMethod;
use App\Models\AnnualLeavePolicy;
use App\Models\AttendanceRecord;
use App\Models\Karyawan;
use App\Models\LeaveRequest;
use App\Models\NationalHoliday;
use App\Models\PayrollItem;
use App\Models\PayrollPeriod;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    Storage::fake('payroll_s3');
    Storage::fake('tenant_s3');
    AnnualLeavePolicy::query()->create([
        'year' => 2026,
        'entitlement_days' => 12,
        'carry_over_max_days' => 3,
    ]);
});

test('admin can manually create cuti sakit and izin for monthly employees', function (
    string $type,
    string $status,
) {
    $admin = User::factory()->create(['role' => 5]);
    $employee = monthlyLeaveEmployee();

    $this->actingAs($admin)
        ->post(route('admin.leave-requests.store'), leaveRequestPayload($employee, [
            'type' => $type,
        ]))
        ->assertRedirect(route('admin.leave-requests.index'))
        ->assertSessionHasNoErrors();

    $leaveRequest = LeaveRequest::query()->firstOrFail();
    $attendance = AttendanceRecord::query()
        ->where('leave_request_id', $leaveRequest->id)
        ->orderBy('attendance_date')
        ->get();

    expect($leaveRequest)
        ->karyawan_id->toBe($employee->id)
        ->type->toBe($type)
        ->total_days->toBe(3)
        ->and($attendance)->toHaveCount(3)
        ->and($attendance->pluck('status')->unique()->all())->toBe([$status])
        ->and((float) $attendance->pluck('worked_days')->sum())->toBe(0.0);
})->with([
    'cuti' => ['leave', 'leave'],
    'sakit' => ['sick', 'sick'],
    'izin' => ['permission', 'permission'],
]);

test('leave request skips sunday and national holiday', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = monthlyLeaveEmployee();
    NationalHoliday::factory()->create([
        'name' => 'Libur Uji',
        'starts_on' => '2026-11-02',
        'ends_on' => '2026-11-02',
        'year' => 2026,
        'total_days' => 1,
    ]);

    $this->actingAs($admin)
        ->post(route('admin.leave-requests.store'), leaveRequestPayload($employee, [
            'starts_on' => '2026-11-01',
            'ends_on' => '2026-11-03',
        ]))
        ->assertRedirect(route('admin.leave-requests.index'));

    $leaveRequest = LeaveRequest::query()->firstOrFail();

    expect($leaveRequest->total_days)->toBe(1)
        ->and(AttendanceRecord::query()
            ->where('leave_request_id', $leaveRequest->id)
            ->value('attendance_date'))
        ->toDateString()->toBe('2026-11-03');
});

test('leave request rejects hourly employees', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = monthlyLeaveEmployee([
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $this->actingAs($admin)
        ->post(route('admin.leave-requests.store'), leaveRequestPayload($employee))
        ->assertSessionHasErrors('karyawan_id');

    expect(LeaveRequest::query()->count())->toBe(0);
});

test('leave request rejects every type at the exact one year anniversary', function (string $type) {
    $admin = User::factory()->create(['role' => 5]);
    $employee = monthlyLeaveEmployee([
        'tanggal_bergabung' => '2025-11-02',
    ]);

    $this->actingAs($admin)
        ->post(route('admin.leave-requests.store'), leaveRequestPayload($employee, [
            'type' => $type,
            'starts_on' => '2026-11-02',
            'ends_on' => '2026-11-04',
        ]))
        ->assertSessionHasErrors([
            'starts_on' => 'Cuti, Izin, dan Sakit baru dapat diajukan setelah masa kerja lebih dari 1 tahun. Tanggal paling awal: 03/11/2026.',
        ]);

    expect(LeaveRequest::query()->count())->toBe(0)
        ->and(AttendanceRecord::query()->count())->toBe(0);
})->with([
    'cuti' => ['leave'],
    'sakit' => ['sick'],
    'izin' => ['permission'],
]);

test('leave request is allowed one day after the one year anniversary', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = monthlyLeaveEmployee([
        'tanggal_bergabung' => '2025-11-02',
    ]);

    $this->actingAs($admin)
        ->post(route('admin.leave-requests.store'), leaveRequestPayload($employee, [
            'starts_on' => '2026-11-03',
            'ends_on' => '2026-11-04',
        ]))
        ->assertRedirect(route('admin.leave-requests.index'))
        ->assertSessionHasNoErrors();

    expect(LeaveRequest::query()->value('total_days'))->toBe(2);
});

test('leave request rejects employees without a joining date', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = monthlyLeaveEmployee([
        'tanggal_bergabung' => null,
    ]);

    $this->actingAs($admin)
        ->post(route('admin.leave-requests.store'), leaveRequestPayload($employee))
        ->assertSessionHasErrors([
            'karyawan_id' => 'Tanggal bergabung karyawan belum diisi. Lengkapi data karyawan terlebih dahulu.',
        ]);

    expect(LeaveRequest::query()->count())->toBe(0);
});

test('leave form employee options only contain monthly employees', function () {
    $admin = User::factory()->create(['role' => 5]);
    $monthly = monthlyLeaveEmployee([
        'nip' => 910001,
        'nama' => 'Monthly Leave Employee',
    ]);
    monthlyLeaveEmployee([
        'nip' => 910002,
        'nama' => 'Hourly Leave Employee',
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $this->actingAs($admin)
        ->getJson(route('admin.employees.options', ['payroll_method' => 'monthly']))
        ->assertOk()
        ->assertJsonCount(1)
        ->assertJsonPath('0.value', $monthly->id)
        ->assertJsonPath('0.nama', 'Monthly Leave Employee');
});

test('leave form employee options exclude employees with one year or less of service', function () {
    $admin = User::factory()->create(['role' => 5]);
    $eligible = monthlyLeaveEmployee([
        'nip' => 910003,
        'nama' => 'Eligible Leave Employee',
        'tanggal_bergabung' => '2025-11-01',
    ]);
    monthlyLeaveEmployee([
        'nip' => 910004,
        'nama' => 'Exact Anniversary Employee',
        'tanggal_bergabung' => '2025-11-02',
    ]);
    monthlyLeaveEmployee([
        'nip' => 910005,
        'nama' => 'New Leave Employee',
        'tanggal_bergabung' => '2026-01-01',
    ]);

    $this->actingAs($admin)
        ->getJson(route('admin.employees.options', [
            'payroll_method' => 'monthly',
            'eligible_for_leave_on' => '2026-11-02',
        ]))
        ->assertOk()
        ->assertJsonCount(1)
        ->assertJsonPath('0.value', $eligible->id)
        ->assertJsonPath('0.leave_eligible_from', '2026-11-02');
});

test('attendance rejects leave statuses before more than one year of service', function (string $status) {
    $admin = User::factory()->create(['role' => 5]);
    $employee = monthlyLeaveEmployee([
        'tanggal_bergabung' => '2026-01-01',
    ]);

    $this->actingAs($admin)
        ->post(route('admin.attendance.store'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-02',
            'status' => $status,
            'first_in' => '08:00',
            'first_out' => '17:00',
            'overtime_hours' => 0,
            'notes' => null,
        ])
        ->assertSessionHasErrors([
            'status' => 'Status Cuti, Sakit, atau Izin baru dapat digunakan setelah masa kerja lebih dari 1 tahun. Tanggal paling awal: 02/01/2027.',
        ]);

    expect(AttendanceRecord::query()->count())->toBe(0);
})->with([
    'cuti' => ['leave'],
    'sakit' => ['sick'],
    'izin' => ['permission'],
]);

test('inline attendance rejects a leave status before more than one year of service', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = monthlyLeaveEmployee([
        'tanggal_bergabung' => '2026-01-01',
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-02',
            'status' => 'permission',
            'first_in' => null,
            'first_out' => null,
            'second_in' => null,
            'second_out' => null,
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertSessionHasErrors('status');

    expect(AttendanceRecord::query()->count())->toBe(0);
});

test('attendance accepts a leave status one day after one year of service', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = monthlyLeaveEmployee([
        'tanggal_bergabung' => '2025-11-01',
    ]);

    $this->actingAs($admin)
        ->post(route('admin.attendance.store'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-02',
            'status' => 'leave',
            'first_in' => null,
            'first_out' => null,
            'overtime_hours' => 0,
            'notes' => null,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(AttendanceRecord::query()->value('status'))->toBe('leave');
});

test('leave request rejects conflicting attendance', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = monthlyLeaveEmployee();
    AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2026-11-03',
        'status' => 'present',
    ]);

    $this->actingAs($admin)
        ->post(route('admin.leave-requests.store'), leaveRequestPayload($employee))
        ->assertSessionHasErrors('starts_on');

    expect(LeaveRequest::query()->count())->toBe(0);
});

test('admin can edit and delete leave request attendance synchronously', function () {
    $admin = User::factory()->create(['role' => 6]);
    $employee = monthlyLeaveEmployee();

    $this->actingAs($admin)
        ->post(route('admin.leave-requests.store'), leaveRequestPayload($employee, [
            'type' => 'leave',
            'reason' => 'Keperluan keluarga',
        ]))
        ->assertRedirect();
    $leaveRequest = LeaveRequest::query()->firstOrFail();

    $this->actingAs($admin)
        ->put(route('admin.leave-requests.update', $leaveRequest), leaveRequestPayload($employee, [
            'type' => 'permission',
            'starts_on' => '2026-11-04',
            'ends_on' => '2026-11-05',
            'reason' => 'Keperluan administrasi',
        ]))
        ->assertRedirect();

    $leaveRequest->refresh();

    expect($leaveRequest)
        ->type->toBe('permission')
        ->reason->toBe('Keperluan administrasi')
        ->total_days->toBe(2)
        ->and(AttendanceRecord::query()
            ->where('leave_request_id', $leaveRequest->id)
            ->where('status', 'permission')
            ->count())->toBe(2)
        ->and(AttendanceRecord::query()
            ->where('leave_request_id', $leaveRequest->id)
            ->whereDate('attendance_date', '2026-11-02')
            ->exists())->toBeFalse();

    $this->actingAs($admin)
        ->delete(route('admin.leave-requests.destroy', $leaveRequest))
        ->assertRedirect();

    $this->assertModelMissing($leaveRequest);
    expect(AttendanceRecord::query()->where('leave_request_id', $leaveRequest->id)->count())->toBe(0);
});

test('leave request stores optional attachment', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = monthlyLeaveEmployee();
    $pdf = UploadedFile::fake()->createWithContent(
        'surat-dokter.pdf',
        "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF",
    );

    $this->actingAs($admin)
        ->post(route('admin.leave-requests.store'), leaveRequestPayload($employee, [
            'type' => 'sick',
            'attachment' => $pdf,
        ]))
        ->assertRedirect();

    $leaveRequest = LeaveRequest::query()->firstOrFail();

    expect($leaveRequest->attachment_name)->toBe('surat-dokter.pdf')
        ->and($leaveRequest->attachment_path)->not->toBeNull();
    $attachmentPath = $leaveRequest->attachment_path;
    Storage::disk('tenant_s3')->assertExists($attachmentPath);
    Storage::disk('payroll_s3')->assertMissing($attachmentPath);

    $this->actingAs($admin)
        ->delete(route('admin.leave-requests.destroy', $leaveRequest))
        ->assertRedirect();

    Storage::disk('tenant_s3')->assertMissing($attachmentPath);
});

test('processed payroll blocks leave request changes', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = monthlyLeaveEmployee();

    $this->actingAs($admin)
        ->post(route('admin.leave-requests.store'), leaveRequestPayload($employee))
        ->assertRedirect();

    $leaveRequest = LeaveRequest::query()->firstOrFail();
    $period = PayrollPeriod::factory()->create([
        'start_date' => '2026-11-01',
        'end_date' => '2026-11-30',
        'pay_date' => '2026-12-01',
        'status' => 'processed',
    ]);
    PayrollItem::factory()->create([
        'payroll_period_id' => $period->id,
        'karyawan_id' => $employee->id,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.leave-requests.update', $leaveRequest), leaveRequestPayload($employee, [
            'reason' => 'Perubahan setelah payroll',
        ]))
        ->assertSessionHasErrors('starts_on');

    expect($leaveRequest->refresh()->reason)->toBe('Keperluan keluarga');
});

test('leave-generated attendance cannot be edited from attendance page', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = monthlyLeaveEmployee();

    $this->actingAs($admin)
        ->post(route('admin.leave-requests.store'), leaveRequestPayload($employee, [
            'type' => 'sick',
        ]))
        ->assertRedirect();

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-02',
            'status' => 'present',
            'first_in' => '08:00',
            'first_out' => '11:00',
            'second_in' => '12:00',
            'second_out' => '17:00',
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertSessionHasErrors('attendance');

    expect(AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->whereDate('attendance_date', '2026-11-02')
        ->value('status'))->toBe('sick');
});

test('super admin and developer can manage leave requests', function (int $role) {
    $actor = User::factory()->create(['role' => $role]);
    $this->withoutVite();

    $this->actingAs($actor)
        ->get(route('admin.leave-requests.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('LeaveRequestIndex')
            ->where('canManage', true));

    $employee = monthlyLeaveEmployee();

    $this->actingAs($actor)
        ->post(route('admin.leave-requests.store'), leaveRequestPayload($employee))
        ->assertRedirect(route('admin.leave-requests.index'));

    $leaveRequest = LeaveRequest::query()->firstOrFail();

    $this->actingAs($actor)
        ->put(route('admin.leave-requests.update', $leaveRequest), leaveRequestPayload($employee, [
            'reason' => 'Diperbarui oleh role '.$role,
        ]))
        ->assertRedirect(route('admin.leave-requests.index'));

    expect($leaveRequest->refresh()->reason)->toBe('Diperbarui oleh role '.$role);

    $this->actingAs($actor)
        ->delete(route('admin.leave-requests.destroy', $leaveRequest))
        ->assertRedirect(route('admin.leave-requests.index'));

    $this->assertModelMissing($leaveRequest);
})->with([
    'super admin' => [7],
    'developer' => [8],
]);

function monthlyLeaveEmployee(array $overrides = []): Karyawan
{
    return Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'outsource' => OutsourceType::NonOs->value,
        'metode_penggajian' => PayrollMethod::Monthly->value,
        'tanggal_bergabung' => '2025-01-01',
        ...$overrides,
    ]);
}

/**
 * @return array<string, mixed>
 */
function leaveRequestPayload(Karyawan $employee, array $overrides = []): array
{
    return [
        'karyawan_id' => $employee->id,
        'type' => 'leave',
        'starts_on' => '2026-11-02',
        'ends_on' => '2026-11-04',
        'reason' => 'Keperluan keluarga',
        'notes' => 'Catatan uji',
        ...$overrides,
    ];
}
