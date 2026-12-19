<?php

use App\Http\Controllers\Admin\AttendanceScheduleGuideController;
use App\Models\SpecialWorkSchedule;
use App\Models\User;
use App\Support\Attendance\SpecialWorkScheduleWorkbookReader;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia as Assert;

test('admin can download the attendance schedule guide', function () {
    $admin = User::factory()->create(['role' => 5]);

    $this->actingAs($admin)
        ->get(route('admin.attendance.schedule-guide.download'))
        ->assertOk()
        ->assertDownload('Jadwal Kerja Regular Yifang - Final + Jam Kerja Maks final.xlsx');
});

test('schedule guide workbook returns downloadable workbook content', function () {
    $contents = AttendanceScheduleGuideController::templateContents();
    $path = tempnam(sys_get_temp_dir(), 'schedule-guide-');
    file_put_contents($path, $contents);
    $archive = new ZipArchive;

    expect($archive->open($path))->toBeTrue();
    $hasScheduleSheet = $archive->locateName('xl/worksheets/sheet1.xml') !== false;
    $hasRegularSheet = $archive->locateName('xl/worksheets/sheet2.xml') !== false;
    $hasRamadanSheet = $archive->locateName('xl/worksheets/sheet3.xml') !== false;
    $hasRulesSheet = $archive->locateName('xl/worksheets/sheet4.xml') !== false;
    $scheduleSheetXml = (string) $archive->getFromName('xl/worksheets/sheet1.xml');
    $ramadanSheetXml = (string) $archive->getFromName('xl/worksheets/sheet3.xml');
    $rulesSheetXml = (string) $archive->getFromName('xl/worksheets/sheet4.xml');
    $sharedStringsXml = $archive->locateName('xl/sharedStrings.xml') !== false
        ? (string) $archive->getFromName('xl/sharedStrings.xml')
        : '';
    $workbookText = $scheduleSheetXml."\n".$rulesSheetXml."\n".$sharedStringsXml;
    $archive->close();
    $regularRows = app(SpecialWorkScheduleWorkbookReader::class)
        ->read($path, 'Jadwal Reguler');
    $generalNightBreaks = collect($regularRows)
        ->where('schedule_profile', 'Produksi / Umum')
        ->where('day_type', 'Minggu - Kamis')
        ->where('shift', 'Shift malam')
        ->values();
    unlink($path);

    expect($hasScheduleSheet)->toBeTrue()
        ->and($hasRegularSheet)->toBeTrue()
        ->and($hasRamadanSheet)->toBeTrue()
        ->and($hasRulesSheet)->toBeTrue()
        ->and($scheduleSheetXml)->toContain(
            'sqref="D36:D68"',
            'sqref="E36:E68"',
            'sqref="F36:F68"',
            'sqref="I36:I68"',
        )
        ->and($workbookText)->toContain(
            '4. SECOND OUT KHUSUS QC AGING (MINGGU – JUMAT)',
            'Shift pagi: 16:00 – 16:59 dan 17:00 –',
            'Shift malam: 04:00 – 04:59 dan 05:00 –',
            '8. KETENTUAN SECOND OUT QC AGING (MINGGU – JUMAT)',
            '16:00 – 16:59 dan 17:00 –',
            '04:00 – 04:59 dan 05:00 –',
        )
        ->and($ramadanSheetXml)->toContain(
            'Nama Periode',
            'Tanggal Mulai',
            'Urutan Istirahat',
            'Keluar Istirahat',
            'Masuk Istirahat',
            'Jam Lembur Mulai',
            'Jam Lembur Selesai',
        )
        ->and($regularRows)->toHaveCount(33)
        ->and($regularRows[0]['schedule_profile'])->toBe('Produksi / Umum')
        ->and($regularRows[0]['break_out'])->toBe('11:00')
        ->and($regularRows[0]['break_in'])->toBe('12:00')
        ->and($generalNightBreaks)->toHaveCount(3)
        ->and($generalNightBreaks[0]['break_out'])->toBe('23:00')
        ->and($generalNightBreaks[0]['break_in'])->toBe('00:00');
});

test('attendance page renders schedule rules and stored special schedules', function () {
    $admin = User::factory()->create(['role' => 5]);
    SpecialWorkSchedule::factory()->create([
        'name' => 'Ramadan 2027',
        'starts_on' => '2027-02-10',
        'ends_on' => '2027-03-10',
    ]);

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['date' => '2027-02-10']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Attendance/Index')
            ->has('specialWorkSchedules', 1)
            ->where('specialWorkSchedules.0.name', 'Ramadan 2027')
            ->has('scheduleGuide.profiles', 3)
            ->has('scheduleGuide.requirements', 7)
            ->where('scheduleGuide.requirements.0.title', 'Jadwal reguler dan shift istirahat')
            ->where('scheduleGuide.requirements.1.items.5.value', 'Setelah jam reguler')
            ->where('scheduleGuide.requirements.1.items.6.title', 'Dua punch parsial per jam')
            ->where(
                'scheduleGuide.requirements.1.items.6.description',
                'Jika karyawan per jam hanya memiliki first in-first out atau second in-second out, jam kerja dihitung dari segmen aktual tanpa potongan keluar cepat tambahan. Hasil dibulatkan ke bawah ke jam penuh pada hari selain Jumat, atau ke bawah per 30 menit pada hari Jumat. Record wajib review.',
            )
            ->where('scheduleGuide.requirements.2.items.5.title', 'Second out QC Aging (Minggu-Jumat)')
            ->where('scheduleGuide.requirements.2.items.5.value', 'Pagi 16:00 - 16:59 dan 17:00 -; Malam 04:00 - 04:59 dan 05:00 -')
            ->where('scheduleGuide.requirements.2.items.2.value', 'Ke atas per slot')
            ->where('scheduleGuide.requirements.3.items.1.value', 'Maksimal jadwal tetap')
            ->where('scheduleGuide.requirements.5.title', 'Shift malam, Minggu, dan hari libur nasional')
            ->where('scheduleGuide.profiles.0.key', 'general')
            ->has('scheduleGuide.profiles.0.days', 3)
            ->has('scheduleGuide.profiles.0.days.0.shifts', 2)
            ->where('scheduleGuide.profiles.0.days.0.shifts.0.time', '08:00 - 17:00')
            ->where('scheduleGuide.profiles.0.days.0.shifts.0.standard_hours', 8)
            ->where('scheduleGuide.profiles.0.days.0.shifts.1.break', 'Istirahat 1: 23:00 - 00:00; Istirahat 2: 23:30 - 00:30; Istirahat 3: 00:00 - 01:00')
            ->has('scheduleGuide.profiles.1.days', 3)
            ->where('scheduleGuide.profiles.1.days.0.label', 'Minggu - Kamis')
            ->where('scheduleGuide.profiles.1.days.0.shifts.0.break', 'Tidak ada istirahat')
            ->where('scheduleGuide.profiles.1.days.0.shifts.0.standard_hours', 8)
            ->where('scheduleGuide.profiles.1.days.1.label', 'Jumat')
            ->where('scheduleGuide.profiles.1.days.1.shifts.0.standard_hours', 7.5)
            ->where('scheduleGuide.profiles.1.days.1.shifts.1.standard_hours', 8)
            ->where('scheduleGuide.profiles.1.days.2.label', 'Sabtu')
            ->where('scheduleGuide.profiles.1.days.2.shifts.0.standard_hours', 6)
            ->where('scheduleGuide.profiles.2.days.2.shifts.1.time', '20:00 - 03:00 (+1 hari)')
            ->where('scheduleGuide.profiles.2.days.1.shifts.0.standard_hours', 7.5)
            ->where('scheduleGuide.profiles.2.days.1.shifts.0.break', 'Istirahat 1: 10:00 - 11:30; Istirahat 2: 11:30 - 13:00')
            ->where('scheduleGuide.profiles.2.days.1.shifts.1.standard_hours', 8)
            ->where('scheduleGuide.profiles.2.days.1.shifts.1.break', 'Istirahat 1: 23:00 - 00:00; Istirahat 2: 00:00 - 01:00')
            ->where('scheduleGuide.downloadAvailable', true));
});

test('developer imports new schedules and updates matching schedules without deleting others', function () {
    $developer = User::factory()->create(['role' => 8]);
    $existingSchedule = SpecialWorkSchedule::factory()->create([
        'name' => 'Ramadan 2027',
        'starts_on' => '2027-02-10',
        'ends_on' => '2027-03-10',
        'schedule_profile' => 'general',
        'day_type' => 'sunday_thursday',
        'shift' => 'day',
        'check_in' => '10:00:00',
        'check_out' => '17:00:00',
        'standard_work_hours' => 7,
    ]);
    $unchangedSchedule = SpecialWorkSchedule::factory()->create([
        'name' => 'Jadwal Lama',
        'starts_on' => '2026-12-01',
        'ends_on' => '2026-12-10',
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'jadwal-ramadan.xlsx',
        specialScheduleWorkbook([
            [
                'Ramadan 2027',
                excelSerial('2027-02-10'),
                excelSerial('2027-03-10'),
                'Produksi / Umum',
                'Minggu - Kamis',
                'Shift pagi',
                0.375,
                0.625,
                0,
                7.5,
                4,
                '',
                'Jadwal Ramadan diperbarui',
                1,
                '11:00',
                '12:00',
                '',
                '',
            ],
            [
                'Ramadan 2027',
                '2027-02-10',
                '2027-03-10',
                'Security',
                'Minggu - Kamis',
                'Shift malam',
                '20:00',
                '08:00',
                1,
                8,
                2,
                '',
                'Security Ramadan',
            ],
        ]),
    );
    $parsedRows = app(SpecialWorkScheduleWorkbookReader::class)
        ->read($file->getRealPath());

    expect($parsedRows[1]['check_out_day_offset'])->toBe('1');

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.special-work-schedules.import'), [
            'schedule_file' => $file,
        ])
        ->assertRedirect(route('admin.developer-settings.index', ['section' => 'work-schedules']))
        ->assertSessionHas('toast', fn (array $toast): bool => $toast['type'] === 'success'
            && str_contains($toast['message'], '1 jadwal baru ditambahkan')
            && str_contains($toast['message'], '1 jadwal diperbarui')
            && str_contains($toast['message'], 'Jadwal lain tetap tersimpan'));

    expect($existingSchedule->refresh())
        ->check_in->toBe('09:00:00')
        ->check_out->toBe('15:00:00')
        ->standard_work_hours->toBe('7.5');
    $this->assertModelExists($unchangedSchedule);
    $this->assertDatabaseHas('special_work_schedules', [
        'name' => 'Ramadan 2027',
        'schedule_profile' => 'security',
        'shift' => 'night',
        'check_in' => '20:00:00',
        'check_out' => '08:00:00',
        'check_out_day_offset' => 1,
    ]);
    $this->assertDatabaseCount('special_work_schedules', 3);
});

test('ramadan import accepts the canonical workbook break columns', function () {
    $developer = User::factory()->create(['role' => 8]);
    $file = UploadedFile::fake()->createWithContent(
        'jadwal-ramadan-format-baku.xlsx',
        specialScheduleWorkbook([
            [
                'Ramadan Baku 2027',
                '2027-02-10',
                '2027-03-10',
                'Produksi / Umum',
                'Minggu - Kamis',
                'Shift pagi',
                '08:00',
                '17:00',
                0,
                8,
                4,
                '',
                'Format baku',
                1,
                '11:30',
                '12:30',
                '',
                '',
            ],
        ]),
    );

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.special-work-schedules.import'), [
            'schedule_file' => $file,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $schedule = SpecialWorkSchedule::query()
        ->with('breaks')
        ->where('name', 'Ramadan Baku 2027')
        ->firstOrFail();

    expect($schedule->standard_work_hours)->toBe('8.0')
        ->and($schedule->breaks)->toHaveCount(1);
    expect($schedule->breaks->first())
        ->break_out->toBe('11:30:00')
        ->break_in->toBe('12:30:00');
});

test('non admins cannot download or import the schedule guide', function () {
    $nonAdmin = User::factory()->create(['role' => 4]);
    $admin = User::factory()->create(['role' => 5]);

    $this->actingAs($nonAdmin)
        ->get(route('admin.attendance.schedule-guide.download'))
        ->assertForbidden();
    $this->actingAs($admin)
        ->post(route('admin.developer-settings.special-work-schedules.import'))
        ->assertForbidden();
    $this->actingAs($admin)
        ->get(route('admin.developer-settings.special-work-schedules.template'))
        ->assertForbidden();
});

test('developer can edit an uploaded ramadan schedule down to two breaks', function () {
    $developer = User::factory()->create(['role' => 8]);
    $schedule = SpecialWorkSchedule::factory()->create([
        'name' => 'Ramadan 2027',
        'starts_on' => '2027-02-10',
        'ends_on' => '2027-03-10',
        'schedule_profile' => 'general',
        'day_type' => 'sunday_thursday',
        'shift' => 'day',
        'check_in' => '08:00:00',
        'check_out' => '16:00:00',
        'check_out_day_offset' => 0,
        'standard_work_hours' => 7.5,
        'expected_punch_count' => 4,
    ]);
    $schedule->breaks()->createMany([
        ['sequence' => 1, 'break_out' => '11:00', 'break_in' => '12:00'],
        ['sequence' => 2, 'break_out' => '11:30', 'break_in' => '12:30'],
        ['sequence' => 3, 'break_out' => '12:00', 'break_in' => '13:00'],
    ]);

    $this->actingAs($developer)
        ->put(route('admin.developer-settings.special-work-schedules.update', $schedule), [
            'name' => 'Ramadan 2027',
            'company_id' => null,
            'directorate_id' => null,
            'department_id' => null,
            'starts_on' => '2027-02-10',
            'ends_on' => '2027-03-10',
            'schedule_profile' => 'general',
            'day_type' => 'sunday_thursday',
            'shift' => 'day',
            'check_in' => '08:00',
            'check_out' => '16:00',
            'check_out_day_offset' => 0,
            'standard_work_hours' => 7.5,
            'expected_punch_count' => 4,
            'overtime_starts_at' => '16:00',
            'overtime_ends_at' => '18:00',
            'breaks' => [
                ['break_out' => '11:00', 'break_in' => '12:00'],
                ['break_out' => '12:00', 'break_in' => '13:00'],
            ],
            'notes' => 'Dikurangi menjadi dua kelompok.',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $schedule->refresh()->load('breaks');

    expect($schedule->breaks)->toHaveCount(2)
        ->and($schedule->breaks->pluck('break_out')->all())
        ->toBe(['11:00:00', '12:00:00']);
});

test('ramadan period upload replaces three break groups with two', function () {
    $developer = User::factory()->create(['role' => 8]);
    $threeBreaks = UploadedFile::fake()->createWithContent(
        'ramadan-three-breaks.xlsx',
        ramadanPeriodWorkbook('Ramadan 2027', '2027-02-10', '2027-03-10', [
            ['Produksi / Umum', 'Minggu - Kamis', 'Shift pagi', '08:00', '16:00', 0, 7.5, 4, '', '', 1, '11:00', '12:00', '16:00', '18:00'],
            ['Produksi / Umum', 'Minggu - Kamis', 'Shift pagi', '08:00', '16:00', 0, 7.5, 4, '', '', 2, '11:30', '12:30', '16:00', '18:00'],
            ['Produksi / Umum', 'Minggu - Kamis', 'Shift pagi', '08:00', '16:00', 0, 7.5, 4, '', '', 3, '12:00', '13:00', '16:00', '18:00'],
        ]),
    );

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.special-work-schedules.import'), [
            'schedule_file' => $threeBreaks,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $schedule = SpecialWorkSchedule::query()
        ->with('breaks')
        ->where('name', 'Ramadan 2027')
        ->firstOrFail();

    expect($schedule->breaks)->toHaveCount(3);

    $twoBreaks = UploadedFile::fake()->createWithContent(
        'ramadan-two-breaks.xlsx',
        ramadanPeriodWorkbook('Ramadan 2027', '2027-02-10', '2027-03-10', [
            ['Produksi / Umum', 'Minggu - Kamis', 'Shift pagi', '08:00', '16:00', 0, 7.5, 4, '', '', 2, '12:00', '13:00', '16:00', '18:00'],
            ['Produksi / Umum', 'Minggu - Kamis', 'Shift pagi', '08:00', '16:00', 0, 7.5, 4, '', '', 1, '11:00', '12:00', '16:00', '18:00'],
        ]),
    );

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.special-work-schedules.import'), [
            'schedule_file' => $twoBreaks,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $breaks = $schedule->refresh()->load('breaks')->breaks;

    expect($breaks)->toHaveCount(2)
        ->and($breaks->pluck('break_out')->all())->toBe(['11:00:00', '12:00:00']);
});

test('ramadan period upload requires a break group for general schedules', function () {
    $developer = User::factory()->create(['role' => 8]);
    $file = UploadedFile::fake()->createWithContent(
        'ramadan-without-break.xlsx',
        ramadanPeriodWorkbook('Ramadan 2027', '2027-02-10', '2027-03-10', [
            ['Produksi / Umum', 'Minggu - Kamis', 'Shift pagi', '08:00', '16:00', 0, 7.5, 4, '', '', '', '', '', '16:00', '18:00'],
        ]),
    );

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.special-work-schedules.import'), [
            'schedule_file' => $file,
        ])
        ->assertSessionHasErrors('schedule_file');
});

test('developer can download the dedicated ramadan upload template', function () {
    $developer = User::factory()->create(['role' => 8]);
    $response = $this->actingAs($developer)
        ->get(route('admin.developer-settings.special-work-schedules.template'))
        ->assertOk()
        ->assertDownload('Template Upload Jadwal Ramadan.xlsx');
    $path = tempnam(sys_get_temp_dir(), 'ramadan-template-');
    file_put_contents($path, $response->baseResponse->getContent());
    $archive = new ZipArchive;

    expect($archive->open($path))->toBeTrue();
    $workbookXml = (string) $archive->getFromName('xl/workbook.xml');
    $ramadanSheetXml = (string) $archive->getFromName('xl/worksheets/sheet4.xml');
    $archive->close();
    unlink($path);

    expect($workbookXml)
        ->toContain('Petunjuk', 'Jadwal Ramadan', 'Contoh', 'Referensi')
        ->and($ramadanSheetXml)
        ->toContain(
            'Nama Periode',
            'Tanggal Mulai',
            'Tanggal Selesai',
            'Urutan Istirahat',
            'Jam Lembur Mulai',
            'Salinan jadwal reguler',
            'QC Aging',
            '23:00',
        )
        ->and(substr_count($ramadanSheetXml, 'Salinan jadwal reguler'))->toBe(33);
});

/**
 * @param  list<array<int, string|int|float>>  $rows
 */
function specialScheduleWorkbook(array $rows): string
{
    $headers = [
        'Nama Periode',
        'Tanggal Mulai',
        'Tanggal Selesai',
        'Profile',
        'Tipe Hari',
        'Shift',
        'Jam Masuk',
        'Jam Keluar',
        'Akhir Shift',
        'Jam Kerja',
        'Jumlah Punch',
        'Company',
        'Catatan',
        'Urutan Istirahat',
        'Keluar Istirahat',
        'Masuk Istirahat',
        'Jam Lembur Mulai',
        'Jam Lembur Selesai',
    ];
    $sheetRows = [
        specialScheduleWorkbookRow(1, ['JADWAL PERUBAHAN / RAMADAN']),
        specialScheduleWorkbookRow(2, ['Isi jadwal khusus pada tabel di bawah.']),
        specialScheduleWorkbookRow(5, $headers),
    ];

    foreach ($rows as $index => $row) {
        $sheetRows[] = specialScheduleWorkbookRow($index + 6, $row);
    }

    $worksheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        .'<sheetData>'.implode('', $sheetRows).'</sheetData></worksheet>';
    $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
        .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        .'<sheets><sheet name="Jadwal Kerja" sheetId="1" r:id="rId1"/></sheets></workbook>';
    $relationships = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" '
        .'Target="worksheets/sheet1.xml"/></Relationships>';
    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        .'<Default Extension="xml" ContentType="application/xml"/>'
        .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        .'</Types>';
    $rootRelationships = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" '
        .'Target="xl/workbook.xml"/></Relationships>';
    $path = tempnam(sys_get_temp_dir(), 'schedule-guide-');
    $archive = new ZipArchive;
    $archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $archive->addFromString('[Content_Types].xml', $contentTypes);
    $archive->addFromString('_rels/.rels', $rootRelationships);
    $archive->addFromString('xl/workbook.xml', $workbook);
    $archive->addFromString('xl/_rels/workbook.xml.rels', $relationships);
    $archive->addFromString('xl/worksheets/sheet1.xml', $worksheet);
    $archive->close();
    $content = file_get_contents($path);
    unlink($path);

    return $content;
}

/**
 * @param  list<array<int, string|int|float>>  $rows
 */
function ramadanPeriodWorkbook(
    string $name,
    string $startsOn,
    string $endsOn,
    array $rows,
): string {
    $headers = [
        'Profile',
        'Tipe Hari',
        'Shift',
        'Jam Masuk',
        'Jam Keluar',
        'Akhir Shift',
        'Jam Kerja',
        'Jumlah Punch',
        'Company',
        'Catatan',
        'Urutan Istirahat',
        'Keluar Istirahat',
        'Masuk Istirahat',
        'Jam Lembur Mulai',
        'Jam Lembur Selesai',
    ];
    $sheetRows = [
        specialScheduleWorkbookRow(1, ['JADWAL RAMADAN']),
        specialScheduleWorkbookRow(3, ['Nama Periode', $name]),
        specialScheduleWorkbookRow(4, ['Tanggal Mulai', $startsOn]),
        specialScheduleWorkbookRow(5, ['Tanggal Selesai', $endsOn]),
        specialScheduleWorkbookRow(7, $headers),
    ];

    foreach ($rows as $index => $row) {
        $sheetRows[] = specialScheduleWorkbookRow($index + 8, $row);
    }
    $sheetRows[] = specialScheduleWorkbookRow(
        count($rows) + 8,
        array_fill(0, count($headers), ''),
    );

    $worksheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        .'<sheetData>'.implode('', $sheetRows).'</sheetData></worksheet>';
    $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
        .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        .'<sheets><sheet name="Jadwal Ramadan" sheetId="1" r:id="rId1"/></sheets></workbook>';
    $relationships = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" '
        .'Target="worksheets/sheet1.xml"/></Relationships>';
    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        .'<Default Extension="xml" ContentType="application/xml"/>'
        .'<Override PartName="/xl/workbook.xml" '
        .'ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        .'<Override PartName="/xl/worksheets/sheet1.xml" '
        .'ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        .'</Types>';
    $rootRelationships = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        .'<Relationship Id="rId1" '
        .'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" '
        .'Target="xl/workbook.xml"/></Relationships>';
    $path = tempnam(sys_get_temp_dir(), 'ramadan-period-');
    $archive = new ZipArchive;
    $archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $archive->addFromString('[Content_Types].xml', $contentTypes);
    $archive->addFromString('_rels/.rels', $rootRelationships);
    $archive->addFromString('xl/workbook.xml', $workbook);
    $archive->addFromString('xl/_rels/workbook.xml.rels', $relationships);
    $archive->addFromString('xl/worksheets/sheet1.xml', $worksheet);
    $archive->close();
    $content = file_get_contents($path);
    unlink($path);

    return $content;
}

/**
 * @param  array<int, string|int|float>  $values
 */
function specialScheduleWorkbookRow(int $rowNumber, array $values): string
{
    $cells = '';

    foreach ($values as $index => $value) {
        $reference = specialScheduleColumn($index + 1).$rowNumber;
        $escaped = htmlspecialchars((string) $value, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $cells .= is_int($value) || is_float($value)
            ? '<c r="'.$reference.'"><v>'.$value.'</v></c>'
            : '<c r="'.$reference.'" t="inlineStr"><is><t>'.$escaped.'</t></is></c>';
    }

    return '<row r="'.$rowNumber.'">'.$cells.'</row>';
}

function specialScheduleColumn(int $number): string
{
    $column = '';

    while ($number > 0) {
        $number--;
        $column = chr(65 + ($number % 26)).$column;
        $number = intdiv($number, 26);
    }

    return $column;
}

function excelSerial(string $date): float
{
    return (float) CarbonImmutable::parse('1899-12-30')->diffInDays(
        CarbonImmutable::parse($date),
    );
}
