<?php

namespace App\Jobs;

use App\Models\EmployeeMigrationOperation;
use App\Support\Payroll\EmployeeMigrationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RunEmployeeMigrationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public string $operationId) {}

    public function handle(EmployeeMigrationService $service): void
    {
        $operation = EmployeeMigrationOperation::query()
            ->where('operation_id', $this->operationId)
            ->firstOrFail();

        $service->run($operation);
    }
}
