<?php

namespace App\Http\Controllers;

use App\Models\EmployeeNotification;
use App\Models\Karyawan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmployeeNotificationApiController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $employee = $this->employee($request);
        $limit = min(100, max(1, (int) $request->query('limit', 30)));
        $query = EmployeeNotification::query()
            ->where('karyawan_id', $employee->id);

        $notifications = (clone $query)
            ->with('campaign:id,title,body,action_url,created_at')
            ->latest('created_at')
            ->limit($limit)
            ->get()
            ->map(fn (EmployeeNotification $notification): array => [
                'id' => $notification->id,
                'title' => $notification->campaign?->title,
                'body' => $notification->campaign?->body,
                'action_url' => $notification->campaign?->action_url ?: '/',
                'created_at' => $notification->created_at?->toIso8601String(),
                'read_at' => $notification->read_at?->toIso8601String(),
            ]);

        return response()->json([
            'notifications' => $notifications,
            'unread_count' => $query->whereNull('read_at')->count(),
            'push_public_key' => config('services.web_push.public_key'),
        ]);
    }

    public function read(
        Request $request,
        string $source,
        EmployeeNotification $notification,
    ): JsonResponse {
        $employee = $this->employee($request);
        abort_unless($notification->karyawan_id === $employee->id, 404);

        if ($notification->read_at === null) {
            $notification->forceFill(['read_at' => now()])->save();
        }

        return response()->json([
            'unread_count' => $this->unreadCount($employee),
        ]);
    }

    public function readAll(Request $request): JsonResponse
    {
        $employee = $this->employee($request);
        EmployeeNotification::query()
            ->where('karyawan_id', $employee->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json([
            'message' => 'Semua notifikasi ditandai sudah dibaca.',
            'unread_count' => 0,
        ]);
    }

    private function employee(Request $request): Karyawan
    {
        $nip = (int) $request->attributes->get('attendance_nip');
        abort_if($nip < 1, 401, 'Identitas karyawan tidak valid.');
        $employee = Karyawan::query()->where('nip', $nip)->first();
        abort_if($employee === null, 404, 'Karyawan tidak ditemukan pada tenant ini.');

        return $employee;
    }

    private function unreadCount(Karyawan $employee): int
    {
        return EmployeeNotification::query()
            ->where('karyawan_id', $employee->id)
            ->whereNull('read_at')
            ->count();
    }
}
