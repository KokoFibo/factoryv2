<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Karyawan;
use App\Support\Payroll\EmployeeDocumentCompletenessService;
use App\Support\Payroll\EmployeeDocumentStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Throwable;

class EmployeeDocumentCompletenessController extends Controller
{
    public function status(
        EmployeeDocumentCompletenessService $service,
    ): JsonResponse {
        Gate::authorize('view-employee-document-completeness');

        return response()->json($service->dashboardPayload());
    }

    public function employees(
        Request $request,
        EmployeeDocumentCompletenessService $service,
    ): JsonResponse {
        Gate::authorize('view-employee-document-completeness');

        return response()->json($service->employees($request));
    }

    public function scan(
        EmployeeDocumentCompletenessService $service,
    ): RedirectResponse {
        Gate::authorize('access-dashboard-risk');

        $service->startScan();

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Scan dokumen dijadwalkan',
            'message' => 'Kelengkapan dokumen karyawan akan dipindai melalui queue worker.',
        ]);
    }

    public function documents(
        Karyawan $karyawan,
        EmployeeDocumentStorage $documents,
    ): JsonResponse {
        Gate::authorize('view-employee-document-completeness');
        Gate::authorize('view', $karyawan);
        $karyawan->loadMissing('company:id,name');
        $error = null;

        try {
            $files = $documents->listFor($karyawan);
        } catch (Throwable $exception) {
            report($exception);
            $files = [];
            $error = 'Dokumen karyawan belum dapat dibaca: '.$exception->getMessage();
        }

        return response()->json([
            'employee' => [
                'uuid' => $karyawan->uuid,
                'nama' => $karyawan->nama,
                'nip' => $karyawan->nip,
                'status_karyawan' => $karyawan->status_karyawan?->value,
                'company' => $karyawan->company?->name,
                'tanggal_bergabung' => $karyawan->tanggal_bergabung?->toDateString(),
            ],
            'files' => $files,
            'documents' => collect(config('payroll.employee_documents', []))
                ->map(fn (array $document, string $key): array => [
                    'key' => $key,
                    ...$document,
                ])
                ->values()
                ->all(),
            'uploadMaxMb' => round(
                (int) config('payroll.employee_document_upload.max_size_kb', 10240) / 1024,
            ),
            'error' => $error,
        ]);
    }
}
