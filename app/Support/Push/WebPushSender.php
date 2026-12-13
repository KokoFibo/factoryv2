<?php

namespace App\Support\Push;

use App\Models\PushSubscription;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class WebPushSender
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function send(PushSubscription $subscription, array $payload): bool
    {
        $privateKey = trim((string) config('services.web_push.private_key', ''));
        $publicKey = trim((string) config('services.web_push.public_key', ''));
        $subject = trim((string) config('services.web_push.subject', ''));

        if (str_starts_with($privateKey, 'base64:')) {
            $privateKey = base64_decode(substr($privateKey, 7), true) ?: '';
        }

        if ($privateKey === '' || $publicKey === '' || $subject === '') {
            throw new RuntimeException('Konfigurasi Web Push VAPID belum lengkap.');
        }

        $endpoint = $subscription->endpoint;
        $origin = $this->origin($endpoint);
        $authorization = 'vapid t='.$this->vapidToken($origin, $subject, $privateKey).',k='.$publicKey;
        $body = $this->encrypt(json_encode($payload, JSON_THROW_ON_ERROR), $subscription);
        $response = Http::withHeaders([
            'Authorization' => $authorization,
            'Content-Encoding' => 'aes128gcm',
            'Content-Type' => 'application/octet-stream',
            'TTL' => '3600',
            'Urgency' => 'normal',
        ])
            ->withBody($body, 'application/octet-stream')
            ->timeout(10)
            ->post($endpoint);

        if (in_array($response->status(), [404, 410], true)) {
            $subscription->delete();

            return false;
        }

        $this->assertSuccessful($response);
        $subscription->forceFill(['last_used_at' => now()])->save();

        return true;
    }

    private function encrypt(string $payload, PushSubscription $subscription): string
    {
        $userPublicKey = $this->decodeBase64Url($subscription->public_key);
        $authSecret = $this->decodeBase64Url($subscription->auth_token);

        if (strlen($userPublicKey) !== 65 || strlen($authSecret) !== 16) {
            throw new RuntimeException('Subscription Web Push tidak valid.');
        }

        $key = $this->newEcKey();

        if ($key === false) {
            throw new RuntimeException('Gagal membuat key Web Push.');
        }

        $details = openssl_pkey_get_details($key);
        $localPublicKey = "\x04".$details['ec']['x'].$details['ec']['y'];
        $userKey = openssl_pkey_get_public($this->publicKeyPem($userPublicKey));

        if ($userKey === false) {
            throw new RuntimeException('Public key subscription tidak dapat dibaca.');
        }

        $sharedSecret = openssl_pkey_derive($userKey, $key, 32);

        if ($sharedSecret === false) {
            throw new RuntimeException('ECDH Web Push gagal.');
        }

        $salt = random_bytes(16);
        $keyInfo = "WebPush: info\0".$userPublicKey.$localPublicKey;
        $prkKey = hash_hmac('sha256', $sharedSecret, $authSecret, true);
        $ikm = $this->hkdfExpand($prkKey, $keyInfo, 32);
        $prk = hash_hmac('sha256', $ikm, $salt, true);
        $contentKey = $this->hkdfExpand($prk, "Content-Encoding: aes128gcm\0", 16);
        $nonce = $this->hkdfExpand($prk, "Content-Encoding: nonce\0", 12);
        $recordSize = 4096;
        $header = $salt.pack('N', $recordSize).chr(strlen($localPublicKey)).$localPublicKey;
        $plaintext = $payload."\x02";
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext,
            'aes-128-gcm',
            $contentKey,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            $header,
            16,
        );

        if ($ciphertext === false) {
            throw new RuntimeException('Payload Web Push gagal dienkripsi.');
        }

        return $header.$ciphertext.$tag;
    }

    private function vapidToken(string $origin, string $subject, string $privateKey): string
    {
        $header = $this->base64UrlEncode(json_encode([
            'typ' => 'JWT',
            'alg' => 'ES256',
        ], JSON_THROW_ON_ERROR));
        $claims = $this->base64UrlEncode(json_encode([
            'aud' => $origin,
            'exp' => now()->addHours(12)->timestamp,
            'sub' => $subject,
        ], JSON_THROW_ON_ERROR));
        $input = $header.'.'.$claims;
        $key = openssl_pkey_get_private($privateKey);

        if ($key === false) {
            throw new RuntimeException('Private key VAPID tidak dapat dibaca.');
        }

        $signature = '';
        openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256);

        return $input.'.'.$this->base64UrlEncode($this->derToJose($signature));
    }

    private function derToJose(string $der): string
    {
        $offset = 2;
        if (ord($der[1]) & 0x80) {
            $offset += ord($der[1]) & 0x7F;
        }

        $rLength = ord($der[$offset + 1]);
        $r = substr($der, $offset + 2, $rLength);
        $offset += 2 + $rLength;
        $sLength = ord($der[$offset + 1]);
        $s = substr($der, $offset + 2, $sLength);

        return str_pad(ltrim($r, "\0"), 32, "\0", STR_PAD_LEFT)
            .str_pad(ltrim($s, "\0"), 32, "\0", STR_PAD_LEFT);
    }

    private function newEcKey(): \OpenSSLAsymmetricKey
    {
        $scalar = random_bytes(32);
        $der = "\x30\x31\x02\x01\x01\x04\x20"
            .$scalar
            ."\xa0\x0a\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07";
        $pem = "-----BEGIN EC PRIVATE KEY-----\n"
            .chunk_split(base64_encode($der), 64, "\n")
            ."-----END EC PRIVATE KEY-----\n";
        $key = openssl_pkey_get_private($pem);

        if ($key === false) {
            throw new RuntimeException('Gagal membuat EC key Web Push.');
        }

        return $key;
    }

    private function hkdfExpand(string $key, string $info, int $length): string
    {
        $output = '';
        $previous = '';

        for ($counter = 1; strlen($output) < $length; $counter++) {
            $previous = hash_hmac('sha256', $previous.$info.chr($counter), $key, true);
            $output .= $previous;
        }

        return substr($output, 0, $length);
    }

    private function publicKeyPem(string $uncompressed): string
    {
        $algorithm = hex2bin('301306072a8648ce3d020106082a8648ce3d030107');
        $bitString = "\x03\x42\x00".$uncompressed;
        $der = "\x30".chr(strlen($algorithm.$bitString)).$algorithm.$bitString;

        return "-----BEGIN PUBLIC KEY-----\n"
            .chunk_split(base64_encode($der), 64, "\n")
            ."-----END PUBLIC KEY-----\n";
    }

    private function origin(string $endpoint): string
    {
        $parts = parse_url($endpoint);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            throw new RuntimeException('Endpoint Web Push tidak valid.');
        }

        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    private function decodeBase64Url(string $value): string
    {
        $value .= str_repeat('=', (4 - strlen($value) % 4) % 4);

        return base64_decode(strtr($value, '-_', '+/'), true) ?: '';
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function assertSuccessful(Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        throw new RuntimeException('Web Push ditolak dengan status '.$response->status().'.');
    }
}
