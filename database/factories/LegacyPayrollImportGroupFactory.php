<?php

namespace Database\Factories;

use App\Models\LegacyPayrollImportGroup;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LegacyPayrollImportGroup>
 */
class LegacyPayrollImportGroupFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'imported_by' => User::factory(),
            'total_files' => 1,
            'status' => LegacyPayrollImportGroup::STATUS_QUEUED,
        ];
    }
}
