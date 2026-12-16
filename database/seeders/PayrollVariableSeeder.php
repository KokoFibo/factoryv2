<?php

namespace Database\Seeders;

use App\Models\PayrollVariable;
use Illuminate\Database\Seeder;

class PayrollVariableSeeder extends Seeder
{
    public function run(): void
    {
        $variables = [
            'bonus' => [
                'Uang Makan',
                'Bonus Lain',
                'THR',
                'bonus',
            ],
            'deduction' => [
                'Iuran Air',
                'Baju ESD',
                'Gelas',
                'Sandal',
                'Seragam',
                'Sport Bra',
                'Hijab Instan',
                'ID Card Hilang',
                'Masker Hijau',
            ],
        ];

        foreach ($variables as $type => $names) {
            foreach ($names as $name) {
                PayrollVariable::query()->updateOrCreate(
                    ['type' => $type, 'name' => $name],
                    [],
                );
            }
        }
    }
}
