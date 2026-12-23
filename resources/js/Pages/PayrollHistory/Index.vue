<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from "vue";
import { Head, router } from "@inertiajs/vue3";
import { useToast } from "primevue/usetoast";
import AdminLayout from "@/Layouts/AdminLayout.vue";
import PageHeader from "@/Components/Admin/PageHeader.vue";
import StatCard from "@/Components/Admin/StatCard.vue";

const props = defineProps({
    batches: { type: Object, required: true },
    filters: { type: Object, required: true },
    statusOptions: { type: Array, required: true },
    activeGroups: { type: Array, default: () => [] },
    latestFinishedGroup: { type: Object, default: null },
    stats: { type: Object, required: true },
    defaultRange: { type: Object, required: true },
});
const toast = useToast();
const activeGroups = computed(() => (
    Array.isArray(props.activeGroups) ? props.activeGroups : []
));
const totalSalary = computed(() => Number(props.stats?.totalSalary ?? 0));

const currency = new Intl.NumberFormat("id-ID", {
    style: "currency",
    currency: "IDR",
    maximumFractionDigits: 0,
});
const filterForm = ref({
    period: props.filters.period || "",
    status: props.filters.status || "",
});
const exportForm = ref({
    start_month: props.defaultRange.startMonth,
    end_month: props.defaultRange.endMonth,
});
const uploadDialogVisible = ref(false);
const selectedFiles = ref([]);
const uploading = ref(false);
const exportError = ref("");
let pollTimer = null;
let notifiedGroupId = props.latestFinishedGroup?.id ?? null;

watch(
    () => props.latestFinishedGroup?.id,
    (groupId) => {
        if (!groupId || groupId === notifiedGroupId) {
            return;
        }

        notifiedGroupId = groupId;
        const group = props.latestFinishedGroup;
        const severity = group.status === "completed"
            ? "success"
            : group.status === "partial"
                ? "warn"
                : "error";
        toast.add({
            severity,
            summary: group.status === "completed" ? "Import payroll selesai" : "Import payroll bermasalah",
            detail: group.message,
            life: 6000,
        });
    },
);

onMounted(() => {
    pollTimer = window.setInterval(() => {
        if (activeGroups.value.length > 0) {
            router.reload({
                only: ["activeGroups", "latestFinishedGroup", "batches", "stats"],
            });
        }
    }, 1500);
});

onBeforeUnmount(() => {
    if (pollTimer !== null) {
        window.clearInterval(pollTimer);
    }
});

function applyFilters() {
    router.get(route("admin.payroll-history.index"), filterForm.value, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}

function resetFilters() {
    filterForm.value = { period: "", status: "" };
    applyFilters();
}

function onPage(event) {
    router.get(
        route("admin.payroll-history.index"),
        { ...filterForm.value, page: event.page + 1 },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}

function openUpload() {
    selectedFiles.value = [];
    uploadDialogVisible.value = true;
}

function onFilesSelected(event) {
    selectedFiles.value = Array.from(event.target.files ?? []);
}

function submitImport() {
    if (selectedFiles.value.length === 0 || uploading.value) {
        return;
    }

    const data = new FormData();
    selectedFiles.value.forEach((file) => data.append("files[]", file));
    uploading.value = true;
    router.post(route("admin.payroll-history.import"), data, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            uploadDialogVisible.value = false;
            selectedFiles.value = [];
        },
        onFinish: () => {
            uploading.value = false;
        },
    });
}

function exportPph21() {
    exportError.value = "";

    if (!exportForm.value.start_month || !exportForm.value.end_month) {
        exportError.value = "Start Month Year dan End Month Year wajib dipilih.";

        return;
    }

    if (exportForm.value.start_month > exportForm.value.end_month) {
        exportError.value = "Start Month Year tidak boleh setelah End Month Year.";

        return;
    }

    window.location.assign(
        route("admin.payroll-history.export-pph21", {
            start_month: exportForm.value.start_month,
            end_month: exportForm.value.end_month,
        }),
    );
}

function exportBatch(batch) {
    window.location.assign(route("admin.payroll-history.export", batch.id));
}

function statusSeverity(status) {
    return {
        queued: "secondary",
        processing: "info",
        completed: "success",
        failed: "danger",
        superseded: "warn",
    }[status] || "secondary";
}

function formatDateTime(value) {
    if (!value) {
        return "-";
    }

    return new Intl.DateTimeFormat("id-ID", {
        day: "2-digit",
        month: "short",
        year: "numeric",
        hour: "2-digit",
        minute: "2-digit",
    }).format(new Date(value));
}
</script>

<template>
    <Head title="Payroll Historis" />

    <AdminLayout>
        <div class="space-y-6">
            <PageHeader
                title="Payroll Historis"
                description="Arsip payroll sistem lama yang sudah dibayar, lengkap dengan import queue dan export PPh 21."
                eyebrow="Arsip read-only"
            >
                <template #actions>
                    <Button label="Import Payroll" icon="pi pi-upload" severity="danger" @click="openUpload" />
                </template>
            </PageHeader>

            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard label="Periode Aktif" :value="stats.activePeriods.toLocaleString('id-ID')" description="Versi aktif per periode" icon="pi pi-calendar" />
                <StatCard label="Dalam Antrean" :value="stats.pending.toLocaleString('id-ID')" description="Queued atau processing" icon="pi pi-clock" tone="sky" />
                <StatCard label="Gagal" :value="stats.failed.toLocaleString('id-ID')" description="Perlu diperiksa" icon="pi pi-exclamation-triangle" tone="amber" />
                <StatCard label="Total Gaji" :value="currency.format(totalSalary)" description="Akumulasi periode aktif" icon="pi pi-wallet" tone="emerald" />
            </div>

            <Card
                v-if="activeGroups.length || latestFinishedGroup"
                class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900"
            >
                <template #title>
                    <div class="px-1">
                        <h2 class="text-base font-bold text-slate-950 dark:text-white">Progress Import</h2>
                        <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">
                            Upload bulk menampilkan satu progress keseluruhan untuk seluruh file.
                        </p>
                    </div>
                </template>
                <template #content>
                    <div class="space-y-5">
                        <div
                            v-for="group in activeGroups"
                            :key="group.id"
                            class="rounded-2xl border border-slate-200 p-4 dark:border-slate-700"
                        >
                            <div class="mb-3 flex flex-wrap items-start justify-between gap-2">
                                <div>
                                    <p class="font-semibold text-slate-900 dark:text-white">
                                        {{ group.total_files > 1 ? `Import Bulk · ${group.total_files} file` : "Import Payroll" }}
                                    </p>
                                    <p class="mt-1 break-all text-xs text-slate-500 dark:text-slate-400">
                                        {{ group.current_filename || group.progress_message }}
                                    </p>
                                </div>
                                <Tag severity="info">{{ group.status_label }}</Tag>
                            </div>
                            <ProgressBar :value="group.progress_percent" />
                            <div class="mt-2 flex flex-wrap justify-between gap-2 text-xs text-slate-500 dark:text-slate-400">
                                <span>{{ group.progress_message }}</span>
                                <span class="font-semibold text-slate-700 dark:text-slate-200">
                                    {{ group.processed_files }} / {{ group.total_files }} file · {{ group.progress_percent }}%
                                </span>
                            </div>
                        </div>

                        <Message
                            v-if="latestFinishedGroup"
                            :severity="latestFinishedGroup.status === 'completed' ? 'success' : latestFinishedGroup.status === 'partial' ? 'warn' : 'error'"
                            :closable="false"
                        >
                            <p class="font-semibold">
                                {{ latestFinishedGroup.status === "completed"
                                    ? (latestFinishedGroup.total_files > 1 ? "Bulk import selesai" : "Excel berhasil diimport")
                                    : latestFinishedGroup.status === "partial"
                                        ? "Import selesai dengan sebagian kegagalan"
                                        : "Import gagal" }}
                            </p>
                            <p class="mt-1">{{ latestFinishedGroup.message }}</p>
                            <p v-if="latestFinishedGroup.status === 'completed'" class="mt-1 font-semibold">
                                {{ latestFinishedGroup.employee_count.toLocaleString("id-ID") }} karyawan ·
                                Total gaji {{ currency.format(latestFinishedGroup.total_salary) }}
                            </p>
                        </Message>
                    </div>
                </template>
            </Card>

            <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                <template #title>
                    <div class="px-1">
                        <h2 class="text-base font-bold text-slate-950 dark:text-white">Export Rekap PPh 21 Dibayar</h2>
                        <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">
                            Dibuat dari batch selesai dan sudah dibayar pada rentang periode yang dipilih.
                        </p>
                    </div>
                </template>
                <template #content>
                    <div class="grid gap-4 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
                        <label class="space-y-1.5 text-sm font-semibold text-slate-700 dark:text-slate-200">
                            <span>Start Month Year</span>
                            <InputText v-model="exportForm.start_month" type="month" class="w-full" />
                        </label>
                        <label class="space-y-1.5 text-sm font-semibold text-slate-700 dark:text-slate-200">
                            <span>End Month Year</span>
                            <InputText v-model="exportForm.end_month" type="month" class="w-full" />
                        </label>
                        <Button label="Export PPh 21" icon="pi pi-file-excel" severity="success" @click="exportPph21" />
                    </div>
                    <Message v-if="exportError" severity="error" :closable="false" class="mt-4">{{ exportError }}</Message>
                </template>
            </Card>

            <Card class="overflow-hidden border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                <template #title>
                    <div class="px-1">
                        <h2 class="text-base font-bold text-slate-950 dark:text-white">Arsip Payroll</h2>
                        <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">
                            Satu periode hanya memiliki satu data aktif. File baru untuk periode yang sama menimpa data sebelumnya.
                        </p>
                    </div>
                </template>
                <template #content>
                    <div class="mb-5 grid gap-3 sm:grid-cols-[180px_210px_auto_auto] sm:items-end">
                        <label class="space-y-1.5 text-xs font-semibold text-slate-600 dark:text-slate-300">
                            <span>Filter Periode</span>
                            <InputText v-model="filterForm.period" type="month" class="w-full" />
                        </label>
                        <label class="space-y-1.5 text-xs font-semibold text-slate-600 dark:text-slate-300">
                            <span>Filter Status</span>
                            <Select
                                v-model="filterForm.status"
                                :options="statusOptions"
                                option-label="label"
                                option-value="value"
                                placeholder="Semua status"
                                show-clear
                                class="w-full"
                            />
                        </label>
                        <Button label="Terapkan" icon="pi pi-filter" severity="secondary" @click="applyFilters" />
                        <Button label="Reset" severity="secondary" text @click="resetFilters" />
                    </div>

                    <DataTable
                        :value="batches.data"
                        lazy
                        paginator
                        :rows="batches.per_page"
                        :total-records="batches.total"
                        :first="(batches.current_page - 1) * batches.per_page"
                        data-key="id"
                        @page="onPage"
                    >
                        <template #empty>
                            <p class="py-8 text-center text-sm text-slate-500">Belum ada file payroll historis.</p>
                        </template>
                        <Column header="Periode" style="min-width: 150px">
                            <template #body="{ data }">
                                <p class="font-semibold text-slate-900 dark:text-white">{{ data.period_label }}</p>
                                <p class="text-xs text-slate-400">{{ data.period_month || "Membaca dari file..." }}</p>
                            </template>
                        </Column>
                        <Column header="File" style="min-width: 230px">
                            <template #body="{ data }">
                                <p class="break-all text-sm text-slate-700 dark:text-slate-200">{{ data.original_filename }}</p>
                                <p v-if="data.error_message" class="mt-1 text-xs text-red-600 dark:text-red-300">{{ data.error_message }}</p>
                            </template>
                        </Column>
                        <Column header="Status" style="min-width: 160px">
                            <template #body="{ data }">
                                <Tag :severity="statusSeverity(data.status)">{{ data.status_label }}</Tag>
                            </template>
                        </Column>
                        <Column header="Karyawan" style="min-width: 105px">
                            <template #body="{ data }">{{ data.employee_count.toLocaleString("id-ID") }}</template>
                        </Column>
                        <Column header="Total Gaji" style="min-width: 165px">
                            <template #body="{ data }">
                                <span class="font-semibold text-emerald-700 dark:text-emerald-300">{{ currency.format(data.total_salary) }}</span>
                            </template>
                        </Column>
                        <Column header="Import" style="min-width: 180px">
                            <template #body="{ data }">
                                <p class="text-xs text-slate-600 dark:text-slate-300">{{ formatDateTime(data.created_at) }}</p>
                                <p class="text-xs text-slate-400">{{ data.imported_by || "-" }}</p>
                            </template>
                        </Column>
                        <Column header="Aksi" style="min-width: 210px">
                            <template #body="{ data }">
                                <div class="flex gap-2">
                                    <Button label="Lihat" icon="pi pi-eye" size="small" severity="secondary" outlined :disabled="!data.can_view" @click="router.visit(route('admin.payroll-history.show', data.id))" />
                                    <Button label="Excel" icon="pi pi-download" size="small" severity="success" outlined :disabled="!data.can_export" @click="exportBatch(data)" />
                                </div>
                            </template>
                        </Column>
                    </DataTable>
                </template>
            </Card>
        </div>

        <Dialog v-model:visible="uploadDialogVisible" modal header="Import Payroll Historis" class="w-full max-w-xl">
            <form class="space-y-4" @submit.prevent="submitImport">
                <Message severity="info" :closable="false">
                    Upload satu atau beberapa file <strong>.xlsx</strong>. Sistem hanya membaca sheet
                    <strong>Payroll Excel View</strong>, membaca periode dari baris judul file, lalu memprosesnya di queue.
                    File baru untuk periode yang sudah ada akan menimpa arsip periode tersebut setelah berhasil diproses.
                </Message>
                <label class="block space-y-1.5 text-sm font-semibold text-slate-700 dark:text-slate-200">
                    <span>File Payroll</span>
                    <input
                        type="file"
                        multiple
                        accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                        class="block w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm text-slate-700 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-900 file:px-3 file:py-2 file:text-xs file:font-semibold file:text-white dark:border-slate-700 dark:bg-slate-950 dark:text-slate-200"
                        @change="onFilesSelected"
                    />
                </label>
                <div v-if="selectedFiles.length" class="space-y-1 rounded-xl bg-slate-50 p-3 text-sm dark:bg-slate-800/60">
                    <p v-for="file in selectedFiles" :key="`${file.name}-${file.size}`" class="break-all text-slate-700 dark:text-slate-200">
                        {{ file.name }} · {{ Math.ceil(file.size / 1024).toLocaleString("id-ID") }} KB
                    </p>
                </div>
                <div class="flex justify-end gap-2">
                    <Button type="button" label="Batal" severity="secondary" text @click="uploadDialogVisible = false" />
                    <Button
                        type="submit"
                        label="Import ke Queue"
                        icon="pi pi-upload"
                        severity="danger"
                        :loading="uploading"
                        :disabled="selectedFiles.length === 0"
                    />
                </div>
            </form>
        </Dialog>
    </AdminLayout>
</template>
