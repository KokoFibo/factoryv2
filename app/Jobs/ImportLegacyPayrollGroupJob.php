<?php

namespace App\Jobs;

use App\Support\Payroll\LegacyPayrollImportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ImportLegacyPayrollGroupJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    public function __construct(
        public int $importGroupId,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [15, 60];
    }

    public function handle(LegacyPayrollImportService $service): void
    {
        $service->processGroup($this->importGroupId);
    }

    public function failed(?Throwable $exception): void
    {
        if ($exception !== null) {
            app(LegacyPayrollImportService::class)->markGroupFailed(
                $this->importGroupId,
                $exception,
            );
        }
    }
}
