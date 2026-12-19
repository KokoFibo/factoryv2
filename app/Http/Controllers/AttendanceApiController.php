<?php

namespace App\Http\Controllers;

use App\Models\AttendanceRecord;
use App\Models\Karyawan;
use App\Models\LeaveRequest;
use App\Support\Attendance\AttendancePolicySettings;
use App\Support\Attendance\AttendanceRecordEditor;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AttendanceApiController extends Controller
{
    private const SLOTS = ['first_in', 'first_out', 'second_in', 'second_out', 'overtime_in', 'overtime_out'];

    public function dashboard(Request $request): JsonResponse
    {
        $employee = $this->employee($request);
        $start = CarbonImmutable::today()->startOfMonth();
        $end = CarbonImmutable::today()->endOfMonth();
        $month = AttendanceRecord::query()
            ->where('karyawan_id', $employee->id)
            ->whereBetween('attendance_date', [$start->toDateString(), $end->toDateString()]);
        $today = AttendanceRecord::query()
            ->where('karyawan_id', $employee->id)
            ->whereDate('attendance_date', CarbonImmutable::today())
            ->first();

        return response()->json([
            'employee' => $this->employeePayload($employee),
            'today' => $today ? $this->serialize($today) : null,
            'stats' => [
                'present' => (clone $month)->whereIn('status', ['present', 'late', 'remote'])->count(),
                'late' => (clone $month)->where('status', 'late')->count(),
                'hours' => round((float) (clone $month)->sum('worked_hours'), 1),
                'pending_leave' => LeaveRequest::query()
                    ->where('karyawan_id', $employee->id)
                    ->whereIn('status', ['pending_supervisor', 'pending_manager', 'pending_hr'])
                    ->count(),
            ],
            'recent' => AttendanceRecord::query()
                ->where('karyawan_id', $employee->id)
                ->latest('attendance_date')
                ->limit(7)
                ->get()
                ->map(fn (AttendanceRecord $record): array => $this->serialize($record)),
        ]);
    }

    public function clock(
        Request $request,
        AttendanceRecordEditor $recordEditor,
        AttendancePolicySettings $policySettings,
    ): JsonResponse {
        $employee = $this->employee($request);
        $data = $request->validate(['slot' => ['required', Rule::in(self::SLOTS)]]);
        $record = AttendanceRecord::query()->firstOrCreate([
            'karyawan_id' => $employee->id,
            'attendance_date' => CarbonImmutable::today()->toDateString(),
        ], [
            'status' => 'present',
            'recorded_by' => null,
        ]);
        $slot = $data['slot'];
        $index = array_search($slot, self::SLOTS, true);
        $previous = $index > 0 ? self::SLOTS[$index - 1] : null;

        if ($record->{$slot}) {
            throw ValidationException::withMessages(['slot' => 'Slot ini sudah tercatat.']);
        }

        $monthlyTwoPunchCheckout = $policySettings->isMonthlyEmployee($employee)
            && $slot === 'second_out'
            && ! $record->first_out
            && ! $record->second_in
            && $record->first_in;
        $hourlyTwoPunchReturnStart = ! $policySettings->isMonthlyEmployee($employee)
            && $slot === 'second_in'
            && ! $record->first_in
            && ! $record->first_out
            && ! $record->second_in;

        if (
            $previous
            && ! $record->{$previous}
            && ! $monthlyTwoPunchCheckout
            && ! $hourlyTwoPunchReturnStart
        ) {
            throw ValidationException::withMessages(['slot' => 'Catat jam sebelumnya terlebih dahulu.']);
        }

        $slotTimes = [];

        foreach (self::SLOTS as $slotName) {
            $slotTimes[$slotName] = $slotName === $slot
                ? now()->format('H:i:s')
                : $record->{$slotName};
        }

        $record = $recordEditor->save(
            karyawan: $employee,
            attendanceDate: $record->attendance_date->toImmutable(),
            status: $record->status,
            slotTimes: $slotTimes,
            recordedBy: null,
            existingRecord: $record,
            preserveExistingReview: false,
        );

        return response()->json([
            'message' => 'Jam attendance tercatat.',
            'today' => $this->serialize($record->refresh()),
        ]);
    }

    public function month(Request $request): JsonResponse
    {
        $employee = $this->employee($request);
        $month = (string) $request->query('month', CarbonImmutable::today()->format('Y-m'));
        $date = preg_match('/^\d{4}-\d{2}$/', $month) === 1
            ? CarbonImmutable::createFromFormat('!Y-m', $month)
            : CarbonImmutable::today();

        abort_if($date === false, 422, 'Format bulan tidak valid.');

        return response()->json([
            'employee' => $this->employeePayload($employee),
            'month' => $date->format('Y-m'),
            'records' => AttendanceRecord::query()
                ->where('karyawan_id', $employee->id)
                ->whereBetween('attendance_date', [
                    $date->startOfMonth()->toDateString(),
                    $date->endOfMonth()->toDateString(),
                ])
                ->orderByDesc('attendance_date')
                ->get()
                ->map(fn (AttendanceRecord $record): array => $this->serialize($record)),
        ]);
    }

    private function employee(Request $request): Karyawan
    {
        $nip = (int) $request->attributes->get('attendance_nip');

        abort_if($nip < 1, 401, 'Identitas attendance tidak valid.');

        return Karyawan::query()->where('nip', $nip)->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    private function employeePayload(Karyawan $employee): array
    {
        return [
            'nip' => $employee->nip,
            'nama' => $employee->nama,
            'department' => $employee->department()->value('name'),
            'jabatan' => $employee->jabatan()->value('name'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(AttendanceRecord $record): array
    {
        return [
            'id' => $record->id,
            'attendance_date' => $record->attendance_date?->toDateString(),
            'status' => $record->status,
            'status_label' => AttendanceRecord::STATUSES[$record->status] ?? $record->status,
            'first_in' => $record->first_in,
            'first_out' => $record->first_out,
            'second_in' => $record->second_in,
            'second_out' => $record->second_out,
            'overtime_in' => $record->overtime_in,
            'overtime_out' => $record->overtime_out,
            'worked_hours' => (float) $record->worked_hours,
            'overtime_hours' => (float) $record->overtime_hours,
            'holiday_worked_hours' => (float) $record->holiday_worked_hours,
            'holiday_overtime_hours' => (float) $record->holiday_overtime_hours,
            'night_shift_allowance' => (float) $record->night_shift_allowance,
            'late_minutes' => $record->late_minutes,
            'requires_review' => $record->requires_review,
            'notes' => $record->notes,
        ];
    }
}
