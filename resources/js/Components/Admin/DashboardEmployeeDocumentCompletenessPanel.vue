<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from "vue";
import { useForm, usePage } from "@inertiajs/vue3";
import EmptyState from "@/Components/Admin/EmptyState.vue";
import EmployeeFileGallery from "@/Components/Admin/EmployeeFileGallery.vue";
import SearchFilterToolbar from "@/Components/Admin/SearchFilterToolbar.vue";

const page = usePage();
const scanForm = useForm({});
const status = ref(null);
const statusLoading = ref(false);
const statusError = ref("");
const detailsOpen = ref(false);
const filtersExpanded = ref(false);
const detailsLoading = ref(false);
const detailsError = ref("");
const details = ref({
    data: [],
    page: 1,
    per_page: 10,
    total: 0,
    last_page: 1,
    scanned_at: null,
});
const filters = reactive({
    search: "",
    company: "",
    missing: "",
    condition: "",
    start_date: "",
    end_date: "",
});
const pagination = reactive({
    page: 1,
    rows: 10,
});
const viewDialogVisible = ref(false);
const viewedEmployee = ref(null);
const viewedFiles = ref([]);
const viewedDocuments = ref([]);
const viewedUploadMaxMb = ref(10);
const viewedLoading = ref(false);
const viewedError = ref("");
const viewedScanStale = ref(false);
let pollTimer = null;
let searchTimer = null;
let statusRequestInFlight = false;

const canScan = computed(
    () => Boolean(page.props.auth?.can?.scanEmployeeDocumentCompleteness),
);
const summary = computed(() => status.value?.summary ?? null);
const requirements = computed(() => status.value?.requirements ?? []);
const requiredCount = computed(() => requirements.value.length);
const isScanning = computed(() => Boolean(status.value?.is_scanning));
const hasSnapshot = computed(() => Boolean(status.value?.scanned_at));
const statusLabel = computed(() => ({
    never: "Belum discan",
    queued: "Menunggu worker",
    scanning: "Sedang scan",
    completed: "Data tersedia",
    failed: "Scan gagal",
}[status.value?.status] ?? "Belum discan"));
const statusSeverity = computed(() => ({
    never: "secondary",
    queued: "info",
    scanning: "info",
    completed: "success",
    failed: "danger",
}[status.value?.status] ?? "secondary"));
const companyOptions = computed(() => (status.value?.companies ?? []).map((company) => ({
    label: company,
    value: company,
})));
const missingOptions = computed(() => requirements.value.map((requirement) => ({
    label: requirement.label,
    value: requirement.key,
})));
const conditionOptions = [
    { label: "Kurang lengkap (1–5/6)", value: "partial" },
    { label: "Belum ada dokumen (0/6)", value: "none" },
];
const activeFilterCount = computed(() => [
    filters.company,
    filters.missing,
    filters.condition,
    filters.start_date,
    filters.end_date,
].filter(Boolean).length);
const startIndex = computed(() => (
    details.value.total === 0
        ? 0
        : ((details.value.page - 1) * details.value.per_page) + 1
));
const endIndex = computed(() => Math.min(
    details.value.total,
    details.value.page * details.value.per_page,
));
const viewDialogHeader = computed(() => (
    viewedEmployee.value
        ? `Dokumen ${viewedEmployee.value.nama}${viewedEmployee.value.nip ? ` · NIP ${viewedEmployee.value.nip}` : ""}`
        : "Dokumen Karyawan"
));

onMounted(() => {
    void loadStatus(true);
});

onBeforeUnmount(() => {
    window.clearTimeout(pollTimer);
    window.clearTimeout(searchTimer);
});

async function loadStatus(showLoading = false) {
    if (statusRequestInFlight) {
        return;
    }

    const previousScannedAt = status.value?.scanned_at ?? null;
    statusRequestInFlight = true;
    statusError.value = "";

    if (showLoading) {
        statusLoading.value = true;
    }

    try {
        const response = await fetch(
            route("admin.dashboard.data.employee-document-completeness"),
            {
                credentials: "same-origin",
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                },
            },
        );
        const payload = await response.json();

        if (!response.ok) {
            throw new Error(payload.message || "Status kelengkapan dokumen gagal dimuat.");
        }

        status.value = payload;

        if (
            detailsOpen.value
            && payload.scanned_at
            && payload.scanned_at !== previousScannedAt
        ) {
            await loadEmployees(1);
        }
    } catch (error) {
        statusError.value = error instanceof Error
            ? error.message
            : "Status kelengkapan dokumen gagal dimuat.";
    } finally {
        statusRequestInFlight = false;
        statusLoading.value = false;
        schedulePolling();
    }
}

function schedulePolling() {
    window.clearTimeout(pollTimer);

    if (isScanning.value) {
        pollTimer = window.setTimeout(() => loadStatus(), 1500);
    }
}

function startScan() {
    if (!canScan.value || scanForm.processing) {
        return;
    }

    scanForm.clearErrors();
    scanForm.post(
        route("admin.dashboard.data.employee-document-completeness.scan"),
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                void loadStatus(true);
            },
        },
    );
}

function toggleDetails() {
    detailsOpen.value = !detailsOpen.value;

    if (detailsOpen.value) {
        void loadEmployees(1);
    }
}

function onSearch() {
    window.clearTimeout(searchTimer);
    searchTimer = window.setTimeout(applyFilters, 300);
}

async function loadEmployees(targetPage = pagination.page) {
    detailsOpen.value = true;
    detailsLoading.value = true;
    detailsError.value = "";

    try {
        const url = new URL(
            route("admin.dashboard.data.employee-document-completeness.employees"),
        );
        const params = {
            page: targetPage,
            per_page: pagination.rows,
            search: filters.search.trim(),
            company: filters.company,
            missing: filters.missing,
            condition: filters.condition,
            start_date: filters.start_date,
            end_date: filters.end_date,
        };

        Object.entries(params).forEach(([key, value]) => {
            if (value !== "" && value !== null && value !== undefined) {
                url.searchParams.set(key, String(value));
            }
        });

        const response = await fetch(url, {
            credentials: "same-origin",
            headers: {
                Accept: "application/json",
                "X-Requested-With": "XMLHttpRequest",
            },
        });
        const payload = await response.json();

        if (!response.ok) {
            const firstError = payload.errors
                ? Object.values(payload.errors).flat()[0]
                : null;

            throw new Error(firstError || payload.message || "Daftar karyawan gagal dimuat.");
        }

        details.value = payload;
        pagination.page = payload.page;
    } catch (error) {
        detailsError.value = error instanceof Error
            ? error.message
            : "Daftar karyawan gagal dimuat.";
    } finally {
        detailsLoading.value = false;
    }
}

function applyFilters() {
    pagination.page = 1;
    void loadEmployees(1);
}

function resetFilters() {
    filters.search = "";
    filters.company = "";
    filters.missing = "";
    filters.condition = "";
    filters.start_date = "";
    filters.end_date = "";
    applyFilters();
}

function changeRows() {
    pagination.page = 1;
    void loadEmployees(1);
}

function goToPage(targetPage) {
    if (
        detailsLoading.value
        || targetPage < 1
        || targetPage > details.value.last_page
    ) {
        return;
    }

    void loadEmployees(targetPage);
}

async function openDocuments(employee) {
    viewDialogVisible.value = true;
    viewedEmployee.value = employee;
    viewedFiles.value = [];
    viewedDocuments.value = [];
    viewedError.value = "";
    viewedScanStale.value = false;
    await loadViewedDocuments(employee.uuid);
}

async function loadViewedDocuments(uuid) {
    viewedLoading.value = true;
    viewedError.value = "";

    try {
        const response = await fetch(
            route("admin.dashboard.data.employee-document-completeness.documents", {
                karyawan: uuid,
            }),
            {
                credentials: "same-origin",
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                },
            },
        );
        const payload = await response.json();

        if (!response.ok) {
            throw new Error(payload.message || "Dokumen karyawan gagal dimuat.");
        }

        viewedEmployee.value = payload.employee;
        viewedFiles.value = payload.files ?? [];
        viewedDocuments.value = payload.documents ?? [];
        viewedUploadMaxMb.value = Number(payload.uploadMaxMb ?? 10);
        viewedError.value = payload.error || "";
    } catch (error) {
        viewedError.value = error instanceof Error
            ? error.message
            : "Dokumen karyawan gagal dimuat.";
    } finally {
        viewedLoading.value = false;
    }
}

async function handleDocumentDeleted() {
    if (!viewedEmployee.value?.uuid) {
        return;
    }

    viewedScanStale.value = true;
    await loadViewedDocuments(viewedEmployee.value.uuid);
}

function formatNumber(value) {
    return Number(value ?? 0).toLocaleString("id-ID");
}

function formatPercentage(value) {
    return `${Number(value ?? 0).toLocaleString("id-ID", {
        maximumFractionDigits: 1,
    })}%`;
}

function formatDate(value) {
    if (!value) {
        return "-";
    }

    const [year, month, day] = String(value).slice(0, 10).split("-").map(Number);

    return new Intl.DateTimeFormat("id-ID", {
        day: "numeric",
        month: "short",
        year: "numeric",
    }).format(new Date(year, month - 1, day));
}

function formatDateTime(value) {
    if (!value) {
        return "-";
    }

    return new Intl.DateTimeFormat("id-ID", {
        dateStyle: "medium",
        timeStyle: "short",
    }).format(new Date(value));
}

function completenessSeverity(employee) {
    const presentCount = Number(employee.present_count ?? 0);

    if (presentCount === 0) {
        return "danger";
    }

    return presentCount >= requiredCount.value ? "success" : "warn";
}

function completenessLabel(employee) {
    const presentCount = Number(employee.present_count ?? 0);
    const label = presentCount === 0
        ? "Belum ada dokumen"
        : (presentCount >= requiredCount.value ? "Lengkap" : "Kurang lengkap");

    return `${label} · ${presentCount}/${requiredCount.value}`;
}
</script>

<template>
    <div>
        <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
            <template #title>
                <div class="flex flex-col gap-4 px-1 xl:flex-row xl:items-start xl:justify-between">
                    <div>
                        <h2 class="text-base font-bold text-slate-950 dark:text-white">Kelengkapan Dokumen Karyawan</h2>
                        <p class="mt-1 max-w-3xl text-xs font-normal leading-5 text-slate-500 dark:text-slate-400">
                            Memeriksa enam dokumen wajib untuk karyawan aktif PKWT dan PKWTT. Data berasal dari scan manual
                            terakhir, bukan pengecekan langsung ke AWS saat dashboard dibuka.
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <Tag :severity="statusSeverity">{{ statusLabel }}</Tag>
                        <Button
                            v-if="canScan"
                            label="Scan Ulang"
                            icon="pi pi-refresh"
                            severity="secondary"
                            outlined
                            size="small"
                            :loading="scanForm.processing || isScanning"
                            :disabled="isScanning"
                            @click="startScan"
                        />
                        <Button
                            v-if="hasSnapshot"
                            :label="detailsOpen ? 'Tutup Daftar' : 'Lihat Karyawan'"
                            :icon="detailsOpen ? 'pi pi-chevron-up' : 'pi pi-list'"
                            severity="primary"
                            size="small"
                            @click="toggleDetails"
                        />
                    </div>
                </div>
            </template>

            <template #content>
                <Message v-if="scanForm.errors.employee_document_scan" severity="error" :closable="false" class="mb-4">
                    {{ scanForm.errors.employee_document_scan }}
                </Message>
                <Message v-if="statusError" severity="error" :closable="false" class="mb-4">
                    {{ statusError }}
                </Message>
                <Message v-if="status?.stalled" severity="warn" :closable="false" class="mb-4">
                    Status scan tidak diperbarui lebih dari 15 menit. Pastikan queue worker berjalan, lalu jalankan scan ulang.
                </Message>
                <Message v-else-if="status?.is_scanning" severity="info" :closable="false" class="mb-4">
                    {{ status.status === "queued"
                        ? "Scan sudah masuk antrean dan menunggu queue worker aktif."
                        : "Scan dokumen sedang berjalan di background." }}
                </Message>
                <Message v-if="status?.status === 'failed' && status?.error" severity="error" :closable="false" class="mb-4">
                    Scan terakhir gagal: {{ status.error }}
                </Message>

                <ProgressBar v-if="(statusLoading && !status) || isScanning" mode="indeterminate" class="mb-4 h-1" />

                <div
                    v-if="!hasSnapshot"
                    class="rounded-2xl border border-dashed border-slate-300 bg-slate-50/70 px-4 py-8 text-center dark:border-slate-700 dark:bg-slate-950/30"
                >
                    <EmptyState
                        title="Belum ada hasil scan dokumen"
                        :description="canScan
                            ? 'Jalankan scan untuk melihat karyawan aktif yang dokumen wajibnya belum lengkap.'
                            : 'Minta Senior Admin, Super Admin, atau Developer untuk menjalankan scan pertama.'"
                        icon="pi pi-folder-open"
                    />
                </div>

                <div v-else-if="summary" class="space-y-5">
                    <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-500 dark:text-slate-400">
                        <span>Scan terakhir: <strong class="text-slate-700 dark:text-slate-200">{{ formatDateTime(status.scanned_at) }}</strong></span>
                        <span>{{ formatNumber(summary.employees_without_reference) }} karyawan belum memiliki ID dokumen</span>
                    </div>

                    <div class="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-5">
                        <div class="rounded-xl border border-slate-200 p-3 dark:border-slate-800">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Karyawan aktif</p>
                            <p class="mt-1 text-xl font-bold text-slate-950 dark:text-white">{{ formatNumber(summary.total_employees) }}</p>
                        </div>
                        <div class="rounded-xl border border-emerald-200 p-3 dark:border-emerald-900/50">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-emerald-600 dark:text-emerald-300">Lengkap 6/6</p>
                            <p class="mt-1 text-xl font-bold text-emerald-700 dark:text-emerald-300">{{ formatNumber(summary.complete_employees) }}</p>
                        </div>
                        <div class="rounded-xl border border-amber-200 p-3 dark:border-amber-900/50">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-amber-600 dark:text-amber-300">Kurang lengkap 1–5/6</p>
                            <p class="mt-1 text-xl font-bold text-amber-700 dark:text-amber-300">{{ formatNumber(summary.partially_complete_employees) }}</p>
                        </div>
                        <div class="rounded-xl border border-rose-200 p-3 dark:border-rose-900/50">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-rose-600 dark:text-rose-300">Belum ada dokumen 0/6</p>
                            <p class="mt-1 text-xl font-bold text-rose-700 dark:text-rose-300">{{ formatNumber(summary.no_documents_employees) }}</p>
                        </div>
                        <div class="rounded-xl border border-sky-200 p-3 dark:border-sky-500/30">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-sky-600 dark:text-sky-300">Persentase lengkap</p>
                            <p class="mt-1 text-xl font-bold text-sky-700 dark:text-sky-300">{{ formatPercentage(summary.completion_percentage) }}</p>
                        </div>
                    </div>

                    <div>
                        <p class="mb-2 text-xs font-bold uppercase tracking-wide text-slate-400">Jumlah karyawan yang kekurangan tiap dokumen</p>
                        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                            <div
                                v-for="item in summary.missing_by_type"
                                :key="item.key"
                                class="flex items-center justify-between gap-3 rounded-xl border border-slate-200 bg-slate-50/70 px-3 py-2.5 dark:border-slate-800 dark:bg-slate-950/30"
                            >
                                <span class="text-xs font-semibold text-slate-700 dark:text-slate-200">{{ item.label }}</span>
                                <Tag :severity="item.missing_count > 0 ? 'warn' : 'success'">
                                    {{ formatNumber(item.missing_count) }} kurang
                                </Tag>
                            </div>
                        </div>
                    </div>

                    <div v-if="summary.incomplete_employees === 0" class="rounded-xl border border-emerald-200 bg-emerald-50/60 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-500/30 dark:bg-emerald-500/10 dark:text-emerald-200">
                        Seluruh karyawan aktif sudah memiliki enam dokumen wajib.
                    </div>

                    <div v-if="detailsOpen" class="space-y-4 border-t border-slate-200 pt-5 dark:border-slate-800">
                        <SearchFilterToolbar
                            v-model="filters.search"
                            v-model:expanded="filtersExpanded"
                            panel-id="dashboard-employee-document-filter"
                            placeholder="Cari nama, NIP, atau ID dokumen"
                            :filter-count="activeFilterCount"
                            clear-tooltip="Hapus kata pencarian"
                            :filter-tooltip="filtersExpanded ? 'Sembunyikan filter' : 'Tampilkan filter'"
                            @search="onSearch"
                        >
                            <div class="mb-3 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">
                                    Persempit karyawan berdasarkan company, kondisi, dokumen kurang, atau tanggal diterima.
                                </p>
                                <Button
                                    label="Reset filter"
                                    icon="pi pi-filter-slash"
                                    severity="secondary"
                                    text
                                    size="small"
                                    :disabled="activeFilterCount === 0 && !filters.search"
                                    @click="resetFilters"
                                />
                            </div>
                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-5">
                                <label class="space-y-1 text-xs font-semibold text-slate-600 dark:text-slate-300">
                                    <span>Company</span>
                                    <Select
                                        v-model="filters.company"
                                        :options="companyOptions"
                                        option-label="label"
                                        option-value="value"
                                        placeholder="Semua company"
                                        show-clear
                                        class="w-full"
                                        @update:model-value="applyFilters"
                                    />
                                </label>
                                <label class="space-y-1 text-xs font-semibold text-slate-600 dark:text-slate-300">
                                    <span>Kondisi</span>
                                    <Select
                                        v-model="filters.condition"
                                        :options="conditionOptions"
                                        option-label="label"
                                        option-value="value"
                                        placeholder="Semua kondisi"
                                        show-clear
                                        class="w-full"
                                        @update:model-value="applyFilters"
                                    />
                                </label>
                                <label class="space-y-1 text-xs font-semibold text-slate-600 dark:text-slate-300">
                                    <span>Dokumen kurang</span>
                                    <Select
                                        v-model="filters.missing"
                                        :options="missingOptions"
                                        option-label="label"
                                        option-value="value"
                                        placeholder="Semua dokumen"
                                        show-clear
                                        class="w-full"
                                        @update:model-value="applyFilters"
                                    />
                                </label>
                                <label class="space-y-1 text-xs font-semibold text-slate-600 dark:text-slate-300">
                                    <span>Tanggal diterima mulai</span>
                                    <InputText
                                        v-model="filters.start_date"
                                        type="date"
                                        :max="filters.end_date || undefined"
                                        class="w-full"
                                        @change="applyFilters"
                                    />
                                </label>
                                <label class="space-y-1 text-xs font-semibold text-slate-600 dark:text-slate-300">
                                    <span>Tanggal diterima akhir</span>
                                    <InputText
                                        v-model="filters.end_date"
                                        type="date"
                                        :min="filters.start_date || undefined"
                                        class="w-full"
                                        @change="applyFilters"
                                    />
                                </label>
                            </div>
                        </SearchFilterToolbar>

                        <Message v-if="detailsError" severity="error" :closable="false">
                            {{ detailsError }}
                        </Message>

                        <DataTable
                            :value="details.data"
                            :loading="detailsLoading"
                            size="small"
                            scrollable
                            class="text-xs"
                        >
                            <template #empty>
                                <EmptyState
                                    title="Tidak ada karyawan sesuai filter"
                                    description="Ubah filter atau jalankan scan ulang jika dokumen baru saja diperbarui."
                                    icon="pi pi-file-check"
                                />
                            </template>
                            <Column header="Karyawan" style="min-width: 220px">
                                <template #body="{ data }">
                                    <p class="font-semibold text-slate-900 dark:text-white">{{ data.nama }}</p>
                                    <p class="mt-0.5 text-[11px] text-slate-500">
                                        NIP {{ data.nip }} · ID {{ data.id_file_karyawan || "-" }}
                                    </p>
                                </template>
                            </Column>
                            <Column field="company_name" header="Company" style="min-width: 150px" />
                            <Column header="Tanggal diterima" style="min-width: 130px">
                                <template #body="{ data }">{{ formatDate(data.tanggal_bergabung) }}</template>
                            </Column>
                            <Column header="Status" style="min-width: 90px">
                                <template #body="{ data }">
                                    <Tag severity="secondary">{{ data.status_karyawan || "-" }}</Tag>
                                </template>
                            </Column>
                            <Column header="Kelengkapan" style="min-width: 190px">
                                <template #body="{ data }">
                                    <Tag :severity="completenessSeverity(data)">
                                        {{ completenessLabel(data) }}
                                    </Tag>
                                </template>
                            </Column>
                            <Column header="Dokumen kurang" style="min-width: 260px">
                                <template #body="{ data }">
                                    <div class="flex flex-wrap gap-1">
                                        <Tag v-if="!data.has_file_reference" severity="danger">ID dokumen belum ada</Tag>
                                        <Tag
                                            v-for="document in data.missing_documents"
                                            :key="document.key"
                                            severity="warn"
                                            class="text-[10px]"
                                        >
                                            {{ document.label }}
                                        </Tag>
                                    </div>
                                </template>
                            </Column>
                            <Column header="Aksi" frozen align-frozen="right" style="min-width: 100px">
                                <template #body="{ data }">
                                    <Button
                                        v-if="Number(data.missing_count) > 0"
                                        label="Lihat"
                                        icon="pi pi-eye"
                                        severity="secondary"
                                        outlined
                                        size="small"
                                        @click="openDocuments(data)"
                                    />
                                </template>
                            </Column>
                        </DataTable>

                        <div class="flex flex-col gap-3 rounded-xl border border-slate-200 px-3 py-2.5 text-xs text-slate-600 dark:border-slate-800 dark:text-slate-300 sm:flex-row sm:items-center sm:justify-between">
                            <div class="flex items-center gap-3">
                                <span>
                                    Menampilkan {{ formatNumber(startIndex) }}–{{ formatNumber(endIndex) }}
                                    dari {{ formatNumber(details.total) }}
                                </span>
                                <Select
                                    v-model="pagination.rows"
                                    :options="[10, 25, 50]"
                                    class="w-20"
                                    @change="changeRows"
                                />
                            </div>
                            <div class="flex items-center gap-2">
                                <Button
                                    icon="pi pi-angle-left"
                                    severity="secondary"
                                    outlined
                                    size="small"
                                    :disabled="details.page <= 1 || detailsLoading"
                                    @click="goToPage(details.page - 1)"
                                />
                                <span class="min-w-16 text-center font-semibold">
                                    {{ details.page }} / {{ details.last_page }}
                                </span>
                                <Button
                                    icon="pi pi-angle-right"
                                    severity="secondary"
                                    outlined
                                    size="small"
                                    :disabled="details.page >= details.last_page || detailsLoading"
                                    @click="goToPage(details.page + 1)"
                                />
                            </div>
                        </div>
                    </div>
                </div>
            </template>
        </Card>

        <Dialog
            v-model:visible="viewDialogVisible"
            modal
            maximizable
            :header="viewDialogHeader"
            class="w-full max-w-[min(96vw,1280px)]"
        >
            <div class="space-y-4">
                <div v-if="viewedEmployee" class="flex flex-wrap gap-2">
                    <Tag severity="secondary">{{ viewedEmployee.status_karyawan || "-" }}</Tag>
                    <Tag v-if="viewedEmployee.company" severity="secondary">{{ viewedEmployee.company }}</Tag>
                    <Tag v-if="viewedEmployee.tanggal_bergabung" severity="secondary">
                        Diterima {{ formatDate(viewedEmployee.tanggal_bergabung) }}
                    </Tag>
                </div>

                <ProgressBar v-if="viewedLoading" mode="indeterminate" class="h-1" />
                <Message v-if="viewedScanStale" severity="warn" :closable="false">
                    Dokumen sudah berubah. Klik Scan Ulang setelah menutup dialog untuk memperbarui ringkasan dashboard.
                </Message>

                <Message v-if="viewedError && !viewedLoading" severity="error" :closable="false">
                    {{ viewedError }}
                </Message>

                <EmployeeFileGallery
                    v-if="viewedEmployee && !viewedLoading"
                    :employee="viewedEmployee"
                    :files="viewedFiles"
                    :documents="viewedDocuments"
                    :upload-max-mb="viewedUploadMaxMb"
                    :editable="false"
                    @deleted="handleDocumentDeleted"
                />
            </div>
        </Dialog>
    </div>
</template>
