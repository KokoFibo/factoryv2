<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\RecreateBlacklistedEmployeeRequest;
use App\Models\Karyawan;
use App\Support\Payroll\BlacklistRecoveryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

class BlacklistRecoveryController extends Controller
{
    public function store(
        RecreateBlacklistedEmployeeRequest $request,
        Karyawan $karyawan,
        BlacklistRecoveryService $recovery,
    ): RedirectResponse {
        Gate::authorize('access-developer-settings');

        $event = $recovery->recreate(
            $karyawan,
            $request->validated('reason'),
            $request->user(),
        );

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Akun Presensi berhasil dibuat ulang',
            'message' => "{$karyawan->nama} aktif kembali dengan email "
                .($event->integration_response['email'] ?? $karyawan->email)
                .'. Minta karyawan menggunakan fitur Lupa Password untuk membuat password baru.',
        ]);
    }
}
