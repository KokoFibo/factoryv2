<?php

use App\Support\Attendance\AttendanceBreakRuleMatcher;
use App\Support\Attendance\AttendanceSchedule;
use Carbon\CarbonImmutable;

it('matches the closest break shift using first out and second in', function () {
    $schedule = new AttendanceSchedule(
        profile: 'general',
        profileLabel: 'Produksi / Umum',
        shift: 'day',
        expectedCheckIn: CarbonImmutable::parse('2026-11-19 08:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-19 17:00:00'),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakRules: [
            ['out' => '11:00', 'in' => '12:00'],
            ['out' => '11:30', 'in' => '12:30'],
            ['out' => '12:00', 'in' => '13:00'],
        ],
    );

    $matched = (new AttendanceBreakRuleMatcher)->match(
        $schedule,
        CarbonImmutable::parse('2026-11-19 11:45:00'),
        CarbonImmutable::parse('2026-11-19 12:20:00'),
    );

    expect($matched['sequence'])->toBe(2)
        ->and($matched['out']->format('H:i'))->toBe('11:30')
        ->and($matched['in']->format('H:i'))->toBe('12:30');
});

it('maps a first out before the earliest break shift to that first shift', function () {
    $schedule = new AttendanceSchedule(
        profile: 'general',
        profileLabel: 'Produksi / Umum',
        shift: 'day',
        expectedCheckIn: CarbonImmutable::parse('2026-11-19 08:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-19 17:00:00'),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakRules: [
            ['out' => '11:00', 'in' => '12:00'],
            ['out' => '11:30', 'in' => '12:30'],
            ['out' => '12:00', 'in' => '13:00'],
        ],
    );
    $matcher = new AttendanceBreakRuleMatcher;
    $matched = $matcher->match(
        $schedule,
        CarbonImmutable::parse('2026-11-19 10:59:00'),
        CarbonImmutable::parse('2026-11-19 13:00:00'),
    );

    expect($matched['sequence'])->toBe(1)
        ->and($matched['out']->format('H:i'))->toBe('11:00')
        ->and($matched['in']->format('H:i'))->toBe('12:00')
        ->and($matcher->earliestBreakOut($schedule)?->format('H:i'))->toBe('11:00');
});

it('maps QC aging night break punches to the first matching window', function () {
    $schedule = new AttendanceSchedule(
        profile: 'qc_aging',
        profileLabel: 'QC Aging',
        shift: 'night',
        expectedCheckIn: CarbonImmutable::parse('2026-12-07 20:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-12-08 05:00:00'),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakRules: [
            ['out' => '23:00', 'in' => '00:00'],
            ['out' => '00:00', 'in' => '01:00'],
        ],
    );
    $matched = (new AttendanceBreakRuleMatcher)->match(
        $schedule,
        CarbonImmutable::parse('2026-12-07 23:29:00'),
        CarbonImmutable::parse('2026-12-08 00:03:00'),
    );

    expect($matched['sequence'])->toBe(1)
        ->and($matched['out']->format('Y-m-d H:i'))->toBe('2026-12-07 23:00')
        ->and($matched['in']->format('Y-m-d H:i'))->toBe('2026-12-08 00:00');
});

it('returns no break match when punches are outside every scheduled window and grace period', function () {
    $schedule = new AttendanceSchedule(
        profile: 'general',
        profileLabel: 'Produksi / Umum',
        shift: 'day',
        expectedCheckIn: CarbonImmutable::parse('2026-11-19 08:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-19 17:00:00'),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakRules: [
            ['out' => '11:00', 'in' => '12:00'],
            ['out' => '11:30', 'in' => '12:30'],
            ['out' => '12:00', 'in' => '13:00'],
        ],
    );

    expect((new AttendanceBreakRuleMatcher)->match(
        $schedule,
        CarbonImmutable::parse('2026-11-19 14:00:00'),
        CarbonImmutable::parse('2026-11-19 14:30:00'),
    ))->toBeNull();
});

it('uses the nearest first-out window when second in is beyond every break grace period', function () {
    $schedule = new AttendanceSchedule(
        profile: 'general',
        profileLabel: 'Produksi / Umum',
        shift: 'day',
        expectedCheckIn: CarbonImmutable::parse('2026-11-23 08:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-23 17:00:00'),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakRules: [
            ['out' => '11:00', 'in' => '12:00'],
            ['out' => '11:30', 'in' => '12:30'],
            ['out' => '12:00', 'in' => '13:00'],
        ],
    );

    $matched = (new AttendanceBreakRuleMatcher)->match(
        $schedule,
        CarbonImmutable::parse('2026-11-23 11:43:00'),
        CarbonImmutable::parse('2026-11-23 14:04:00'),
    );

    expect($matched['sequence'])->toBe(2)
        ->and($matched['out']->format('H:i'))->toBe('11:30')
        ->and($matched['in']->format('H:i'))->toBe('12:30');
});

it('matches a night break shift across midnight', function () {
    $schedule = new AttendanceSchedule(
        profile: 'general',
        profileLabel: 'Produksi / Umum',
        shift: 'night',
        expectedCheckIn: CarbonImmutable::parse('2026-11-23 20:00:00'),
        expectedCheckOut: CarbonImmutable::parse('2026-11-24 05:00:00'),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakRules: [
            ['out' => '23:00', 'in' => '00:00'],
            ['out' => '23:30', 'in' => '00:30'],
            ['out' => '00:00', 'in' => '01:00'],
        ],
    );

    $matched = (new AttendanceBreakRuleMatcher)->match(
        $schedule,
        CarbonImmutable::parse('2026-11-23 23:05:00'),
        CarbonImmutable::parse('2026-11-24 00:05:00'),
    );

    expect($matched['sequence'])->toBe(1)
        ->and($matched['out']->format('Y-m-d H:i'))->toBe('2026-11-23 23:00')
        ->and($matched['in']->format('Y-m-d H:i'))->toBe('2026-11-24 00:00');
});

it('chooses overlapping break shifts by combined first out and second in distance', function (
    string $checkIn,
    string $checkOut,
    array $breakRules,
    string $firstOut,
    string $secondIn,
    int $expectedSequence,
    string $expectedOut,
    string $expectedIn,
) {
    $schedule = new AttendanceSchedule(
        profile: 'general',
        profileLabel: 'Produksi / Umum',
        shift: 'night',
        expectedCheckIn: CarbonImmutable::parse($checkIn),
        expectedCheckOut: CarbonImmutable::parse($checkOut),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakRules: $breakRules,
    );

    $matched = (new AttendanceBreakRuleMatcher)->match(
        $schedule,
        CarbonImmutable::parse($firstOut),
        CarbonImmutable::parse($secondIn),
    );

    expect($matched['sequence'])->toBe($expectedSequence)
        ->and($matched['out']->format('Y-m-d H:i'))->toBe($expectedOut)
        ->and($matched['in']->format('Y-m-d H:i'))->toBe($expectedIn);
})->with([
    'wednesday 23:36 chooses pair ending 00:30' => [
        '2026-11-18 20:00:00',
        '2026-11-19 05:00:00',
        [
            ['out' => '23:00', 'in' => '00:00'],
            ['out' => '23:30', 'in' => '00:30'],
            ['out' => '00:00', 'in' => '01:00'],
        ],
        '2026-11-18 23:36:00',
        '2026-11-19 00:23:00',
        2,
        '2026-11-18 23:30',
        '2026-11-19 00:30',
    ],
    'wednesday 23:46 uses second in proximity' => [
        '2026-11-18 20:00:00',
        '2026-11-19 05:00:00',
        [
            ['out' => '23:00', 'in' => '00:00'],
            ['out' => '23:30', 'in' => '00:30'],
            ['out' => '00:00', 'in' => '01:00'],
        ],
        '2026-11-18 23:46:00',
        '2026-11-19 00:19:00',
        2,
        '2026-11-18 23:30',
        '2026-11-19 00:30',
    ],
    'friday 23:46 uses the same paired rule' => [
        '2026-11-20 20:00:00',
        '2026-11-21 05:00:00',
        [
            ['out' => '23:00', 'in' => '00:00'],
            ['out' => '23:30', 'in' => '00:30'],
            ['out' => '00:00', 'in' => '01:00'],
        ],
        '2026-11-20 23:46:00',
        '2026-11-21 00:19:00',
        2,
        '2026-11-20 23:30',
        '2026-11-21 00:30',
    ],
    'saturday 20:46 uses first pair returning 21:30' => [
        '2026-11-21 17:00:00',
        '2026-11-22 00:00:00',
        [
            ['out' => '20:30', 'in' => '21:30'],
            ['out' => '21:00', 'in' => '22:00'],
        ],
        '2026-11-21 20:46:00',
        '2026-11-21 21:19:00',
        1,
        '2026-11-21 20:30',
        '2026-11-21 21:30',
    ],
]);

it('applies QC aging break mapping and preserves Friday behavior', function (
    string $date,
    array $breakRules,
    string $firstOut,
    string $secondIn,
    int $expectedSequence,
    string $expectedOut,
    string $expectedIn,
) {
    $schedule = new AttendanceSchedule(
        profile: 'qc_aging',
        profileLabel: 'QC Aging',
        shift: 'day',
        expectedCheckIn: CarbonImmutable::parse("{$date} 08:00:00"),
        expectedCheckOut: CarbonImmutable::parse("{$date} 17:00:00"),
        standardWorkHours: 8,
        isHolidayPay: false,
        holidayName: null,
        expectedPunchCount: 4,
        requiresReview: false,
        breakRules: $breakRules,
    );

    $matched = (new AttendanceBreakRuleMatcher)->match(
        $schedule,
        CarbonImmutable::parse("{$date} {$firstOut}"),
        CarbonImmutable::parse("{$date} {$secondIn}"),
    );

    expect($matched['sequence'])->toBe($expectedSequence)
        ->and($matched['out']->format('H:i'))->toBe($expectedOut)
        ->and($matched['in']->format('H:i'))->toBe($expectedIn);
})->with([
    'monday 11:00 uses first break' => [
        '2026-12-07',
        [
            ['out' => '11:00', 'in' => '12:00'],
            ['out' => '12:00', 'in' => '13:00'],
        ],
        '11:00',
        '12:00',
        1,
        '11:00',
        '12:00',
    ],
    'monday 11:29 uses first break' => [
        '2026-12-07',
        [
            ['out' => '11:00', 'in' => '12:00'],
            ['out' => '12:00', 'in' => '13:00'],
        ],
        '11:29',
        '12:00',
        1,
        '11:00',
        '12:00',
    ],
    'monday 11:30 remains first break' => [
        '2026-12-07',
        [
            ['out' => '11:00', 'in' => '12:00'],
            ['out' => '12:00', 'in' => '13:00'],
        ],
        '11:30',
        '12:00',
        1,
        '11:00',
        '12:00',
    ],
    'monday 11:59 remains first break' => [
        '2026-12-07',
        [
            ['out' => '11:00', 'in' => '12:00'],
            ['out' => '12:00', 'in' => '13:00'],
        ],
        '11:59:00',
        '11:59:30',
        1,
        '11:00',
        '12:00',
    ],
    'friday 10:30 remains first break' => [
        '2026-12-11',
        [
            ['out' => '10:00', 'in' => '11:30'],
            ['out' => '11:30', 'in' => '13:00'],
        ],
        '10:30',
        '11:30',
        1,
        '10:00',
        '11:30',
    ],
    'friday 11:00 uses first break' => [
        '2026-12-11',
        [
            ['out' => '10:00', 'in' => '11:30'],
            ['out' => '11:30', 'in' => '13:00'],
        ],
        '11:00',
        '11:30',
        1,
        '10:00',
        '11:30',
    ],
    'friday 11:29 uses first break' => [
        '2026-12-11',
        [
            ['out' => '10:00', 'in' => '11:30'],
            ['out' => '11:30', 'in' => '13:00'],
        ],
        '11:29',
        '11:30',
        1,
        '10:00',
        '11:30',
    ],
    'friday 11:30 uses second break' => [
        '2026-12-11',
        [
            ['out' => '10:00', 'in' => '11:30'],
            ['out' => '11:30', 'in' => '13:00'],
        ],
        '11:30',
        '13:00',
        2,
        '11:30',
        '13:00',
    ],
    'saturday 11:30 remains first break' => [
        '2026-12-12',
        [
            ['out' => '11:00', 'in' => '12:00'],
            ['out' => '12:00', 'in' => '13:00'],
        ],
        '11:30',
        '11:59',
        1,
        '11:00',
        '12:00',
    ],
    'saturday 11:59 remains first break' => [
        '2026-12-12',
        [
            ['out' => '11:00', 'in' => '12:00'],
            ['out' => '12:00', 'in' => '13:00'],
        ],
        '11:59:00',
        '11:59:30',
        1,
        '11:00',
        '12:00',
    ],
    'saturday 12:00 uses second break' => [
        '2026-12-12',
        [
            ['out' => '11:00', 'in' => '12:00'],
            ['out' => '12:00', 'in' => '13:00'],
        ],
        '12:00',
        '13:00',
        2,
        '12:00',
        '13:00',
    ],
]);
