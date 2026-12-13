<?php

use App\Models\PushSubscription;
use App\Support\Push\WebPushSender;
use Minishlink\WebPush\MessageSentReport;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

function webPushTestSubscription(): array
{
    $scalar = random_bytes(32);
    $der = "\x30\x31\x02\x01\x01\x04\x20"
        .$scalar
        ."\xa0\x0a\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07";
    $key = openssl_pkey_get_private(
        "-----BEGIN EC PRIVATE KEY-----\n"
        .chunk_split(base64_encode($der), 64, "\n")
        ."-----END EC PRIVATE KEY-----\n",
    );
    $details = openssl_pkey_get_details($key);
    $publicKey = rtrim(strtr(base64_encode(
        "\x04".$details['ec']['x'].$details['ec']['y'],
    ), '+/', '-_'), '=');

    return [
        'public_key' => $publicKey,
        'auth_token' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
    ];
}

test('web push sender uses minishlink and marks successful subscription usage', function () {
    $keys = webPushTestSubscription();
    $subscription = PushSubscription::query()->create([
        'karyawan_nip' => 9001,
        'endpoint' => 'https://push.example/send/abc',
        'endpoint_hash' => hash('sha256', 'https://push.example/send/abc'),
        'public_key' => $keys['public_key'],
        'auth_token' => $keys['auth_token'],
        'content_encoding' => 'aes128gcm',
    ]);
    $report = Mockery::mock(MessageSentReport::class);
    $report->shouldReceive('isSubscriptionExpired')->once()->andReturnFalse();
    $report->shouldReceive('isSuccess')->once()->andReturnTrue();
    $client = Mockery::mock(WebPush::class);
    $client->shouldReceive('sendOneNotification')
        ->once()
        ->withArgs(function (
            Subscription $pushSubscription,
            string $payload,
            array $options,
        ): bool {
            $decoded = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);

            return $pushSubscription->getEndpoint() === 'https://push.example/send/abc'
                && $decoded['title'] === 'Test'
                && $decoded['body'] === 'Notification'
                && $options['TTL'] === 3600
                && $options['urgency'] === 'normal';
        })
        ->andReturn($report);

    expect((new WebPushSender($client))->send($subscription, [
        'title' => 'Test',
        'body' => 'Notification',
    ]))->toBeTrue()
        ->and($subscription->refresh()->last_used_at)->not->toBeNull();
});

test('web push sender deletes an expired subscription', function () {
    $keys = webPushTestSubscription();
    $subscription = PushSubscription::query()->create([
        'karyawan_nip' => 9002,
        'endpoint' => 'https://push.example/send/expired',
        'endpoint_hash' => hash('sha256', 'https://push.example/send/expired'),
        'public_key' => $keys['public_key'],
        'auth_token' => $keys['auth_token'],
        'content_encoding' => 'aes128gcm',
    ]);
    $report = Mockery::mock(MessageSentReport::class);
    $report->shouldReceive('isSubscriptionExpired')->once()->andReturnTrue();
    $client = Mockery::mock(WebPush::class);
    $client->shouldReceive('sendOneNotification')->once()->andReturn($report);

    expect((new WebPushSender($client))->send($subscription, [
        'title' => 'Expired',
        'body' => 'Subscription lama',
    ]))->toBeFalse();

    $this->assertModelMissing($subscription);
});

test('web push sender reports a failed push response', function () {
    $keys = webPushTestSubscription();
    $subscription = PushSubscription::query()->create([
        'karyawan_nip' => 9003,
        'endpoint' => 'https://push.example/send/failed',
        'endpoint_hash' => hash('sha256', 'https://push.example/send/failed'),
        'public_key' => $keys['public_key'],
        'auth_token' => $keys['auth_token'],
        'content_encoding' => 'aes128gcm',
    ]);
    $report = Mockery::mock(MessageSentReport::class);
    $report->shouldReceive('isSubscriptionExpired')->once()->andReturnFalse();
    $report->shouldReceive('isSuccess')->once()->andReturnFalse();
    $report->shouldReceive('getResponse')->once()->andReturnNull();
    $report->shouldReceive('getReason')->once()->andReturn('Rejected');
    $client = Mockery::mock(WebPush::class);
    $client->shouldReceive('sendOneNotification')->once()->andReturn($report);

    expect(fn () => (new WebPushSender($client))->send($subscription, [
        'title' => 'Failed',
        'body' => 'Push gagal',
    ]))->toThrow(RuntimeException::class, 'Web Push ditolak: Rejected');
});
