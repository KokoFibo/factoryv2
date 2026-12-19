<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\Payroll\EmployeeDocumentCopyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

class EmployeeDocumentCopyController extends Controller
{
    public function status(EmployeeDocumentCopyService $service): JsonResponse
    {
        Gate::authorize('access-developer-settings');

        return response()->json($service->status());
    }

    public function store(EmployeeDocumentCopyService $service): RedirectResponse
    {
        Gate::authorize('access-developer-settings');

        $service->start();

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Proses copy dijadwalkan',
            'message' => 'Dokumen karyawan akan disalin ke bucket tenant melalui queue worker.',
        ]);
    }
}
