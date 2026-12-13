<?php

namespace App\Support\Push;

use App\Jobs\SendLeavePushNotification;
use App\Models\LeaveRequest;

class LeavePushNotifier
{
    public function submitted(LeaveRequest $leaveRequest): void
    {
        $nip = $leaveRequest->status === 'pending_supervisor'
            ? $leaveRequest->supervisor_nip
            : $leaveRequest->manager_nip;

        if ($nip !== null) {
            $this->send([$nip], $leaveRequest, 'Pengajuan baru menunggu persetujuan Anda.');
        }
    }

    public function advanced(LeaveRequest $leaveRequest): void
    {
        if ($leaveRequest->status === 'pending_manager' && $leaveRequest->manager_nip !== null) {
            $this->send([$leaveRequest->manager_nip], $leaveRequest, 'Pengajuan telah disetujui Supervisor.');
        }

        if ($leaveRequest->status === 'pending_hr') {
            $this->send([$leaveRequest->requested_by_nip], $leaveRequest, 'Pengajuan Anda diteruskan ke HR.');
        }
    }

    public function completed(LeaveRequest $leaveRequest): void
    {
        if ($leaveRequest->requested_by_nip === null) {
            return;
        }

        $message = $leaveRequest->status === 'approved'
            ? 'Pengajuan cuti Anda telah dikonfirmasi HR.'
            : 'Pengajuan cuti Anda ditolak.';
        $this->send([$leaveRequest->requested_by_nip], $leaveRequest, $message);
    }

    /**
     * @param  array<int, int>  $nips
     */
    private function send(array $nips, LeaveRequest $leaveRequest, string $message): void
    {
        try {
            SendLeavePushNotification::dispatch(
                array_map('intval', $nips),
                [
                    'title' => $leaveRequest->status === 'rejected' ? 'Pengajuan ditolak' : 'Pembaruan pengajuan cuti',
                    'body' => $message,
                    'url' => $leaveRequest->status === 'pending_supervisor' || $leaveRequest->status === 'pending_manager'
                        ? '/leave-approvals'
                        : '/leave',
                ],
            );
        } catch (\Throwable $exception) {
            report($exception);
        }
    }
}
