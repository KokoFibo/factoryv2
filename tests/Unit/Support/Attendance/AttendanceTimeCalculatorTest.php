<?php

use App\Support\Attendance\AttendanceSchedule;
use App\Support\Attendance\AttendanceTimeCalculator;
use Carbon\CarbonImmutable;

it('starts regular work at the scheduled time when the employee arrives early', function () {
    $result = (new AttendanceTimeCalculator)->calculate(
        attendanceTimeSchedule('2026-11-19'),
        [
            attendancePunch('2026-11-19 07:00:00'),
            attendancePunch('2026-11-19 11:30:00'),
            attendancePunch('2026-11-19 12:30:00'),
            attendancePunch('2026-11-19 17:29:00'),
        ],
    );

    expect($result)
        ->worked_hours->toBe(8.0)
        ->overtime_hours->toBe(0.0);
});

it('counts a general half-day up to four hours from entry to midday exit', function () {
    $result = (new AttendanceTimeCalculator)->calculate(
        attendanceTimeSchedule('2026-11-19', breakHours: 1),
        [
            attendancePunch('2026-11-19 07:38:00'),
            null,
            null,
            attendancePunch('2026-11-19 12:04:00'),
        ],
    );

    expect($result['worked_hours'])->toBe(4.0)
        ->and($result['overtime_hours'])->toBe(0.0)
        ->and($result['is_half_day'])->toBeTrue()
        ->and($result['requires_review'])->toBeTrue()
        ->and($result['notes'])->toContain('Punch keluar istirahat (first out) belum tersedia.');
});

it('counts work through first out when the employee stops at the break window', function () {
    $result = (new AttendanceTimeCalculator)->calculate(
        attendanceTimeSchedule('2026-11-19', breakHours: 1),
        [
            attendancePunch('2026-11-19 07:38:00'),
            attendancePunch('2026-11-19 12:04:00'),
            null,
            null,
        ],
    );

    expect($result['worked_hours'])->toBe(4.0)
        ->and($result['overtime_hours'])->toBe(0.0)
        ->and($result['night_shift_allowance'])->toBe(0.0)
        ->and($result['is_two_punch_break_exit'])->toBeTrue()
        ->and($result['requires_review'])->toBeTrue()
        ->and($result['notes'])->toContain(
            'Dua punch hanya membentuk segmen pagi; jam kerja dihitung dari segmen aktual, dibulatkan ke bawah ke jam penuh, dan record wajib review.',
        );
});

it('rounds two-punch break exit work down to a whole hour', function () {
    $result = (new AttendanceTimeCalculator)->calculate(
        attendanceTimeSchedule('2026-11-19', breakHours: 1),
        [
            attendancePunch('2026-11-19 07:38:00'),
            attendancePunch('2026-11-19 12:37:00'),
            null,
            null,
        ],
    );

    expect($result['worked_hours'])->toBe(4.0)
        ->and($result['is_two_punch_break_exit'])->toBeTrue()
        ->and($result['requires_review'])->toBeTrue();
});

it('requires review when qc aging has no second out', function () {
    $schedule = new AttendanceSchedule(
        profile: 'qc_aging',
        profileLabel: 'QC Aging',
        shift: 'day',
        expectedCheckIn: CarbonImmutable::parse('2026-11-19 08:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-19 17:00:00'),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakHours: 1,
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch('2026-11-19 08:00:00'),
            attendancePunch('2026-11-19 11:00:00'),
            attendancePunch('2026-11-19 12:00:00'),
        ],
    );

    expect($result['requires_review'])->toBeTrue()
        ->and($result['notes'])->toContain('Punch keluar reguler (second out) belum tersedia.');
});

it('requires all four regular punches for non-security profiles', function (string $profile) {
    $schedule = new AttendanceSchedule(
        profile: $profile,
        profileLabel: $profile === 'qc_aging' ? 'QC Aging' : 'Produksi / Umum',
        shift: 'day',
        expectedCheckIn: CarbonImmutable::parse('2026-11-19 08:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-19 17:00:00'),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch('2026-11-19 08:00:00'),
            null,
            null,
            attendancePunch('2026-11-19 17:00:00'),
        ],
    );

    expect($result['requires_review'])->toBeTrue()
        ->and($result['notes'])->toContain('Punch keluar istirahat (first out) belum tersedia.')
        ->and($result['notes'])->toContain('Punch masuk istirahat (second in) belum tersedia.');
})->with([
    'general' => ['general'],
    'qc aging' => ['qc_aging'],
]);

it('does not require break punches for security profiles', function () {
    $schedule = new AttendanceSchedule(
        profile: 'security',
        profileLabel: 'Security',
        shift: 'night',
        expectedCheckIn: CarbonImmutable::parse('2026-11-19 20:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-20 08:00:00'),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 2,
        requiresReview: false,
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch('2026-11-19 20:00:00'),
            null,
            null,
            attendancePunch('2026-11-20 08:00:00'),
        ],
    );

    expect($result['requires_review'])->toBeFalse();
});

it('uses the first checkout as the final security checkout when second out is empty', function () {
    $schedule = new AttendanceSchedule(
        profile: 'security',
        profileLabel: 'Security',
        shift: 'night',
        expectedCheckIn: CarbonImmutable::parse('2026-11-19 20:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-20 08:00:00'),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 2,
        requiresReview: false,
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch('2026-11-19 20:00:00'),
            attendancePunch('2026-11-20 08:00:00'),
            null,
            null,
        ],
    );

    expect($result['worked_hours'])->toBe(8.0)
        ->and($result['requires_review'])->toBeFalse();
});

it('uses the QC aging overtime start regardless of overtime in', function (
    string $shift,
    string $checkIn,
    string $checkOut,
    array $punches,
    float $expectedOvertimeHours,
) {
    $schedule = new AttendanceSchedule(
        profile: 'qc_aging',
        profileLabel: 'QC Aging',
        shift: $shift,
        expectedCheckIn: CarbonImmutable::parse($checkIn),
        expectedCheckOut: CarbonImmutable::parse($checkOut),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        array_map(attendancePunch(...), $punches),
    );

    expect($result['overtime_hours'])->toBe($expectedOvertimeHours);
})->with([
    'day with overtime pair uses rounded overtime in' => [
        'day',
        '2026-11-19 08:00:00',
        '2026-11-19 17:00:00',
        [
            '2026-11-19 08:00:00',
            '2026-11-19 11:00:00',
            '2026-11-19 12:00:00',
            '2026-11-19 17:00:00',
            '2026-11-19 17:15:00',
            '2026-11-19 19:30:00',
        ],
        2.0,
    ],
    'day without overtime pair starts at 17' => [
        'day',
        '2026-11-19 08:00:00',
        '2026-11-19 17:00:00',
        [
            '2026-11-19 08:00:00',
            '2026-11-19 11:00:00',
            '2026-11-19 12:00:00',
            '2026-11-19 18:30:00',
        ],
        1.5,
    ],
    'night with overtime pair uses rounded overtime in' => [
        'night',
        '2026-11-19 20:00:00',
        '2026-11-20 05:00:00',
        [
            '2026-11-19 20:00:00',
            '2026-11-19 23:00:00',
            '2026-11-20 00:00:00',
            '2026-11-20 05:00:00',
            '2026-11-20 06:00:00',
            '2026-11-20 07:30:00',
        ],
        1.5,
    ],
    'night without overtime pair starts at 05' => [
        'night',
        '2026-11-19 20:00:00',
        '2026-11-20 05:00:00',
        [
            '2026-11-19 20:00:00',
            '2026-11-19 23:00:00',
            '2026-11-20 00:00:00',
            '2026-11-20 06:30:00',
        ],
        1.5,
    ],
    'night group two separates checkout overtime from the overtime pair' => [
        'night',
        '2026-11-19 20:00:00',
        '2026-11-20 05:00:00',
        [
            '2026-11-19 20:00:00',
            '2026-11-19 23:00:00',
            '2026-11-20 00:00:00',
            '2026-11-20 07:02:00',
            '2026-11-20 07:56:00',
            '2026-11-20 10:05:00',
        ],
        4.0,
    ],
]);

it('rounds the QC aging night overtime start from 05:56 to 06:00', function () {
    $schedule = new AttendanceSchedule(
        profile: 'qc_aging',
        profileLabel: 'QC Aging',
        shift: 'night',
        expectedCheckIn: CarbonImmutable::parse('2026-11-19 20:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-20 05:00:00'),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch('2026-11-19 20:00:00'),
            attendancePunch('2026-11-19 23:00:00'),
            attendancePunch('2026-11-20 00:00:00'),
            attendancePunch('2026-11-20 05:00:00'),
            attendancePunch('2026-11-20 05:56:00'),
            attendancePunch('2026-11-20 08:21:00'),
        ],
    );

    expect($result['overtime_hours'])->toBe(2.0)
        ->and($result['night_shift_allowance'])->toBe(1.0);
});

it('applies the QC aging night second out band rules', function (
    string $secondOut,
    float $expectedOvertimeHours,
) {
    $schedule = new AttendanceSchedule(
        profile: 'qc_aging',
        profileLabel: 'QC Aging',
        shift: 'night',
        expectedCheckIn: CarbonImmutable::parse('2026-11-19 20:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-20 05:00:00'),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakHours: 1,
        earlyCheckoutCutoff: CarbonImmutable::parse('2026-11-19 23:00:00'),
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch('2026-11-19 20:00:00'),
            attendancePunch('2026-11-19 23:00:00'),
            attendancePunch('2026-11-20 00:00:00'),
            attendancePunch("2026-11-20 {$secondOut}"),
            attendancePunch('2026-11-20 05:56:00'),
            attendancePunch('2026-11-20 08:21:00'),
        ],
    );

    expect($result['worked_hours'])->toBe(8.0)
        ->and($result['overtime_hours'])->toBe($expectedOvertimeHours);
})->with([
    '04:29 remains group one and moves one overtime hour' => ['04:29:00', 1.0],
    '04:30 remains group one and moves one overtime hour' => ['04:30:00', 1.0],
    '05:00 uses normal group two' => ['05:00:00', 2.0],
]);

it('applies the QC aging second out band rules', function (
    string $secondOut,
    ?string $overtimeIn,
    ?string $overtimeOut,
    float $expectedWorkedHours,
    float $expectedOvertimeHours,
) {
    $schedule = new AttendanceSchedule(
        profile: 'qc_aging',
        profileLabel: 'QC Aging',
        shift: 'day',
        expectedCheckIn: CarbonImmutable::parse('2026-11-19 08:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-19 17:00:00'),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakHours: 1,
        earlyCheckoutCutoff: CarbonImmutable::parse('2026-11-19 16:00:00'),
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch('2026-11-19 08:00:00'),
            attendancePunch('2026-11-19 11:00:00'),
            attendancePunch('2026-11-19 12:00:00'),
            attendancePunch("2026-11-19 {$secondOut}"),
            $overtimeIn === null ? null : attendancePunch("2026-11-19 {$overtimeIn}"),
            $overtimeOut === null ? null : attendancePunch("2026-11-19 {$overtimeOut}"),
        ],
    );

    expect($result['worked_hours'])->toBe($expectedWorkedHours)
        ->and($result['overtime_hours'])->toBe($expectedOvertimeHours);
})->with([
    'before 16 without overtime adds one early checkout hour' => ['15:30:00', null, null, 6.0, 0.0],
    '15:59 with overtime adds one early checkout hour and still receives subsidy' => ['15:59:00', '16:59:00', '20:38:00', 7.0, 2.5],
    '16:00 with overtime uses group one rules and subsidy' => ['16:01:00', '16:56:00', '20:21:00', 8.0, 2.0],
    '16:29 with overtime uses group one rules and subsidy' => ['16:29:00', '16:59:00', '20:00:00', 8.0, 2.0],
    '16:30 with overtime uses group one rules and subsidy' => ['16:30:00', '16:59:00', '20:00:00', 8.0, 2.0],
    '16:30 without overtime uses maximum minus one hour' => ['16:30:00', null, null, 7.0, 0.0],
    '16:59 without overtime uses maximum minus one hour' => ['16:59:00', null, null, 7.0, 0.0],
    '17:00 uses normal group two' => ['17:00:00', null, null, 8.0, 0.0],
]);

it('calculates QC aging Friday day from actual schedule segments excluding the matched break', function () {
    $schedule = new AttendanceSchedule(
        profile: 'qc_aging',
        profileLabel: 'QC Aging',
        shift: 'day',
        expectedCheckIn: CarbonImmutable::parse('2026-11-20 08:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-20 17:00:00'),
        standardWorkHours: 7.5,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakHours: 1.5,
        breakRules: [
            ['out' => '10:00', 'in' => '11:30'],
            ['out' => '11:30', 'in' => '13:00'],
        ],
        earlyCheckoutCutoff: CarbonImmutable::parse('2026-11-20 16:00:00'),
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch('2026-11-20 07:42:00'),
            attendancePunch('2026-11-20 10:01:00'),
            attendancePunch('2026-11-20 11:25:00'),
            attendancePunch('2026-11-20 16:02:00'),
            attendancePunch('2026-11-20 16:53:00'),
            attendancePunch('2026-11-20 20:17:00'),
        ],
    );

    expect($result['worked_hours'])->toBe(7.5)
        ->and($result['overtime_hours'])->toBe(2.0);
});

it('uses only one scheduled hour of QC aging Friday night break', function () {
    $schedule = new AttendanceSchedule(
        profile: 'qc_aging',
        profileLabel: 'QC Aging',
        shift: 'night',
        expectedCheckIn: CarbonImmutable::parse('2026-11-20 20:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-21 05:00:00'),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakHours: 1,
        breakRules: [
            ['out' => '23:00', 'in' => '00:00'],
            ['out' => '00:00', 'in' => '01:00'],
        ],
        earlyCheckoutCutoff: CarbonImmutable::parse('2026-11-20 23:00:00'),
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch('2026-11-20 20:00:00'),
            attendancePunch('2026-11-20 23:00:00'),
            attendancePunch('2026-11-21 00:00:00'),
            attendancePunch('2026-11-21 05:00:00'),
        ],
    );

    expect($result['worked_hours'])->toBe(8.0)
        ->and($result['overtime_hours'])->toBe(0.0);
});

it('deducts QC aging late break returns by the matched schedule across day types and shifts', function (
    string $shift,
    string $checkIn,
    string $checkOut,
    float $standardHours,
    array $breakRules,
    string $firstOut,
    string $secondIn,
    string $secondOut,
    string $creditedReturn,
    float $expectedWorkedHours,
) {
    $schedule = new AttendanceSchedule(
        profile: 'qc_aging',
        profileLabel: 'QC Aging',
        shift: $shift,
        expectedCheckIn: CarbonImmutable::parse($checkIn),
        expectedCheckOut: CarbonImmutable::parse($checkOut),
        standardWorkHours: $standardHours,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakHours: 1,
        breakRules: $breakRules,
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch($checkIn),
            attendancePunch($firstOut),
            attendancePunch($secondIn),
            attendancePunch($secondOut),
        ],
    );

    expect($result['worked_hours'])->toBe($expectedWorkedHours)
        ->and($result['notes'])->toContain(
            "QC Aging: second in melewati toleransi; jam mulai diakui {$creditedReturn}, jam kerja reguler dipotong "
            .($standardHours - $expectedWorkedHours).' jam.',
        );
})->with([
    'weekday day' => [
        'day',
        '2026-11-19 08:00:00',
        '2026-11-19 17:00:00',
        8.0,
        [
            ['out' => '11:00', 'in' => '12:00'],
            ['out' => '12:00', 'in' => '13:00'],
        ],
        '2026-11-19 11:00:00',
        '2026-11-19 12:04:00',
        '2026-11-19 17:00:00',
        '13:00',
        7.0,
    ],
    'weekday night' => [
        'night',
        '2026-11-19 20:00:00',
        '2026-11-20 05:00:00',
        8.0,
        [
            ['out' => '23:00', 'in' => '00:00'],
            ['out' => '00:00', 'in' => '01:00'],
        ],
        '2026-11-19 23:00:00',
        '2026-11-20 00:04:00',
        '2026-11-20 05:00:00',
        '01:00',
        7.0,
    ],
    'friday day' => [
        'day',
        '2026-11-20 08:00:00',
        '2026-11-20 17:00:00',
        7.5,
        [
            ['out' => '10:00', 'in' => '11:30'],
            ['out' => '11:30', 'in' => '13:00'],
        ],
        '2026-11-20 10:00:00',
        '2026-11-20 11:34:00',
        '2026-11-20 17:00:00',
        '12:30',
        6.5,
    ],
    'saturday day' => [
        'day',
        '2026-11-21 08:00:00',
        '2026-11-21 15:00:00',
        6.0,
        [
            ['out' => '11:00', 'in' => '12:00'],
            ['out' => '12:00', 'in' => '13:00'],
        ],
        '2026-11-21 11:00:00',
        '2026-11-21 12:04:00',
        '2026-11-21 15:00:00',
        '13:00',
        5.0,
    ],
    'saturday night' => [
        'night',
        '2026-11-21 20:00:00',
        '2026-11-22 03:00:00',
        6.0,
        [
            ['out' => '23:00', 'in' => '00:00'],
            ['out' => '00:00', 'in' => '01:00'],
        ],
        '2026-11-21 23:00:00',
        '2026-11-22 00:04:00',
        '2026-11-22 03:00:00',
        '01:00',
        5.0,
    ],
]);

it('does not deduct QC aging break lateness within the configured tolerance', function () {
    $schedule = new AttendanceSchedule(
        profile: 'qc_aging',
        profileLabel: 'QC Aging',
        shift: 'day',
        expectedCheckIn: CarbonImmutable::parse('2026-11-19 08:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-19 17:00:00'),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakHours: 1,
        breakRules: [
            ['out' => '11:00', 'in' => '12:00'],
            ['out' => '12:00', 'in' => '13:00'],
        ],
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch('2026-11-19 08:00:00'),
            attendancePunch('2026-11-19 11:00:00'),
            attendancePunch('2026-11-19 12:03:00'),
            attendancePunch('2026-11-19 17:00:00'),
        ],
    );

    expect($result['worked_hours'])->toBe(8.0)
        ->and($result['notes'])->not->toContain('QC Aging: second in melewati toleransi');
});

it('deducts QC aging first in lateness by rounded hour across day types and shifts', function (
    string $shift,
    string $checkIn,
    string $checkOut,
    string $firstIn,
    string $firstOut,
    string $secondIn,
    string $secondOut,
    string $creditedStart,
    float $standardHours,
    float $expectedWorkedHours,
) {
    $schedule = new AttendanceSchedule(
        profile: 'qc_aging',
        profileLabel: 'QC Aging',
        shift: $shift,
        expectedCheckIn: CarbonImmutable::parse($checkIn),
        expectedCheckOut: CarbonImmutable::parse($checkOut),
        standardWorkHours: $standardHours,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakHours: 1,
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch($firstIn),
            attendancePunch($firstOut),
            attendancePunch($secondIn),
            attendancePunch($secondOut),
        ],
    );

    expect($result['worked_hours'])->toBe($expectedWorkedHours)
        ->and($result['notes'])->toContain(
            "QC Aging: first in melewati toleransi; jam mulai diakui {$creditedStart}, jam kerja reguler dipotong 1 jam.",
        );
})->with([
    'weekday day' => [
        'day',
        '2026-11-19 08:00:00',
        '2026-11-19 17:00:00',
        '2026-11-19 08:44:00',
        '2026-11-19 11:00:00',
        '2026-11-19 12:00:00',
        '2026-11-19 17:00:00',
        '09:00',
        8.0,
        7.0,
    ],
    'weekday night' => [
        'night',
        '2026-11-19 20:00:00',
        '2026-11-20 05:00:00',
        '2026-11-19 20:44:00',
        '2026-11-19 23:00:00',
        '2026-11-20 00:00:00',
        '2026-11-20 05:00:00',
        '21:00',
        8.0,
        7.0,
    ],
    'friday day' => [
        'day',
        '2026-11-20 08:00:00',
        '2026-11-20 17:00:00',
        '2026-11-20 08:44:00',
        '2026-11-20 10:00:00',
        '2026-11-20 11:30:00',
        '2026-11-20 17:00:00',
        '09:00',
        7.5,
        6.5,
    ],
    'saturday day' => [
        'day',
        '2026-11-21 08:00:00',
        '2026-11-21 15:00:00',
        '2026-11-21 08:44:00',
        '2026-11-21 11:00:00',
        '2026-11-21 12:00:00',
        '2026-11-21 15:00:00',
        '09:00',
        6.0,
        5.0,
    ],
    'saturday night' => [
        'night',
        '2026-11-21 20:00:00',
        '2026-11-22 03:00:00',
        '2026-11-21 20:44:00',
        '2026-11-21 23:00:00',
        '2026-11-22 00:00:00',
        '2026-11-22 03:00:00',
        '21:00',
        6.0,
        5.0,
    ],
]);

it('does not deduct QC aging first in lateness within the configured tolerance', function () {
    $schedule = new AttendanceSchedule(
        profile: 'qc_aging',
        profileLabel: 'QC Aging',
        shift: 'day',
        expectedCheckIn: CarbonImmutable::parse('2026-11-19 08:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-19 17:00:00'),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakHours: 1,
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch('2026-11-19 08:03:00'),
            attendancePunch('2026-11-19 11:00:00'),
            attendancePunch('2026-11-19 12:00:00'),
            attendancePunch('2026-11-19 17:00:00'),
        ],
    );

    expect($result['worked_hours'])->toBe(8.0)
        ->and($result['notes'])->not->toContain('QC Aging: first in melewati toleransi');
});

it('caps the QC aging group one overtime subsidy at the shift maximum', function () {
    $schedule = new AttendanceSchedule(
        profile: 'qc_aging',
        profileLabel: 'QC Aging',
        shift: 'day',
        expectedCheckIn: CarbonImmutable::parse('2026-11-19 08:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-19 17:00:00'),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakHours: 1,
        earlyCheckoutCutoff: CarbonImmutable::parse('2026-11-19 16:00:00'),
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch('2026-11-19 07:00:00'),
            attendancePunch('2026-11-19 11:00:00'),
            attendancePunch('2026-11-19 12:00:00'),
            attendancePunch('2026-11-19 16:01:00'),
            attendancePunch('2026-11-19 16:59:00'),
            attendancePunch('2026-11-19 20:38:00'),
        ],
    );

    expect($result['worked_hours'])->toBe(8.0)
        ->and($result['overtime_hours'])->toBe(2.5);
});

it('uses QC aging saturday overtime starts and six regular hours', function (
    string $shift,
    string $checkIn,
    string $checkOut,
    string $secondOut,
    string $overtimeIn,
    string $overtimeOut,
    float $expectedWorkedHours,
    float $expectedOvertimeHours,
) {
    $schedule = new AttendanceSchedule(
        profile: 'qc_aging',
        profileLabel: 'QC Aging',
        shift: $shift,
        expectedCheckIn: CarbonImmutable::parse($checkIn),
        expectedCheckOut: CarbonImmutable::parse($checkOut),
        standardWorkHours: 6,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakHours: 1,
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch($checkIn),
            attendancePunch('2026-11-21 11:00:00'),
            attendancePunch('2026-11-21 12:00:00'),
            attendancePunch($secondOut),
            attendancePunch($overtimeIn),
            attendancePunch($overtimeOut),
        ],
    );

    expect($result['worked_hours'])->toBe($expectedWorkedHours)
        ->and($result['overtime_hours'])->toBe($expectedOvertimeHours);
})->with([
    'saturday day counts a checkout after 15 separately from the overtime pair' => [
        'day',
        '2026-11-21 08:00:00',
        '2026-11-21 15:00:00',
        '2026-11-21 17:02:00',
        '2026-11-21 17:56:00',
        '2026-11-21 20:05:00',
        6.0,
        4.0,
    ],
    'saturday night counts a checkout after 03 separately from the overtime pair' => [
        'night',
        '2026-11-21 20:00:00',
        '2026-11-22 03:00:00',
        '2026-11-22 05:02:00',
        '2026-11-22 05:56:00',
        '2026-11-22 08:05:00',
        6.0,
        4.0,
    ],
]);

it('excludes the gap between QC aging second out and overtime pair', function () {
    $schedule = new AttendanceSchedule(
        profile: 'qc_aging',
        profileLabel: 'QC Aging',
        shift: 'day',
        expectedCheckIn: CarbonImmutable::parse('2026-11-21 08:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-21 15:00:00'),
        standardWorkHours: 6,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakHours: 1,
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch('2026-11-21 07:20:00'),
            attendancePunch('2026-11-21 12:03:00'),
            attendancePunch('2026-11-21 12:55:00'),
            attendancePunch('2026-11-21 17:02:00'),
            attendancePunch('2026-11-21 17:56:00'),
            attendancePunch('2026-11-21 20:05:00'),
        ],
    );

    expect($result['worked_hours'])->toBe(6.0)
        ->and($result['overtime_hours'])->toBe(4.0);
});

it('does not double count overlapping QC aging second out and overtime pair', function () {
    $schedule = new AttendanceSchedule(
        profile: 'qc_aging',
        profileLabel: 'QC Aging',
        shift: 'day',
        expectedCheckIn: CarbonImmutable::parse('2026-11-21 08:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-21 15:00:00'),
        standardWorkHours: 6,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakHours: 1,
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch('2026-11-21 08:00:00'),
            attendancePunch('2026-11-21 11:00:00'),
            attendancePunch('2026-11-21 12:00:00'),
            attendancePunch('2026-11-21 18:00:00'),
            attendancePunch('2026-11-21 17:00:00'),
            attendancePunch('2026-11-21 20:00:00'),
        ],
    );

    expect($result['worked_hours'])->toBe(6.0)
        ->and($result['overtime_hours'])->toBe(5.0);
});

it('withholds the night allowance when QC aging or security meet the early checkout rule', function (
    string $profile,
    string $checkIn,
    string $checkOut,
    string $actualCheckOut,
    string $expectedNote,
) {
    $schedule = new AttendanceSchedule(
        profile: $profile,
        profileLabel: $profile === 'qc_aging' ? 'QC Aging' : 'Security',
        shift: 'night',
        expectedCheckIn: CarbonImmutable::parse($checkIn),
        expectedCheckOut: CarbonImmutable::parse($checkOut),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: $profile === 'security' ? 2 : 4,
        requiresReview: false,
    );
    $punches = $profile === 'security'
        ? [
            attendancePunch($checkIn),
            null,
            null,
            attendancePunch($actualCheckOut),
        ]
        : [
            attendancePunch($checkIn),
            attendancePunch('2026-11-19 23:00:00'),
            attendancePunch('2026-11-20 00:00:00'),
            attendancePunch($actualCheckOut),
        ];
    $result = (new AttendanceTimeCalculator)->calculate($schedule, $punches);

    expect($result['night_shift_allowance'])->toBe(0.0)
        ->and($result['notes'])->toContain($expectedNote);
})->with([
    'qc aging' => ['qc_aging', '2026-11-19 20:00:00', '2026-11-20 05:00:00', '2026-11-20 03:59:00', 'Allowance shift malam tidak diberikan karena second out lebih cepat dari jadwal pulang.'],
    'security' => ['security', '2026-11-19 20:00:00', '2026-11-20 08:00:00', '2026-11-20 03:00:00', 'Allowance shift malam tidak diberikan karena jam kerja aktual kurang dari maksimum Security.'],
]);

it('withholds non-security night allowance when first out is before the first break', function () {
    $schedule = new AttendanceSchedule(
        profile: 'general',
        profileLabel: 'Produksi / Umum',
        shift: 'night',
        expectedCheckIn: CarbonImmutable::parse('2026-11-19 20:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-20 05:00:00'),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakHours: 1,
        breakRules: [
            ['out' => '23:00', 'in' => '00:00'],
            ['out' => '23:30', 'in' => '00:30'],
            ['out' => '00:00', 'in' => '01:00'],
        ],
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch('2026-11-19 20:00:00'),
            attendancePunch('2026-11-19 22:59:00'),
            attendancePunch('2026-11-20 00:00:00'),
            attendancePunch('2026-11-20 05:00:00'),
        ],
    );

    expect($result['night_shift_allowance'])->toBe(0.0)
        ->and($result['worked_hours'])->toBe(7.0)
        ->and($result['notes'])->toContain(
            'Allowance shift malam tidak diberikan karena first out lebih cepat dari jadwal istirahat.',
        );
});

it('withholds non-security night allowance when second out is before the scheduled checkout', function () {
    $schedule = new AttendanceSchedule(
        profile: 'general',
        profileLabel: 'Produksi / Umum',
        shift: 'night',
        expectedCheckIn: CarbonImmutable::parse('2026-11-19 20:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-20 05:00:00'),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakHours: 1,
        breakRules: [
            ['out' => '23:00', 'in' => '00:00'],
            ['out' => '23:30', 'in' => '00:30'],
            ['out' => '00:00', 'in' => '01:00'],
        ],
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch('2026-11-19 20:00:00'),
            attendancePunch('2026-11-19 23:00:00'),
            attendancePunch('2026-11-20 00:00:00'),
            attendancePunch('2026-11-20 04:59:00'),
        ],
    );

    expect($result['night_shift_allowance'])->toBe(0.0)
        ->and($result['notes'])->toContain(
            'Allowance shift malam tidak diberikan karena second out lebih cepat dari jadwal pulang.',
        );
});

it('withholds security night allowance for late arrival even when actual duration reaches the maximum', function () {
    $schedule = new AttendanceSchedule(
        profile: 'security',
        profileLabel: 'Security',
        shift: 'night',
        expectedCheckIn: CarbonImmutable::parse('2026-11-19 20:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-20 08:00:00'),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 2,
        requiresReview: false,
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch('2026-11-19 20:10:00'),
            null,
            null,
            attendancePunch('2026-11-20 06:10:00'),
        ],
    );

    expect($result['night_shift_allowance'])->toBe(0.0)
        ->and($result['notes'])->toContain(
            'Allowance shift malam tidak diberikan karena ada keterlambatan.',
        );
});

it('requires security actual duration to meet the configured maximum for the night allowance', function (
    string $checkOut,
    float $expectedAllowance,
) {
    $schedule = new AttendanceSchedule(
        profile: 'security',
        profileLabel: 'Security',
        shift: 'night',
        expectedCheckIn: CarbonImmutable::parse('2026-11-19 20:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-20 06:00:00'),
        standardWorkHours: 7.5,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 2,
        requiresReview: false,
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch('2026-11-19 20:00:00'),
            null,
            null,
            attendancePunch("2026-11-20 {$checkOut}"),
        ],
    );

    expect($result['night_shift_allowance'])->toBe($expectedAllowance);
})->with([
    'short of seven and a half maximum' => ['03:29:00', 0.0],
    'at seven and a half maximum' => ['03:30:00', 1.0],
]);

it('deducts the rounded early first out duration for QC aging', function (
    string $firstOut,
    float $expectedWorkedHours,
    int $expectedPenaltyHours,
) {
    $schedule = new AttendanceSchedule(
        profile: 'qc_aging',
        profileLabel: 'QC Aging',
        shift: 'day',
        expectedCheckIn: CarbonImmutable::parse('2026-11-19 08:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-19 17:00:00'),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakHours: 1,
        breakRules: [
            ['out' => '11:00', 'in' => '12:00'],
            ['out' => '12:00', 'in' => '13:00'],
        ],
        earlyCheckoutCutoff: CarbonImmutable::parse('2026-11-19 16:00:00'),
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch('2026-11-19 07:35:00'),
            attendancePunch($firstOut),
            attendancePunch('2026-11-19 11:45:00'),
            attendancePunch('2026-11-19 17:00:00'),
        ],
    );

    expect($result['worked_hours'])->toBe($expectedWorkedHours)
        ->and($result['notes'])->toContain(
            "First out lebih cepat dari jadwal istirahat: jam kerja reguler dipotong {$expectedPenaltyHours} jam.",
        );
})->with([
    'one minute early' => ['2026-11-19 10:59:00', 7.0, 1],
    'more than one hour early' => ['2026-11-19 09:53:00', 6.0, 2],
]);

it('deducts the rounded second out duration for QC aging on Saturday', function () {
    $schedule = new AttendanceSchedule(
        profile: 'qc_aging',
        profileLabel: 'QC Aging',
        shift: 'day',
        expectedCheckIn: CarbonImmutable::parse('2026-11-21 08:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-21 15:00:00'),
        standardWorkHours: 6,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakHours: 1,
        breakRules: [
            ['out' => '11:00', 'in' => '12:00'],
            ['out' => '12:00', 'in' => '13:00'],
        ],
        earlyCheckoutCutoff: CarbonImmutable::parse('2026-11-21 16:00:00'),
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch('2026-11-21 08:00:00'),
            attendancePunch('2026-11-21 11:00:00'),
            attendancePunch('2026-11-21 12:00:00'),
            attendancePunch('2026-11-21 13:30:00'),
        ],
    );

    expect($result['worked_hours'])->toBe(4.0)
        ->and($result['notes'])->toContain(
            'Keluar lebih awal: jam kerja reguler dipotong 2 jam.',
        );
});

it('counts overtime from the first complete half hour after the regular shift', function (string $checkOut, float $overtime) {
    $result = (new AttendanceTimeCalculator)->calculate(
        attendanceTimeSchedule('2026-11-19'),
        [
            attendancePunch('2026-11-19 08:00:00'),
            attendancePunch('2026-11-19 11:30:00'),
            attendancePunch('2026-11-19 12:30:00'),
            attendancePunch($checkOut),
        ],
    );

    expect($result['overtime_hours'])->toBe($overtime)
        ->and($result['worked_hours'])->toBe(8.0);
})->with([
    '29 minutes past' => ['2026-11-19 17:29:00', 0.0],
    '30 minutes past' => ['2026-11-19 17:30:00', 0.5],
    '1 hour 29 minutes past' => ['2026-11-19 18:29:00', 1.0],
    '1 hour 30 minutes past' => ['2026-11-19 18:30:00', 1.5],
]);

it('uses overtime slots when the second checkout is followed by a break and overtime', function () {
    $result = (new AttendanceTimeCalculator)->calculate(
        attendanceTimeSchedule('2026-11-19'),
        [
            attendancePunch('2026-11-19 08:00:00'),
            attendancePunch('2026-11-19 11:30:00'),
            attendancePunch('2026-11-19 12:30:00'),
            attendancePunch('2026-11-19 17:00:00'),
            attendancePunch('2026-11-19 17:30:00'),
            attendancePunch('2026-11-19 18:30:00'),
        ],
    );

    expect($result)
        ->worked_hours->toBe(8.0)
        ->overtime_hours->toBe(1.0);
});

it('rounds overtime start with grace and overtime end down to half hours', function (
    string $overtimeIn,
    string $overtimeOut,
    float $expectedOvertimeHours,
) {
    $result = (new AttendanceTimeCalculator)->calculate(
        attendanceTimeSchedule('2026-11-19'),
        [
            attendancePunch('2026-11-19 08:00:00'),
            attendancePunch('2026-11-19 11:30:00'),
            attendancePunch('2026-11-19 12:30:00'),
            attendancePunch('2026-11-19 17:00:00'),
            attendancePunch("2026-11-19 {$overtimeIn}"),
            attendancePunch("2026-11-19 {$overtimeOut}"),
        ],
    );

    expect($result['overtime_hours'])->toBe($expectedOvertimeHours);
})->with([
    'three minutes after the slot uses the slot start' => ['18:03:00', '19:59:00', 1.5],
    'four minutes after the slot rounds up' => ['18:04:00', '19:59:00', 1.0],
    'ending before the next half hour rounds down to one hour' => ['18:00:00', '19:29:00', 1.0],
    'ending three minutes after the half hour rounds down' => ['18:00:00', '19:03:00', 1.0],
]);

it('doubles regular and overtime hours on holiday pay dates', function () {
    $result = (new AttendanceTimeCalculator)->calculate(
        attendanceTimeSchedule('2026-11-19', holidayPay: true),
        [
            attendancePunch('2026-11-19 08:00:00'),
            attendancePunch('2026-11-19 11:30:00'),
            attendancePunch('2026-11-19 12:30:00'),
            attendancePunch('2026-11-19 18:30:00'),
        ],
    );

    expect($result)
        ->worked_hours->toBe(0.0)
        ->overtime_hours->toBe(0.0)
        ->holiday_worked_hours->toBe(16.0)
        ->holiday_overtime_hours->toBe(3.0);
});

it('does not double the night allowance on a holiday shift', function () {
    $schedule = new AttendanceSchedule(
        profile: 'general',
        profileLabel: 'Produksi / Umum',
        shift: 'night',
        expectedCheckIn: CarbonImmutable::parse('2026-11-19 20:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-20 05:00:00'),
        standardWorkHours: 8,
        isHolidayPay: true,
        holidayName: 'Hari Libur',
        expectedPunchCount: 4,
        requiresReview: false,
        breakHours: 1,
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch('2026-11-19 20:00:00'),
            attendancePunch('2026-11-19 23:00:00'),
            attendancePunch('2026-11-20 00:00:00'),
            attendancePunch('2026-11-20 05:00:00'),
        ],
    );

    expect($result['holiday_worked_hours'])->toBe(16.0)
        ->and($result['night_shift_allowance'])->toBe(1.0);
});

it('counts security regular hours by day type and overtime after scheduled checkout', function (
    string $checkIn,
    string $expectedCheckOut,
    string $checkOut,
    float $expectedWorkedHours,
    float $expectedOvertimeHours,
) {
    $attendanceDate = CarbonImmutable::parse($checkIn)->startOfDay();
    $isSaturday = $attendanceDate->isSaturday();
    $schedule = new AttendanceSchedule(
        profile: 'security',
        profileLabel: 'Security',
        shift: CarbonImmutable::parse($checkIn)->hour >= 12 ? 'night' : 'day',
        expectedCheckIn: CarbonImmutable::parse($checkIn),
        expectedCheckOut: CarbonImmutable::parse($expectedCheckOut),
        standardWorkHours: $isSaturday ? 6 : 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 2,
        requiresReview: false,
        breakHours: $isSaturday ? 1 : 0,
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch($checkIn),
            null,
            null,
            attendancePunch($checkOut),
        ],
    );

    expect($result)
        ->worked_hours->toBe($expectedWorkedHours)
        ->overtime_hours->toBe($expectedOvertimeHours);
})->with([
    'twelve hour shift' => ['2026-11-19 08:00:00', '2026-11-19 20:00:00', '2026-11-19 20:00:00', 8.0, 0.0],
    'saturday day with one hour overtime' => ['2026-11-21 08:00:00', '2026-11-21 17:00:00', '2026-11-21 18:00:00', 6.0, 1.0],
    'saturday night without overtime' => ['2026-11-21 17:00:00', '2026-11-22 00:00:00', '2026-11-22 00:00:00', 6.0, 0.0],
    'saturday night with one hour overtime' => ['2026-11-21 17:00:00', '2026-11-22 00:00:00', '2026-11-22 01:00:00', 6.0, 2.0],
]);

it('weights saturday security night overtime before and after five', function (
    string $checkOut,
    float $expectedOvertimeHours,
) {
    $schedule = new AttendanceSchedule(
        profile: 'security',
        profileLabel: 'Security',
        shift: 'night',
        expectedCheckIn: CarbonImmutable::parse('2026-11-21 17:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-22 00:00:00'),
        standardWorkHours: 6,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 2,
        requiresReview: false,
        breakHours: 1,
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch('2026-11-21 17:00:00'),
            null,
            null,
            attendancePunch($checkOut),
        ],
    );

    expect($result)
        ->worked_hours->toBe(6.0)
        ->overtime_hours->toBe($expectedOvertimeHours);
})->with([
    'at five with ten weighted hours' => ['2026-11-22 05:00:00', 10.0],
    'at six twenty nine with eleven weighted hours' => ['2026-11-22 06:29:00', 11.0],
    'at eight twenty nine with thirteen weighted hours' => ['2026-11-22 08:29:00', 13.0],
]);

it('grants security night allowance only when actual duration reaches the maximum', function (
    string $checkIn,
    string $expectedCheckOut,
    string $checkOut,
    float $expectedAllowance,
) {
    $schedule = new AttendanceSchedule(
        profile: 'security',
        profileLabel: 'Security',
        shift: 'night',
        expectedCheckIn: CarbonImmutable::parse($checkIn),
        expectedCheckOut: CarbonImmutable::parse($expectedCheckOut),
        standardWorkHours: CarbonImmutable::parse($checkIn)->isSaturday() ? 6 : 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 2,
        requiresReview: false,
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch($checkIn),
            null,
            null,
            attendancePunch($checkOut),
        ],
    );

    expect($result['night_shift_allowance'])->toBe($expectedAllowance);
})->with([
    'weekday before five with eight actual hours' => ['2026-11-19 20:00:00', '2026-11-20 08:00:00', '2026-11-20 04:59:00', 1.0],
    'weekday at five' => ['2026-11-19 20:00:00', '2026-11-20 08:00:00', '2026-11-20 05:00:00', 1.0],
    'saturday before midnight with six actual hours' => ['2026-11-21 17:00:00', '2026-11-22 00:00:00', '2026-11-21 23:59:00', 1.0],
    'saturday at midnight' => ['2026-11-21 17:00:00', '2026-11-22 00:00:00', '2026-11-22 00:00:00', 1.0],
]);

it('counts saturday overtime only in complete half hours after checkout', function (
    string $checkOut,
    float $expectedOvertimeHours,
) {
    $schedule = new AttendanceSchedule(
        profile: 'general',
        profileLabel: 'Produksi / Umum',
        shift: 'night',
        expectedCheckIn: CarbonImmutable::parse('2026-11-21 17:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-22 00:00:00'),
        standardWorkHours: 6,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakHours: 1,
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch('2026-11-21 16:33:00'),
            attendancePunch('2026-11-21 20:36:00'),
            attendancePunch('2026-11-21 21:10:00'),
            attendancePunch($checkOut),
        ],
    );

    expect($result)
        ->worked_hours->toBe(6.0)
        ->overtime_hours->toBe($expectedOvertimeHours);
})->with([
    'two minutes after midnight' => ['2026-11-22 00:02:00', 0.0],
    'twelve minutes after midnight' => ['2026-11-22 00:12:00', 0.0],
    'twenty nine minutes after midnight' => ['2026-11-22 00:29:00', 0.0],
    'thirty minutes after midnight' => ['2026-11-22 00:30:00', 0.5],
    'fifty nine minutes after midnight' => ['2026-11-22 00:59:00', 0.5],
    'one hour after midnight' => ['2026-11-22 01:00:00', 1.0],
    'six hours twenty nine minutes after midnight' => ['2026-11-22 06:29:00', 6.0],
]);

it('uses configured friday night hours before counting overtime', function (
    string $checkOut,
    float $expectedOvertimeHours,
) {
    $schedule = new AttendanceSchedule(
        profile: 'general',
        profileLabel: 'Produksi / Umum',
        shift: 'night',
        expectedCheckIn: CarbonImmutable::parse('2026-11-20 20:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-21 05:00:00'),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakHours: 1,
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch('2026-11-20 20:00:00'),
            null,
            null,
            attendancePunch($checkOut),
        ],
    );

    expect($result)
        ->worked_hours->toBe(8.0)
        ->overtime_hours->toBe($expectedOvertimeHours);
})->with([
    'at scheduled checkout' => ['2026-11-21 05:00:00', 0.0],
    'twenty nine minutes after checkout' => ['2026-11-21 05:29:00', 0.0],
    'thirty minutes after checkout' => ['2026-11-21 05:30:00', 0.5],
]);

it('counts a full security shift when checkout is before the scheduled end', function (
    string $shift,
    string $checkIn,
    string $expectedCheckOut,
    string $checkOut,
) {
    $schedule = new AttendanceSchedule(
        profile: 'security',
        profileLabel: 'Security',
        shift: $shift,
        expectedCheckIn: CarbonImmutable::parse($checkIn),
        expectedCheckOut: CarbonImmutable::parse($expectedCheckOut),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 2,
        requiresReview: false,
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch($checkIn),
            null,
            null,
            attendancePunch($checkOut),
        ],
    );

    expect($result)
        ->worked_hours->toBe(8.0)
        ->overtime_hours->toBe(0.0);
})->with([
    'day checkout before 20:00' => [
        'day',
        '2026-11-20 08:00:00',
        '2026-11-20 20:00:00',
        '2026-11-20 15:00:00',
    ],
    'night checkout before 08:00' => [
        'night',
        '2026-11-20 20:00:00',
        '2026-11-21 08:00:00',
        '2026-11-21 04:00:00',
    ],
]);

it('caps regular hours at zero when rounded early deviations exceed the schedule maximum', function () {
    $result = (new AttendanceTimeCalculator)->calculate(
        attendanceTimeSchedule('2026-11-19'),
        [
            attendancePunch('2026-11-19 08:00:00'),
            attendancePunch('2026-11-19 09:36:00'),
            attendancePunch('2026-11-19 09:36:00'),
            attendancePunch('2026-11-19 09:36:00'),
        ],
    );

    expect($result['worked_hours'])->toBe(0.0);
});

it('caps regular hours at zero when short-shift early deviations cover the full schedule', function () {
    $result = (new AttendanceTimeCalculator)->calculate(
        attendanceTimeSchedule('2026-11-19'),
        [
            attendancePunch('2026-11-19 08:00:00'),
            attendancePunch('2026-11-19 08:50:00'),
            attendancePunch('2026-11-19 09:10:00'),
            attendancePunch('2026-11-19 09:58:00'),
        ],
    );

    expect($result['worked_hours'])->toBe(0.0);
});

it('uses eight maximum regular hours for friday night shift', function () {
    $schedule = new AttendanceSchedule(
        profile: 'general',
        profileLabel: 'Produksi / Umum',
        shift: 'night',
        expectedCheckIn: CarbonImmutable::parse('2026-11-20 20:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-21 05:00:00'),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakHours: 1,
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch('2026-11-20 20:00:00'),
            attendancePunch('2026-11-20 23:30:00'),
            attendancePunch('2026-11-21 00:30:00'),
            attendancePunch('2026-11-21 05:00:00'),
        ],
    );

    expect($result)
        ->worked_hours->toBe(8.0)
        ->overtime_hours->toBe(0.0);
});

it('caps friday and saturday regular work hours', function (string $date, float $standardHours) {
    $result = (new AttendanceTimeCalculator)->calculate(
        attendanceTimeSchedule($date, standardHours: $standardHours),
        [
            attendancePunch("{$date} 08:00:00"),
            attendancePunch("{$date} 11:30:00"),
            attendancePunch("{$date} 12:30:00"),
            attendancePunch("{$date} 17:00:00"),
        ],
    );

    expect($result['worked_hours'])->toBe($standardHours);
})->with([
    'friday' => ['2026-11-20', 7.5],
    'saturday' => ['2026-11-21', 6.0],
]);

it('uses the full saturday regular quota when checkout reaches the scheduled end', function () {
    $schedule = new AttendanceSchedule(
        profile: 'general',
        profileLabel: 'Produksi / Umum',
        shift: 'day',
        expectedCheckIn: CarbonImmutable::parse('2026-11-21 08:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-21 15:00:00'),
        standardWorkHours: 6,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakHours: 1,
    );
    $result = (new AttendanceTimeCalculator)->calculate(
        $schedule,
        [
            attendancePunch('2026-11-21 07:43:00'),
            attendancePunch('2026-11-21 12:00:00'),
            attendancePunch('2026-11-21 13:04:00'),
            attendancePunch('2026-11-21 16:06:00'),
        ],
    );

    expect($result)
        ->worked_hours->toBe(6.0)
        ->overtime_hours->toBe(1.0);
});

function attendanceTimeSchedule(
    string $date,
    float $standardHours = 8,
    bool $holidayPay = false,
    float $breakHours = 0,
): AttendanceSchedule {
    $attendanceDate = CarbonImmutable::parse($date);

    return new AttendanceSchedule(
        profile: 'general',
        profileLabel: 'Produksi / Umum',
        shift: 'day',
        expectedCheckIn: $attendanceDate->setTime(8, 0),
        expectedCheckOut: $attendanceDate->setTime(17, 0),
        standardWorkHours: $standardHours,
        isHolidayPay: $holidayPay,
        holidayName: $holidayPay ? 'Hari Libur' : null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakHours: $breakHours,
    );
}

/**
 * @return array{raw_value: string, punched_at: CarbonImmutable, is_next_day: bool, sequence: int}
 */
function attendancePunch(string $dateTime): array
{
    $punchedAt = CarbonImmutable::parse($dateTime);

    return [
        'raw_value' => $punchedAt->format('g:i A'),
        'punched_at' => $punchedAt,
        'is_next_day' => false,
        'sequence' => 1,
    ];
}
