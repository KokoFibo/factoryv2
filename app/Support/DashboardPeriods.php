<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Throwable;

class DashboardPeriods
{
    public function selectedMonth(
        Request $request,
        string $parameter = 'month',
    ): CarbonImmutable {
        $value = trim((string) $request->query($parameter, ''));

        if ($value !== '') {
            try {
                $month = CarbonImmutable::createFromFormat('!Y-m', $value);

                if ($month !== false && $month->format('Y-m') === $value) {
                    return $month->startOfMonth();
                }
            } catch (Throwable) {
                //
            }
        }

        return CarbonImmutable::now()->startOfMonth();
    }

    /**
     * @return array{
     *     month: CarbonImmutable,
     *     options: list<array{value: string, label: string}>
     * }
     */
    public function employeeMonth(Request $request): array
    {
        $current = CarbonImmutable::now()->startOfMonth();
        $options = collect(range(-2, 2))
            ->map(function (int $offset) use ($current): array {
                $option = $current->addMonthsNoOverflow($offset);

                return [
                    'value' => $option->format('Y-m'),
                    'label' => $option->locale('id')->translatedFormat('F Y'),
                ];
            })
            ->values();
        $selected = $this->selectedMonth($request, 'employee_month');

        if (! $options->pluck('value')->contains($selected->format('Y-m'))) {
            $selected = $current;
        }

        return [
            'month' => $selected,
            'options' => $options->all(),
        ];
    }

    /**
     * @return array{
     *     mode: string,
     *     year: int,
     *     month: int|null,
     *     label: string,
     *     start: CarbonImmutable,
     *     end: CarbonImmutable
     * }
     */
    public function turnoverPeriod(
        Request $request,
        CarbonImmutable $selectedMonth,
    ): array {
        $mode = $request->query('turnover_period') === 'monthly'
            ? 'monthly'
            : 'yearly';
        $year = (int) $request->query('year', $selectedMonth->year);

        if ($year < 1900 || $year > 2200) {
            $year = $selectedMonth->year;
        }

        if ($mode === 'monthly') {
            $start = CarbonImmutable::create($year, $selectedMonth->month, 1)->startOfMonth();

            return [
                'mode' => $mode,
                'year' => $start->year,
                'month' => $start->month,
                'label' => $start->locale('id')->translatedFormat('F Y'),
                'start' => $start,
                'end' => $start->endOfMonth(),
            ];
        }

        $start = CarbonImmutable::create($year, 1, 1)->startOfYear();

        return [
            'mode' => 'yearly',
            'year' => $start->year,
            'month' => null,
            'label' => 'Tahun '.$start->year,
            'start' => $start,
            'end' => $start->endOfYear(),
        ];
    }
}
