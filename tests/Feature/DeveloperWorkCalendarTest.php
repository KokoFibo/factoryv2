<?php

use App\Models\AttendanceRecord;
use App\Models\CalendarOverride;
use App\Models\CalendarOverrideWorkSchedule;
use App\Models\CalendarOverrideWorkScheduleBreak;
use App\Models\Company;
use App\Models\Department;
use App\Models\Directorate;
use App\Models\Jabatan;
use App\Models\Karyawan;
use App\Models\NationalHoliday;
use App\Models\RegularWorkSchedule;
use App\Models\SpecialWorkSchedule;
use App\Models\User;
use App\Support\Attendance\AttendanceScheduleResolver;
use App\Support\Attendance\CalendarOverrideResolver;
use App\Support\Attendance\NationalHolidayResolver;
use App\Support\Attendance\SpecialWorkScheduleResolver;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;

test('admin can create update and delete national holidays', function () {
    $admin = User::factory()->create(['role' => 5]);

    $this->actingAs($admin)
        ->post(route('admin.holidays.store'), [
            'name' => 'Libur Tahun Baru',
            'starts_on' => '2027-01-01',
            'ends_on' => '2027-01-03',
            'is_active' => true,
        ])
        ->assertRedirect();

    $holiday = NationalHoliday::query()->firstOrFail();

    expect($holiday->name)->toBe('Libur Tahun Baru')
        ->and($holiday->total_days)->toBe(3);

    $this->actingAs($admin)
        ->put(route('admin.holidays.update', $holiday), [
            'name' => 'Libur Tahun Baru Diperbarui',
            'starts_on' => '2027-01-01',
            'ends_on' => '2027-01-02',
            'is_active' => true,
        ])
        ->assertRedirect();

    expect($holiday->refresh())
        ->name->toBe('Libur Tahun Baru Diperbarui')
        ->total_days->toBe(2);

    $this->actingAs($admin)
        ->delete(route('admin.holidays.destroy', $holiday))
        ->assertRedirect();

    $this->assertModelMissing($holiday);
});

test('national holidays are listed by start date ascending', function () {
    $admin = User::factory()->create(['role' => 5]);
    NationalHoliday::factory()->create([
        'name' => 'Libur Maret',
        'starts_on' => '2027-03-01',
        'ends_on' => '2027-03-01',
        'year' => 2027,
        'total_days' => 1,
    ]);
    NationalHoliday::factory()->create([
        'name' => 'Libur Januari',
        'starts_on' => '2027-01-01',
        'ends_on' => '2027-01-01',
        'year' => 2027,
        'total_days' => 1,
    ]);

    $this->withoutVite();

    $this->actingAs($admin)
        ->get(route('admin.holidays.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('HolidayIndex')
            ->has('holidays', 2)
            ->where('holidays.0.starts_on', '2027-01-01')
            ->where('holidays.1.starts_on', '2027-03-01'));
});

test('regular work schedule breaks match the final yifang workbook', function () {
    $expected = [
        'general:sunday_thursday:day' => ['11:00-12:00', '11:30-12:30', '12:00-13:00'],
        'general:sunday_thursday:night' => ['23:00-00:00', '23:30-00:30', '00:00-01:00'],
        'general:friday:day' => ['11:30-13:00'],
        'general:friday:night' => ['23:00-00:00', '23:30-00:30', '00:00-01:00'],
        'general:saturday:day' => ['11:00-12:00', '11:30-12:30', '12:00-13:00'],
        'general:saturday:night' => ['20:30-21:30', '21:00-22:00'],
        'security:sunday_thursday:day' => [],
        'security:sunday_thursday:night' => [],
        'security:friday:day' => [],
        'security:friday:night' => [],
        'security:saturday:day' => [],
        'security:saturday:night' => [],
        'qc_aging:sunday_thursday:day' => ['11:00-12:00', '12:00-13:00'],
        'qc_aging:sunday_thursday:night' => ['23:00-00:00', '00:00-01:00'],
        'qc_aging:friday:day' => ['10:00-11:30', '11:30-13:00'],
        'qc_aging:friday:night' => ['23:00-00:00', '00:00-01:00'],
        'qc_aging:saturday:day' => ['11:00-12:00', '12:00-13:00'],
        'qc_aging:saturday:night' => ['23:00-00:00', '00:00-01:00'],
    ];

    $actual = RegularWorkSchedule::query()
        ->with('breaks')
        ->where('name', 'Jadwal Reguler Yifang')
        ->get()
        ->mapWithKeys(fn (RegularWorkSchedule $schedule): array => [
            implode(':', [$schedule->schedule_profile, $schedule->day_type, $schedule->shift]) => $schedule->breaks
                ->sortBy('sequence')
                ->map(fn ($break): string => substr((string) $break->break_out, 0, 5)
                    .'-'.substr((string) $break->break_in, 0, 5))
                ->values()
                ->all(),
        ])
        ->all();
    ksort($actual);
    ksort($expected);

    expect($actual)->toBe($expected);
});

test('adding a one-day national holiday recalculates attendance into holiday fields', function () {
    $admin = User::factory()->create(['role' => 5]);
    $importer = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Production']);
    $position = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $position->id,
    ]);
    $record = AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2026-11-19',
        'status' => 'present',
        'first_in' => '08:00:00',
        'first_out' => '11:30:00',
        'second_in' => '12:30:00',
        'second_out' => '18:30:00',
        'worked_hours' => 8,
        'worked_days' => 1,
        'overtime_hours' => 1.5,
        'raw_punch_count' => 6,
        'effective_punch_count' => 4,
        'duplicate_punch_count' => 2,
        'has_duplicate_punch' => true,
        'recorded_by' => $importer->id,
    ]);

    $this->actingAs($admin)
        ->post(route('admin.holidays.store'), [
            'name' => 'Hari Libur Satu Hari',
            'starts_on' => '2026-11-19',
            'ends_on' => null,
            'is_active' => true,
        ])
        ->assertRedirect();

    $holiday = NationalHoliday::query()->firstOrFail();

    expect($holiday)
        ->ends_on->toDateString()->toBe('2026-11-19')
        ->total_days->toBe(1)
        ->and($record->refresh())
        ->is_holiday_pay->toBeTrue()
        ->worked_hours->toBe('0.0')
        ->overtime_hours->toBe('0.0')
        ->holiday_worked_hours->toBe('16.0')
        ->holiday_overtime_hours->toBe('3.0')
        ->raw_punch_count->toBe(6)
        ->effective_punch_count->toBe(4)
        ->duplicate_punch_count->toBe(2)
        ->has_duplicate_punch->toBeTrue()
        ->recorded_by->toBe($importer->id)
        ->comparison_notes->toContain('dikali 2');
});

test('schedule resolver detects a legacy holiday without an end date', function () {
    $department = Department::factory()->create(['name' => 'Production']);
    $position = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $position->id,
    ]);
    NationalHoliday::factory()->create([
        'name' => 'Libur Lama Satu Hari',
        'starts_on' => '2026-11-19',
        'ends_on' => null,
        'total_days' => 1,
    ]);

    $schedule = app(AttendanceScheduleResolver::class)->resolve(
        $employee,
        CarbonImmutable::parse('2026-11-19'),
        CarbonImmutable::parse('2026-11-19 08:00:00'),
    );

    expect($schedule)
        ->isHolidayPay->toBeTrue()
        ->holidayName->toBe('Libur Lama Satu Hari');
});

test('developer can create update and delete special work schedules', function () {
    $developer = User::factory()->create(['role' => 8]);

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.special-work-schedules.store'), [
            'name' => 'Ramadan 2027',
            'starts_on' => '2027-02-01',
            'ends_on' => '2027-03-01',
            'schedule_profile' => 'general',
            'day_type' => 'sunday_thursday',
            'shift' => 'day',
            'check_in' => '08:00',
            'check_out' => '16:00',
            'check_out_day_offset' => 0,
            'standard_work_hours' => 8,
            'expected_punch_count' => 4,
            'breaks' => [
                ['break_out' => '11:00', 'break_in' => '12:00'],
            ],
            'notes' => 'Jam kerja Ramadan.',
        ])
        ->assertRedirect();

    $schedule = SpecialWorkSchedule::query()->firstOrFail();

    expect($schedule->name)->toBe('Ramadan 2027')
        ->and($schedule->check_out)->toBe('16:00:00');

    $this->actingAs($developer)
        ->put(route('admin.developer-settings.special-work-schedules.update', $schedule), [
            'name' => 'Ramadan 2027 Revisi',
            'starts_on' => '2027-02-01',
            'ends_on' => '2027-03-01',
            'schedule_profile' => null,
            'day_type' => null,
            'shift' => null,
            'check_in' => '07:30',
            'check_out' => '15:30',
            'check_out_day_offset' => 0,
            'standard_work_hours' => 7.5,
            'expected_punch_count' => 4,
            'notes' => 'Berlaku semua profile.',
        ])
        ->assertRedirect();

    expect($schedule->refresh())
        ->name->toBe('Ramadan 2027 Revisi')
        ->schedule_profile->toBeNull()
        ->check_in->toBe('07:30:00');

    $this->actingAs($developer)
        ->delete(route('admin.developer-settings.special-work-schedules.destroy', $schedule))
        ->assertRedirect();

    $this->assertModelMissing($schedule);
});

test('developer can apply and revise a bulk schedule and existing attendance is recalculated', function () {
    $developer = User::factory()->create(['role' => 8]);
    $department = Department::factory()->create(['name' => 'Production']);
    $position = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $position->id,
    ]);
    $attendance = AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2027-02-04',
        'status' => 'present',
        'first_in' => '08:00:00',
        'first_out' => '11:30:00',
        'second_in' => '12:30:00',
        'second_out' => '16:00:00',
        'worked_hours' => 8,
        'has_missing_punch' => false,
    ]);
    $payload = [
        'name' => 'Ramadan 2027',
        'starts_on' => '2027-02-01',
        'ends_on' => '2027-03-01',
        'schedules' => [
            [
                'enabled' => true,
                'schedule_profile' => 'general',
                'shift' => 'day',
                'check_in' => '08:00',
                'check_out' => '16:00',
                'check_out_day_offset' => 0,
                'standard_work_hours' => 7,
                'expected_punch_count' => 4,
            ],
        ],
    ];

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.special-work-schedules.bulk'), $payload)
        ->assertRedirect();

    expect(SpecialWorkSchedule::query()->count())->toBe(1);
    expect($attendance->refresh())
        ->expected_check_in->toBe('08:00:00')
        ->expected_check_out->toBe('16:00:00')
        ->worked_hours->toBe('7.0');

    $payload['schedules'][0]['check_in'] = '09:00';
    $payload['schedules'][0]['check_out'] = '15:00';
    $payload['schedules'][0]['standard_work_hours'] = 6;

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.special-work-schedules.bulk'), $payload)
        ->assertRedirect();

    expect(SpecialWorkSchedule::query()->count())->toBe(1);
    expect($attendance->refresh())
        ->expected_check_in->toBe('09:00:00')
        ->expected_check_out->toBe('15:00:00')
        ->worked_hours->toBe('6.0');

    $payload['schedules'][0]['enabled'] = false;

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.special-work-schedules.bulk'), $payload)
        ->assertRedirect();

    expect(SpecialWorkSchedule::query()->count())->toBe(0);
    expect($attendance->refresh())
        ->expected_check_in->toBe('08:00:00')
        ->expected_check_out->toBe('17:00:00');
});

test('developer can create update and delete company calendar overrides', function () {
    $developer = User::factory()->create(['role' => 8]);
    $company = Company::factory()->create(['name' => 'Company Shift Kalender']);

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.calendar-overrides.store'), [
            'company_ids' => [$company->id],
            'calendar_date' => '2026-11-20',
            'name' => 'Libur nasional dijadikan hari kerja',
            'is_holiday_pay' => false,
            'schedule_day_type' => 'friday',
            'notes' => 'Khusus company ini.',
        ])
        ->assertRedirect();

    $override = CalendarOverride::query()->firstOrFail();

    expect($override)
        ->company_id->toBe($company->id)
        ->calendar_date->toDateString()->toBe('2026-11-20')
        ->is_holiday_pay->toBeFalse()
        ->schedule_day_type->toBe('friday');

    $this->actingAs($developer)
        ->put(route('admin.developer-settings.calendar-overrides.update', $override), [
            'company_id' => $company->id,
            'calendar_date' => '2026-11-21',
            'name' => 'Libur dipindahkan ke Sabtu',
            'is_holiday_pay' => true,
            'schedule_day_type' => null,
            'notes' => 'Libur x2 pada Sabtu.',
        ])
        ->assertRedirect();

    expect($override->refresh())
        ->calendar_date->toDateString()->toBe('2026-11-21')
        ->is_holiday_pay->toBeTrue()
        ->schedule_day_type->toBeNull();

    $this->actingAs($developer)
        ->delete(route('admin.developer-settings.calendar-overrides.destroy', $override))
        ->assertRedirect();

    $this->assertModelMissing($override);
});

test('developer can create or update a calendar override for multiple companies at once', function () {
    $developer = User::factory()->create(['role' => 8]);
    $companies = Company::factory()->count(3)->create();
    $existingOverride = CalendarOverride::factory()->create([
        'company_id' => $companies[0]->id,
        'calendar_date' => '2026-11-20',
        'name' => 'Nama sebelumnya',
        'is_holiday_pay' => true,
    ]);

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.calendar-overrides.store'), [
            'company_ids' => $companies->pluck('id')->all(),
            'calendar_date' => '2026-11-20',
            'name' => 'Jumat masuk untuk semua company terpilih',
            'is_holiday_pay' => false,
            'schedule_day_type' => 'friday',
            'notes' => 'Dibuat dalam satu aksi.',
        ])
        ->assertRedirect();

    $overrides = CalendarOverride::query()
        ->whereDate('calendar_date', '2026-11-20')
        ->orderBy('company_id')
        ->get();

    expect($overrides)->toHaveCount(3)
        ->and($overrides->pluck('company_id')->sort()->values()->all())
        ->toBe($companies->pluck('id')->sort()->values()->all())
        ->and($existingOverride->refresh())
        ->name->toBe('Jumat masuk untuk semua company terpilih')
        ->is_holiday_pay->toBeFalse()
        ->schedule_day_type->toBe('friday');
});

test('developer can store date-specific work schedules without changing regular schedules', function () {
    $developer = User::factory()->create(['role' => 8]);
    $company = Company::factory()->create(['name' => 'Company Jam Khusus']);
    $regularSchedule = RegularWorkSchedule::factory()->create([
        'company_id' => $company->id,
        'schedule_profile' => 'general',
        'day_type' => 'friday',
        'shift' => 'day',
        'check_in' => '08:00:00',
        'check_out' => '17:00:00',
        'standard_work_hours' => 8,
        'expected_punch_count' => 4,
    ]);
    $regularSchedule->breaks()->create([
        'sequence' => 1,
        'break_out' => '12:00:00',
        'break_in' => '13:00:00',
    ]);

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.calendar-overrides.store'), [
            'company_ids' => [$company->id],
            'calendar_date' => '2026-11-20',
            'name' => 'Jumat dengan jam khusus',
            'is_holiday_pay' => false,
            'schedule_day_type' => 'friday',
            'override_work_hours' => true,
            'work_schedule_overrides' => [[
                'company_id' => $company->id,
                'schedule_profile' => 'general',
                'scope_type' => 'company',
                'directorate_id' => null,
                'department_id' => null,
                'shift' => 'day',
                'check_in' => '09:00',
                'check_out' => '18:00',
                'check_out_day_offset' => 0,
                'standard_work_hours' => 7.5,
                'expected_punch_count' => 4,
                'overtime_starts_at' => null,
                'overtime_ends_at' => null,
                'breaks' => [[
                    'break_out' => '12:30',
                    'break_in' => '13:30',
                    'break_out_day_offset' => 0,
                    'break_in_day_offset' => 0,
                ]],
            ]],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $calendarOverride = CalendarOverride::query()->firstOrFail();
    $workSchedule = $calendarOverride->workSchedules()->with('breaks')->firstOrFail();

    expect($workSchedule)
        ->day_type->toBe('friday')
        ->schedule_profile->toBe('general')
        ->scope_type->toBe('company')
        ->shift->toBe('day')
        ->check_in->toBe('09:00:00')
        ->check_out->toBe('18:00:00')
        ->standard_work_hours->toBe('7.5')
        ->and($workSchedule->breaks)->toHaveCount(1)
        ->and(substr((string) $workSchedule->breaks->first()->break_out, 0, 5))->toBe('12:30')
        ->and(substr((string) $workSchedule->breaks->first()->break_in, 0, 5))->toBe('13:30')
        ->and($regularSchedule->refresh())
        ->check_in->toBe('08:00:00')
        ->check_out->toBe('17:00:00')
        ->standard_work_hours->toBe('8.0')
        ->and($regularSchedule->breaks()->count())->toBe(1)
        ->and(substr((string) $regularSchedule->breaks()->first()->break_out, 0, 5))->toBe('12:00');
});

test('calendar override work schedules apply only on the selected date company and shift', function () {
    $company = Company::factory()->create();
    $otherCompany = Company::factory()->create();
    $department = Department::factory()->create(['name' => 'Production']);
    $position = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'company_id' => $company->id,
        'department_id' => $department->id,
        'jabatan_id' => $position->id,
    ]);
    $otherEmployee = Karyawan::factory()->create([
        'company_id' => $otherCompany->id,
        'department_id' => $department->id,
        'jabatan_id' => $position->id,
    ]);
    $regularDay = RegularWorkSchedule::factory()->create([
        'company_id' => $company->id,
        'schedule_profile' => 'general',
        'day_type' => 'friday',
        'shift' => 'day',
        'check_in' => '08:00:00',
        'check_out' => '17:00:00',
        'standard_work_hours' => 8,
    ]);
    $regularDay->breaks()->create([
        'sequence' => 1,
        'break_out' => '12:00:00',
        'break_in' => '13:00:00',
    ]);
    RegularWorkSchedule::factory()->create([
        'company_id' => $company->id,
        'schedule_profile' => 'general',
        'day_type' => 'friday',
        'shift' => 'night',
        'check_in' => '20:00:00',
        'check_out' => '05:00:00',
        'check_out_day_offset' => 1,
        'standard_work_hours' => 8,
    ]);
    $calendarOverride = CalendarOverride::factory()->create([
        'company_id' => $company->id,
        'calendar_date' => '2026-11-20',
        'name' => 'Jam khusus satu hari',
        'is_holiday_pay' => false,
        'schedule_day_type' => 'friday',
    ]);
    $workSchedule = CalendarOverrideWorkSchedule::factory()->for(
        $calendarOverride,
        'calendarOverride',
    )->create([
        'day_type' => 'friday',
        'schedule_profile' => 'general',
        'scope_type' => 'company',
        'scope_key' => 'company',
        'shift' => 'day',
        'check_in' => '09:00:00',
        'check_out' => '18:00:00',
        'standard_work_hours' => 7.5,
    ]);
    $workSchedule->breaks()->create([
        'sequence' => 1,
        'break_out' => '12:30:00',
        'break_in' => '13:30:00',
    ]);
    $resolver = app(AttendanceScheduleResolver::class);
    $exceptionDate = CarbonImmutable::parse('2026-11-20');
    $nextWeek = CarbonImmutable::parse('2026-11-27');

    $exceptionSchedule = $resolver->resolve(
        $employee,
        $exceptionDate,
        CarbonImmutable::parse('2026-11-20 09:00:00'),
    );
    $nextWeekSchedule = $resolver->resolve(
        $employee,
        $nextWeek,
        CarbonImmutable::parse('2026-11-27 09:00:00'),
    );
    $otherCompanySchedule = $resolver->resolve(
        $otherEmployee,
        $exceptionDate,
        CarbonImmutable::parse('2026-11-20 09:00:00'),
    );

    expect($exceptionSchedule)
        ->standardWorkHours->toBe(7.5)
        ->breakRules->toBe([[
            'out' => '12:30',
            'in' => '13:30',
            'out_day_offset' => 0,
            'in_day_offset' => 0,
        ]])
        ->and($exceptionSchedule->expectedCheckIn->toDateTimeString())
        ->toBe('2026-11-20 09:00:00')
        ->and($exceptionSchedule->expectedCheckOut->toDateTimeString())
        ->toBe('2026-11-20 18:00:00')
        ->and($nextWeekSchedule->expectedCheckIn->toDateTimeString())
        ->toBe('2026-11-27 08:00:00')
        ->and($nextWeekSchedule->expectedCheckOut->toDateTimeString())
        ->toBe('2026-11-27 17:00:00')
        ->and($nextWeekSchedule->standardWorkHours)
        ->toBe(8.0)
        ->and($otherCompanySchedule->expectedCheckIn->toDateTimeString())
        ->toBe('2026-11-20 08:00:00')
        ->and($otherCompanySchedule->expectedCheckOut->toDateTimeString())
        ->toBe('2026-11-20 17:00:00')
        ->and($otherCompanySchedule->standardWorkHours)
        ->toBe(7.5);
});

test('deleting a calendar override removes its work schedule copy and restores attendance', function () {
    $developer = User::factory()->create(['role' => 8]);
    $company = Company::factory()->create();
    $department = Department::factory()->create(['name' => 'Production']);
    $position = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'company_id' => $company->id,
        'department_id' => $department->id,
        'jabatan_id' => $position->id,
    ]);
    $regularDay = RegularWorkSchedule::factory()->create([
        'company_id' => $company->id,
        'schedule_profile' => 'general',
        'day_type' => 'friday',
        'shift' => 'day',
        'check_in' => '08:00:00',
        'check_out' => '17:00:00',
        'standard_work_hours' => 8,
    ]);
    $regularDay->breaks()->create([
        'sequence' => 1,
        'break_out' => '12:00:00',
        'break_in' => '13:00:00',
    ]);
    $record = AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2026-11-20',
        'status' => 'present',
        'first_in' => '09:00:00',
        'first_out' => '12:00:00',
        'second_in' => '13:00:00',
        'second_out' => '18:00:00',
        'worked_hours' => 0,
        'overtime_hours' => 0,
        'holiday_worked_hours' => 0,
        'holiday_overtime_hours' => 0,
        'is_holiday_pay' => false,
    ]);

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.calendar-overrides.store'), [
            'company_ids' => [$company->id],
            'calendar_date' => '2026-11-20',
            'name' => 'Jumat dengan jam khusus',
            'is_holiday_pay' => false,
            'schedule_day_type' => 'friday',
            'override_work_hours' => true,
            'work_schedule_overrides' => [[
                'company_id' => $company->id,
                'schedule_profile' => 'general',
                'scope_type' => 'company',
                'shift' => 'day',
                'check_in' => '09:00',
                'check_out' => '18:00',
                'check_out_day_offset' => 0,
                'standard_work_hours' => 7.5,
                'expected_punch_count' => 4,
                'breaks' => [[
                    'break_out' => '12:30',
                    'break_in' => '13:30',
                ]],
            ]],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $calendarOverride = CalendarOverride::query()->firstOrFail();
    $copiedSchedule = $calendarOverride->workSchedules()->firstOrFail();

    expect($record->refresh())
        ->expected_check_in->toBe('09:00:00')
        ->expected_check_out->toBe('18:00:00')
        ->standard_work_hours->toBe('7.5');

    $this->actingAs($developer)
        ->delete(route('admin.developer-settings.calendar-overrides.destroy', $calendarOverride))
        ->assertRedirect();

    $this->assertModelMissing($calendarOverride);
    $this->assertModelMissing($copiedSchedule);
    expect(CalendarOverrideWorkScheduleBreak::query()->count())->toBe(0)
        ->and($record->refresh())
        ->expected_check_in->toBe('08:00:00')
        ->expected_check_out->toBe('17:00:00')
        ->standard_work_hours->toBe('8.0');
});

test('calendar work schedule preview includes profile scope and break data', function () {
    $developer = User::factory()->create(['role' => 8]);
    $company = Company::factory()->create(['name' => 'Company Preview']);
    $directorate = Directorate::factory()->create(['name' => 'Direktorat Produksi']);
    $companySchedule = RegularWorkSchedule::factory()->create([
        'company_id' => $company->id,
        'schedule_profile' => 'general',
        'day_type' => 'friday',
        'shift' => 'day',
        'check_in' => '08:00:00',
        'check_out' => '17:00:00',
        'standard_work_hours' => 8,
    ]);
    $companySchedule->breaks()->create([
        'sequence' => 1,
        'break_out' => '12:00:00',
        'break_in' => '13:00:00',
    ]);
    RegularWorkSchedule::factory()->create([
        'company_id' => $company->id,
        'directorate_id' => $directorate->id,
        'schedule_profile' => 'general',
        'day_type' => 'friday',
        'shift' => 'day',
        'check_in' => '07:00:00',
        'check_out' => '16:00:00',
        'standard_work_hours' => 7.5,
    ]);

    $response = $this->actingAs($developer)
        ->getJson(route(
            'admin.developer-settings.calendar-overrides.work-schedule-preview',
            [
                'company_ids' => [$company->id],
                'calendar_date' => '2026-11-20',
                'schedule_day_type' => 'friday',
            ],
        ))
        ->assertOk();
    $rows = collect($response->json('schedules'));
    $companyRow = $rows->first(fn (array $row): bool => $row['schedule_profile'] === 'general'
        && $row['scope_type'] === 'company'
        && $row['shift'] === 'day');
    $directorateRow = $rows->first(fn (array $row): bool => $row['schedule_profile'] === 'general'
        && $row['scope_type'] === 'directorate'
        && $row['shift'] === 'day');

    expect($companyRow)
        ->not->toBeNull()
        ->and($companyRow['company_name'])->toBe('Company Preview')
        ->and($companyRow['scope_label'])->toBe('Company Preview')
        ->and($companyRow['check_in'])->toBe('08:00')
        ->and($companyRow['check_out'])->toBe('17:00')
        ->and($companyRow['standard_work_hours'])->toBe(8)
        ->and($companyRow['breaks'][0]['break_out'])->toBe('12:00')
        ->and($companyRow['breaks'][0]['break_in'])->toBe('13:00')
        ->and($directorateRow)->not->toBeNull()
        ->and($directorateRow['scope_label'])->toBe('Direktorat Produksi')
        ->and($directorateRow['check_in'])->toBe('07:00')
        ->and($directorateRow['standard_work_hours'])->toBe(7.5);
});

test('calendar override with no company creates one global exception for all companies', function () {
    $developer = User::factory()->create(['role' => 8]);
    $companies = Company::factory()->count(2)->create();
    $department = Department::factory()->create(['name' => 'Production']);
    $position = Jabatan::factory()->create(['name' => 'General Worker']);
    $employees = $companies->map(fn (Company $company): Karyawan => Karyawan::factory()->create([
        'company_id' => $company->id,
        'department_id' => $department->id,
        'jabatan_id' => $position->id,
    ]));

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.calendar-overrides.store'), [
            'company_ids' => [],
            'calendar_date' => '2026-11-20',
            'name' => 'Tanpa company',
            'is_holiday_pay' => false,
            'schedule_day_type' => 'friday',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $calendarOverride = CalendarOverride::query()->sole();
    $resolver = app(AttendanceScheduleResolver::class);
    $date = CarbonImmutable::parse('2026-11-20');
    $firstPunch = CarbonImmutable::parse('2026-11-20 07:55:00');

    expect($calendarOverride->company_id)->toBeNull()
        ->and($employees->map(
            fn (Karyawan $employee): ?int => $resolver->resolve(
                $employee,
                $date,
                $firstPunch,
            )->calendarOverrideId,
        )->all())->toBe([$calendarOverride->id, $calendarOverride->id]);
});

test('company calendar override takes priority over a global calendar override', function () {
    $companies = Company::factory()->count(2)->create();
    $department = Department::factory()->create(['name' => 'Production']);
    $position = Jabatan::factory()->create(['name' => 'General Worker']);
    $employees = $companies->map(fn (Company $company): Karyawan => Karyawan::factory()->create([
        'company_id' => $company->id,
        'department_id' => $department->id,
        'jabatan_id' => $position->id,
    ]));
    $globalOverride = CalendarOverride::factory()->create([
        'company_id' => null,
        'calendar_date' => '2026-11-20',
        'name' => 'Global',
        'is_holiday_pay' => false,
        'schedule_day_type' => 'friday',
    ]);
    $companyOverride = CalendarOverride::factory()->create([
        'company_id' => $companies[0]->id,
        'calendar_date' => '2026-11-20',
        'name' => 'Company pertama',
        'is_holiday_pay' => true,
        'schedule_day_type' => 'friday',
    ]);
    $resolver = app(AttendanceScheduleResolver::class);
    $date = CarbonImmutable::parse('2026-11-20');
    $firstPunch = CarbonImmutable::parse('2026-11-20 07:55:00');

    $firstCompanySchedule = $resolver->resolve($employees[0], $date, $firstPunch);
    $secondCompanySchedule = $resolver->resolve($employees[1], $date, $firstPunch);

    expect($firstCompanySchedule->calendarOverrideId)->toBe($companyOverride->id)
        ->and($secondCompanySchedule->calendarOverrideId)->toBe($globalOverride->id);
});

test('global work schedule override applies and is deleted once for all companies', function () {
    $developer = User::factory()->create(['role' => 8]);
    $companies = Company::factory()->count(2)->create();
    $department = Department::factory()->create(['name' => 'Production']);
    $position = Jabatan::factory()->create(['name' => 'General Worker']);
    $employees = $companies->map(fn (Company $company): Karyawan => Karyawan::factory()->create([
        'company_id' => $company->id,
        'department_id' => $department->id,
        'jabatan_id' => $position->id,
    ]));
    $regularSchedules = collect([
        ['company_id' => $companies[0]->id, 'check_in' => '08:00:00', 'check_out' => '17:00:00', 'standard_work_hours' => 8],
        ['company_id' => $companies[1]->id, 'check_in' => '08:00:00', 'check_out' => '16:00:00', 'standard_work_hours' => 7.5],
    ])->map(fn (array $attributes): RegularWorkSchedule => RegularWorkSchedule::factory()->create([
        ...$attributes,
        'schedule_profile' => 'general',
        'day_type' => 'friday',
        'shift' => 'day',
    ]));
    $records = $employees->map(fn (Karyawan $employee): AttendanceRecord => AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2026-11-20',
        'status' => 'present',
        'first_in' => '09:00:00',
        'first_out' => '12:00:00',
        'second_in' => '13:00:00',
        'second_out' => '18:00:00',
        'worked_hours' => 0,
        'overtime_hours' => 0,
        'holiday_worked_hours' => 0,
        'holiday_overtime_hours' => 0,
        'is_holiday_pay' => false,
    ]));

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.calendar-overrides.store'), [
            'company_ids' => [],
            'calendar_date' => '2026-11-20',
            'name' => 'Jam khusus semua company',
            'is_holiday_pay' => false,
            'schedule_day_type' => 'friday',
            'override_work_hours' => true,
            'work_schedule_overrides' => [[
                'company_id' => null,
                'schedule_profile' => 'general',
                'scope_type' => 'company',
                'shift' => 'day',
                'check_in' => '09:00',
                'check_out' => '18:00',
                'check_out_day_offset' => 0,
                'standard_work_hours' => 7.5,
                'expected_punch_count' => 4,
                'breaks' => [[
                    'break_out' => '12:30',
                    'break_in' => '13:30',
                ]],
            ]],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $calendarOverride = CalendarOverride::query()->sole();
    $initialCopiedSchedule = $calendarOverride->workSchedules()->with('breaks')->sole();

    expect($calendarOverride->company_id)->toBeNull()
        ->and($initialCopiedSchedule->company_id)->toBeNull()
        ->and($initialCopiedSchedule->check_in)->toBe('09:00:00')
        ->and($initialCopiedSchedule->breaks)->toHaveCount(1)
        ->and($records[0]->refresh())
        ->expected_check_in->toBe('09:00:00')
        ->expected_check_out->toBe('18:00:00')
        ->standard_work_hours->toBe('7.5')
        ->and($records[1]->refresh())
        ->expected_check_in->toBe('09:00:00')
        ->expected_check_out->toBe('18:00:00')
        ->standard_work_hours->toBe('7.5');

    $this->actingAs($developer)
        ->put(route('admin.developer-settings.calendar-overrides.update', $calendarOverride), [
            'company_id' => null,
            'calendar_date' => '2026-11-20',
            'name' => 'Jam khusus semua company diperbarui',
            'is_holiday_pay' => false,
            'schedule_day_type' => 'friday',
            'override_work_hours' => true,
            'work_schedule_overrides' => [[
                'company_id' => null,
                'schedule_profile' => 'general',
                'scope_type' => 'company',
                'shift' => 'day',
                'check_in' => '09:30',
                'check_out' => '18:30',
                'check_out_day_offset' => 0,
                'standard_work_hours' => 7,
                'expected_punch_count' => 4,
                'breaks' => [],
            ]],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $updatedCopiedSchedule = $calendarOverride->refresh()->workSchedules()->sole();

    $this->assertModelMissing($initialCopiedSchedule);
    expect(CalendarOverride::query()->count())->toBe(1)
        ->and($updatedCopiedSchedule->company_id)->toBeNull()
        ->and($updatedCopiedSchedule->check_in)->toBe('09:30:00')
        ->and($updatedCopiedSchedule->check_out)->toBe('18:30:00')
        ->and($records[0]->refresh())
        ->expected_check_in->toBe('09:30:00')
        ->expected_check_out->toBe('18:30:00')
        ->standard_work_hours->toBe('7.0')
        ->and($records[1]->refresh())
        ->expected_check_in->toBe('09:30:00')
        ->expected_check_out->toBe('18:30:00')
        ->standard_work_hours->toBe('7.0');

    $this->actingAs($developer)
        ->delete(route('admin.developer-settings.calendar-overrides.destroy', $calendarOverride))
        ->assertRedirect();

    $this->assertModelMissing($calendarOverride);
    $this->assertModelMissing($updatedCopiedSchedule);
    expect($records[0]->refresh())
        ->expected_check_in->toBe('08:00:00')
        ->expected_check_out->toBe('17:00:00')
        ->standard_work_hours->toBe('8.0')
        ->and($records[1]->refresh())
        ->expected_check_in->toBe('08:00:00')
        ->expected_check_out->toBe('16:00:00')
        ->standard_work_hours->toBe('7.5')
        ->and($regularSchedules[0]->refresh()->standard_work_hours)->toBe('8.0')
        ->and($regularSchedules[1]->refresh()->standard_work_hours)->toBe('7.5');
});

test('global work schedule preview reports differing regular schedules by company', function () {
    $developer = User::factory()->create(['role' => 8]);
    $companies = Company::factory()->count(2)->create();
    RegularWorkSchedule::factory()->create([
        'company_id' => $companies[0]->id,
        'schedule_profile' => 'general',
        'day_type' => 'friday',
        'shift' => 'day',
        'check_in' => '08:00:00',
        'check_out' => '17:00:00',
        'standard_work_hours' => 8,
    ]);
    RegularWorkSchedule::factory()->create([
        'company_id' => $companies[1]->id,
        'schedule_profile' => 'general',
        'day_type' => 'friday',
        'shift' => 'day',
        'check_in' => '07:00:00',
        'check_out' => '16:00:00',
        'standard_work_hours' => 7.5,
    ]);

    $response = $this->actingAs($developer)
        ->getJson(route(
            'admin.developer-settings.calendar-overrides.work-schedule-preview',
            [
                'calendar_date' => '2026-11-20',
                'schedule_day_type' => 'friday',
            ],
        ))
        ->assertOk();
    $row = collect($response->json('schedules'))->first(
        fn (array $row): bool => $row['schedule_profile'] === 'general'
            && $row['scope_type'] === 'company'
            && $row['shift'] === 'day',
    );

    expect($row)
        ->not->toBeNull()
        ->and($row['company_id'])->toBeNull()
        ->and($row['company_name'])->toBe('Semua company')
        ->and($row['has_company_variations'])->toBeTrue()
        ->and($row['company_variations'])->toHaveCount(2)
        ->and(collect($row['company_variations'])->pluck('standard_work_hours')->map(
            fn (mixed $hours): float => (float) $hours,
        )->sort()->values()->all())
        ->toBe([7.5, 8.0]);
});

test('company calendar override recalculates existing holiday attendance', function () {
    $developer = User::factory()->create(['role' => 8]);
    $company = Company::factory()->create();
    $department = Department::factory()->create(['name' => 'Production']);
    $position = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'company_id' => $company->id,
        'department_id' => $department->id,
        'jabatan_id' => $position->id,
    ]);
    NationalHoliday::factory()->create([
        'name' => 'Libur Nasional',
        'starts_on' => '2026-11-19',
        'ends_on' => '2026-11-19',
    ]);
    $record = AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2026-11-19',
        'status' => 'present',
        'first_in' => '08:00:00',
        'first_out' => '11:30:00',
        'second_in' => '12:30:00',
        'second_out' => '18:30:00',
        'worked_hours' => 0,
        'overtime_hours' => 0,
        'holiday_worked_hours' => 16,
        'holiday_overtime_hours' => 3,
        'is_holiday_pay' => true,
    ]);

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.calendar-overrides.store'), [
            'company_ids' => [$company->id],
            'calendar_date' => '2026-11-19',
            'name' => 'Company masuk pada hari libur',
            'is_holiday_pay' => false,
            'schedule_day_type' => 'sunday_thursday',
        ])
        ->assertRedirect();

    expect($record->refresh())
        ->is_holiday_pay->toBeFalse()
        ->worked_hours->toBe('8.0')
        ->overtime_hours->toBe('1.5')
        ->holiday_worked_hours->toBe('0.0')
        ->holiday_overtime_hours->toBe('0.0');
});

test('attendance schedule resolver applies holiday overrides per company', function () {
    $holiday = NationalHoliday::factory()->create([
        'name' => 'Libur Nasional Jumat',
        'starts_on' => '2026-11-20',
        'ends_on' => '2026-11-20',
    ]);
    $normalCompany = Company::factory()->create(['name' => 'Company Hari Kerja']);
    $holidayCompany = Company::factory()->create(['name' => 'Company Tetap Libur']);
    $department = Department::factory()->create(['name' => 'Production']);
    $position = Jabatan::factory()->create(['name' => 'General Worker']);
    $normalEmployee = Karyawan::factory()->create([
        'company_id' => $normalCompany->id,
        'department_id' => $department->id,
        'jabatan_id' => $position->id,
    ]);
    $holidayEmployee = Karyawan::factory()->create([
        'company_id' => $holidayCompany->id,
        'department_id' => $department->id,
        'jabatan_id' => $position->id,
    ]);
    $override = CalendarOverride::factory()->create([
        'company_id' => $normalCompany->id,
        'calendar_date' => '2026-11-20',
        'name' => 'Jumat tetap masuk',
        'is_holiday_pay' => false,
        'schedule_day_type' => 'friday',
    ]);
    $resolver = app(AttendanceScheduleResolver::class);
    $attendanceDate = CarbonImmutable::parse('2026-11-20');
    $firstPunch = CarbonImmutable::parse('2026-11-20 07:55:00');

    $normalSchedule = $resolver->resolve($normalEmployee, $attendanceDate, $firstPunch);
    $holidaySchedule = $resolver->resolve($holidayEmployee, $attendanceDate, $firstPunch);

    expect($normalSchedule)
        ->isHolidayPay->toBeFalse()
        ->standardWorkHours->toBe(7.5)
        ->calendarOverrideId->toBe($override->id)
        ->and($holidaySchedule)
        ->isHolidayPay->toBeTrue()
        ->standardWorkHours->toBe(8.0)
        ->holidayName->toBe($holiday->name)
        ->calendarOverrideId->toBeNull();
});

test('calendar override resolver prefers department scope over company scope', function () {
    $company = Company::factory()->create();
    $directorate = Directorate::factory()->create();
    $department = Department::factory()->create();
    $employee = Karyawan::factory()->create([
        'company_id' => $company->id,
        'directorate_id' => $directorate->id,
        'department_id' => $department->id,
    ]);
    CalendarOverride::factory()->create([
        'company_id' => $company->id,
        'calendar_date' => '2026-11-20',
        'name' => 'Aturan company',
        'is_holiday_pay' => false,
    ]);
    $departmentOverride = CalendarOverride::factory()->create([
        'company_id' => $company->id,
        'department_id' => $department->id,
        'calendar_date' => '2026-11-20',
        'name' => 'Aturan department',
        'is_holiday_pay' => true,
    ]);

    $override = (new CalendarOverrideResolver)->findFor(
        $employee,
        CarbonImmutable::parse('2026-11-20'),
    );

    expect($override?->id)->toBe($departmentOverride->id);
});

test('attendance schedule resolver prefers the most specific special schedule', function () {
    $company = Company::factory()->create(['name' => 'Company Schedule']);
    $directorate = Directorate::factory()->create(['name' => 'Directorate Schedule']);
    $department = Department::factory()->create(['name' => 'Production']);
    $position = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'company_id' => $company->id,
        'directorate_id' => $directorate->id,
        'department_id' => $department->id,
        'jabatan_id' => $position->id,
    ]);
    SpecialWorkSchedule::factory()->create([
        'name' => 'Ramadan Semua Profile',
        'starts_on' => '2027-02-01',
        'ends_on' => '2027-03-01',
        'schedule_profile' => null,
        'day_type' => null,
        'shift' => null,
        'check_in' => '08:00:00',
        'check_out' => '16:00:00',
    ]);
    SpecialWorkSchedule::factory()->create([
        'name' => 'Ramadan Produksi',
        'starts_on' => '2027-02-01',
        'ends_on' => '2027-03-01',
        'schedule_profile' => 'general',
        'day_type' => 'sunday_thursday',
        'shift' => 'day',
        'check_in' => '09:00:00',
        'check_out' => '15:00:00',
    ]);
    SpecialWorkSchedule::factory()->create([
        'name' => 'Ramadan Department Produksi',
        'company_id' => $company->id,
        'directorate_id' => $directorate->id,
        'department_id' => $department->id,
        'starts_on' => '2027-02-01',
        'ends_on' => '2027-03-01',
        'schedule_profile' => 'general',
        'day_type' => 'sunday_thursday',
        'shift' => 'day',
        'check_in' => '10:00:00',
        'check_out' => '14:00:00',
    ]);
    $resolver = new AttendanceScheduleResolver(new SpecialWorkScheduleResolver);

    $schedule = $resolver->resolve(
        $employee,
        CarbonImmutable::parse('2027-02-04'),
        CarbonImmutable::parse('2027-02-04 08:55:00'),
    );

    expect($schedule)
        ->expectedCheckIn->format('H:i')->toBe('10:00')
        ->expectedCheckOut->format('H:i')->toBe('14:00')
        ->and($schedule->reviewNotes)->toContain('Menggunakan jadwal khusus: Ramadan Department Produksi.');
});

test('special schedule stores flexible break shifts and overtime times', function () {
    $developer = User::factory()->create(['role' => 8]);
    $department = Department::factory()->create(['name' => 'Production']);
    $position = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $position->id,
    ]);

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.special-work-schedules.store'), [
            'name' => 'Ramadan Fleksibel',
            'company_id' => null,
            'directorate_id' => null,
            'department_id' => null,
            'starts_on' => '2027-02-01',
            'ends_on' => '2027-03-01',
            'schedule_profile' => 'general',
            'day_type' => 'sunday_thursday',
            'shift' => 'day',
            'check_in' => '08:30',
            'check_out' => '16:30',
            'check_out_day_offset' => 0,
            'standard_work_hours' => 7,
            'expected_punch_count' => 4,
            'overtime_starts_at' => '17:00',
            'overtime_ends_at' => '19:00',
            'breaks' => [
                ['break_out' => '11:00', 'break_in' => '12:00'],
                ['break_out' => '11:30', 'break_in' => '12:30'],
                ['break_out' => '12:00', 'break_in' => '13:00'],
            ],
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $schedule = SpecialWorkSchedule::query()
        ->where('name', 'Ramadan Fleksibel')
        ->with('breaks')
        ->firstOrFail();
    $resolved = (new AttendanceScheduleResolver(
        new SpecialWorkScheduleResolver,
    ))->resolve(
        $employee,
        CarbonImmutable::parse('2027-02-02'),
        CarbonImmutable::parse('2027-02-02 08:25:00'),
    );

    expect($schedule->breaks)->toHaveCount(3)
        ->and($schedule->overtime_starts_at)->toBe('17:00:00')
        ->and($resolved->expectedCheckIn->format('H:i'))->toBe('08:30')
        ->and($resolved->expectedCheckOut->format('H:i'))->toBe('16:30')
        ->and($resolved->breakRules)->toHaveCount(3)
        ->and($resolved->expectedOvertimeStart?->format('H:i'))->toBe('17:00');
});

test('inactive national holiday does not affect attendance', function () {
    $admin = User::factory()->create(['role' => 5]);

    $this->actingAs($admin)
        ->post(route('admin.holidays.store'), [
            'name' => 'Libur Nonaktif',
            'starts_on' => '2027-02-05',
            'ends_on' => null,
            'is_active' => false,
        ])
        ->assertRedirect();

    expect(app(NationalHolidayResolver::class)->findFor(CarbonImmutable::parse('2027-02-05')))
        ->toBeNull();
});

test('senior admin super admin and developer can manage national holidays', function (int $role) {
    $admin = User::factory()->create(['role' => $role]);
    $this->withoutVite();

    $this->actingAs($admin)
        ->get(route('admin.holidays.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('HolidayIndex')
            ->where('canManage', true));

    $this->actingAs($admin)
        ->post(route('admin.holidays.store'), [
            'name' => 'Hari Libur Role '.$role,
            'starts_on' => '2027-02-10',
            'ends_on' => '2027-02-11',
            'is_active' => true,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $holiday = NationalHoliday::query()->firstOrFail();

    expect($holiday)
        ->name->toBe('Hari Libur Role '.$role)
        ->total_days->toBe(2);

    $this->actingAs($admin)
        ->put(route('admin.holidays.update', $holiday), [
            'name' => 'Hari Libur Role '.$role.' Diperbarui',
            'starts_on' => '2027-02-10',
            'ends_on' => '2027-02-10',
            'is_active' => false,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($holiday->refresh())
        ->name->toBe('Hari Libur Role '.$role.' Diperbarui')
        ->total_days->toBe(1)
        ->is_active->toBeFalse();

    $this->actingAs($admin)
        ->delete(route('admin.holidays.destroy', $holiday))
        ->assertRedirect();

    $this->assertModelMissing($holiday);
})->with([
    'senior admin' => [6],
    'super admin' => [7],
    'developer' => [8],
]);

test('roles below admin cannot access national holiday management', function (int $role) {
    $user = User::factory()->create(['role' => $role]);

    $this->actingAs($user)
        ->get(route('admin.holidays.index'))
        ->assertForbidden();
})->with([
    'staff' => [1],
    'supervisor' => [3],
    'manager' => [4],
]);

test('manager cannot create a national holiday', function () {
    $manager = User::factory()->create(['role' => 4]);

    $this->actingAs($manager)
        ->post(route('admin.holidays.store'), [
            'name' => 'Tidak Boleh',
            'starts_on' => '2027-01-01',
            'is_active' => true,
        ])
        ->assertForbidden();

    expect(NationalHoliday::query()->count())->toBe(0);
});
