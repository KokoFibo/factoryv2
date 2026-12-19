<?php

namespace App\Support\Payroll;

use App\Enums\KaryawanStatus;
use App\Enums\PayrollMethod;
use App\Models\Karyawan;
use App\Models\SalaryAdjustmentHistory;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class SalaryHistoryEmployeeSummaryService
{
    private const SORT_COLUMNS = [
        'nip' => 'nip',
        'nama' => 'nama',
        'tanggal_bergabung' => 'tanggal_bergabung',
        'gaji_pokok' => 'gaji_pokok',
        'gaji_overtime' => 'gaji_overtime',
    ];

    /**
     * @param  array{search: string, payroll_method: string, change_status: string, sort: string, direction: string}  $filters
     */
    public function paginate(array $filters): LengthAwarePaginator
    {
        return $this->baseQuery($filters)
            ->with('salaryAdjustmentHistories')
            ->orderBy(self::SORT_COLUMNS[$filters['sort']] ?? 'nama', $filters['direction'])
            ->orderBy('id')
            ->paginate(20, ['*'], 'employee_page')
            ->withQueryString()
            ->through(fn (Karyawan $employee): array => $this->summary($employee));
    }

    /**
     * @return array{summaries: list<array<string, mixed>>, details: list<array<string, mixed>>}
     */
    public function exportRows(): array
    {
        $summaries = [];

        $this->baseQuery($this->defaultFilters())
            ->with('salaryAdjustmentHistories')
            ->orderBy('nama')
            ->orderBy('id')
            ->lazy(200)
            ->each(function (Karyawan $employee) use (&$summaries): void {
                $summaries[] = $this->summary($employee);
            });

        $employeeIds = collect($summaries)->pluck('employee_id')->all();
        $details = SalaryAdjustmentHistory::query()
            ->with('karyawan:id,nip,nama,metode_penggajian')
            ->with('creator:id,name')
            ->whereIn('karyawan_id', $employeeIds)
            ->orderBy('karyawan_id')
            ->orderBy('effective_on')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (SalaryAdjustmentHistory $history): array => [
                'nip' => $history->karyawan?->nip,
                'employee_name' => $history->karyawan?->nama,
                'payroll_method_label' => $this->methodFor($history)?->label(),
                'effective_on' => $history->effective_on?->toDateString(),
                'period_month' => $history->period_month,
                'old_base_salary' => $history->old_base_salary,
                'new_base_salary' => $history->new_base_salary,
                'base_salary_delta' => $history->base_salary_delta,
                'base_salary_delta_percent' => $this->deltaPercent($history),
                'old_overtime_salary' => $history->old_overtime_salary,
                'new_overtime_salary' => $history->new_overtime_salary,
                'overtime_salary_delta' => $history->overtime_salary_delta,
                'source_label' => SalaryAdjustmentHistory::SOURCES[$history->source] ?? $history->source,
                'reason' => $history->reason,
                'created_by' => $history->created_by_name
                    ?: $history->creator?->name,
            ])
            ->values()
            ->all();

        return compact('summaries', 'details');
    }

    /**
     * @return array{search: string, payroll_method: string, change_status: string, sort: string, direction: string}
     */
    public function filtersFromRequest(array $input): array
    {
        $method = (string) ($input['employee_method'] ?? '');
        $status = (string) ($input['employee_change_status'] ?? '');
        $sort = (string) ($input['employee_sort'] ?? 'nama');
        $direction = strtolower((string) ($input['employee_direction'] ?? 'asc')) === 'desc'
            ? 'desc'
            : 'asc';

        return [
            'search' => trim((string) ($input['employee_search'] ?? '')),
            'payroll_method' => in_array($method, ['monthly', 'hourly'], true) ? $method : '',
            'change_status' => in_array($status, ['changed', 'unchanged'], true) ? $status : '',
            'sort' => array_key_exists($sort, self::SORT_COLUMNS) ? $sort : 'nama',
            'direction' => $direction,
        ];
    }

    /**
     * @param  array{search: string, payroll_method: string, change_status: string, sort: string, direction: string}  $filters
     */
    private function baseQuery(array $filters): Builder
    {
        return Karyawan::query()
            ->whereIn('status_karyawan', KaryawanStatus::valuesForFilter('active'))
            ->when($filters['search'] !== '', function (Builder $query) use ($filters): void {
                $query->where(function (Builder $query) use ($filters): void {
                    $query->where('nama', 'like', "%{$filters['search']}%")
                        ->orWhere('nip', 'like', "%{$filters['search']}%");
                });
            })
            ->when(
                $filters['payroll_method'] !== '',
                fn (Builder $query) => $query->where('metode_penggajian', $filters['payroll_method']),
            )
            ->when($filters['change_status'] === 'changed', fn (Builder $query) => $query->whereHas(
                'salaryAdjustmentHistories',
                fn (Builder $query) => $query->where(function (Builder $query): void {
                    $query->where('base_salary_delta', '!=', 0)
                        ->orWhere('overtime_salary_delta', '!=', 0);
                }),
            ))
            ->when($filters['change_status'] === 'unchanged', fn (Builder $query) => $query->whereDoesntHave(
                'salaryAdjustmentHistories',
                fn (Builder $query) => $query->where(function (Builder $query): void {
                    $query->where('base_salary_delta', '!=', 0)
                        ->orWhere('overtime_salary_delta', '!=', 0);
                }),
            ));
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(Karyawan $employee): array
    {
        $method = $employee->metode_penggajian;
        $histories = $employee->salaryAdjustmentHistories;
        $firstBaseSalary = $histories
            ->pluck('new_base_salary')
            ->filter(fn (mixed $value): bool => $value !== null)
            ->first() ?? (int) ($employee->gaji_pokok ?? 0);
        $changeHistories = $histories->filter(
            fn (SalaryAdjustmentHistory $history): bool => $history->old_base_salary !== null
                && ((int) ($history->base_salary_delta ?? 0) !== 0
                    || (int) ($history->overtime_salary_delta ?? 0) !== 0),
        );
        $lastChange = $changeHistories
            ->sortByDesc(fn (SalaryAdjustmentHistory $history): string => (string) $history->effective_on)
            ->first();
        $currentBaseSalary = (int) ($employee->gaji_pokok ?? 0);
        $totalIncrease = $currentBaseSalary - (int) $firstBaseSalary;

        return [
            'employee_id' => $employee->id,
            'uuid' => $employee->uuid,
            'nip' => $employee->nip,
            'name' => $employee->nama,
            'status' => $employee->status_karyawan?->value,
            'joined_at' => $employee->tanggal_bergabung?->toDateString(),
            'payroll_method' => $method?->value,
            'payroll_method_label' => $method?->label(),
            'monthly_salary' => $method === PayrollMethod::Monthly ? $currentBaseSalary : null,
            'hourly_salary' => $method === PayrollMethod::Hourly ? $currentBaseSalary : null,
            'overtime_rate' => (int) ($employee->gaji_overtime ?? 0),
            'first_recorded_base_salary' => $firstBaseSalary,
            'last_change_at' => $lastChange?->effective_on?->toDateString(),
            'change_count' => $changeHistories->count(),
            'total_increase' => $totalIncrease,
            'total_increase_percent' => $firstBaseSalary > 0
                ? round(($totalIncrease / $firstBaseSalary) * 100, 2)
                : null,
            'change_status' => $changeHistories->isEmpty() ? 'unchanged' : 'changed',
            'change_status_label' => $changeHistories->isEmpty()
                ? 'Belum ada perubahan'
                : 'Ada perubahan',
        ];
    }

    private function methodFor(SalaryAdjustmentHistory $history): ?PayrollMethod
    {
        return PayrollMethod::tryFrom((string) $history->payroll_method)
            ?? $history->karyawan?->metode_penggajian;
    }

    private function deltaPercent(SalaryAdjustmentHistory $history): ?float
    {
        if (
            $history->old_base_salary === null
            || (int) $history->old_base_salary <= 0
            || $history->base_salary_delta === null
        ) {
            return null;
        }

        return round(
            ((float) $history->base_salary_delta / (int) $history->old_base_salary) * 100,
            2,
        );
    }

    /**
     * @return array{search: string, payroll_method: string, change_status: string, sort: string, direction: string}
     */
    private function defaultFilters(): array
    {
        return [
            'search' => '',
            'payroll_method' => '',
            'change_status' => '',
            'sort' => 'nama',
            'direction' => 'asc',
        ];
    }
}
