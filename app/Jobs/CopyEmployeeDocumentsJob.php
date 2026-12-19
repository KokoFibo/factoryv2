<?php

namespace App\Jobs;

use App\Support\Payroll\EmployeeDocumentCopyService;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class CopyEmployeeDocumentsJob implements ShouldQueue
{
    use Batchable;
    use Queueable;

    public int $tries = 3;

    public int $timeout = 75;

    /**
     * @param  list<int>  $employeeIds
     */
    public function __construct(
        public string $operationId,
        public array $employeeIds,
    ) {}

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [15, 60];
    }

    public function handle(EmployeeDocumentCopyService $service): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $service->copyEmployeeChunk(
            $this->operationId,
            $this->employeeIds,
        );
    }
}
