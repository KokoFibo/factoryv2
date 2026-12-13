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
            $vapid['pem'] = $privateKey;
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
}
