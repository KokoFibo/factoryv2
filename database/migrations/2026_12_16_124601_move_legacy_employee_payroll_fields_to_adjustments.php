<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var array<string, array{type: string, name: string, schedule_type: string}>
     */
    private const LegacyAdjustmentFields = [
        'iuran_air' => [
            'type' => 'deduction',
            'name' => 'Iuran Air',
            'schedule_type' => 'recurring',
        ],
    ];

    public function up(): void
    {
        $now = now();
        $timestamp = $now->toDateTimeString();
        $effectiveDate = $now->toDateString();
        $variableIds = [];

        foreach (self::LegacyAdjustmentFields as $sourceField => $definition) {
            DB::table('payroll_variables')->insertOrIgnore([
                'type' => $definition['type'],
                'name' => $definition['name'],
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);

            $variableIds[$sourceField] = (int) DB::table('payroll_variables')
                ->where('type', $definition['type'])
                ->where('name', $definition['name'])
                ->value('id');
        }

        DB::table('karyawans')
            ->whereIn('status_karyawan', ['PKWT', 'PKWTT'])
            ->select([
                'id',
                'status_karyawan',
                'iuran_air',
            ])
            ->orderBy('id')
            ->chunkById(500, function ($employees) use (
                $effectiveDate,
                $timestamp,
                $variableIds,
            ): void {
                $rows = [];

                foreach ($employees as $employee) {
                    foreach (self::LegacyAdjustmentFields as $sourceField => $definition) {
                        $amount = $employee->{$sourceField} ?? null;

                        if ($amount === null || (int) $amount <= 0 || $variableIds[$sourceField] === 0) {
                            continue;
                        }

                        $rows[] = [
                            'karyawan_id' => $employee->id,
                            'payroll_variable_id' => $variableIds[$sourceField],
                            'type' => $definition['type'],
                            'name' => $definition['name'],
                            'amount' => (int) $amount,
                            'schedule_type' => $definition['schedule_type'],
                            'start_date' => $effectiveDate,
                            'end_date' => null,
                            'is_active' => true,
                            'notes' => 'Dipindahkan otomatis dari field karyawan '.$sourceField.'.',
                            'payout_period' => null,
                            'source_type' => 'legacy_employee_field',
                            'source_id' => $employee->id,
                            'source_field' => $sourceField,
                            'created_by' => null,
                            'updated_by' => null,
                            'created_at' => $timestamp,
                            'updated_at' => $timestamp,
                        ];
                    }
                }

                if ($rows !== []) {
                    DB::table('payroll_adjustments')->insertOrIgnore($rows);
                }
            });

        Schema::table('karyawans', function (Blueprint $table): void {
            $table->dropColumn([
                'iuran_air',
                'iuran_locker',
                'denda',
                'bonus',
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('karyawans', function (Blueprint $table): void {
            $table->unsignedBigInteger('bonus')->nullable();
            $table->unsignedBigInteger('iuran_air')->nullable();
            $table->unsignedBigInteger('denda')->nullable();
            $table->unsignedBigInteger('iuran_locker')->nullable();
        });
    }
};
