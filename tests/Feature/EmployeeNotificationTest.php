<?php

use App\Enums\KaryawanStatus;
use App\Jobs\SendNotificationCampaignChunk;
use App\Models\Company;
use App\Models\Department;
use App\Models\Directorate;
use App\Models\EmployeeNotification;
use App\Models\Jabatan;
use App\Models\Karyawan;
use App\Models\NotificationCampaign;
use App\Models\PushSubscription;
use App\Models\User;
use App\Support\Push\WebPushSender;
use Illuminate\Support\Facades\Queue;

function employeeNotificationToken(string $source, string $dbCode, int $nip): string
{
    $encode = fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    $payload = $encode(json_encode([
        'v' => 1,
        'source' => $source,
        'db_code' => $dbCode,
        'nip' => $nip,
        'user_id' => $nip,
        'role' => 1,
        'outsource' => 0,
        'exp' => now()->addMinutes(10)->timestamp,
    ], JSON_THROW_ON_ERROR));

    return $payload.'.'.$encode(hash_hmac('sha256', $payload, 'notification-secret', true));
}

beforeEach(function (): void {
    config([
        'payroll.company_code' => 'factoryv2',
        'services.attendance_api.secret' => 'notification-secret',
        'services.attendance_api.source_uuid' => '22222222-2222-4222-8222-222222222222',
    ]);
});

test('authorized admin searches recipients and sends to all active employees matching the filters', function (): void {
    Queue::fake();
    $company = Company::factory()->create(['code' => 'factoryv2', 'name' => 'Factory']);
    $otherCompany = Company::factory()->create(['code' => 'officev2', 'name' => 'Office']);
    $directorate = Directorate::factory()->create(['name' => 'Operations']);
    $department = Department::factory()->create(['name' => 'Production']);
    $jabatan = Jabatan::factory()->create(['name' => 'Operator']);
    $target = Karyawan::factory()->create([
        'nip' => 91001,
        'company_id' => $company->id,
        'directorate_id' => $directorate->id,
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);
    Karyawan::factory()->create([
        'nip' => 91002,
        'company_id' => $company->id,
        'directorate_id' => $directorate->id,
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
        'status_karyawan' => KaryawanStatus::Resigned->value,
    ]);
    Karyawan::factory()->create([
        'nip' => 91003,
        'company_id' => $otherCompany->id,
        'directorate_id' => $directorate->id,
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);
    $admin = User::factory()->create(['role' => 5]);

    $this->actingAs($admin)
        ->getJson(route('admin.employees.notifications.recipients', [
            'company_id' => $company->id,
            'directorate_id' => $directorate->id,
            'department_id' => $department->id,
            'jabatan_id' => $jabatan->id,
        ]))
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('employees.0.nip', 91001)
        ->assertJsonPath('filter_options.directorates.0.value', $directorate->id)
        ->assertJsonPath('filter_options.departments.0.value', $department->id)
        ->assertJsonPath('filter_options.jabatans.0.value', $jabatan->id);

    $this->actingAs($admin)
        ->post(route('admin.employees.notifications.store'), [
            'title' => 'Perubahan jadwal',
            'body' => 'Jadwal shift berubah mulai Senin.',
            'action_url' => '/',
            'selection_mode' => 'all_filtered',
            'company_id' => $company->id,
            'directorate_id' => $directorate->id,
            'department_id' => $department->id,
            'jabatan_id' => $jabatan->id,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $campaign = NotificationCampaign::query()->firstOrFail();

    expect($campaign->target_count)->toBe(1)
        ->and($campaign->selection_mode)->toBe('all_filtered')
        ->and($campaign->audience_type)->toBe('filtered')
        ->and($campaign->status)->toBe(NotificationCampaign::STATUS_QUEUED)
        ->and(EmployeeNotification::query()
            ->where('notification_campaign_id', $campaign->id)
            ->where('karyawan_id', $target->id)
            ->exists())->toBeTrue()
        ->and(EmployeeNotification::query()->count())->toBe(1);

    Queue::assertPushed(
        SendNotificationCampaignChunk::class,
        fn (SendNotificationCampaignChunk $job): bool => $job->campaignId === $campaign->id
            && count($job->notificationIds) === 1,
    );
});

test('notification campaign rejects roles below admin', function (int $role): void {
    $user = User::factory()->create(['role' => $role]);

    $this->actingAs($user)
        ->post(route('admin.employees.notifications.store'), [
            'title' => 'Test',
            'body' => 'Test',
            'action_url' => '/',
            'selection_mode' => 'all_filtered',
        ])
        ->assertForbidden();
})->with([
    'employee' => [1],
    'supervisor' => [3],
    'manager' => [4],
]);

test('manual notification selection requires an eligible employee', function (): void {
    $admin = User::factory()->create(['role' => 5]);

    $this->actingAs($admin)
        ->post(route('admin.employees.notifications.store'), [
            'title' => 'Test',
            'body' => 'Test',
            'action_url' => '/',
            'selection_mode' => 'selected',
        ])
        ->assertSessionHasErrors('selected_ids');
});

test('admin can search employees by nip or name and send only manual selections', function (): void {
    Queue::fake();
    $company = Company::factory()->create(['code' => 'factoryv2']);
    $first = Karyawan::factory()->create([
        'nip' => 94001,
        'nama' => 'Budi Santoso',
        'company_id' => $company->id,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);
    Karyawan::factory()->create([
        'nip' => 94002,
        'nama' => 'Siti Aminah',
        'company_id' => $company->id,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);
    $admin = User::factory()->create(['role' => 5]);

    $this->actingAs($admin)
        ->getJson(route('admin.employees.notifications.recipients', ['search' => 'Budi']))
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('employees.0.id', $first->id);

    $this->actingAs($admin)
        ->getJson(route('admin.employees.notifications.recipients', ['search' => '94002']))
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('employees.0.nip', 94002);

    $this->actingAs($admin)
        ->post(route('admin.employees.notifications.store'), [
            'title' => 'Pesan khusus',
            'body' => 'Hanya untuk karyawan terpilih.',
            'action_url' => '/',
            'selection_mode' => 'selected',
            'selected_ids' => [$first->id],
            'search' => 'Budi',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(EmployeeNotification::query()
        ->where('karyawan_id', $first->id)
        ->exists())->toBeTrue()
        ->and(EmployeeNotification::query()->count())->toBe(1);
});

test('pwa notification inbox only exposes the token employees notifications', function (): void {
    $company = Company::factory()->create(['code' => 'factoryv2']);
    $first = Karyawan::factory()->create([
        'nip' => 92001,
        'company_id' => $company->id,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);
    $second = Karyawan::factory()->create([
        'nip' => 92002,
        'company_id' => $company->id,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);
    $campaign = NotificationCampaign::query()->create([
        'title' => 'Informasi perusahaan',
        'body' => 'Plant tetap beroperasi.',
        'action_url' => '/',
        'audience_type' => 'all',
        'status' => NotificationCampaign::STATUS_COMPLETED,
        'target_count' => 1,
    ]);
    $notification = EmployeeNotification::query()->create([
        'notification_campaign_id' => $campaign->id,
        'karyawan_id' => $first->id,
        'push_status' => EmployeeNotification::PUSH_SKIPPED,
    ]);
    $source = '22222222-2222-4222-8222-222222222222';
    $basePath = "/api/v1/presensi/{$source}/notifications";
    $firstToken = employeeNotificationToken($source, 'factoryv2', $first->nip);
    $secondToken = employeeNotificationToken($source, 'factoryv2', $second->nip);

    $this->withToken($firstToken)
        ->getJson($basePath)
        ->assertOk()
        ->assertJsonPath('unread_count', 1)
        ->assertJsonPath('notifications.0.title', 'Informasi perusahaan');

    $this->withToken($firstToken)
        ->postJson($basePath.'/'.$notification->id.'/read')
        ->assertOk()
        ->assertJsonPath('unread_count', 0);

    expect($notification->refresh()->read_at)->not->toBeNull();

    $this->withToken($secondToken)
        ->postJson($basePath.'/'.$notification->id.'/read')
        ->assertNotFound();
});

test('campaign chunk sends web push and completes campaign progress', function (): void {
    $company = Company::factory()->create(['code' => 'factoryv2']);
    $employee = Karyawan::factory()->create([
        'nip' => 93001,
        'company_id' => $company->id,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);
    $campaign = NotificationCampaign::query()->create([
        'title' => 'Pengingat',
        'body' => 'Lengkapi data rekening.',
        'action_url' => '/profile',
        'audience_type' => 'all',
        'status' => NotificationCampaign::STATUS_QUEUED,
        'target_count' => 1,
    ]);
    $notification = EmployeeNotification::query()->create([
        'notification_campaign_id' => $campaign->id,
        'karyawan_id' => $employee->id,
        'push_status' => EmployeeNotification::PUSH_PENDING,
    ]);
    PushSubscription::query()->create([
        'karyawan_nip' => $employee->nip,
        'endpoint' => 'https://push.example/send/campaign',
        'endpoint_hash' => hash('sha256', 'https://push.example/send/campaign'),
        'public_key' => 'public-key',
        'auth_token' => 'auth-token',
        'content_encoding' => 'aes128gcm',
    ]);
    $sender = Mockery::mock(WebPushSender::class);
    $sender->shouldReceive('send')
        ->once()
        ->withArgs(fn (PushSubscription $subscription, array $payload): bool => (
            $subscription->karyawan_nip === $employee->nip
            && $payload['title'] === 'Pengingat'
            && $payload['url'] === '/profile'
        ))
        ->andReturn(true);

    (new SendNotificationCampaignChunk($campaign->id, [$notification->id]))->handle($sender);

    expect($notification->refresh()->push_status)->toBe(EmployeeNotification::PUSH_SENT)
        ->and($campaign->refresh()->status)->toBe(NotificationCampaign::STATUS_COMPLETED)
        ->and($campaign->pushed_count)->toBe(1)
        ->and($campaign->failed_count)->toBe(0)
        ->and($campaign->completed_at)->not->toBeNull();
});
