<?php

use App\Models\Company;
use App\Models\Karyawan;

function attendanceApiToken(string $source, string $dbCode, int $nip, string $secret): string
{
    $encode = fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    $payload = $encode(json_encode([
        'v' => 1,
        'source' => $source,
        'db_code' => $dbCode,
        'nip' => $nip,
        'user_id' => 1,
        'exp' => now()->addMinutes(10)->timestamp,
    ], JSON_THROW_ON_ERROR));

    return $payload.'.'.$encode(hash_hmac('sha256', $payload, $secret, true));
}

beforeEach(function () {
    config([
        'payroll.tenant_code' => 'factory',
        'services.attendance_api.secret' => 'attendance-secret',
        'services.attendance_api.source_uuid' => '11111111-1111-4111-8111-111111111111',
    ]);
});

test('payroll attendance api returns employee data using attendance token', function () {
    $company = Company::factory()->create(['code' => 'factory']);
    $employee = Karyawan::factory()->create([
        'company_id' => $company->id,
        'nip' => 9001,
        'nama' => 'Attendance Employee',
    ]);
    $token = attendanceApiToken(
        '11111111-1111-4111-8111-111111111111',
        'factory',
        9001,
        'attendance-secret',
    );

    $this->withToken($token)
        ->getJson('/api/v1/presensi/11111111-1111-4111-8111-111111111111/attendance')
        ->assertOk()
        ->assertJsonPath('employee.nip', 9001)
        ->assertJsonPath('employee.nama', 'Attendance Employee');
});

test('attendance clock uses the schedule and official work segments', function () {
    $company = Company::factory()->create(['code' => 'factory']);
    $employee = Karyawan::factory()->create([
        'company_id' => $company->id,
        'nip' => 9002,
        'nama' => 'Scheduled Clock Employee',
        'metode_penggajian' => 'hourly',
    ]);
    $path = '/api/v1/presensi/11111111-1111-4111-8111-111111111111/attendance/clock';

    foreach ([
        ['2026-11-20 06:52:00', 'first_in'],
        ['2026-11-20 11:30:00', 'first_out'],
        ['2026-11-20 13:00:00', 'second_in'],
        ['2026-11-20 15:30:00', 'second_out'],
    ] as [$time, $slot]) {
        $this->travelTo($time);
        $token = attendanceApiToken(
            '11111111-1111-4111-8111-111111111111',
            'factory',
            9002,
            'attendance-secret',
        );

        $this->withToken($token)
            ->postJson($path, ['slot' => $slot])
            ->assertOk();
    }

    $record = $employee->attendanceRecords()->firstOrFail();

    expect($record)
        ->first_in->toBe('06:52:00')
        ->worked_hours->toBe('5.5')
        ->overtime_hours->toBe('0.0')
        ->status->toBe('present')
        ->requires_review->toBeFalse();
});

test('hourly attendance clock accepts only the return and final checkout on Friday', function () {
    $company = Company::factory()->create(['code' => 'factory']);
    $employee = Karyawan::factory()->create([
        'company_id' => $company->id,
        'nip' => 9004,
        'nama' => 'Friday Partial Clock Employee',
        'metode_penggajian' => 'hourly',
    ]);
    $path = '/api/v1/presensi/11111111-1111-4111-8111-111111111111/attendance/clock';

    foreach ([
        ['2026-11-20 12:15:00', 'second_in'],
        ['2026-11-20 15:45:00', 'second_out'],
    ] as [$time, $slot]) {
        $this->travelTo($time);
        $token = attendanceApiToken(
            '11111111-1111-4111-8111-111111111111',
            'factory',
            9004,
            'attendance-secret',
        );

        $this->withToken($token)
            ->postJson($path, ['slot' => $slot])
            ->assertOk();
    }

    expect($employee->attendanceRecords()->firstOrFail())
        ->first_in->toBeNull()
        ->second_in->toBe('12:15:00')
        ->second_out->toBe('15:45:00')
        ->worked_hours->toBe('3.5')
        ->overtime_hours->toBe('0.0')
        ->requires_review->toBeTrue();
});

test('monthly attendance clock accepts first in directly followed by second out', function () {
    $company = Company::factory()->create(['code' => 'factory']);
    $employee = Karyawan::factory()->create([
        'company_id' => $company->id,
        'nip' => 9003,
        'nama' => 'Monthly Clock Employee',
    ]);
    $path = '/api/v1/presensi/11111111-1111-4111-8111-111111111111/attendance/clock';

    foreach ([
        ['2026-11-20 06:52:00', 'first_in'],
        ['2026-11-20 15:30:00', 'second_out'],
    ] as [$time, $slot]) {
        $this->travelTo($time);
        $token = attendanceApiToken(
            '11111111-1111-4111-8111-111111111111',
            'factory',
            9003,
            'attendance-secret',
        );

        $this->withToken($token)
            ->postJson($path, ['slot' => $slot])
            ->assertOk();
    }

    expect($employee->attendanceRecords()->firstOrFail())
        ->first_in->toBe('06:52:00')
        ->second_out->toBe('15:30:00')
        ->worked_hours->toBe('7.5')
        ->requires_review->toBeFalse();
});

test('payroll attendance api rejects an invalid source token', function () {
    $token = attendanceApiToken(
        '11111111-1111-4111-8111-111111111111',
        'factory',
        9001,
        'wrong-secret',
    );

    $this->withToken($token)
        ->getJson('/api/v1/presensi/11111111-1111-4111-8111-111111111111/attendance')
        ->assertUnauthorized();
});

test('payroll attendance api only exposes cors headers to configured origins', function () {
    config(['cors.allowed_origins' => ['http://localhost:5174']]);
    $path = '/api/v1/presensi/11111111-1111-4111-8111-111111111111/attendance';

    $allowed = $this->call('OPTIONS', $path, server: [
        'HTTP_ORIGIN' => 'http://localhost:5174',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'Authorization',
    ]);
    $denied = $this->call('OPTIONS', $path, server: [
        'HTTP_ORIGIN' => 'https://attacker.example',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
    ]);

    $allowed
        ->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5174');
    expect($denied->headers->get('Access-Control-Allow-Origin'))
        ->not->toBe('https://attacker.example');
});
