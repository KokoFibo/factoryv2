<?php

namespace App\Console\Commands;

use App\Models\LegacyPayrollImportGroup;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;
use ZipArchive;

#[Signature('payroll-history:purge {--dry-run : Tampilkan data yang akan dihapus tanpa menghapus} {--backup : Buat backup ZIP sebelum menghapus} {--force : Lewati konfirmasi interaktif}')]
#[Description('Hapus seluruh arsip payroll historis, database, file upload, dan export PPh 21')]
class PurgeLegacyPayrollArchive extends Command
{
    public function handle(): int
    {
        $activeGroups = LegacyPayrollImportGroup::query()
            ->whereIn('status', [
                LegacyPayrollImportGroup::STATUS_QUEUED,
                LegacyPayrollImportGroup::STATUS_PROCESSING,
            ])
            ->count();

        if ($activeGroups > 0) {
            $this->error(
                "Tidak dapat purge: masih ada {$activeGroups} proses import yang queued/processing.",
            );

            return self::FAILURE;
        }

        $uploadFiles = Storage::disk('local')->files('legacy-payroll-imports');
        $exportFiles = collect(Storage::disk('local')->files('exports'))
            ->filter(fn (string $path): bool => str_starts_with(
                basename($path),
                'rekap-pph21-dibayar-',
            ) && str_ends_with(mb_strtolower($path), '.xlsx'))
            ->values()
            ->all();
        $counts = [
            'groups' => DB::table('legacy_payroll_import_groups')->count(),
            'batches' => DB::table('legacy_payroll_batches')->count(),
            'records' => DB::table('legacy_payroll_records')->count(),
            'upload_files' => count($uploadFiles),
            'export_files' => count($exportFiles),
        ];

        $this->table(
            ['Data', 'Jumlah'],
            [
                ['Import groups', $counts['groups']],
                ['Payroll batches', $counts['batches']],
                ['Payroll records', $counts['records']],
                ['File upload', $counts['upload_files']],
                ['File export PPh 21', $counts['export_files']],
            ],
        );

        if ($this->option('dry-run')) {
            $this->info('Dry-run selesai. Tidak ada data atau file yang dihapus.');

            return self::SUCCESS;
        }

        if (! $this->option('force')) {
            $confirmation = trim((string) $this->ask(
                'Ketik HAPUS SEMUA ARSIP PAYROLL untuk melanjutkan',
            ));

            if ($confirmation !== 'HAPUS SEMUA ARSIP PAYROLL') {
                $this->error('Purge dibatalkan.');

                return self::FAILURE;
            }
        }

        $backupPath = null;

        if ($this->option('backup')) {
            try {
                $backupPath = $this->createBackup($uploadFiles, $exportFiles);
                $this->info('Backup dibuat: '.$backupPath);
            } catch (Throwable $exception) {
                report($exception);
                $this->error('Backup gagal dibuat. Purge dibatalkan. '.$exception->getMessage());

                return self::FAILURE;
            }
        }

        DB::transaction(function (): void {
            DB::table('legacy_payroll_records')->delete();
            DB::table('legacy_payroll_batches')->delete();
            DB::table('legacy_payroll_import_groups')->delete();
        });

        $failedFiles = [];

        foreach ([...$uploadFiles, ...$exportFiles] as $path) {
            try {
                if (Storage::disk('local')->exists($path) && ! Storage::disk('local')->delete($path)) {
                    $failedFiles[] = $path;
                }
            } catch (Throwable) {
                $failedFiles[] = $path;
            }
        }

        Log::info('Legacy payroll archive purged.', [
            'counts' => $counts,
            'failed_files' => count($failedFiles),
            'backup' => $backupPath,
        ]);

        $this->info(
            "Purge selesai: {$counts['records']} record, {$counts['batches']} batch, "
            ."{$counts['groups']} group, dan "
            .($counts['upload_files'] + $counts['export_files'])
            .' file diproses.',
        );

        if ($failedFiles !== []) {
            $this->error('Sebagian file gagal dihapus:');

            foreach ($failedFiles as $path) {
                $this->line(' - '.$path);
            }

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $uploadFiles
     * @param  list<string>  $exportFiles
     */
    private function createBackup(array $uploadFiles, array $exportFiles): string
    {
        Storage::disk('local')->makeDirectory('backups');
        $filename = 'payroll-history-backup-'.now()->format('Ymd-His').'.zip';
        $relativePath = 'backups/'.$filename;
        $absolutePath = Storage::disk('local')->path($relativePath);
        $archive = new ZipArchive;

        if ($archive->open($absolutePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('File backup ZIP tidak dapat dibuat.');
        }

        try {
            $archive->addFromString(
                'data/legacy_payroll_import_groups.json',
                json_encode(DB::table('legacy_payroll_import_groups')->get(), JSON_THROW_ON_ERROR),
            );
            $archive->addFromString(
                'data/legacy_payroll_batches.json',
                json_encode(DB::table('legacy_payroll_batches')->get(), JSON_THROW_ON_ERROR),
            );
            $archive->addFromString(
                'data/legacy_payroll_records.json',
                json_encode(DB::table('legacy_payroll_records')->get(), JSON_THROW_ON_ERROR),
            );

            foreach ($uploadFiles as $path) {
                $archive->addFile(
                    Storage::disk('local')->path($path),
                    'files/legacy-payroll-imports/'.basename($path),
                );
            }

            foreach ($exportFiles as $path) {
                $archive->addFile(
                    Storage::disk('local')->path($path),
                    'files/exports/'.basename($path),
                );
            }
        } finally {
            $archive->close();
        }

        return $absolutePath;
    }
}
