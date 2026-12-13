<?php

namespace App\Support\Push;

use App\Models\PushSubscription;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use RuntimeException;

class WebPushSender
{
    private ?WebPush $client = null;

    public function __construct(?WebPush $client = null)
    {
        $this->client = $client;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function send(PushSubscription $subscription, array $payload): bool
    {
        $report = $this->client()->sendOneNotification(
            Subscription::create([
                'endpoint' => $subscription->endpoint,
                'keys' => [
                    'p256dh' => $subscription->public_key,
                    'auth' => $subscription->auth_token,
                ],
                'contentEncoding' => $subscription->content_encoding ?: 'aes128gcm',
            ]),
            json_encode($payload, JSON_THROW_ON_ERROR),
            [
                'TTL' => 3600,
                'urgency' => 'normal',
            ],
        );

        if ($report->isSubscriptionExpired()) {
            $subscription->delete();

            return false;
        }

        if (! $report->isSuccess()) {
            $status = $report->getResponse()?->getStatusCode();
            $reason = trim((string) $report->getReason());

            throw new RuntimeException(
                $status === null
                    ? 'Web Push ditolak: '.($reason !== '' ? $reason : 'tanpa alasan.')
                    : "Web Push ditolak dengan status {$status}: ".($reason !== '' ? $reason : 'tanpa alasan.'),
            );
        }

        $subscription->forceFill(['last_used_at' => now()])->save();

        return true;
    }

    private function client(): WebPush
    {
        if ($this->client !== null) {
            return $this->client;
        }

        $privateKey = trim((string) config('services.web_push.private_key', ''));
        $publicKey = trim((string) config('services.web_push.public_key', ''));
        $subject = trim((string) config('services.web_push.subject', ''));

        if ($privateKey === '' || $publicKey === '' || $subject === '') {
            throw new RuntimeException('Konfigurasi Web Push VAPID belum lengkap.');
        }

        if (str_starts_with($privateKey, 'base64:')) {
            $privateKey = base64_decode(substr($privateKey, 7), true) ?: '';
        }

        if ($privateKey === '') {
            throw new RuntimeException('Private key VAPID tidak dapat dibaca.');
        }

        $vapid = ['subject' => $subject];

        if (str_contains($privateKey, '-----BEGIN')) {
            $vapid = $this->vapidKeysFromPem($privateKey, $publicKey, $subject);
        } else {
            $vapid['privateKey'] = $privateKey;
            $vapid['publicKey'] = $publicKey;
        }

        $this->client = new WebPush(
            ['VAPID' => $vapid],
            [
                'TTL' => 3600,
                'urgency' => 'normal',
                'batchSize' => 100,
                'contentType' => 'application/json',
            ],
        );
        $this->client->setReuseVAPIDHeaders(true);

        return $this->client;
    }

    /**
     * @return array{subject: string, publicKey: string, privateKey: string}
     */
    private function vapidKeysFromPem(string $pem, string $publicKey, string $subject): array
    {
        $key = openssl_pkey_get_private($pem);

        if ($key === false) {
            throw new RuntimeException('Private key VAPID tidak dapat dibaca.');
        }

        $details = openssl_pkey_get_details($key);

        if (! is_array($details) || ! isset($details['ec']['x'], $details['ec']['y'], $details['ec']['d'])) {
            throw new RuntimeException('Private key VAPID harus berupa kunci EC P-256.');
        }

        $x = str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
        $derivedPublicKey = $this->base64UrlUnpadded("\x04".$x.$y);

        if (! hash_equals($this->base64UrlDecode($publicKey), "\x04".$x.$y)) {
            throw new RuntimeException('Public key dan private key VAPID tidak sepasang.');
        }

        return [
            'subject' => $subject,
            'publicKey' => $derivedPublicKey,
            'privateKey' => $this->base64UrlUnpadded(str_pad($details['ec']['d'], 32, "\0", STR_PAD_LEFT)),
        ];
    }

    private function base64UrlUnpadded(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): string
    {
        $padded = str_pad(strtr($value, '-_', '+/'), (int) ceil(strlen($value) / 4) * 4, '=');

        return base64_decode($padded, true) ?: '';
    }
}
