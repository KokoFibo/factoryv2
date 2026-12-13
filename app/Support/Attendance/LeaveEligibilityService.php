<?php

namespace App\Support\Attendance;

use App\Enums\OutsourceType;
use App\Enums\PayrollMethod;
use App\Models\Karyawan;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

class LeaveEligibilityService
{
    private const ATTENDANCE_LEAVE_STATUSES = ['leave', 'sick', 'permission'];

    public function __construct(private readonly LeavePolicySettings $settings) {}

    public function eligibleFrom(Karyawan $employee): ?CarbonImmutable
    {
        if ($employee->tanggal_bergabung === null) {
            return null;
        }

        return $employee->tanggal_bergabung
            ->toImmutable()
            ->startOfDay()
            ->addYearNoOverflow()
            ->addDay();
    }

    public function latestJoiningDate(CarbonImmutable $date): CarbonImmutable
    {
        return $date->startOfDay()->subYearNoOverflow();
    }

    public function assertRequestEligible(Karyawan $employee, CarbonImmutable $startsOn): void
    {
        if ($employee->outsource !== OutsourceType::NonOs) {
            throw ValidationException::withMessages([
                'karyawan_id' => 'Karyawan OS tidak berhak mengajukan cuti, izin, atau sakit.',
            ]);
        }

        $payrollMethod = $employee->metode_penggajian;

        if ($payrollMethod === null || ! $this->settings->allowsPayrollMethod($payrollMethod)) {
            $method = $payrollMethod instanceof PayrollMethod
                ? $payrollMethod->label()
                : 'yang belum diisi';

            throw ValidationException::withMessages([
                'karyawan_id' => "Metode penggajian {$method} tidak diizinkan untuk pengajuan cuti pada tenant ini.",
            ]);
        }

        $eligibleFrom = $this->eligibleFrom($employee);

        if ($eligibleFrom === null) {
            throw ValidationException::withMessages([
                'karyawan_id' => 'Tanggal bergabung karyawan belum diisi. Lengkapi data karyawan terlebih dahulu.',
            ]);
        }

        if ($startsOn->lt($eligibleFrom)) {
            throw ValidationException::withMessages([
                'starts_on' => 'Cuti, Izin, dan Sakit baru dapat diajukan setelah masa kerja lebih dari 1 tahun. Tanggal paling awal: '.$eligibleFrom->format('d/m/Y').'.',
            ]);
        }
    }

    public function assertAttendanceStatusEligible(
        Karyawan $employee,
        string $status,
        CarbonImmutable $attendanceDate,
    ): void {
        if (! in_array($status, self::ATTENDANCE_LEAVE_STATUSES, true)) {
            return;
        }

        if ($employee->outsource !== OutsourceType::NonOs) {
            throw ValidationException::withMessages([
                'status' => 'Status Cuti, Sakit, atau Izin hanya berlaku untuk karyawan Non OS.',
            ]);
        }

        $eligibleFrom = $this->eligibleFrom($employee);

        if ($eligibleFrom === null) {
            throw ValidationException::withMessages([
                'status' => 'Tanggal bergabung karyawan belum diisi. Status Cuti, Sakit, atau Izin belum dapat digunakan.',
            ]);
        }

        if ($attendanceDate->lt($eligibleFrom)) {
            throw ValidationException::withMessages([
                'status' => 'Status Cuti, Sakit, atau Izin baru dapat digunakan setelah masa kerja lebih dari 1 tahun. Tanggal paling awal: '.$eligibleFrom->format('d/m/Y').'.',
            ]);
        }
    }
}
