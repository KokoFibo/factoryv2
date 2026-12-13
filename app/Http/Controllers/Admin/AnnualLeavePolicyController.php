<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveAnnualLeavePolicyRequest;
use App\Models\AnnualLeavePolicy;
use App\Models\Karyawan;
use App\Support\Attendance\AnnualLeaveService;
use App\Support\PayrollAuditService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class AnnualLeavePolicyController extends Controller
{
    public function store(
        SaveAnnualLeavePolicyRequest $request,
        PayrollAuditService $audit,
    ): RedirectResponse {
        Gate::authorize('access-developer-settings');

        $policy = AnnualLeavePolicy::query()->create([
            ...$request->validated(),
            'created_by' => $request->user()->id,
            'updated_by' => $request->user()->id,
        ]);
        $audit->record(
            eventType: 'annual_leave_policy_created',
            subjectType: 'annual_leave_policy',
            subjectId: $policy->id,
            subjectLabel: 'Kebijakan cuti '.$policy->year,
            metadata: $request->validated(),
            actor: $request->user(),
        );

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Kebijakan cuti dibuat',
            'message' => "Jatah cuti tahun {$policy->year} ditetapkan {$policy->entitlement_days} hari.",
        ]);
    }

    public function update(
        SaveAnnualLeavePolicyRequest $request,
        AnnualLeavePolicy $annualLeavePolicy,
        PayrollAuditService $audit,
    ): RedirectResponse {
        Gate::authorize('access-developer-settings');
        $annualLeavePolicy->update([
            ...$request->validated(),
            'updated_by' => $request->user()->id,
        ]);
        $audit->record(
            eventType: 'annual_leave_policy_updated',
            subjectType: 'annual_leave_policy',
            subjectId: $annualLeavePolicy->id,
            subjectLabel: 'Kebijakan cuti '.$annualLeavePolicy->year,
            changes: $audit->changesFor(
                $annualLeavePolicy,
                [
                    'year' => 'Tahun',
                    'entitlement_days' => 'Jatah Hari',
                    'carry_over_max_days' => 'Maksimal Carry Over',
                    'notes' => 'Catatan',
                ],
                'updated',
            ),
            actor: $request->user(),
        );

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Kebijakan cuti diperbarui',
            'message' => 'Perubahan berlaku untuk saldo karyawan yang belum terbentuk.',
        ]);
    }

    public function destroy(
        AnnualLeavePolicy $annualLeavePolicy,
        PayrollAuditService $audit,
    ): RedirectResponse {
        Gate::authorize('access-developer-settings');

        if ($annualLeavePolicy->balances()->exists()) {
            return back()->withErrors([
                'policy' => 'Kebijakan sudah memiliki saldo karyawan dan tidak dapat dihapus.',
            ]);
        }

        $label = 'Kebijakan cuti '.$annualLeavePolicy->year;
        $annualLeavePolicy->delete();
        $audit->record(
            eventType: 'annual_leave_policy_deleted',
            subjectType: 'annual_leave_policy',
            subjectId: null,
            subjectLabel: $label,
        );

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Kebijakan cuti dihapus',
            'message' => 'Kebijakan tahunan berhasil dihapus.',
        ]);
    }

    public function adjustBalance(
        Request $request,
        AnnualLeaveService $annualLeave,
        PayrollAuditService $audit,
    ): RedirectResponse {
        abort_unless(
            in_array((int) $request->user()->role, [5, 6, 7, 8], true),
            403,
            'Role ini tidak memiliki akses koreksi saldo cuti.',
        );
        $validated = $request->validate([
            'karyawan_id' => ['required', 'integer', 'exists:karyawans,id'],
            'year' => ['required', 'integer', 'between:2000,2100'],
            'days' => ['required', 'numeric', 'between:-366,366', 'not_in:0'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $employee = Karyawan::query()->findOrFail($validated['karyawan_id']);

        DB::transaction(function () use ($validated, $employee, $request, $annualLeave, $audit): void {
            $balance = $annualLeave->adjustBalance(
                $employee,
                (int) $validated['year'],
                (float) $validated['days'],
                $validated['reason'],
                $request->user(),
            );
            $audit->record(
                eventType: 'leave_balance_adjusted',
                subjectType: 'employee_leave_balance',
                subjectId: $balance->id,
                subjectLabel: "Saldo cuti {$employee->nama} {$balance->year}",
                metadata: [
                    'days' => $validated['days'],
                    'reason' => $validated['reason'],
                    'available_days' => $balance->availableDays(),
                ],
                employee: $employee,
                actor: $request->user(),
            );
        });

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Saldo cuti dikoreksi',
            'message' => 'Adjustment saldo dan audit log berhasil disimpan.',
        ]);
    }
}
