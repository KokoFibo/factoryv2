<?php

namespace Database\Factories;

use App\Models\LegacyPayrollRecord;
use App\Models\LegacyPayrollBatch;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LegacyPayrollRecord>
 */
class LegacyPayrollRecordFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'legacy_payroll_batch_id' => LegacyPayrollBatch::factory(),
            'source_row_number' => fake()->unique()->numberBetween(4, 5000),
            'legacy_employee_id' => (string) fake()->unique()->numberBetween(1, 9000),
            'employee_name' => fake()->name(),
            'company_name' => 'YAM',
            'directorate_name' => 'Operations',
            'department_name' => 'Produksi',
            'position_name' => 'Staff',
            'employment_status' => 'PKWT',
            'payroll_method' => 'Perbulan',
            'ptkp' => 'TK0',
            'ter' => 'A',
            'rate_percent' => 0,
            'taxable_income' => 5000000,
            'source_pph21' => 0,
            'summary_pph21' => 0,
            'calculated_pph21' => 0,
            'pph21_difference' => 0,
            'net_total' => 5000000,
            'validation_status' => 'valid',
            'payload' => [],
        ];
    }
}
