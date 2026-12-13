<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use RuntimeException;

class GenerateWebPushKeys extends Command
{
    protected $signature = 'webpush:keys';

    protected $description = 'Generate VAPID keys for PWA Web Push';

    public function handle(): int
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
            throw new RuntimeException('Gagal membuat VAPID key.');
        }

        $privatePem = $pem;

        $details = openssl_pkey_get_details($key);
        $publicKey = rtrim(strtr(base64_encode(
            "\x04".$details['ec']['x'].$details['ec']['y'],
        ), '+/', '-_'), '=');

        $this->line('WEB_PUSH_PUBLIC_KEY='.$publicKey);
        $this->line('WEB_PUSH_PRIVATE_KEY=base64:'.base64_encode($privatePem));
        $this->line('WEB_PUSH_SUBJECT=mailto:admin@yifang.co.id');

        return self::SUCCESS;
    }
}
