<?php

namespace App\Console\Commands;

use App\Support\Payroll\EmployeeMigrationRetentionService;
use Illuminate\Console\Command;

class PurgeExpiredEmployeeMigrations extends Command
{
    protected $signature = 'employee-migrations:purge';

    protected $description = 'Hapus arsip migrasi karyawan dan file sumber yang masa retensinya sudah berakhir';

    public function handle(EmployeeMigrationRetentionService $retention): int
    {
        $purged = $retention->purgeExpired();
        $this->info("{$purged} arsip migrasi karyawan dibersihkan.");

        return self::SUCCESS;
    }
}
