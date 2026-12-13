<?php

use App\Models\PushSubscription;
use App\Support\Push\WebPushSender;
use Illuminate\Support\Facades\Http;

test('web push sender creates an encrypted request with a vapid authorization', function () {
    $ecKey = function (): array {
        $scalar = random_bytes(32);
        $der = "\x30\x31\x02\x01\x01\x04\x20"
            .$scalar
            ."\xa0\x0a\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07";
        $privatePem = "-----BEGIN EC PRIVATE KEY-----\n"
            .chunk_split(base64_encode($der), 64, "\n")
            ."-----END EC PRIVATE KEY-----\n";
        $key = openssl_pkey_get_private($privatePem);

        return [$key, $privatePem];
    };
    [$vapid, $privatePem] = $ecKey();
    $vapidDetails = openssl_pkey_get_details($vapid);
    $vapidPublic = rtrim(strtr(base64_encode(
        "\x04".$vapidDetails['ec']['x'].$vapidDetails['ec']['y'],
    ), '+/', '-_'), '=');
    [$subscriptionKey] = $ecKey();
    $subscriptionDetails = openssl_pkey_get_details($subscriptionKey);
    $subscriptionPublic = rtrim(strtr(base64_encode(
        "\x04".$subscriptionDetails['ec']['x'].$subscriptionDetails['ec']['y'],
    ), '+/', '-_'), '=');
    config([
        'services.web_push.private_key' => 'base64:'.base64_encode($privatePem),
        'services.web_push.public_key' => $vapidPublic,
        'services.web_push.subject' => 'mailto:test@example.com',
    ]);
    Http::fake(['https://push.example/*' => Http::response('', 201)]);
    $subscription = PushSubscription::query()->create([
        'karyawan_nip' => 9001,
        'endpoint' => 'https://push.example/send/abc',
        'endpoint_hash' => hash('sha256', 'https://push.example/send/abc'),
        'public_key' => $subscriptionPublic,
        'auth_token' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
        'content_encoding' => 'aes128gcm',
    ]);

    expect(app(WebPushSender::class)->send($subscription, [
        'title' => 'Test',
        'body' => 'Notification',
    ]))->toBeTrue();

    Http::assertSent(function ($request): bool {
        return $request->url() === 'https://push.example/send/abc'
            && str_starts_with($request->header('Authorization')[0] ?? '', 'vapid t=')
            && $request->header('Content-Encoding')[0] === 'aes128gcm'
            && strlen($request->body()) > 100;
    });
});
