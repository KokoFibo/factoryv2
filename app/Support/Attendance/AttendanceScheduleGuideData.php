<?php

namespace App\Support\Attendance;

class AttendanceScheduleGuideData
{
    public function __construct(
        private ?RegularWorkScheduleResolver $regularWorkScheduleResolver = null,
        private ?AttendancePolicySettings $policySettings = null,
    ) {}

    /**
     * @return list<array{
     *     key: string,
     *     label: string,
     *     review_required: bool,
     *     notice: string|null,
     *     days: list<array{
     *         key: string,
     *         label: string,
     *         shifts: list<array{
     *             key: string,
     *             label: string,
     *             time: string,
     *             break: string,
     *             standard_hours: float,
     *             punch_count: int,
     *             note: string
     *         }>
     *     }>
     * }>
     */
    public function profiles(): array
    {
        $profiles = config('attendance.profiles', []);
        $days = [
            'sunday_thursday' => 'Minggu - Kamis',
            'friday' => 'Jumat',
            'saturday' => 'Sabtu',
        ];
        $shifts = [
            'day' => 'Shift pagi',
            'night' => 'Shift malam',
        ];
        $result = [];

        foreach ($profiles as $profileKey => $profile) {
            if (! is_array($profile)) {
                continue;
            }

            $profileDays = [];

            foreach ($days as $dayKey => $dayLabel) {
                $profileShifts = [];

                foreach ($shifts as $shiftKey => $shiftLabel) {
                    $shift = data_get($profile, "days.{$dayKey}.{$shiftKey}");

                    if (! is_array($shift)) {
                        continue;
                    }

                    $regularSchedule = $this->regularWorkScheduleResolver?->findFor(
                        $profileKey,
                        $dayKey,
                        $shiftKey,
                        now()->toImmutable()->startOfDay(),
                    );

                    if ($regularSchedule !== null) {
                        $shift = [
                            'check_in' => substr((string) $regularSchedule->check_in, 0, 5),
                            'check_out' => substr((string) $regularSchedule->check_out, 0, 5),
                            'check_out_day_offset' => $regularSchedule->check_out_day_offset,
                            'standard_hours' => (float) $regularSchedule->standard_work_hours,
                            'break_rules' => $regularSchedule->breaks->map(fn ($break): array => [
                                'out' => substr((string) $break->break_out, 0, 5),
                                'in' => substr((string) $break->break_in, 0, 5),
                            ])->values()->all(),
                        ];
                    }

                    $profileShifts[] = [
                        'key' => $shiftKey,
                        'label' => $shiftLabel,
                        'time' => $this->timeRange($shift),
                        'break' => $this->breakLabel($shift),
                        'standard_hours' => (float) ($shift['standard_hours'] ?? 8),
                        'punch_count' => (int) ($profile['expected_punch_count'] ?? 4),
                        'note' => $this->shiftNote($profileKey, $dayKey, $shiftKey),
                    ];
                }

                if ($profileShifts !== []) {
                    $profileDays[] = [
                        'key' => $dayKey,
                        'label' => $dayLabel,
                        'shifts' => $profileShifts,
                    ];
                }
            }

            $result[] = [
                'key' => $profileKey,
                'label' => (string) ($profile['label'] ?? $profileKey),
                'review_required' => (bool) ($profile['requires_review'] ?? false),
                'notice' => $profile['review_note'] ?? null,
                'days' => $this->mergeEquivalentDays($profileKey, $profileDays),
            ];
        }

        return $result;
    }

    /**
     * @param  list<array<string, mixed>>  $days
     * @return list<array<string, mixed>>
     */
    private function mergeEquivalentDays(string $profile, array $days): array
    {
        if ($profile !== 'security') {
            return $days;
        }

        $weekday = collect($days)->firstWhere('key', 'sunday_thursday');
        $friday = collect($days)->firstWhere('key', 'friday');

        if ($weekday === null || $friday === null || $weekday['shifts'] !== $friday['shifts']) {
            return $days;
        }

        $merged = [];

        foreach ($days as $day) {
            if ($day['key'] === 'sunday_thursday') {
                $merged[] = [
                    ...$day,
                    'key' => 'sunday_friday',
                    'label' => 'Minggu - Jumat',
                ];

                continue;
            }

            if ($day['key'] !== 'friday') {
                $merged[] = $day;
            }
        }

        return $merged;
    }

    /**
     * @return list<array{
     *     title: string,
     *     items: list<array{title: string, value: string, description: string}>
     * }>
     */
    public function requirements(): array
    {
        $tolerance = $this->policySettings?->toleranceMinutes()
            ?? (int) config('attendance.tolerance_minutes');
        $breakGrace = (int) config('attendance.break_window_grace_minutes', 45);
        $profiles = $this->profiles();

        return [
            [
                'title' => 'Jadwal reguler dan shift istirahat',
                'items' => [
                    [
                        'title' => 'Produksi / Umum',
                        'value' => '4 punch',
                        'description' => $this->profileScheduleSummary($profiles, 'general'),
                    ],
                    [
                        'title' => 'Security',
                        'value' => '2 punch',
                        'description' => $this->profileScheduleSummary($profiles, 'security'),
                    ],
                    [
                        'title' => 'QC Aging',
                        'value' => '4 punch',
                        'description' => $this->profileScheduleSummary($profiles, 'qc_aging'),
                    ],
                    [
                        'title' => 'Pilihan shift istirahat',
                        'value' => 'Satu shift per hari',
                        'description' => 'Beberapa waktu istirahat pada jadwal adalah pilihan shift istirahat yang berbeda. Karyawan memakai satu pasangan first out dan second in, bukan menjalani semua pilihan istirahat.',
                    ],
                    [
                        'title' => 'Toleransi jendela istirahat',
                        'value' => $breakGrace.' menit',
                        'description' => 'Punch dalam rentang '.$breakGrace.' menit sebelum atau sesudah jendela istirahat masih dapat dipetakan sebagai first out atau second in.',
                    ],
                    [
                        'title' => 'Jadwal khusus',
                        'value' => 'Menggantikan jadwal reguler',
                        'description' => 'Ramadan atau jadwal khusus lain mengganti jam kerja, jam istirahat, batas lembur, dan standar jam kerja selama tanggal periode aktif.',
                    ],
                ],
            ],
            [
                'title' => 'Pemetaan punch berdasarkan jadwal',
                'items' => [
                    [
                        'title' => 'First in',
                        'value' => 'Punch masuk',
                        'description' => 'Punch efektif paling awal dipakai sebagai jam masuk. Waktu datang lebih awal tidak otomatis menjadi lembur.',
                    ],
                    [
                        'title' => 'First out',
                        'value' => 'Keluar istirahat',
                        'description' => 'Punch dipilih dari area shift istirahat yang paling sesuai. Punch di jendela istirahat tidak boleh dipakai sebagai second out.',
                    ],
                    [
                        'title' => 'QC Aging istirahat pagi',
                        'value' => '11:00-11:59',
                        'description' => 'Khusus QC Aging Minggu-Kamis dan Sabtu, first out dan second in pukul 11:00 sampai 11:59 dipetakan sebagai Istirahat 1 11:00-12:00. Mulai 12:00 memakai Istirahat 2 12:00-13:00. Jadwal dan pemetaan Jumat tidak diubah.',
                    ],
                    [
                        'title' => 'Second in',
                        'value' => 'Kembali dari istirahat',
                        'description' => 'Punch dipilih setelah first out dan dipasangkan dengan shift istirahat yang sama.',
                    ],
                    [
                        'title' => 'Second out',
                        'value' => 'Pulang reguler',
                        'description' => 'Punch dipilih dari waktu yang paling dekat dengan jam pulang reguler setelah area istirahat, bukan sekadar urutan punch berikutnya.',
                    ],
                    [
                        'title' => 'Overtime in dan out',
                        'value' => 'Setelah jam reguler',
                        'description' => 'Punch setelah second out dipetakan sebagai pasangan overtime. Pasangan yang tidak lengkap menandai record untuk review.',
                    ],
                    [
                        'title' => 'Dua punch parsial per jam',
                        'value' => 'Jam kerja sementara',
                        'description' => 'Jika karyawan per jam hanya memiliki first in-first out atau second in-second out, jam kerja dihitung dari segmen aktual tanpa potongan keluar cepat tambahan. Hasil dibulatkan ke bawah ke jam penuh pada hari selain Jumat, atau ke bawah per 30 menit pada hari Jumat. Record wajib review.',
                    ],
                    [
                        'title' => 'Pemetaan ambigu',
                        'value' => 'Wajib review',
                        'description' => 'Punch yang tidak dapat ditempatkan pada jadwal atau tidak memiliki pasangan yang jelas tidak dipaksakan ke slot lain.',
                    ],
                ],
            ],
            [
                'title' => 'Keterlambatan dan pembulatan',
                'items' => [
                    [
                        'title' => 'Toleransi masuk dan kembali istirahat',
                        'value' => $tolerance.' menit',
                        'description' => 'Masuk atau kembali istirahat dalam batas toleransi dianggap tepat waktu.',
                    ],
                    [
                        'title' => 'Komponen keterlambatan',
                        'value' => 'Empat pemeriksaan',
                        'description' => 'Sistem menghitung durasi first in terlambat, first out lebih awal, second in terlambat, dan second out lebih awal untuk Produksi/Umum serta QC Aging non-Monthly.',
                    ],
                    [
                        'title' => 'Pembulatan denda',
                        'value' => 'Ke atas per slot',
                        'description' => 'Setiap selisih slot dibulatkan ke atas ke jam penuh, lalu dijumlahkan. Contoh first in 09:53 pada jadwal 08:00 terlambat 1 jam 53 menit menjadi 2 jam; jam kerja 8 - 2 = 6 jam.',
                    ],
                    [
                        'title' => 'Setengah hari',
                        'value' => 'Tanpa keterlambatan',
                        'description' => 'Setengah hari yang diisi secara eksplisit melalui edit memakai selisih jam masuk dan pulang, maksimal setengah standar kerja, tanpa penalti keterlambatan.',
                    ],
                    [
                        'title' => 'QC Aging tanpa second out',
                        'value' => 'Wajib review',
                        'description' => 'Second out pada QC Aging Minggu-Jumat wajib tersedia. Jika kosong, record tetap disimpan sebagai review dan tidak boleh dianggap selesai.',
                    ],
                    [
                        'title' => 'Second out QC Aging (Minggu-Jumat)',
                        'value' => 'Pagi 16:00 - 16:59 dan 17:00 -; Malam 04:00 - 04:59 dan 05:00 -',
                        'description' => 'Khusus QC Aging. Shift pagi: second out 16:00 - 16:59 masuk kelompok 1 atau mulai 17:00 masuk kelompok 2. Shift malam: second out 04:00 - 04:59 masuk kelompok 1 atau mulai 05:00 masuk kelompok 2.',
                    ],
                    [
                        'title' => 'Security pulang lebih awal',
                        'value' => 'Bukan keterlambatan',
                        'description' => 'Pulang lebih awal Security tidak menambah menit keterlambatan, tetapi tetap mempengaruhi syarat bonus shift malam.',
                    ],
                ],
            ],
            [
                'title' => 'Perhitungan jam kerja',
                'items' => [
                    [
                        'title' => 'Produksi / Umum',
                        'value' => 'Maksimal - durasi potongan',
                        'description' => 'Jam kerja reguler memakai batas maksimal jadwal, lalu dikurangi total durasi keterlambatan dan keluar cepat yang sudah dibulatkan ke atas per slot.',
                    ],
                    [
                        'title' => 'Security',
                        'value' => 'Maksimal jadwal tetap',
                        'description' => 'Jam kerja reguler selalu memakai batas maksimal jadwal, termasuk Security Jumat shift pagi 7,5 jam. Keterlambatan dan keluar cepat tidak mengurangi jam kerja reguler. Kelebihan setelah jam pulang dihitung lembur.',
                    ],
                    [
                        'title' => 'QC Aging kelompok 1',
                        'value' => 'Kerja 7 jam',
                        'description' => 'Second out pagi sebelum 17:00 atau malam sebelum 05:00 termasuk kelompok 1 dan dihitung bekerja 7 jam. Jika pasangan overtime tersedia, maksimal 1 jam dipindahkan dari OT ke jam kerja tanpa melewati batas maksimum shift.',
                    ],
                    [
                        'title' => 'QC Aging selain kondisi khusus',
                        'value' => 'Maksimal - durasi potongan',
                        'description' => 'Jam kerja reguler mengikuti maksimum jadwal dan dikurangi durasi keterlambatan atau keluar cepat yang dibulatkan ke atas per slot. Overtime dihitung terpisah sesuai aturan QC Aging.',
                    ],
                    [
                        'title' => 'Kurang dari 4 punch',
                        'value' => 'Wajib review',
                        'description' => 'Produksi/Umum dan QC Aging wajib memiliki first in, first out, second in, dan second out. Jika salah satu dari empat punch tersebut kosong, record wajib review. Security hanya wajib memiliki punch masuk dan keluar.',
                    ],
                ],
            ],
            [
                'title' => 'Perhitungan lembur',
                'items' => [
                    [
                        'title' => 'Pembulatan lembur',
                        'value' => 'Ke bawah per 30 menit',
                        'description' => 'Durasi lembur hanya mengambil slot 30 menit yang lengkap. Kelebihan 29 menit tidak menambah lembur.',
                    ],
                    [
                        'title' => 'Produksi / Umum',
                        'value' => 'Setelah batas lembur',
                        'description' => 'Lembur dimulai dari batas yang lebih akhir antara jam pulang dan overtime start. Second out yang melewati batas juga menghasilkan lembur.',
                    ],
                    [
                        'title' => 'QC Aging shift pagi',
                        'value' => 'Berdasarkan overtime in',
                        'description' => 'Lembur dihitung dari overtime in sampai overtime out, lalu dibulatkan ke slot 30 menit. Bukan selalu dimulai pukul 18:00 atau dipaksa mulai setelah jam pulang reguler. Jika second out juga melewati jam pulang, bagian second out dan pasangan OT dihitung terpisah.',
                    ],
                    [
                        'title' => 'QC Aging shift malam',
                        'value' => '05:00 dan slot 30 menit',
                        'description' => 'Tanpa pasangan overtime, lembur dimulai 05:00. Dengan pasangan, overtime in dibulatkan ke slot 30 menit berikutnya berdasarkan toleransi. Jika second out juga melewati jam pulang, bagian second out dan pasangan OT dihitung terpisah.',
                    ],
                    [
                        'title' => 'QC Aging Sabtu',
                        'value' => 'Pagi 15:00 / malam 03:00',
                        'description' => 'Second out setelah batas kerja Sabtu dihitung lembur. Pasangan overtime in sampai overtime out dihitung terpisah. Jeda antara second out dan overtime in tidak dihitung dan waktu yang tumpang tindih tidak dihitung dua kali.',
                    ],
                    [
                        'title' => 'QC Aging band khusus',
                        'value' => '< 17:00 / < 05:00',
                        'description' => 'Kelompok 1 pagi adalah second out sebelum 17:00 dan kelompok 1 malam adalah sebelum 05:00. Kerja dasar 7 jam. Jika pasangan OT tersedia, maksimal 1 jam dipindahkan dari OT ke kerja; jam kerja dibatasi maksimum shift dan sisa OT tetap OT. Mulai 17:00 atau 05:00 masuk kelompok 2 dan dihitung normal.',
                    ],
                    [
                        'title' => 'Security Sabtu malam',
                        'value' => '00:00-05:00 x2',
                        'description' => 'Lembur sebelum pukul 05:00 dikali dua. Setelah 05:00 dihitung satu kali.',
                    ],
                    [
                        'title' => 'Pasangan overtime tidak lengkap',
                        'value' => 'Wajib review',
                        'description' => 'Overtime in tanpa overtime out atau sebaliknya tidak dianggap final.',
                    ],
                ],
            ],
            [
                'title' => 'Shift malam, Minggu, dan hari libur nasional',
                'items' => [
                    [
                        'title' => 'Bonus shift malam',
                        'value' => '1 jam',
                        'description' => 'Bonus diberikan satu jam untuk shift malam yang memenuhi syarat. Bonus tidak dikali dua pada hari libur.',
                    ],
                    [
                        'title' => 'Keterlambatan menghapus bonus',
                        'value' => 'Semua profile',
                        'description' => 'Semua shift malam kehilangan bonus jika terdapat keterlambatan.',
                    ],
                    [
                        'title' => 'Security checkout malam',
                        'value' => '05:00 / 00:00',
                        'description' => 'Minggu-Jumat wajib checkout minimal 05:00. Sabtu wajib checkout minimal 00:00. Pulang sebelum batas menghapus bonus tetapi tidak menjadi keterlambatan.',
                    ],
                    [
                        'title' => 'QC Aging checkout malam',
                        'value' => 'Sesuai jadwal',
                        'description' => 'Checkout sebelum jam pulang menghapus bonus shift malam.',
                    ],
                    [
                        'title' => 'Minggu',
                        'value' => 'Hari libur berbayar',
                        'description' => 'Minggu otomatis menggunakan perhitungan libur dan jadwal tipe hari Minggu-Kamis.',
                    ],
                    [
                        'title' => 'Hari libur nasional',
                        'value' => 'Jam kerja dan lembur x2',
                        'description' => 'Hasil dasar jam kerja dan lembur dikali dua, lalu dipindahkan ke field kerja libur dan lembur libur.',
                    ],
                    [
                        'title' => 'Penalti pada hari libur',
                        'value' => 'Dikali dua',
                        'description' => 'Satu jam penalti mengurangi dua jam kerja libur.',
                    ],
                    [
                        'title' => 'Pengecualian perusahaan',
                        'value' => 'Mengikuti kalender',
                        'description' => 'Kalender perusahaan dapat menentukan hari libur tetap dibayar sebagai libur atau diperlakukan sebagai hari kerja biasa.',
                    ],
                ],
            ],
            [
                'title' => 'Review, jadwal Ramadan, dan perubahan data',
                'items' => [
                    [
                        'title' => 'Punch duplikat',
                        'value' => 'Tidak otomatis review',
                        'description' => 'Punch berulang dalam jendela waktu dekat disimpan satu kali. Punch tambahan yang tidak terpakai tetap dicatat sebagai ignored punch.',
                    ],
                    [
                        'title' => 'Scan anomaly',
                        'value' => 'Warning atau critical menjadi review',
                        'description' => 'Temuan severity warning atau critical dari scan anomaly otomatis menandai attendance sebagai perlu review.',
                    ],
                    [
                        'title' => 'Penyelesaian review',
                        'value' => 'Tandai benar',
                        'description' => 'Setelah data dikoreksi, admin menandai review selesai dan sistem menyimpan nama, waktu, serta catatan review.',
                    ],
                    [
                        'title' => 'Prioritas jadwal khusus',
                        'value' => 'Paling spesifik',
                        'description' => 'Scope organisasi, profile, tipe hari, shift, dan tanggal mulai terbaru menentukan jadwal khusus yang dipakai.',
                    ],
                    [
                        'title' => 'Perubahan jadwal Ramadan',
                        'value' => 'Hitung ulang',
                        'description' => 'Membuat, mengubah, menghapus, atau mengimpor jadwal Ramadan akan menghitung ulang attendance pada periode terdampak.',
                    ],
                    [
                        'title' => 'Upload dari aplikasi',
                        'value' => 'Developer Settings',
                        'description' => 'Gunakan Developer Settings > Jadwal Kerja. Import memperbarui jadwal dengan kunci yang sama dan tidak menghapus jadwal lain.',
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $profiles
     */
    private function profileScheduleSummary(array $profiles, string $profileKey): string
    {
        $profile = collect($profiles)->firstWhere('key', $profileKey);

        if (! is_array($profile)) {
            return 'Jadwal belum tersedia.';
        }

        $parts = [];

        foreach ($profile['days'] ?? [] as $day) {
            foreach ($day['shifts'] ?? [] as $shift) {
                $parts[] = $day['label'].' '.$shift['label'].': '
                    .$shift['time'].', '.$shift['standard_hours'].' jam reguler, '
                    .$shift['break'].'.';
            }
        }

        return implode(' ', $parts);
    }

    /**
     * @param  array<string, mixed>  $shift
     */
    private function timeRange(array $shift): string
    {
        $checkIn = (string) ($shift['check_in'] ?? '-');
        $checkOut = (string) ($shift['check_out'] ?? '-');
        $dayOffset = (int) ($shift['check_out_day_offset'] ?? 0);

        return $checkIn.' - '.$checkOut.($dayOffset > 0 ? ' (+'.$dayOffset.' hari)' : '');
    }

    /**
     * @param  array<string, mixed>  $shift
     */
    private function breakLabel(array $shift): string
    {
        $rules = $shift['break_rules'] ?? [];

        if (! is_array($rules) || $rules === []) {
            $window = $shift['break_window'] ?? null;

            if (! is_array($window) || count($window) < 2) {
                return 'Tidak ada istirahat';
            }

            return $window[0].' - '.$window[1];
        }

        $labels = [];

        foreach (array_values($rules) as $index => $rule) {
            if (! is_array($rule)) {
                continue;
            }

            $labels[] = 'Istirahat '.($index + 1).': '
                .($rule['out'] ?? '-')
                .' - '
                .($rule['in'] ?? '-');
        }

        return $labels === [] ? 'Tidak ada istirahat' : implode('; ', $labels);
    }

    private function shiftNote(string $profile, string $dayType, string $shift): string
    {
        if ($profile === 'security' && $dayType === 'saturday' && $shift === 'night') {
            return 'Lembur 00:00-05:00 x2, setelah 05:00 x1.';
        }

        if ($profile === 'security') {
            return 'Kelebihan setelah jam pulang dihitung lembur.';
        }

        if ($profile === 'qc_aging') {
            $checkoutCutoff = (string) config(
                "attendance.profiles.qc_aging.early_checkout_cutoffs.{$shift}.time",
                $shift === 'day' ? '16:00' : '23:00',
            );

            if ($dayType === 'saturday') {
                return $shift === 'day'
                    ? '08:00-15:00. Second out setelah 15:00 dihitung lembur. Pasangan OT dihitung terpisah.'
                    : '20:00-03:00. Second out setelah 03:00 dihitung lembur. Pasangan OT dihitung terpisah. Bonus malam tidak berlaku jika pulang sebelum 03:00.';
            }

            return $shift === 'day'
                ? "08:00-17:00, maksimum 7,5 jam. Second out Minggu-Jumat: 16:00-16:59 memakai kelompok 1 atau mulai 17:00 dihitung normal. Kelompok 1 memakai reguler maksimum - 1 jam, ditambah subsidi maksimal 1 jam dari lembur. Checkout sebelum {$checkoutCutoff} dikurangi lagi 1 jam untuk setiap kelipatan keterlambatan checkout, tetapi subsidi tetap diberikan."
                : "20:00-05:00, maksimum 8 jam. Second out Minggu-Jumat: 04:00-04:59 memakai kelompok 1 atau mulai 05:00 dihitung normal. Kelompok 1 memakai reguler maksimum - 1 jam, ditambah subsidi maksimal 1 jam dari lembur. Checkout sebelum {$checkoutCutoff} pada tanggal mulai shift dikurangi lagi 1 jam untuk setiap kelipatan keterlambatan checkout, tetapi subsidi tetap diberikan. Bonus malam tidak diberikan jika terlambat atau checkout sebelum jadwal pulang.";
        }

        return 'Lembur dihitung setelah jam pulang.';
    }
}
