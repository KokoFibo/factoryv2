<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\RunEmployeeMigrationJob;
use App\Models\EmployeeMigrationOperation;
use App\Models\Karyawan;
use App\Support\Payroll\EmployeeMigrationDestinationRegistry;
use App\Support\Payroll\EmployeeMigrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class EmployeeMigrationController extends Controller
{
    public function __construct(
        private readonly EmployeeMigrationService $migrations,
        private readonly EmployeeMigrationDestinationRegistry $destinations,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorizeMigrationUse();

        return Inertia::render('EmployeeMigrations/Index', [
            'operations' => EmployeeMigrationOperation::query()
                ->latest('id')
                ->limit(50)
                ->get()
                ->map(fn (EmployeeMigrationOperation $operation): array => [
                    ...$operation->only([
                        'operation_id',
                        'source_tenant_code',
                        'target_tenant_code',
                        'source_nip',
                        'target_nip',
                        'status',
                        'error_message',
                        'purge_after_at',
                        'created_at',
                        'rollback_completed_at',
                    ]),
                    'can_rollback' => $operation->status === 'completed',
                ]),
        ]);
    }

    public function preflight(Request $request, Karyawan $karyawan): JsonResponse
    {
        $this->authorizeMigrationUse();
        $data = $this->validateStart($request, false);

        return response()->json($this->migrations->preflight($karyawan, $data['target_tenant']));
    }

    public function store(Request $request, Karyawan $karyawan): JsonResponse|RedirectResponse
    {
        $this->authorizeMigrationUse();
        $data = $this->validateStart($request, true);
        $operation = $this->migrations->start(
            employee: $karyawan,
            targetTenant: $data['target_tenant'],
            approvers: [
                'supervisor_nip' => $data['supervisor_nip'] ?? null,
                'manager_nip' => $data['manager_nip'] ?? null,
            ],
            actor: $request->user(),
        );
        RunEmployeeMigrationJob::dispatch($operation->operation_id);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Migrasi karyawan dijadwalkan.',
                'operation' => $operation->fresh(),
            ], 202);
        }

        return back()->with('success', 'Migrasi karyawan dijadwalkan.');
    }

    public function status(Request $request, EmployeeMigrationOperation $operation): JsonResponse
    {
        $this->authorizeMigrationUse();

        return response()->json($operation->fresh());
    }

    public function rollback(Request $request, EmployeeMigrationOperation $operation): JsonResponse|RedirectResponse
    {
        $this->authorizeDeveloper($request);
        $operation = $this->migrations->rollback($operation);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Migrasi karyawan berhasil dibatalkan.',
                'operation' => $operation,
            ]);
        }

        return back()->with('success', 'Migrasi karyawan berhasil dibatalkan.');
    }

    private function authorizeMigrationUse(): void
    {
        Gate::authorize('use-employee-migration');
        abort_unless($this->destinations->enabled(), 404);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateStart(Request $request, bool $includeApprovers): array
    {
        $rules = [
            'target_tenant' => ['required', 'string', Rule::in(array_keys($this->destinations->options()))],
        ];

        if ($includeApprovers) {
            $rules['supervisor_nip'] = ['nullable', 'integer', 'min:1'];
            $rules['manager_nip'] = ['nullable', 'integer', 'min:1'];
        }

        return $request->validate($rules);
    }
}
