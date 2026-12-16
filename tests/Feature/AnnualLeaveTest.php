<?php

use App\Enums\KaryawanStatus;
use App\Enums\OutsourceType;
use App\Enums\PayrollMethod;
use App\Models\AnnualLeavePolicy;
use App\Models\EmployeeLeaveBalance;
use App\Models\Karyawan;
use App\Models\LeaveBalanceAdjustment;
use App\Models\LeaveRequest;
use App\Models\PayrollItem;
use App\Models\User;

test('cuti automatically consumes annual leave balance and is marked paid', function () {
    annualPolicy(2026, 12, 3);
    $admin = User::factory()->create(['role' => 5]);
    $employee = annualLeaveEmployee();

    $this->actingAs($admin)
        ->post(route('admin.leave-requests.store'), annualLeavePayload($employee))
        ->assertRedirect(route('admin.leave-requests.index'))
        ->assertSessionHasNoErrors();

    $request = LeaveRequest::query()->firstOrFail();
    $balance = EmployeeLeaveBalance::query()->firstOrFail();

    expect($request->use_annual_leave)->toBeTrue()
        ->and((float) $request->annual_leave_days)->toBe(3.0)
        ->and($request->payroll_status)->toBe('paid')
        ->and((float) $balance->used_days)->toBe(3.0)
        ->and($balance->availableDays())->toBe(9.0);
});

test('leave can be saved without using annual leave when the option is unchecked', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = annualLeaveEmployee();

    $this->actingAs($admin)
        ->post(route('admin.leave-requests.store'), annualLeavePayload($employee, [
            'use_annual_leave' => false,
        ]))
        ->assertRedirect(route('admin.leave-requests.index'))
        ->assertSessionHasNoErrors();

    $request = LeaveRequest::query()->firstOrFail();

    expect($request->use_annual_leave)->toBeFalse()
        ->and((float) $request->annual_leave_days)->toBe(0.0)
        ->and((float) $request->unpaid_absence_days)->toBe(3.0)
        ->and($request->payroll_status)->toBe('unpaid')
        ->and(EmployeeLeaveBalance::query()->exists())->toBeFalse();
});

test('sick and permission use annual leave only when requested', function () {
    annualPolicy(2026, 12, 3);
    $admin = User::factory()->create(['role' => 5]);
    $unpaidEmployee = annualLeaveEmployee();
    $paidEmployee = annualLeaveEmployee();

    $this->actingAs($admin)
        ->post(route('admin.leave-requests.store'), annualLeavePayload($unpaidEmployee, [
            'type' => 'sick',
            'use_annual_leave' => false,
        ]))
        ->assertSessionHasNoErrors();
    $this->actingAs($admin)
        ->post(route('admin.leave-requests.store'), annualLeavePayload($paidEmployee, [
            'type' => 'permission',
            'use_annual_leave' => true,
        ]))
        ->assertSessionHasNoErrors();

    $requests = LeaveRequest::query()->orderBy('id')->get();

    expect($requests[0]->payroll_status)->toBe('unpaid')
        ->and((float) $requests[0]->annual_leave_days)->toBe(0.0)
        ->and($requests[1]->payroll_status)->toBe('paid')
        ->and((float) $requests[1]->annual_leave_days)->toBe(3.0)
        ->and(EmployeeLeaveBalance::query()->where('karyawan_id', $unpaidEmployee->id)->exists())->toBeFalse()
        ->and((float) EmployeeLeaveBalance::query()
            ->where('karyawan_id', $paidEmployee->id)
            ->value('used_days'))->toBe(3.0);
});

test('sick charged to annual leave is paid by payroll', function () {
    annualPolicy(2026, 12, 3);
    $admin = User::factory()->create(['role' => 8]);
    $employee = annualLeaveEmployee(['gaji_pokok' => 5_000_000]);
    $this->actingAs($admin)
        ->post(route('admin.leave-requests.store'), annualLeavePayload($employee, [
            'type' => 'sick',
            'use_annual_leave' => true,
        ]))
        ->assertSessionHasNoErrors();

    $this->actingAs($admin)->post(route('admin.payroll.store'), [
        'name' => 'Payroll Cuti Tahunan November 2026',
        'start_date' => '2026-11-01',
        'end_date' => '2026-11-30',
        'pay_date' => '2026-12-01',
    ])->assertRedirect();

    $item = PayrollItem::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect((float) $item->paid_leave_days)->toBe(3.0)
        ->and((float) $item->unpaid_leave_days)->toBe(0.0)
        ->and((float) $item->annual_leave_days)->toBe(3.0);
});

test('request is split into paid and unpaid days when annual balance is insufficient', function () {
    annualPolicy(2026, 3, 0);
    $admin = User::factory()->create(['role' => 8]);
    $employee = annualLeaveEmployee(['gaji_pokok' => 5_000_000]);

    $this->actingAs($admin)
        ->getJson(route('admin.leave-requests.balance-preview', [
            'karyawan_id' => $employee->id,
            'starts_on' => '2026-11-02',
            'ends_on' => '2026-11-05',
            'type' => 'leave',
            'use_annual_leave' => 1,
        ]))
        ->assertOk()
        ->assertJsonPath('working_days', 4)
        ->assertJsonPath('paid_days', 3)
        ->assertJsonPath('unpaid_days', 1)
        ->assertJsonPath('payroll_status', 'partial');

    $this->actingAs($admin)
        ->post(route('admin.leave-requests.store'), annualLeavePayload($employee, [
            'starts_on' => '2026-11-02',
            'ends_on' => '2026-11-05',
        ]))
        ->assertSessionHasNoErrors();

    $request = LeaveRequest::query()->firstOrFail();

    expect($request->payroll_status)->toBe('partial')
        ->and((float) $request->annual_leave_days)->toBe(3.0)
        ->and((float) $request->unpaid_absence_days)->toBe(1.0)
        ->and((float) EmployeeLeaveBalance::query()->value('used_days'))->toBe(3.0);

    $this->actingAs($admin)->post(route('admin.payroll.store'), [
        'name' => 'Payroll Split Cuti November 2026',
        'start_date' => '2026-11-01',
        'end_date' => '2026-11-30',
        'pay_date' => '2026-12-01',
    ])->assertRedirect();

    $item = PayrollItem::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect((float) $item->paid_leave_days)->toBe(3.0)
        ->and((float) $item->unpaid_leave_days)->toBe(1.0)
        ->and((float) $item->annual_leave_days)->toBe(3.0);
});

test('annual leave days are counted only in the payroll period containing each date', function () {
    annualPolicy(2026, 12, 0);
    $admin = User::factory()->create(['role' => 8]);
    $employee = annualLeaveEmployee(['gaji_pokok' => 5_000_000]);

    $this->actingAs($admin)
        ->post(route('admin.leave-requests.store'), annualLeavePayload($employee, [
            'starts_on' => '2026-11-30',
            'ends_on' => '2026-12-02',
        ]))
        ->assertSessionHasNoErrors();

    $this->actingAs($admin)->post(route('admin.payroll.store'), [
        'name' => 'Payroll November 2026',
        'start_date' => '2026-11-01',
        'end_date' => '2026-11-30',
        'pay_date' => '2026-12-01',
    ])->assertRedirect();
    $this->actingAs($admin)->post(route('admin.payroll.store'), [
        'name' => 'Payroll Desember 2026',
        'start_date' => '2026-12-01',
        'end_date' => '2026-12-31',
        'pay_date' => '2027-01-01',
    ])->assertRedirect();

    $items = PayrollItem::query()
        ->where('karyawan_id', $employee->id)
        ->orderBy('payroll_period_id')
        ->get();

    expect($items)->toHaveCount(2)
        ->and((float) $items[0]->annual_leave_days)->toBe(1.0)
        ->and((float) $items[0]->paid_leave_days)->toBe(1.0)
        ->and((float) $items[1]->annual_leave_days)->toBe(2.0)
        ->and((float) $items[1]->paid_leave_days)->toBe(2.0);
});

test('editing and deleting leave request releases annual balance usage', function () {
    annualPolicy(2026, 12, 3);
    $admin = User::factory()->create(['role' => 6]);
    $employee = annualLeaveEmployee();
    $this->actingAs($admin)
        ->post(route('admin.leave-requests.store'), annualLeavePayload($employee))
        ->assertSessionHasNoErrors();
    $request = LeaveRequest::query()->firstOrFail();

    $this->actingAs($admin)
        ->put(route('admin.leave-requests.update', $request), annualLeavePayload($employee, [
            'type' => 'sick',
            'use_annual_leave' => false,
            'starts_on' => '2026-11-05',
            'ends_on' => '2026-11-06',
        ]))
        ->assertSessionHasNoErrors();

    expect($request->refresh()->payroll_status)->toBe('unpaid')
        ->and((float) EmployeeLeaveBalance::query()->value('used_days'))->toBe(0.0);

    $this->actingAs($admin)
        ->delete(route('admin.leave-requests.destroy', $request))
        ->assertRedirect();

    $this->assertModelMissing($request);
});

test('unused leave is carried over according to next year policy limit', function () {
    annualPolicy(2025, 10, 3);
    annualPolicy(2026, 12, 3);
    $admin = User::factory()->create(['role' => 5]);
    $employee = annualLeaveEmployee(['tanggal_bergabung' => '2024-01-01']);
    $this->actingAs($admin)
        ->post(route('admin.leave-requests.store'), annualLeavePayload($employee, [
            'starts_on' => '2025-11-03',
            'ends_on' => '2025-11-07',
        ]))
        ->assertSessionHasNoErrors();

    $this->actingAs($admin)
        ->post(route('admin.leave-requests.store'), annualLeavePayload($employee, [
            'starts_on' => '2026-11-02',
            'ends_on' => '2026-11-03',
        ]))
        ->assertSessionHasNoErrors();

    $balance2026 = EmployeeLeaveBalance::query()->where('year', 2026)->firstOrFail();

    expect((float) $balance2026->carry_over_days)->toBe(3.0)
        ->and((float) $balance2026->entitlement_days)->toBe(12.0)
        ->and($balance2026->availableDays())->toBe(13.0);
});

test('developer can manage annual policies and adjust employee balance', function () {
    $developer = User::factory()->create(['role' => 8]);
    $employee = annualLeaveEmployee();

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.annual-leave-policies.store'), [
            'year' => 2026,
            'entitlement_days' => 12,
            'carry_over_max_days' => 3,
            'notes' => 'Kebijakan awal',
        ])
        ->assertSessionHasNoErrors();
    $policy = AnnualLeavePolicy::query()->firstOrFail();

    $this->actingAs($developer)
        ->put(route('admin.developer-settings.annual-leave-policies.update', $policy), [
            'year' => 2026,
            'entitlement_days' => 14,
            'carry_over_max_days' => 4,
            'notes' => 'Diperbarui',
        ])
        ->assertSessionHasNoErrors();

    $this->actingAs($developer)
        ->post(route('admin.leave-requests.leave-balance-adjustments.store'), [
            'karyawan_id' => $employee->id,
            'year' => 2026,
            'days' => 2,
            'reason' => 'Koreksi masa kerja',
        ])
        ->assertSessionHasNoErrors();

    expect((float) $policy->refresh()->entitlement_days)->toBe(14.0)
        ->and(LeaveBalanceAdjustment::query()->count())->toBe(1)
        ->and((float) EmployeeLeaveBalance::query()->value('adjustment_days'))->toBe(2.0);
});

test('admin can adjust leave balance from the leave request page', function () {
    annualPolicy(2026, 12, 0);
    $admin = User::factory()->create(['role' => 5]);
    $employee = annualLeaveEmployee();

    $this->actingAs($admin)
        ->post(route('admin.leave-requests.leave-balance-adjustments.store'), [
            'karyawan_id' => $employee->id,
            'year' => 2026,
            'days' => 1,
            'reason' => 'Koreksi dari halaman cuti',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect((float) EmployeeLeaveBalance::query()->value('adjustment_days'))->toBe(1.0);
});

function annualPolicy(int $year, float $entitlement, float $carryOver): AnnualLeavePolicy
{
    return AnnualLeavePolicy::query()->create([
        'year' => $year,
        'entitlement_days' => $entitlement,
        'carry_over_max_days' => $carryOver,
    ]);
}

function annualLeaveEmployee(array $overrides = []): Karyawan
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
function annualLeavePayload(Karyawan $employee, array $overrides = []): array
{
    return [
        'karyawan_id' => $employee->id,
        'type' => 'leave',
        'starts_on' => '2026-11-02',
        'ends_on' => '2026-11-04',
        'reason' => 'Keperluan keluarga',
        'notes' => null,
        'use_annual_leave' => true,
        ...$overrides,
    ];
}
