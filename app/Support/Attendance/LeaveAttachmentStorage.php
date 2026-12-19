<?php

namespace App\Support\Attendance;

use App\Models\LeaveRequest;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class LeaveAttachmentStorage
{
    /**
     * @return array{path: string, name: string}
     */
    public function store(UploadedFile $file, LeaveRequest $leaveRequest): array
    {
        $extension = mb_strtolower($file->extension() ?: 'bin');
        $path = $file->storeAs(
            "leave-attachments/{$leaveRequest->id}",
            Str::uuid().'.'.$extension,
            'tenant_s3',
        );

        if (! is_string($path) || $path === '') {
            throw new RuntimeException('Lampiran pengajuan gagal disimpan.');
        }

        return [
            'path' => $path,
            'name' => $file->getClientOriginalName(),
        ];
    }

    public function delete(?string $path): void
    {
        if ($path !== null && $path !== '') {
            foreach ($this->disks() as $disk) {
                if ($disk->exists($path)) {
                    $disk->delete($path);
                }
            }
        }
    }

    public function url(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        foreach ($this->disks() as $disk) {
            try {
                if (! $disk->exists($path)) {
                    continue;
                }

                return $disk->temporaryUrl(
                    $path,
                    now()->addMinutes((int) config('payroll.files.url_ttl_minutes', 10)),
                );
            } catch (Throwable) {
                //
            }
        }

        return null;
    }

    /**
     * @return list<Filesystem>
     */
    private function disks(): array
    {
        return [
            Storage::disk('tenant_s3'),
            Storage::disk('payroll_s3'),
        ];
    }
}
