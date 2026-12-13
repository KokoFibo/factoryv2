<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\NotificationCampaign;
use App\Support\Notifications\NotificationCampaignService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EmployeeNotificationController extends Controller
{
    public function recipients(Request $request, NotificationCampaignService $service): JsonResponse
    {
        Gate::authorize('send-employee-notifications');
        $data = $this->validateRecipientFilters($request);
        $perPage = min(50, max(10, (int) ($data['per_page'] ?? 25)));
        $page = max(1, (int) ($data['page'] ?? 1));
        $employees = $service->recipientQuery($data)
            ->with([
                'company:id,name',
                'directorate:id,name',
                'department:id,name',
                'jabatan:id,name',
            ])
            ->paginate($perPage, [
                'id',
                'nip',
                'nama',
                'company_id',
                'directorate_id',
                'department_id',
                'jabatan_id',
                'status_karyawan',
            ], 'page', $page)
            ->through(fn ($employee): array => [
                'id' => $employee->id,
                'nip' => $employee->nip,
                'name' => $employee->nama,
                'company' => $employee->company?->name,
                'directorate' => $employee->directorate?->name,
                'department' => $employee->department?->name,
                'jabatan' => $employee->jabatan?->name,
                'status' => $employee->status_karyawan?->displayLabel(),
            ]);

        return response()->json([
            'employees' => $employees->items(),
            'total' => $employees->total(),
            'current_page' => $employees->currentPage(),
            'last_page' => $employees->lastPage(),
            'per_page' => $employees->perPage(),
            'filter_options' => $service->filterOptions($data),
        ]);
    }

    public function store(
        Request $request,
        NotificationCampaignService $service,
    ): RedirectResponse {
        Gate::authorize('send-employee-notifications');
        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'body' => ['required', 'string', 'max:2000'],
            'action_url' => ['nullable', 'string', 'max:255', 'regex:/^\/(?!\/)/'],
            'selection_mode' => ['required', Rule::in(['all_filtered', 'selected'])],
            'selected_ids' => ['nullable', 'array', 'max:5000'],
            'selected_ids.*' => ['integer', 'distinct', 'exists:karyawans,id'],
            'search' => ['nullable', 'string', 'max:100'],
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'directorate_id' => ['nullable', 'integer', 'exists:directorates,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'jabatan_id' => ['nullable', 'integer', 'exists:jabatans,id'],
        ]);
        $this->assertSelectedEmployees($data, $service);
        $data['action_url'] = $data['action_url'] ?: '/';
        $campaign = $service->create($data, $request->user());

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Notifikasi dijadwalkan',
            'message' => "{$campaign->target_count} notifikasi in-app dibuat. Web Push diproses di background.",
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateRecipientFilters(Request $request): array
    {
        return $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'directorate_id' => ['nullable', 'integer', 'exists:directorates,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'jabatan_id' => ['nullable', 'integer', 'exists:jabatans,id'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'in:10,25,50'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertSelectedEmployees(
        array $data,
        NotificationCampaignService $service,
    ): void {
        if ($data['selection_mode'] !== 'selected') {
            return;
        }

        $selectedIds = collect($data['selected_ids'] ?? [])
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        if ($selectedIds->isEmpty()) {
            throw ValidationException::withMessages([
                'selected_ids' => 'Pilih minimal satu karyawan penerima.',
            ]);
        }

        $eligibleCount = $service->recipientQuery($data)
            ->whereIn('id', $selectedIds->all())
            ->count();

        if ($eligibleCount !== $selectedIds->count()) {
            throw ValidationException::withMessages([
                'selected_ids' => 'Sebagian karyawan terpilih tidak aktif atau tidak sesuai dengan filter.',
            ]);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function recentCampaigns(): array
    {
        return NotificationCampaign::query()
            ->latest()
            ->limit(10)
            ->get()
            ->map(fn (NotificationCampaign $campaign): array => [
                'id' => $campaign->id,
                'title' => $campaign->title,
                'target_count' => $campaign->target_count,
                'pushed_count' => $campaign->pushed_count,
                'failed_count' => $campaign->failed_count,
                'status' => $campaign->status,
                'created_at' => $campaign->created_at?->toIso8601String(),
            ])
            ->all();
    }
}
