# Payroll Workspace

Aplikasi internal untuk pengelolaan karyawan, attendance, jadwal kerja, cuti/izin, penyesuaian gaji, payroll period, laporan, dan audit perubahan.

## Stack

- Laravel 13 / PHP 8.3
- Inertia.js v2
- Vue 3, PrimeVue, dan Tailwind CSS
- MySQL
- S3 untuk dokumen karyawan
- Pest untuk pengujian

## Setup Development

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate:fresh --seed
npm install
npm run build
```

Sesuaikan konfigurasi database, S3, dan layanan AI di `.env`. Jangan commit file `.env` atau kredensial.

Untuk pengembangan frontend:

```bash
composer run dev
```

## Pengujian

```bash
php artisan config:clear
php artisan test --compact
```

Test hanya diizinkan berjalan pada database `payroll_test`.

## Role

| Role         |  ID | Akses utama                                                          |
| ------------ | --: | -------------------------------------------------------------------- |
| Supervisor   |   3 | Dipertahankan untuk data lama, tidak memiliki akses aplikasi payroll |
| Manager      |   4 | Dipertahankan untuk data lama, tidak memiliki akses aplikasi payroll |
| Admin        |   5 | Karyawan dan data operasional                                        |
| Senior Admin |   6 | Payroll, laporan, dan penghapusan karyawan                           |
| Super Admin  |   7 | Pengelolaan user selain Developer                                    |
| Developer    |   8 | Akses teknis dan seluruh role                                        |

Hanya Developer yang dapat membuat akun Developer, mengangkat role menjadi Developer, atau mengubah dan menghapus akun Developer.

## Reinstate dan Undo Status

- Reinstate hanya berlaku untuk karyawan `Resigned`; `Blacklist` ditolak.
- Admin ke atas dapat memilih status baru `PKWT` atau `PKWTT` serta tanggal aktif reinstate.
- NIP lama dipertahankan jika tersedia pada database company; layanan PresensiDB dapat menetapkan NIP baru.
- Email karyawan dapat berubah saat reinstate dan akun PresensiDB diaktifkan kembali.
- Histori status, penempatan, kompensasi, integrasi PresensiDB, dan hasil email disimpan pada `karyawan_employment_events`.
- Kesalahan status `Resigned` atau `Blacklist` dapat di-undo maksimal enam jam.

Integrasi memerlukan konfigurasi:

```env
PRESENSI_INTERNAL_URL=http://127.0.0.1:8001/api/v1
PRESENSI_INTERNAL_TOKEN=secret-yang-sama-dengan-presensidb
```

## Konvensi Migration

Proyek masih berada pada tahap development dan menggunakan `migrate:fresh --seed`.

- Schema baru harus ditulis langsung di migration pembuat tabel induk.
- Jangan membuat migration dengan nama `add_*`.
- Perubahan schema lanjutan harus digabungkan ke migration pembuat tabel terkait.
- Migration data yang memang harus berjalan setelah seed tetap boleh berdiri sendiri.

## Area Utama

- `app/Http/Controllers/Admin`: endpoint aplikasi admin.
- `app/Support/Attendance`: import, perhitungan, jadwal, dan koreksi attendance.
- `app/Support/Payroll`: payroll, penyesuaian gaji, audit, dan migrasi karyawan.
- `app/Support/AiSearch`: query planner dan eksekusi pencarian berbasis AI.
- `resources/js/Pages`: halaman Inertia Vue.
- `tests/Feature` dan `tests/Unit`: pengujian Pest.
      <!-- test -->

    php artisan serve --host=127.0.0.1 --port=8000
    php artisan queue:listen --tries=1 --timeout=0
    npm run dev -- --port=5173

    php artisan queue:work
    php artisan test --compact tests/Feature/LeaveWorkflowTest.php tests/Feature/LeaveRequestTest.php tests/Feature/AnnualLeaveTest.php tests/Feature/WebPushSenderTest.php tests/Feature/DeveloperSettingsTest.php

Tidak perlu cron hanya untuk mengirim notifikasi Web Push. Yang diperlukan adalah **queue worker yang berjalan terus**.

Development:

```bash
php artisan queue:work
```

atau jika memakai script project:

```bash
composer run dev
```

Produksi Linux disarankan menggunakan Supervisor, systemd, atau process manager lain:

```ini
[program:factoryv2-worker]
command=php /path/factoryv2/artisan queue:work --sleep=3 --tries=3 --timeout=60
autostart=true
autorestart=true
numprocs=1
user=www-data
redirect_stderr=true
stdout_logfile=/path/factoryv2/storage/logs/worker.log
```

Cron dapat dipakai sebagai alternatif sederhana:

```cron
* * * * * cd /path/factoryv2 && php artisan queue:work --stop-when-empty --max-time=50
```

Namun cara cron ini:

- Dijalankan setiap menit.
- Notifikasi dapat tertunda hingga sekitar 60 detik.
- Lebih sulit mengatur concurrency dan retry.
- Tidak sebaik worker permanen.

Cron tetap diperlukan untuk Laravel Scheduler jika nanti ada tugas terjadwal:

```cron
* * * * * cd /path/project && php artisan schedule:run >> /dev/null 2>&1
```

Tetapi `schedule:run` berbeda dari queue worker.

Ringkasnya:

```text
Web Push notification -> queue worker, bukan cron
Laravel scheduled tasks -> cron untuk schedule:run
```

Jika queue worker tidak berjalan, data cuti tetap tersimpan normal, tetapi notifikasi akan tertahan sampai worker dijalankan
tanda perhitungan baru
