<?php

use App\Enums\KaryawanStatus;
use App\Models\Karyawan;
use App\Models\KaryawanEmploymentEvent;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config([
        'payroll.tenant_code' => 'factory',
        'services.presensi_internal.base_url' => 'https://presensi.test/api/v1',
        'services.presensi_internal.token' => 'service-token',
    ]);
});

function blacklistRecoveryEmployee(array $overrides = []): Karyawan
{
    return Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Blacklist->value,
        'nip' => 890001,
        'nama' => 'Blacklisted Recovery Employee',
        'email' => 'original.employee@example.com',
        'tanggal_bergabung' => '2024-01-01',
        'tanggal_resigned' => null,
        'tanggal_blacklist' => '2026-12-10',
        ...$overrides,
    ]);
}

function blacklistRecoveryEvent(Karyawan $employee, User $actor, array $overrides = []): KaryawanEmploymentEvent
{
    return KaryawanEmploymentEvent::query()->create([
        'karyawan_id' => $employee->id,
        'operation_id' => (string) Str::uuid(),
        'event_type' => 'status_changed',
        'from_status' => KaryawanStatus::Pkwt->value,
        'to_status' => KaryawanStatus::Blacklist->value,
        'previous_join_date' => '2024-01-01',
        'previous_resigned_at' => null,
        'previous_blacklisted_at' => null,
        'effective_at' => '2026-12-10',
        'snapshot' => [
            'email' => 'original.employee@example.com',
            'employment' => ['outsource' => 'OS'],
            'organization' => ['company' => 'Factory'],
        ],
        'reason' => 'Blacklist melalui dashboard',
        'changed_by' => $actor->id,
        'changed_at' => now(),
        'undo_deadline_at' => null,
        'integration_status' => 'completed',
        'integration_response' => [
            'deleted' => true,
            'role' => 3,
            'language' => 'Id',
        ],
        ...$overrides,
    ]);
}

test('developer can recreate a blacklisted presensi account and restore payroll status', function () {
    $developer = User::factory()->create(['role' => 8]);
    $employee = blacklistRecoveryEmployee();
    $blacklistEvent = blacklistRecoveryEvent($employee, $developer);
    Http::preventStrayRequests();
    Http::fake([
        '*/internal/employees/recreate-blacklisted' => Http::response([
            'user_id' => 501,
            'email' => 'original.employee@example.com',
            'resolved_nip' => 890002,
            'idempotent' => false,
            'email_sent' => false,
            'password_reset_required' => true,
        ]),
    ]);

    $this->actingAs($developer)
        ->get(route('admin.developer-settings.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('DeveloperSettings/Index')
            ->has('blacklistRecoveryEmployees', 1)
            ->where('blacklistRecoveryEmployees.0.uuid', $employee->uuid)
            ->where('blacklistRecoveryEmployees.0.previous_status', 'PKWT')
            ->where('blacklistRecoveryEmployees.0.previous_email', 'original.employee@example.com')
            ->where('blacklistRecoveryEmployees.0.can_recover', true));

    $this->actingAs($developer)
        ->from(route('admin.developer-settings.index'))
        ->post(route('admin.developer-settings.blacklist-recovery.store', $employee), [
            'reason' => 'Admin tidak sengaja melakukan Blacklist.',
        ])
        ->assertRedirect(route('admin.developer-settings.index'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('toast', fn (array $toast): bool => $toast['type'] === 'success'
            && str_contains($toast['message'], 'Lupa Password'));

    $employee->refresh();
    $recoveryEvent = KaryawanEmploymentEvent::query()->latest('id')->firstOrFail();

    expect($employee->status_karyawan)->toBe(KaryawanStatus::Pkwt)
        ->and($employee->email)->toBe('original.employee@example.com')
        ->and($employee->nip)->toBe(890002)
        ->and($employee->tanggal_blacklist)->toBeNull()
        ->and($recoveryEvent->event_type)->toBe('blacklist_recreation')
        ->and($recoveryEvent->from_status)->toBe('Blacklist')
        ->and($recoveryEvent->to_status)->toBe('PKWT')
        ->and($recoveryEvent->reason)->toBe('Admin tidak sengaja melakukan Blacklist.')
        ->and($recoveryEvent->changed_by)->toBe($developer->id)
        ->and($recoveryEvent->integration_status)->toBe('completed')
        ->and($recoveryEvent->integration_response['email_sent'])->toBeFalse();

    Http::assertSent(fn ($request): bool => $request->url() === 'https://presensi.test/api/v1/internal/employees/recreate-blacklisted'
        && $request['operation_id'] !== ''
        && $request['db_code'] === 'factory'
        && $request['nip'] === 890001
        && $request['name'] === $employee->nama
        && $request['email'] === $blacklistEvent->snapshot['email']
        && $request['company_name'] === 'Factory'
        && $request['role'] === 3
        && $request['language'] === 'Id'
        && $request['outsource'] === 1);
});

test('developer blacklist recovery rolls back payroll when presensi rejects recreation', function () {
    $developer = User::factory()->create(['role' => 8]);
    $employee = blacklistRecoveryEmployee();
    blacklistRecoveryEvent($employee, $developer);
    Http::preventStrayRequests();
    Http::fake([
        '*/internal/employees/recreate-blacklisted' => Http::response([
            'message' => 'Email sudah digunakan oleh akun presensi lain.',
        ], 422),
    ]);

    $this->actingAs($developer)
        ->from(route('admin.developer-settings.index'))
        ->post(route('admin.developer-settings.blacklist-recovery.store', $employee), [
            'reason' => 'Blacklist keliru.',
        ])
        ->assertRedirect(route('admin.developer-settings.index'))
        ->assertSessionHasErrors([
            'recovery' => 'Email sudah digunakan oleh akun presensi lain.',
        ]);

    expect($employee->refresh())
        ->status_karyawan->toBe(KaryawanStatus::Blacklist)
        ->tanggal_blacklist->toDateString()->toBe('2026-12-10')
        ->and(KaryawanEmploymentEvent::query()->where('event_type', 'blacklist_recreation')->count())->toBe(0);
});

test('developer blacklist recovery rejects employees without a recoverable snapshot', function () {
    $developer = User::factory()->create(['role' => 8]);
    $employee = blacklistRecoveryEmployee(['email' => 'legacy.employee@example.com']);
    Http::preventStrayRequests();

    $this->actingAs($developer)
        ->from(route('admin.developer-settings.index'))
        ->post(route('admin.developer-settings.blacklist-recovery.store', $employee), [
            'reason' => 'Mencoba memulihkan data lama.',
        ])
        ->assertRedirect(route('admin.developer-settings.index'))
        ->assertSessionHasErrors([
            'recovery' => 'Snapshot sebelum Blacklist belum tersedia.',
        ]);

    expect($employee->refresh()->status_karyawan)->toBe(KaryawanStatus::Blacklist);
});

test('blacklist recovery is restricted to the developer role', function () {
    $superAdmin = User::factory()->create(['role' => 7]);
    $employee = blacklistRecoveryEmployee();
    blacklistRecoveryEvent($employee, $superAdmin);
    Http::preventStrayRequests();

    $this->actingAs($superAdmin)
        ->post(route('admin.developer-settings.blacklist-recovery.store', $employee), [
            'reason' => 'Tidak boleh diproses Super Admin.',
        ])
        ->assertForbidden();

    expect($employee->refresh()->status_karyawan)->toBe(KaryawanStatus::Blacklist);
});

test('blacklist recovery requires a reason', function () {
    $developer = User::factory()->create(['role' => 8]);
    $employee = blacklistRecoveryEmployee();
    blacklistRecoveryEvent($employee, $developer);
    Http::preventStrayRequests();

    $this->actingAs($developer)
        ->from(route('admin.developer-settings.index'))
        ->post(route('admin.developer-settings.blacklist-recovery.store', $employee), [
            'reason' => '',
        ])
        ->assertRedirect(route('admin.developer-settings.index'))
        ->assertSessionHasErrors('reason');
});
