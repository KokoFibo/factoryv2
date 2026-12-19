<?php

namespace App\Support\Payroll;

use App\Enums\KaryawanStatus;
use App\Models\Karyawan;
use App\Models\KaryawanEmploymentEvent;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class BlacklistRecoveryService
{
    public function __construct(
        private readonly KaryawanEmploymentService $employment,
    ) {}

    /**
     * @return list<array{
     *     id: int,
     *     uuid: string,
     *     nip: int,
     *     name: string,
     *     company_name: string,
     *     department_name: string|null,
     *     previous_status: string|null,
     *     previous_email: string|null,
     *     blacklisted_at: string|null,
     *     can_recover: bool,
     *     unavailable_reason: string|null
     * }>
     */
    public function candidates(): array
    {
        $employees = Karyawan::query()
            ->where('status_karyawan', KaryawanStatus::Blacklist->value)
            ->with([
                'company:id,name',
                'department:id,name',
            ])
            ->orderBy('nama')
            ->get([
                'id',
                'uuid',
                'nip',
                'nama',
                'email',
                'status_karyawan',
                'tanggal_blacklist',
                'company_id',
                'department_id',
            ]);
        $events = KaryawanEmploymentEvent::query()
            ->whereIn('karyawan_id', $employees->pluck('id'))
            ->where('event_type', 'status_changed')
            ->where('to_status', KaryawanStatus::Blacklist->value)
            ->orderByDesc('id')
            ->get()
            ->unique('karyawan_id')
            ->keyBy('karyawan_id');

        return $employees
            ->map(function (Karyawan $employee) use ($events): array {
                $event = $events->get($employee->id);
                $details = $this->recoveryDetails($employee, $event);

                return [
                    'id' => $employee->id,
                    'uuid' => $employee->uuid,
                    'nip' => (int) $employee->nip,
                    'name' => $employee->nama,
                    'company_name' => $employee->company?->name ?? 'Tanpa Company',
                    'department_name' => $employee->department?->name,
                    'previous_status' => $details['previous_status'],
                    'previous_email' => $details['email'],
                    'blacklisted_at' => $details['blacklisted_at'],
                    'can_recover' => $details['can_recover'],
                    'unavailable_reason' => $details['unavailable_reason'],
                ];
            })
            ->values()
            ->all();
    }

    public function recreate(Karyawan $employee, string $reason, User $actor): KaryawanEmploymentEvent
    {
        $event = $this->latestBlacklistEvent($employee);
        $details = $this->recoveryDetails($employee, $event);

        if (! $details['can_recover'] || $event === null || $details['email'] === null) {
            throw ValidationException::withMessages([
                'recovery' => $details['unavailable_reason']
                    ?? 'Karyawan belum dapat dipulihkan karena data snapshot tidak lengkap.',
            ]);
        }

        return $this->employment->recreateBlacklisted(
            employee: $employee,
            blacklistEvent: $event,
            data: [
                'previous_status' => (string) $details['previous_status'],
                'email' => $details['email'],
                'role' => $details['role'],
                'language' => $details['language'],
                'outsource' => $details['outsource'],
                'company_name' => $details['company_name'],
                'reason' => trim($reason),
            ],
            actor: $actor,
        );
    }

    private function latestBlacklistEvent(Karyawan $employee): ?KaryawanEmploymentEvent
    {
        return KaryawanEmploymentEvent::query()
            ->where('karyawan_id', $employee->id)
            ->where('event_type', 'status_changed')
            ->where('to_status', KaryawanStatus::Blacklist->value)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return array{
     *     previous_status: string|null,
     *     email: string|null,
     *     role: int,
     *     language: string,
     *     outsource: int,
     *     company_name: string|null,
     *     blacklisted_at: string|null,
     *     can_recover: bool,
     *     unavailable_reason: string|null
     * }
     */
    private function recoveryDetails(
        Karyawan $employee,
        ?KaryawanEmploymentEvent $event,
    ): array {
        $email = $event === null
            ? null
            : mb_strtolower(trim((string) data_get($event->snapshot, 'email', '')));
        $previousStatus = $event?->from_status;
        $recoverableStatuses = [
            KaryawanStatus::Pkwt->value,
            KaryawanStatus::Pkwtt->value,
            KaryawanStatus::Dirumahkan->value,
        ];
        $unavailableReason = null;

        if ($event === null) {
            $unavailableReason = 'Snapshot sebelum Blacklist belum tersedia.';
        } elseif ($event->integration_status !== 'completed') {
            $unavailableReason = 'Proses Blacklist sebelumnya belum selesai terintegrasi.';
        } elseif (! in_array($previousStatus, $recoverableStatuses, true)) {
            $unavailableReason = 'Status sebelum Blacklist bukan status yang dapat dibuat ulang sebagai akun aktif.';
        } elseif ($email === null || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $unavailableReason = 'Email asli sebelum Blacklist tidak tersedia atau tidak valid.';
        }

        $role = (int) data_get($event?->integration_response, 'role', 1);
        $language = trim((string) data_get($event?->integration_response, 'language', 'Id'));
        $companyName = data_get($event?->snapshot, 'organization.company');

        return [
            'previous_status' => $previousStatus,
            'email' => $email === '' ? null : $email,
            'role' => $role >= 1 && $role <= 7 ? $role : 1,
            'language' => $language !== '' ? $language : 'Id',
            'outsource' => data_get($event?->snapshot, 'employment.outsource') === 'OS' ? 1 : 0,
            'company_name' => is_string($companyName) && $companyName !== ''
                ? $companyName
                : $employee->company?->name,
            'blacklisted_at' => $event?->effective_at?->toDateString()
                ?? $employee->tanggal_blacklist?->toDateString(),
            'can_recover' => $unavailableReason === null,
            'unavailable_reason' => $unavailableReason,
        ];
    }
}
