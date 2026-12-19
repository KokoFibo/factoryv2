<?php

namespace App\Jobs;

use App\Support\Payroll\EmployeeDocumentCompletenessService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ScanEmployeeDocumentCompletenessJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 75;

    public function __construct(
        public string $operationId,
    ) {}

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [15, 60];
    }

    public function handle(EmployeeDocumentCompletenessService $service): void
    {
        $service->scan($this->operationId);
    }

    public function failed(?Throwable $exception): void
    {
        if ($exception !== null) {
            app(EmployeeDocumentCompletenessService::class)->markFailed(
                $this->operationId,
                $exception,
            );
        }
    }
}
