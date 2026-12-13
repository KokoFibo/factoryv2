<?php

namespace App\Support\Notifications;

use App\Enums\KaryawanStatus;
use App\Jobs\SendNotificationCampaignChunk;
use App\Models\Department;
use App\Models\Directorate;
use App\Models\EmployeeNotification;
use App\Models\Jabatan;
use App\Models\Karyawan;
use App\Models\NotificationCampaign;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class NotificationCampaignService
{
    private const INSERT_CHUNK_SIZE = 200;

    private const PUSH_CHUNK_SIZE = 100;

    /**
     * @param  array<string, mixed>  $data
     */
    public function recipientQuery(array $data): Builder
    {
        $search = trim((string) ($data['search'] ?? ''));

        return $this->activeEmployeeQuery()
            ->when(
                ! empty($data['company_id']),
                fn (Builder $query) => $query->where('company_id', (int) $data['company_id']),
            )
            ->when(
                ! empty($data['directorate_id']),
                fn (Builder $query) => $query->where('directorate_id', (int) $data['directorate_id']),
            )
            ->when(
                ! empty($data['department_id']),
                fn (Builder $query) => $query->where('department_id', (int) $data['department_id']),
            )
            ->when(
                ! empty($data['jabatan_id']),
                fn (Builder $query) => $query->where('jabatan_id', (int) $data['jabatan_id']),
            )
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query
                        ->where('nama', 'like', "%{$search}%")
                        ->orWhere('nip', 'like', "%{$search}%");
                });
            });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, list<array{value: int, label: string}>>
     */
    public function filterOptions(array $data): array
    {
        $base = $this->activeEmployeeQuery();

        $directorateIds = (clone $base)
            ->reorder()
            ->when(
                ! empty($data['company_id']),
                fn (Builder $query) => $query->where('company_id', (int) $data['company_id']),
            )
            ->whereNotNull('directorate_id')
            ->distinct()
            ->pluck('directorate_id');

        $departmentIds = (clone $base)
            ->reorder()
            ->when(
                ! empty($data['company_id']),
                fn (Builder $query) => $query->where('company_id', (int) $data['company_id']),
            )
            ->when(
                ! empty($data['directorate_id']),
                fn (Builder $query) => $query->where('directorate_id', (int) $data['directorate_id']),
            )
            ->whereNotNull('department_id')
            ->distinct()
            ->pluck('department_id');

        $jabatanIds = (clone $base)
            ->reorder()
            ->when(
                ! empty($data['company_id']),
                fn (Builder $query) => $query->where('company_id', (int) $data['company_id']),
            )
            ->when(
                ! empty($data['directorate_id']),
                fn (Builder $query) => $query->where('directorate_id', (int) $data['directorate_id']),
            )
            ->when(
                ! empty($data['department_id']),
                fn (Builder $query) => $query->where('department_id', (int) $data['department_id']),
            )
            ->whereNotNull('jabatan_id')
            ->distinct()
            ->pluck('jabatan_id');

        return [
            'directorates' => $this->modelOptions(Directorate::class, $directorateIds),
            'departments' => $this->modelOptions(Department::class, $departmentIds),
            'jabatans' => $this->modelOptions(Jabatan::class, $jabatanIds),
        ];
    }

    private function activeEmployeeQuery(): Builder
    {
        return Karyawan::query()
            ->whereIn('status_karyawan', KaryawanStatus::valuesForFilter('active'))
            ->orderBy('nama')
            ->orderBy('id');
    }

    /**
     * @param  class-string<Department|Directorate|Jabatan>  $modelClass
     * @param  Collection<int, int>  $ids
     * @return list<array{value: int, label: string}>
     */
    private function modelOptions(string $modelClass, $ids): array
    {
        return $modelClass::query()
            ->whereIn('id', $ids)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($record): array => [
                'value' => (int) $record->id,
                'label' => (string) $record->name,
            ])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $creator): NotificationCampaign
    {
        $campaign = DB::transaction(function () use ($data, $creator): NotificationCampaign {
            $filters = array_filter([
                'company_id' => $data['company_id'] ?? null,
                'directorate_id' => $data['directorate_id'] ?? null,
                'department_id' => $data['department_id'] ?? null,
                'jabatan_id' => $data['jabatan_id'] ?? null,
                'search' => trim((string) ($data['search'] ?? '')) ?: null,
            ]);

            $campaign = NotificationCampaign::query()->create([
                'title' => $data['title'],
                'body' => $data['body'],
                'action_url' => $data['action_url'] ?: '/',
                'audience_type' => $filters === [] ? 'all' : 'filtered',
                'selection_mode' => $data['selection_mode'],
                'filters' => $filters === [] ? null : $filters,
                'status' => NotificationCampaign::STATUS_QUEUED,
                'created_by' => $creator->id,
            ]);

            $targetCount = 0;
            $targetQuery = $this->recipientQuery($data);

            if ($data['selection_mode'] === 'selected') {
                $targetQuery->whereIn('id', array_map('intval', $data['selected_ids'] ?? []));
            }

            $targetQuery
                ->select('id')
                ->chunkById(self::INSERT_CHUNK_SIZE, function ($employees) use ($campaign, &$targetCount): void {
                    $timestamp = now();
                    $rows = $employees->map(fn (Karyawan $employee): array => [
                        'notification_campaign_id' => $campaign->id,
                        'karyawan_id' => $employee->id,
                        'read_at' => null,
                        'push_status' => EmployeeNotification::PUSH_PENDING,
                        'pushed_at' => null,
                        'push_error' => null,
                        'created_at' => $timestamp,
                        'updated_at' => $timestamp,
                    ])->all();

                    if ($rows !== []) {
                        EmployeeNotification::query()->insert($rows);
                        $targetCount += count($rows);
                    }
                });

            if ($targetCount === 0) {
                throw ValidationException::withMessages([
                    'audience' => 'Tidak ada karyawan aktif yang sesuai dengan target notifikasi.',
                ]);
            }

            $campaign->forceFill(['target_count' => $targetCount])->save();

            return $campaign;
        });

        try {
            EmployeeNotification::query()
                ->where('notification_campaign_id', $campaign->id)
                ->select('id')
                ->chunkById(self::PUSH_CHUNK_SIZE, function ($notifications) use ($campaign): void {
                    SendNotificationCampaignChunk::dispatch(
                        $campaign->id,
                        $notifications->pluck('id')->map(fn ($id): int => (int) $id)->all(),
                    );
                });
        } catch (Throwable $exception) {
            $campaign->forceFill(['status' => NotificationCampaign::STATUS_FAILED])->save();
            report($exception);

            throw $exception;
        }

        return $campaign->refresh();
    }
}
