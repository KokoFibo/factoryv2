<?php

namespace App\Jobs;

use App\Models\EmployeeNotification;
use App\Models\NotificationCampaign;
use App\Models\PushSubscription;
use App\Support\Push\WebPushSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

class SendNotificationCampaignChunk implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    /**
     * @param  array<int, int>  $notificationIds
     */
    public function __construct(
        public int $campaignId,
        public array $notificationIds,
    ) {
        $this->afterCommit();
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [30, 90];
    }

    public function handle(WebPushSender $sender): void
    {
        $campaign = NotificationCampaign::query()->find($this->campaignId);

        if ($campaign === null) {
            return;
        }

        if ($campaign->started_at === null) {
            $campaign->forceFill([
                'status' => NotificationCampaign::STATUS_PROCESSING,
                'started_at' => now(),
            ])->save();
        }

        EmployeeNotification::query()
            ->with([
                'campaign:id,title,body,action_url',
                'employee:id,nip',
            ])
            ->where('notification_campaign_id', $campaign->id)
            ->whereIn('id', $this->notificationIds)
            ->where('push_status', EmployeeNotification::PUSH_PENDING)
            ->get()
            ->each(function (EmployeeNotification $notification) use ($sender): void {
                $this->sendForNotification($notification, $sender);
            });

        $this->refreshCampaignProgress($campaign);
    }

    private function sendForNotification(EmployeeNotification $notification, WebPushSender $sender): void
    {
        $campaign = $notification->campaign;
        $employee = $notification->employee;

        if ($campaign === null || $employee === null) {
            $notification->forceFill(['push_status' => EmployeeNotification::PUSH_SKIPPED])->save();

            return;
        }

        $subscriptions = PushSubscription::query()
            ->where('karyawan_nip', $employee->nip)
            ->get();

        if ($subscriptions->isEmpty()) {
            $notification->forceFill(['push_status' => EmployeeNotification::PUSH_SKIPPED])->save();

            return;
        }

        $pushed = false;
        $lastError = null;

        foreach ($subscriptions as $subscription) {
            try {
                if ($sender->send($subscription, [
                    'title' => $campaign->title,
                    'body' => $campaign->body,
                    'url' => $campaign->action_url ?: '/',
                ])) {
                    $pushed = true;
                }
            } catch (Throwable $exception) {
                $lastError = $exception->getMessage();
            }
        }

        $notification->forceFill([
            'push_status' => $pushed
                ? EmployeeNotification::PUSH_SENT
                : EmployeeNotification::PUSH_FAILED,
            'pushed_at' => $pushed ? now() : null,
            'push_error' => $pushed ? null : mb_substr((string) $lastError, 0, 500),
        ])->save();
    }

    private function refreshCampaignProgress(NotificationCampaign $campaign): void
    {
        $counts = DB::table('employee_notifications')
            ->where('notification_campaign_id', $campaign->id)
            ->selectRaw('COUNT(*) as target_count')
            ->selectRaw('SUM(CASE WHEN push_status = ? THEN 1 ELSE 0 END) as pushed_count', [
                EmployeeNotification::PUSH_SENT,
            ])
            ->selectRaw('SUM(CASE WHEN push_status = ? THEN 1 ELSE 0 END) as failed_count', [
                EmployeeNotification::PUSH_FAILED,
            ])
            ->selectRaw('SUM(CASE WHEN push_status = ? THEN 1 ELSE 0 END) as pending_count', [
                EmployeeNotification::PUSH_PENDING,
            ])
            ->first();

        $campaign->forceFill([
            'target_count' => (int) ($counts->target_count ?? 0),
            'pushed_count' => (int) ($counts->pushed_count ?? 0),
            'failed_count' => (int) ($counts->failed_count ?? 0),
            'status' => (int) ($counts->pending_count ?? 0) === 0
                ? NotificationCampaign::STATUS_COMPLETED
                : NotificationCampaign::STATUS_PROCESSING,
            'completed_at' => (int) ($counts->pending_count ?? 0) === 0 ? now() : null,
        ])->save();
    }
}
