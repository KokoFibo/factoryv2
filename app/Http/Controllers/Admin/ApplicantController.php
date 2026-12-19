<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ApplicantStatus;
use App\Http\Controllers\Controller;
use App\Models\ApplicantAcceptanceEvent;
use App\Models\ApplicantData;
use App\Models\Karyawan;
use App\Support\Payroll\ApplicantAcceptanceService;
use App\Support\Payroll\ApplicantFileStorage;
use App\Support\Payroll\ApplicantLifecycleService;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ApplicantController extends Controller
{
    private const PER_PAGE_OPTIONS = [10, 25, 50, 100];

    private const SORTABLE_FIELDS = [
        'applicant_id',
        'nama',
        'email',
        'created_at',
        'recruitment_status',
    ];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ApplicantFileStorage $files,
        private readonly ApplicantAcceptanceService $acceptance,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('manage-payroll');

        $filters = $this->filterState($request);
        $applicants = $this->companyQuery()
            ->with('company:id,code,name')
            ->withCount('files')
            ->when($filters['search'] !== '', function (Builder $query) use ($filters): void {
                $search = $filters['search'];
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('nama', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('applicant_id', 'like', "%{$search}%")
                        ->orWhere('hp', 'like', "%{$search}%")
                        ->orWhere('no_identitas', 'like', "%{$search}%");
                });
            })
            ->when(
                $filters['status'] !== '',
                fn (Builder $query) => $query->where('recruitment_status', $filters['status']),
            )
            ->when(
                $filters['education'] !== '',
                fn (Builder $query) => $query->where('pendidikan', $filters['education']),
            )
            ->when(
                $filters['gender'] !== '',
                fn (Builder $query) => $query->where('gender', $filters['gender']),
            )
            ->when(
                $filters['dateFrom'] !== '',
                fn (Builder $query) => $query->whereDate('created_at', '>=', $filters['dateFrom']),
            )
            ->when(
                $filters['dateTo'] !== '',
                fn (Builder $query) => $query->whereDate('created_at', '<=', $filters['dateTo']),
            )
            ->orderBy($filters['sortField'], $filters['sortDirection'])
            ->when(
                $filters['sortField'] !== 'created_at',
                fn (Builder $query) => $query->orderByDesc('created_at'),
            )
            ->orderByDesc('id')
            ->paginate($filters['perPage'])
            ->withQueryString();
        $undoEvents = ApplicantAcceptanceEvent::query()
            ->whereIn('applicant_id', $applicants->pluck('id'))
            ->where('integration_status', 'completed')
            ->whereNull('undone_at')
            ->where('undo_deadline_at', '>=', now())
            ->latest('accepted_at')
            ->get()
            ->unique('applicant_id')
            ->keyBy('applicant_id');

        $applicants->through(function (ApplicantData $applicant) use ($undoEvents): array {
            $undoEvent = $undoEvents->get($applicant->id);

            return [
                'id' => $applicant->id,
                'applicant_id' => $applicant->applicant_id,
                'nama' => $applicant->nama,
                'email' => $applicant->email,
                'hp' => $applicant->hp,
                'gender' => $applicant->gender,
                'education' => $applicant->pendidikan,
                'company' => $applicant->company?->name,
                'status' => $applicant->recruitment_status?->value ?? ApplicantStatus::Applied->value,
                'status_label' => ($applicant->recruitment_status ?? ApplicantStatus::Applied)->label(),
                'status_severity' => ($applicant->recruitment_status ?? ApplicantStatus::Applied)->severity(),
                'files_count' => $applicant->files_count,
                'created_at' => $applicant->created_at?->format('Y-m-d H:i'),
                'undo_acceptance' => $undoEvent ? [
                    'event_id' => $undoEvent->id,
                    'deadline' => $undoEvent->undo_deadline_at?->toIso8601String(),
                ] : null,
            ];
        });

        return Inertia::render('ApplicantIndex', [
            'applicants' => $applicants,
            'filters' => $filters,
            'statuses' => ApplicantStatus::options(),
            'filterOptions' => [
                'genders' => ['Laki-laki', 'Perempuan'],
                'educations' => [
                    'Tidak Bersekolah', 'SD', 'SMP', 'SMA/SMK',
                    'D1', 'D2', 'D3', 'D4', 'S1', 'S2', 'S3',
                ],
                'perPage' => self::PER_PAGE_OPTIONS,
            ],
        ]);
    }

    public function show(ApplicantData $applicant): Response
    {
        Gate::authorize('manage-payroll');
        $this->ensureApplicantIsInCompany($applicant);

        $applicant->load(['company:id,code,name', 'files' => fn ($query) => $query->orderBy('id')]);
        $latestAcceptance = ApplicantAcceptanceEvent::query()
            ->where('applicant_id', $applicant->id)
            ->latest('accepted_at')
            ->first();
        $undoAcceptance = $this->acceptance->latestUndoable($applicant);

        return Inertia::render('ApplicantShow', [
            'applicant' => [
                ...$applicant->only([
                    'id', 'applicant_id', 'nama', 'email', 'hp', 'telp',
                    'tempat_lahir', 'gender', 'status_pernikahan', 'golongan_darah',
                    'agama', 'etnis', 'ptkp', 'no_npwp', 'nama_contact_darurat',
                    'contact_darurat_1', 'hubungan_1', 'nama_contact_darurat_2',
                    'contact_darurat_2', 'hubungan_2', 'jenis_identitas',
                    'no_identitas', 'alamat_identitas', 'alamat_tinggal_sekarang',
                    'nama_bank', 'nomor_rekening', 'pendidikan', 'jurusan', 'nama_kampus', 'created_at',
                ]),
                'tgl_lahir' => $applicant->tgl_lahir?->toDateString(),
                'company' => $applicant->company?->name,
                'status' => $applicant->recruitment_status?->value ?? ApplicantStatus::Applied->value,
                'status_label' => ($applicant->recruitment_status ?? ApplicantStatus::Applied)->label(),
                'status_severity' => ($applicant->recruitment_status ?? ApplicantStatus::Applied)->severity(),
                'files' => $applicant->files->map(fn ($file): array => [
                    'id' => $file->id,
                    'type' => $file->type,
                    'type_label' => $this->documentLabel($file->type),
                    'original_name' => $file->originalName,
                    'url' => $this->files->sourceUrl($file),
                ])->values(),
            ],
            'statuses' => ApplicantStatus::options(),
            'acceptance' => $latestAcceptance ? [
                'employee_nip' => $latestAcceptance->employee_nip,
                'presensi_user_id' => $latestAcceptance->presensi_user_id,
                'accepted_at' => $latestAcceptance->accepted_at?->toIso8601String(),
                'undo_deadline_at' => $latestAcceptance->undo_deadline_at?->toIso8601String(),
                'undone_at' => $latestAcceptance->undone_at?->toIso8601String(),
                'integration_status' => $latestAcceptance->integration_status,
            ] : null,
            'undoAcceptance' => $undoAcceptance ? [
                'deadline' => $undoAcceptance->undo_deadline_at?->toIso8601String(),
            ] : null,
        ]);
    }

    public function updateStatus(
        Request $request,
        ApplicantData $applicant,
        ApplicantLifecycleService $lifecycle,
    ): RedirectResponse {
        Gate::authorize('manage-payroll');
        $this->ensureApplicantIsInCompany($applicant);

        $validated = $request->validate([
            'status' => ['required', Rule::enum(ApplicantStatus::class)],
        ]);
        $status = ApplicantStatus::from($validated['status']);
        $result = $lifecycle->updateStatus($applicant, $status, $request->user());
        $acceptance = $result instanceof Karyawan
            ? ApplicantAcceptanceEvent::query()
                ->where('applicant_id', $applicant->id)
                ->latest('accepted_at')
                ->first()
            : null;

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Status applicant diperbarui',
            'message' => $result instanceof Karyawan
                ? "{$applicant->nama} diterima sebagai karyawan NIP {$result->nip}. "
                    ."Akun Presensi {$result->email} siap digunakan. Undo tersedia sampai "
                    .$acceptance?->undo_deadline_at?->format('d-m-Y H:i').'.'
                : "Status {$applicant->nama} sekarang {$status->label()}.",
        ]);
    }

    public function undoAcceptance(
        Request $request,
        ApplicantData $applicant,
    ): RedirectResponse {
        Gate::authorize('manage-payroll');
        $this->ensureApplicantIsInCompany($applicant);

        $event = $this->acceptance->undo($applicant, $request->user());

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Penerimaan applicant dibatalkan',
            'message' => "{$applicant->nama} dikembalikan ke status "
                .ApplicantStatus::from($event->previous_status)->label()
                .'. Data yang dibuat pada proses acceptance sudah dibersihkan.',
        ]);
    }

    public function destroy(
        Request $request,
        ApplicantData $applicant,
        ApplicantLifecycleService $lifecycle,
    ): RedirectResponse {
        Gate::authorize('delete-applicants');
        $this->ensureApplicantIsInCompany($applicant);

        $name = $applicant->nama ?: $applicant->applicant_id;
        $lifecycle->delete($applicant, $request->user());

        return redirect()
            ->route('admin.applicants.index')
            ->with('toast', [
                'type' => 'success',
                'title' => 'Applicant dihapus',
                'message' => "Data dan seluruh gambar {$name} sudah dihapus permanen.",
            ]);
    }

    private function companyQuery(): Builder
    {
        $code = $this->tenant->tenantCode();

        abort_if($code === null, 503, 'TENANT_CODE belum dikonfigurasi.');

        return ApplicantData::query()->forCompanyCode($code);
    }

    private function ensureApplicantIsInCompany(ApplicantData $applicant): void
    {
        $code = $this->tenant->tenantCode();

        abort_if(
            $code === null || ! $this->companyQuery()->whereKey($applicant->id)->exists(),
            404,
        );
    }

    /**
     * @return array{
     *     search: string,
     *     status: string,
     *     gender: string,
     *     education: string,
     *     dateFrom: string,
     *     dateTo: string,
     *     perPage: int,
     *     sortField: string,
     *     sortDirection: string
     * }
     */
    private function filterState(Request $request): array
    {
        $perPage = $request->integer('perPage', 10);
        $sortField = (string) $request->query('sortField', 'created_at');
        $sortDirection = strtolower((string) $request->query('sortDirection', 'desc'));

        return [
            'search' => trim((string) $request->query('search', '')),
            'status' => (string) $request->query('status', ''),
            'gender' => (string) $request->query('gender', ''),
            'education' => (string) $request->query('education', ''),
            'dateFrom' => (string) $request->query('dateFrom', ''),
            'dateTo' => (string) $request->query('dateTo', ''),
            'perPage' => in_array($perPage, self::PER_PAGE_OPTIONS, true) ? $perPage : 10,
            'sortField' => in_array($sortField, self::SORTABLE_FIELDS, true) ? $sortField : 'created_at',
            'sortDirection' => in_array($sortDirection, ['asc', 'desc'], true) ? $sortDirection : 'desc',
        ];
    }

    private function documentLabel(?string $type): string
    {
        return config("payroll.applicant_document_labels.{$type}", ucfirst((string) ($type ?: 'Dokumen')));
    }
}
