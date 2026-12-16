<?php

use App\Enums\KaryawanStatus;
use App\Models\Karyawan;
use App\Models\PayrollAdjustment;
use App\Models\PayrollAdjustmentApplication;
use App\Models\PayrollItem;
use App\Models\PayrollPeriod;
use App\Models\PayrollVariable;
use App\Models\User;
use Database\Seeders\PayrollVariableSeeder;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->seed(PayrollVariableSeeder::class);
});

function createPayrollPeriod(User $admin, string $name, string $start, string $end): PayrollPeriod
{
    test()->actingAs($admin)
        ->post(route('admin.payroll.store'), [
            'name' => $name,
            'start_date' => $start,
            'end_date' => $end,
            'pay_date' => $end,
        ])
        ->assertRedirect();

    return PayrollPeriod::query()->where('name', $name)->firstOrFail();
}

function createAdjustment(User $admin, Karyawan $employee, array $overrides = []): PayrollAdjustment
{
    $type = $overrides['type'] ?? 'deduction';
    $name = $overrides['name'] ?? 'Seragam';
    unset($overrides['name']);
    $variable = PayrollVariable::query()->firstOrCreate([
        'type' => $type,
        'name' => $name,
    ]);

    test()->actingAs($admin)
        ->post(route('admin.payroll-adjustments.store'), [
            'karyawan_id' => $employee->id,
            'payroll_variable_id' => $variable->id,
            'type' => $type,
            'amount' => 150_000,
            'schedule_type' => 'recurring',
            'start_date' => '2026-11-01',
            'end_date' => '2027-01-31',
            'is_active' => true,
            ...$overrides,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    return PayrollAdjustment::query()->latest('id')->firstOrFail();
}

test('payroll adjustment page renders for payroll managers', function () {
    $admin = User::factory()->create(['role' => 5]);
    Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);

    $this->actingAs($admin)
        ->get(route('admin.payroll-adjustments.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('PayrollAdjustments/Index')
            ->has('adjustments')
            ->has('options.types', 2)
            ->has('options.schedules', 3)
            ->has('variables', 13));
});

test('payroll variable seeder provides default bonus and deduction names', function () {
    expect(PayrollVariable::query()->where('type', 'bonus')->orderBy('name')->pluck('name')->all())
        ->toContain('Bonus Lain', 'THR', 'Uang Makan', 'bonus')
        ->and(PayrollVariable::query()->where('type', 'deduction')->count())->toBe(9)
        ->and(PayrollVariable::query()->where('type', 'deduction')->whereIn('name', ['Iuran Air', 'Seragam'])->count())->toBe(2)
        ->and(PayrollVariable::query()->whereIn('name', ['Iuran Locker', 'Denda'])->exists())->toBeFalse();
});

test('recurring adjustment is applied once in each payroll month', function () {
    $admin = User::factory()->create(['role' => 8]);
    $employee = Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'gaji_pokok' => 5_000_000,
    ]);
    createAdjustment($admin, $employee);

    $firstNovember = createPayrollPeriod($admin, 'November 1-15', '2026-11-01', '2026-11-15');
    $secondNovember = createPayrollPeriod($admin, 'November 16-30', '2026-11-16', '2026-11-30');
    $december = createPayrollPeriod($admin, 'December 2026', '2026-12-01', '2026-12-31');

    expect($firstNovember->items()->firstOrFail()->other_deduction)->toBe(150_000)
        ->and($secondNovember->items()->firstOrFail()->other_deduction)->toBe(0)
        ->and($december->items()->firstOrFail()->other_deduction)->toBe(150_000)
        ->and(PayrollAdjustmentApplication::query()->count())->toBe(2);
});

test('one time adjustment is applied only once', function () {
    $admin = User::factory()->create(['role' => 8]);
    $employee = Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'gaji_pokok' => 4_000_000,
    ]);
    createAdjustment($admin, $employee, [
        'name' => 'ID Card Hilang',
        'schedule_type' => 'one_time',
        'start_date' => '2026-11-10',
        'end_date' => null,
        'amount' => 50_000,
    ]);

    $november = createPayrollPeriod($admin, 'November 2026', '2026-11-01', '2026-11-30');
    $december = createPayrollPeriod($admin, 'December 2026', '2026-12-01', '2026-12-31');

    expect($november->items()->firstOrFail()->other_deduction)->toBe(50_000)
        ->and($december->items()->firstOrFail()->other_deduction)->toBe(0)
        ->and(PayrollAdjustmentApplication::query()->count())->toBe(1);
});

test('regenerating a draft replaces bonus and deduction snapshots without duplication', function () {
    $admin = User::factory()->create(['role' => 8]);
    $employee = Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'gaji_pokok' => 5_000_000,
        'gaji_tetap' => 0,
        'gaji_overtime' => 0,
    ]);
    $period = createPayrollPeriod($admin, 'November 2026 regenerate', '2026-11-01', '2026-11-30');
    createAdjustment($admin, $employee, [
        'type' => 'bonus',
        'name' => 'Bonus Kinerja',
        'schedule_type' => 'one_time',
        'start_date' => '2026-11-10',
        'end_date' => '2026-11-10',
        'amount' => 100_000,
    ]);
    createAdjustment($admin, $employee, [
        'type' => 'deduction',
        'name' => 'Seragam',
        'schedule_type' => 'recurring',
        'start_date' => '2026-11-01',
        'end_date' => '2026-11-30',
        'amount' => 50_000,
    ]);

    $this->actingAs($admin)
        ->post(route('admin.payroll.regenerate', $period))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $firstId = $period->items()->firstOrFail()->id;
    $applicationCount = PayrollAdjustmentApplication::query()->count();

    $this->actingAs($admin)
        ->post(route('admin.payroll.regenerate', $period))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($period->items()->firstOrFail()->bonus)->toBe(100_000)
        ->and($period->items()->firstOrFail()->other_deduction)->toBe(50_000)
        ->and($period->items()->count())->toBe(1)
        ->and(PayrollAdjustmentApplication::query()->count())->toBe($applicationCount)
        ->and(PayrollItem::query()->whereKey($firstId)->exists())->toBeFalse();

    $netSalary = $period->items()->firstOrFail()->net_salary;

    $this->actingAs($admin)
        ->post(route('admin.payroll.process', $period))
        ->assertRedirect();

    $this->actingAs($admin)
        ->post(route('admin.payroll.regenerate', $period))
        ->assertRedirect()
        ->assertSessionHasErrors('status');

    expect($period->items()->firstOrFail()->net_salary)->toBe($netSalary);
});

test('annual THR is applied once per year and only in its payout period', function () {
    $admin = User::factory()->create(['role' => 8]);
    $employee = Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'gaji_pokok' => 5_000_000,
        'gaji_tetap' => 0,
    ]);
    $november = createPayrollPeriod($admin, 'THR November 2026', '2026-11-01', '2026-11-30');
    createAdjustment($admin, $employee, [
        'type' => 'bonus',
        'name' => 'THR',
        'schedule_type' => 'annual',
        'start_date' => '2026-11-15',
        'end_date' => '2026-11-15',
        'amount' => 2_000_000,
    ]);
    $december = createPayrollPeriod($admin, 'THR December 2026', '2026-12-01', '2026-12-31');

    $this->actingAs($admin)
        ->post(route('admin.payroll.regenerate', $november))
        ->assertRedirect()
        ->assertSessionHasNoErrors();
    $this->actingAs($admin)
        ->post(route('admin.payroll.regenerate', $november))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $application = PayrollAdjustmentApplication::query()->firstOrFail();

    expect($november->items()->firstOrFail()->thr_salary)->toBe(2_000_000)
        ->and($december->items()->firstOrFail()->thr_salary)->toBe(0)
        ->and(PayrollAdjustmentApplication::query()->count())->toBe(1)
        ->and($application->application_key)->toBe('ANNUAL-2026')
        ->and($application->period_month)->toBe('2026-11');
});

test('multiple adjustments are summed for one employee', function () {
    $admin = User::factory()->create(['role' => 8]);
    $employee = Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'gaji_pokok' => 5_000_000,
        'gaji_tetap' => 0,
        'gaji_overtime' => 0,
        'gaji_shift_malam_satpam' => 0,
        'tunjangan_jabatan' => 0,
        'tunjangan_bahasa' => 0,
        'tunjangan_skill' => 0,
        'tunjangan_lembur_sabtu' => 0,
        'tunjangan_lama_kerja' => 0,
        'tunjangan_housing' => 0,
        'gaji_bpjs' => 0,
    ]);
    createAdjustment($admin, $employee, [
        'type' => 'bonus',
        'name' => 'Bonus Kinerja',
        'schedule_type' => 'one_time',
        'start_date' => '2026-11-01',
        'end_date' => null,
        'amount' => 25_000,
    ]);
    createAdjustment($admin, $employee, [
        'name' => 'Seragam',
        'amount' => 150_000,
    ]);
    createAdjustment($admin, $employee, [
        'name' => 'Peralatan',
        'amount' => 35_000,
    ]);

    createPayrollPeriod($admin, 'November 2026', '2026-11-01', '2026-11-30');
    $item = PayrollItem::query()->firstOrFail();

    expect($item->bonus)->toBe(25_000)
        ->and($item->other_deduction)->toBe(185_000)
        ->and($item->gross_salary)->toBe(5_025_000)
        ->and($item->net_salary)->toBe(4_840_000)
        ->and(PayrollAdjustmentApplication::query()->count())->toBe(3);
});

test('iuran air adjustment is recurring without end date and reduces payroll', function () {
    $admin = User::factory()->create(['role' => 8]);
    $employee = Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'gaji_pokok' => 5_000_000,
        'gaji_tetap' => 0,
        'gaji_overtime' => 0,
        'gaji_shift_malam_satpam' => 0,
        'tunjangan_jabatan' => 0,
        'tunjangan_bahasa' => 0,
        'tunjangan_skill' => 0,
        'tunjangan_lembur_sabtu' => 0,
        'tunjangan_lama_kerja' => 0,
        'tunjangan_housing' => 0,
        'gaji_bpjs' => 0,
    ]);
    $adjustment = createAdjustment($admin, $employee, [
        'name' => 'Iuran Air',
        'amount' => 10_000,
        'schedule_type' => 'recurring',
        'start_date' => '2026-11-01',
        'end_date' => null,
    ]);

    createPayrollPeriod($admin, 'November 2026', '2026-11-01', '2026-11-30');
    createPayrollPeriod($admin, 'Januari 2030', '2030-01-01', '2030-01-31');
    $items = PayrollItem::query()
        ->where('karyawan_id', $employee->id)
        ->orderBy('payroll_period_id')
        ->get();

    expect($adjustment->schedule_type)->toBe('recurring')
        ->and($adjustment->end_date)->toBeNull()
        ->and($items)->toHaveCount(2)
        ->and($items->pluck('other_deduction')->all())->toBe([10_000, 10_000])
        ->and($items->pluck('net_salary')->all())->toBe([4_990_000, 4_990_000])
        ->and($items->pluck('water_fee')->all())->toBe([0, 0])
        ->and($items->pluck('locker_fee')->all())->toBe([0, 0])
        ->and($items->pluck('penalty')->all())->toBe([0, 0]);
});

test('repeatable fields create multiple bonus and deduction variables for one employee', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);
    $bonus = PayrollVariable::query()->where('type', 'bonus')->where('name', 'THR')->firstOrFail();
    $uniform = PayrollVariable::query()->where('type', 'deduction')->where('name', 'Seragam')->firstOrFail();
    $card = PayrollVariable::query()->where('type', 'deduction')->where('name', 'ID Card Hilang')->firstOrFail();

    $this->actingAs($admin)
        ->post(route('admin.payroll-adjustments.store'), [
            'karyawan_id' => $employee->id,
            'items' => [
                [
                    'payroll_variable_id' => $bonus->id,
                    'type' => 'bonus',
                    'amount' => 500_000,
                    'schedule_type' => 'one_time',
                    'start_date' => '2026-11-01',
                    'end_date' => null,
                    'is_active' => true,
                    'notes' => 'THR',
                ],
                [
                    'payroll_variable_id' => $uniform->id,
                    'type' => 'deduction',
                    'amount' => 150_000,
                    'schedule_type' => 'recurring',
                    'start_date' => '2026-11-01',
                    'end_date' => '2027-01-31',
                    'is_active' => true,
                    'notes' => null,
                ],
                [
                    'payroll_variable_id' => $card->id,
                    'type' => 'deduction',
                    'amount' => 50_000,
                    'schedule_type' => 'one_time',
                    'start_date' => '2026-11-01',
                    'end_date' => null,
                    'is_active' => true,
                    'notes' => null,
                ],
            ],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(PayrollAdjustment::query()->where('karyawan_id', $employee->id)->count())->toBe(3)
        ->and((int) PayrollAdjustment::query()->sum('amount'))->toBe(700_000);
});

test('changing adjustment recalculates drafts but leaves processed payroll unchanged', function () {
    $admin = User::factory()->create(['role' => 8]);
    $employee = Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'gaji_pokok' => 5_000_000,
        'gaji_tetap' => 0,
        'gaji_overtime' => 0,
        'gaji_shift_malam_satpam' => 0,
        'tunjangan_jabatan' => 0,
        'tunjangan_bahasa' => 0,
        'tunjangan_skill' => 0,
        'tunjangan_lembur_sabtu' => 0,
        'tunjangan_lama_kerja' => 0,
        'tunjangan_housing' => 0,
        'gaji_bpjs' => 0,
    ]);
    $adjustment = createAdjustment($admin, $employee);
    $period = createPayrollPeriod($admin, 'November 2026', '2026-11-01', '2026-11-30');

    $this->actingAs($admin)
        ->put(route('admin.payroll-adjustments.update', $adjustment), [
            'karyawan_id' => $employee->id,
            'payroll_variable_id' => $adjustment->payroll_variable_id,
            'type' => 'deduction',
            'amount' => 200_000,
            'schedule_type' => 'recurring',
            'start_date' => '2026-11-01',
            'end_date' => '2027-01-31',
            'is_active' => true,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($period->items()->firstOrFail()->other_deduction)->toBe(200_000);

    $this->actingAs($admin)
        ->post(route('admin.payroll.process', $period))
        ->assertRedirect();

    $this->actingAs($admin)
        ->put(route('admin.payroll-adjustments.update', $adjustment), [
            'karyawan_id' => $employee->id,
            'payroll_variable_id' => $adjustment->payroll_variable_id,
            'type' => 'deduction',
            'amount' => 300_000,
            'schedule_type' => 'recurring',
            'start_date' => '2026-11-01',
            'end_date' => '2027-01-31',
            'is_active' => true,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($period->items()->firstOrFail()->other_deduction)->toBe(200_000)
        ->and($period->items()->firstOrFail()->net_salary)->toBe(4_800_000);
});

test('adjustment can be deleted while draft and is preserved after payroll is processed', function () {
    $admin = User::factory()->create(['role' => 8]);
    $employee = Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'gaji_pokok' => 5_000_000,
    ]);
    $adjustment = createAdjustment($admin, $employee);
    $period = createPayrollPeriod($admin, 'November 2026', '2026-11-01', '2026-11-30');

    $this->actingAs($admin)
        ->delete(route('admin.payroll-adjustments.destroy', $adjustment))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($period->items()->firstOrFail()->other_deduction)->toBe(0)
        ->and(PayrollAdjustment::query()->count())->toBe(0);

    $lockedAdjustment = createAdjustment($admin, $employee, [
        'name' => 'Peralatan',
    ]);
    $secondPeriod = createPayrollPeriod($admin, 'December 2026', '2026-12-01', '2026-12-31');

    $this->actingAs($admin)
        ->post(route('admin.payroll.process', $secondPeriod))
        ->assertRedirect();

    $this->actingAs($admin)
        ->delete(route('admin.payroll-adjustments.destroy', $lockedAdjustment))
        ->assertRedirect()
        ->assertSessionHasErrors('adjustment');

    expect(PayrollAdjustment::query()->whereKey($lockedAdjustment->id)->exists())->toBeTrue();
});

test('payroll variable names can be added edited and deleted', function () {
    $admin = User::factory()->create(['role' => 6]);

    $this->actingAs($admin)
        ->post(route('admin.payroll-variables.store'), [
            'type' => 'deduction',
            'name' => 'Sepatu',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $variable = PayrollVariable::query()->where('name', 'Sepatu')->firstOrFail();

    $this->actingAs($admin)
        ->put(route('admin.payroll-variables.update', $variable), [
            'type' => 'deduction',
            'name' => 'Sepatu Kerja',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($variable->refresh()->name)->toBe('Sepatu Kerja');

    $this->actingAs($admin)
        ->delete(route('admin.payroll-variables.destroy', $variable))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(PayrollVariable::query()->whereKey($variable->id)->exists())->toBeFalse();
});

test('payroll variable used by a transaction cannot be deleted', function () {
    $admin = User::factory()->create(['role' => 6]);
    $employee = Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);
    $adjustment = createAdjustment($admin, $employee);

    $this->actingAs($admin)
        ->delete(route('admin.payroll-variables.destroy', $adjustment->payroll_variable_id))
        ->assertRedirect()
        ->assertSessionHasErrors('variable');

    expect(PayrollVariable::query()->whereKey($adjustment->payroll_variable_id)->exists())->toBeTrue();
});

test('renaming a used payroll variable updates adjustment snapshots and draft payroll', function () {
    $admin = User::factory()->create(['role' => 8]);
    $employee = Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'gaji_pokok' => 5_000_000,
    ]);
    $adjustment = createAdjustment($admin, $employee);
    $period = createPayrollPeriod($admin, 'November 2026', '2026-11-01', '2026-11-30');

    $this->actingAs($admin)
        ->put(route('admin.payroll-variables.update', $adjustment->payroll_variable_id), [
            'type' => 'deduction',
            'name' => 'Seragam Baru',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($adjustment->refresh()->name)->toBe('Seragam Baru')
        ->and($period->items()->firstOrFail()->other_deduction)->toBe(150_000)
        ->and(PayrollAdjustmentApplication::query()->firstOrFail()->name)->toBe('Seragam Baru');
});
