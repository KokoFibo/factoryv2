<?php

namespace App\Jobs;

use App\Models\PushSubscription;
use App\Support\Push\WebPushSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendLeavePushNotification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array<int, string>  $nips
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public array $nips,
        public array $payload,
    ) {
        $this->afterCommit();
    }

    public function handle(WebPushSender $sender): void
    {
        PushSubscription::query()
            ->whereIn('karyawan_nip', array_values(array_unique($this->nips)))
            ->each(function (PushSubscription $subscription) use ($sender): void {
                try {
                    $sender->send($subscription, $this->payload);
                } catch (\Throwable $exception) {
                    report($exception);
                }
            });
    }
}
