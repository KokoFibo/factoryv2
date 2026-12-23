<?php

namespace Database\Factories;

use App\Models\LegacyPayrollBatch;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LegacyPayrollBatch>
 */
class LegacyPayrollBatchFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'period_month' => '2026-11',
            'original_filename' => fake()->uuid().'.xlsx',
            'stored_path' => 'legacy-payroll-imports/'.fake()->uuid().'.xlsx',
            'file_checksum' => hash('sha256', fake()->uuid()),
            'source_sheet' => 'Payroll Excel View',
            'status' => LegacyPayrollBatch::STATUS_QUEUED,
            'is_paid' => false,
            'imported_by' => User::factory(),
        ];
    }

    public function completed(): static
    {
        return $this->state(fn (): array => [
            'status' => LegacyPayrollBatch::STATUS_COMPLETED,
            'is_paid' => true,
            'paid_at' => now(),
            'completed_at' => now(),
        ]);
    }
}
