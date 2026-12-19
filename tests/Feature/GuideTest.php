<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('guide page is available to payroll admin roles', function (int $role) {
    $user = User::factory()->create(['role' => $role]);

    $this->actingAs($user)
        ->get(route('admin.guide.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Panduan/Index'));
})->with([
    'admin' => [5],
    'senior admin' => [6],
    'super admin' => [7],
    'developer' => [8],
]);

test('guide page requires an authenticated user', function () {
    $this->get(route('admin.guide.index'))
        ->assertRedirect(route('login'));
});

test('guide page rejects roles without payroll access', function () {
    $user = User::factory()->create(['role' => 4]);

    $this->actingAs($user)
        ->get(route('admin.guide.index'))
        ->assertForbidden();
});

test('attendance schedule guide workbook contains the QC aging rules', function () {
    $user = User::factory()->create(['role' => 5]);
    $response = $this->actingAs($user)
        ->get(route('admin.attendance.schedule-guide.download'))
        ->assertOk();
    $path = tempnam(sys_get_temp_dir(), 'attendance-guide-');
    file_put_contents($path, $response->baseResponse->getContent());
    $archive = new ZipArchive;

    expect($archive->open($path))->toBeTrue();
    $sharedStrings = $archive->getFromName('xl/sharedStrings.xml');
    $rulesSheet = $archive->getFromName('xl/worksheets/sheet4.xml');
    $archive->close();
    unlink($path);

    expect($sharedStrings.$rulesSheet)
        ->toContain('kerja dasar 7 jam + subsidi OT 1 jam')
        ->toContain('OT 3,5 - 1 = 2,5 jam')
        ->toContain('Hitung kelompok 1 sebelum 05:00')
        ->toContain('Hitung lembur dari overtime in sampai overtime out')
        ->toContain('Shift malam pulang sebelum 05:00 tidak mendapat bonus')
        ->toContain('Jika salah satunya kosong, record wajib review')
        ->toContain('mengikuti pengaturan Toleransi keterlambatan attendance')
        ->toContain('11:30-11:59 tetap Istirahat 1')
        ->toContain('menghasilkan 6 jam kerja dan 4 jam lembur')
        ->toContain('Jeda 17:02-17:56 tidak dihitung')
        ->toContain('Pasangan overtime in sampai overtime out dihitung terpisah')
        ->toContain('Jumat pagi 7,5 jam')
        ->toContain('Setiap selisih slot dibulatkan ke atas ke jam penuh')
        ->toContain('selisih 1 jam 53 menit menjadi 2 jam')
        ->toContain('Minggu-Kamis 8 jam; Jumat pagi 7,5 jam; Jumat malam 8 jam; Sabtu 6 jam')
        ->toContain('Dua punch parsial per jam')
        ->toContain('Hari Jumat dibulatkan ke bawah per 30 menit')
        ->toContain('Contoh Jumat 12:15-15:45 menjadi 3,5 jam')
        ->not->toContain('Keterlambatan sampai 3 menit');
});
