<script setup>
import { computed, onBeforeUnmount, ref, watch } from "vue";
import { useForm } from "@inertiajs/vue3";
import { useConfirm } from "primevue/useconfirm";

const props = defineProps({
    active: { type: Boolean, default: false },
});

const confirm = useConfirm();
const form = useForm({});
const status = ref(null);
const statusLoading = ref(false);
const statusError = ref("");
let pollTimer = null;
let requestInFlight = false;

const configuration = computed(() => status.value?.configuration ?? {});
const isActive = computed(() => Boolean(status.value?.is_active));
const progress = computed(() => {
    const total = Number(status.value?.total_employees ?? 0);
    const processed = Number(status.value?.processed_employees ?? 0);

    if (total <= 0) {
        return status.value?.status === "completed" ? 100 : 0;
    }

    return Math.min(100, Math.round((processed / total) * 100));
});
const canStart = computed(() => (
    configuration.value.ready
    && !isActive.value
    && !form.processing
));
const statusLabel = computed(() => ({
    never: "Belum pernah dijalankan",
    queued: "Menunggu worker",
    running: "Sedang berjalan",
    completed: "Selesai",
    completed_with_errors: "Selesai dengan catatan",
    failed: "Gagal",
}[status.value?.status] ?? "Status tidak diketahui"));
const statusSeverity = computed(() => ({
    never: "secondary",
    queued: "info",
    running: "info",
    completed: "success",
    completed_with_errors: "warn",
    failed: "danger",
}[status.value?.status] ?? "secondary"));

async function loadStatus(showLoading = false) {
    if (requestInFlight) {
        return;
    }

    requestInFlight = true;
    statusError.value = "";

    if (showLoading) {
        statusLoading.value = true;
    }

    try {
        const response = await fetch(
            route("admin.developer-settings.employee-document-copy.status"),
            {
                credentials: "same-origin",
                headers: { Accept: "application/json" },
            },
        );
        const payload = await response.json();

        if (!response.ok) {
            throw new Error(payload.message || "Status copy dokumen gagal dimuat.");
        }

        status.value = payload;
    } catch (error) {
        statusError.value = error.message;
    } finally {
        requestInFlight = false;
        statusLoading.value = false;
        schedulePolling();
    }
}

function schedulePolling() {
    window.clearTimeout(pollTimer);

    if (props.active && isActive.value) {
        pollTimer = window.setTimeout(() => loadStatus(), 1500);
    }
}

function startCopy() {
    if (!canStart.value) {
        return;
    }

    confirm.require({
        message: `Salin seluruh dokumen karyawan tenant ${configuration.value.tenant_code} dari ${configuration.value.source_bucket} ke folder employees/${configuration.value.tenant_code}/{id_file_karyawan} di ${configuration.value.target_bucket}? Nama file tetap sama, file sumber tidak dihapus, dan database tidak diubah.`,
        header: "Mulai copy dokumen karyawan?",
        icon: "pi pi-copy",
        rejectLabel: "Batal",
        acceptLabel: "Mulai Copy",
        rejectClass: "p-button-secondary p-button-outlined",
        acceptClass: "p-button-primary",
        accept: () => {
            form.clearErrors();
            form.post(route("admin.developer-settings.employee-document-copy.store"), {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => loadStatus(true),
            });
        },
    });
}

function formatNumber(value) {
    return Number(value ?? 0).toLocaleString("id-ID");
}

function formatDate(value) {
    if (!value) {
        return "-";
    }

    return new Intl.DateTimeFormat("id-ID", {
        dateStyle: "medium",
        timeStyle: "short",
    }).format(new Date(value));
}

watch(
    () => props.active,
    (active) => {
        if (active) {
            loadStatus(true);
        } else {
            window.clearTimeout(pollTimer);
        }
    },
    { immediate: true },
);

onBeforeUnmount(() => window.clearTimeout(pollTimer));
</script>

<template>
    <div>
        <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
            <template #title>
                <div class="flex flex-col gap-4 px-1 lg:flex-row lg:items-start lg:justify-between">
                    <div>
                        <h2 class="text-base font-bold text-slate-950 dark:text-white">Copy Dokumen Karyawan</h2>
                        <p class="mt-1 max-w-3xl text-xs leading-5 text-slate-500 dark:text-slate-400">
                            Menyalin seluruh dokumen karyawan dari semua company dalam database tenant, dari
                            <span class="font-mono">SOURCE_AWS_BUCKET</span> ke
                            <span class="font-mono">TENANT_AWS_BUCKET</span> pada folder
                            <span class="font-mono">employees/{TENANT_CODE}/{id_file_karyawan}</span>.
                            Nama file tetap sama, file sumber tidak dihapus, file yang sudah ada tidak ditimpa,
                            dan data database tidak diubah.
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <Button
                            label="Perbarui Status"
                            icon="pi pi-refresh"
                            severity="secondary"
                            outlined
                            :loading="statusLoading"
                            @click="loadStatus(true)"
                        />
                        <Button
                            label="Mulai Copy"
                            icon="pi pi-copy"
                            :loading="form.processing"
                            :disabled="!canStart"
                            @click="startCopy"
                        />
                    </div>
                </div>
            </template>

            <template #content>
                <Message v-if="form.errors.employee_document_copy" severity="error" :closable="false" class="mb-4">
                    {{ form.errors.employee_document_copy }}
                </Message>
                <Message v-if="statusError" severity="error" :closable="false" class="mb-4">
                    {{ statusError }}
                </Message>
                <Message v-if="configuration.error" severity="warn" :closable="false" class="mb-4">
                    {{ configuration.error }}
                </Message>
                <ProgressBar v-if="statusLoading && !status" mode="indeterminate" class="mb-4" />

                <div v-if="status" class="space-y-5">
                    <div class="grid gap-3 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
                        <div class="rounded-2xl border border-slate-200 bg-slate-50/70 p-4 dark:border-slate-800 dark:bg-slate-950/30">
                            <p class="text-xs font-bold uppercase tracking-wide text-slate-400">Konfigurasi sumber dan tujuan</p>
                            <dl class="mt-3 space-y-2 text-sm">
                                <div class="flex justify-between gap-4">
                                    <dt class="text-slate-500">Tenant</dt>
                                    <dd class="font-mono font-semibold text-slate-900 dark:text-white">{{ configuration.tenant_code || "-" }}</dd>
                                </div>
                                <div class="flex justify-between gap-4">
                                    <dt class="text-slate-500">Bucket sumber</dt>
                                    <dd class="max-w-[65%] break-all text-right font-mono font-semibold text-slate-900 dark:text-white">{{ configuration.source_bucket || "-" }}</dd>
                                </div>
                                <div class="flex justify-between gap-4">
                                    <dt class="text-slate-500">Bucket tujuan</dt>
                                    <dd class="max-w-[65%] break-all text-right font-mono font-semibold text-slate-900 dark:text-white">{{ configuration.target_bucket || "-" }}</dd>
                                </div>
                                <div class="flex justify-between gap-4">
                                    <dt class="text-slate-500">Prefix tujuan</dt>
                                    <dd class="max-w-[65%] break-all text-right font-mono font-semibold text-slate-900 dark:text-white">{{ configuration.target_prefix || "-" }}</dd>
                                </div>
                            </dl>
                        </div>

                        <div class="rounded-2xl border border-slate-200 bg-slate-50/70 p-4 dark:border-slate-800 dark:bg-slate-950/30">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <p class="text-xs font-bold uppercase tracking-wide text-slate-400">Status proses</p>
                                <Tag :severity="statusSeverity" :value="statusLabel" />
                            </div>
                            <dl class="mt-3 space-y-2 text-sm">
                                <div class="flex justify-between gap-4">
                                    <dt class="text-slate-500">Mulai</dt>
                                    <dd class="font-semibold text-slate-900 dark:text-white">{{ formatDate(status.started_at) }}</dd>
                                </div>
                                <div class="flex justify-between gap-4">
                                    <dt class="text-slate-500">Selesai</dt>
                                    <dd class="font-semibold text-slate-900 dark:text-white">{{ formatDate(status.finished_at) }}</dd>
                                </div>
                                <div class="flex justify-between gap-4">
                                    <dt class="text-slate-500">Terakhir diperbarui</dt>
                                    <dd class="font-semibold text-slate-900 dark:text-white">{{ formatDate(status.updated_at) }}</dd>
                                </div>
                                <div class="flex justify-between gap-4">
                                    <dt class="text-slate-500">Mode baca Employee</dt>
                                    <dd class="font-semibold text-slate-900 dark:text-white">
                                        {{ configuration.source_fallback_enabled ? "Tenant → Source" : "Tenant saja" }}
                                    </dd>
                                </div>
                            </dl>
                        </div>
                    </div>

                    <Message severity="info" :closable="false">
                        Cutover manual:
                        <span class="font-mono">EMPLOYEE_DOCUMENTS_SOURCE_FALLBACK=true</span> berarti halaman Employee
                        tetap memakai fallback source ketika file belum ada di tenant. Setelah proses copy selesai dan
                        diverifikasi, ubah nilainya menjadi
                        <span class="font-mono">false</span> agar pembacaan hanya memakai bucket tenant.
                    </Message>

                    <Message v-if="status.stalled" severity="warn" :closable="false">
                        Status proses tidak diperbarui lebih dari 15 menit. Worker mungkin berhenti. Proses dapat
                        dimulai kembali; file yang sudah tersalin akan dilewati.
                    </Message>
                    <Message v-else-if="status.status === 'queued'" severity="info" :closable="false">
                        Proses sudah masuk antrean dan menunggu queue worker aktif.
                    </Message>

                    <div v-if="status.status !== 'never'" class="rounded-2xl border border-slate-200 p-4 dark:border-slate-800">
                        <div class="flex items-center justify-between gap-3">
                            <p class="text-sm font-semibold text-slate-900 dark:text-white">Progres karyawan</p>
                            <span class="text-sm font-bold tabular-nums text-slate-700 dark:text-slate-200">
                                {{ formatNumber(status.processed_employees) }}/{{ formatNumber(status.total_employees) }}
                                ({{ progress }}%)
                            </span>
                        </div>
                        <ProgressBar :value="progress" :show-value="false" class="mt-3" />
                    </div>

                    <div class="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-6">
                        <div class="rounded-xl border border-slate-200 p-3 dark:border-slate-800">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Karyawan dipindai</p>
                            <p class="mt-1 text-xl font-bold text-slate-950 dark:text-white">{{ formatNumber(status.total_employees) }}</p>
                        </div>
                        <div class="rounded-xl border border-slate-200 p-3 dark:border-slate-800">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">Dokumen ditemukan</p>
                            <p class="mt-1 text-xl font-bold text-slate-950 dark:text-white">{{ formatNumber(status.documents_found) }}</p>
                        </div>
                        <div class="rounded-xl border border-emerald-200 p-3 dark:border-emerald-900/50">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-emerald-600 dark:text-emerald-300">Disalin</p>
                            <p class="mt-1 text-xl font-bold text-emerald-700 dark:text-emerald-300">{{ formatNumber(status.copied) }}</p>
                        </div>
                        <div class="rounded-xl border border-sky-200 p-3 dark:border-sky-500/30">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-sky-600 dark:text-sky-300">Dilewati</p>
                            <p class="mt-1 text-xl font-bold text-sky-700 dark:text-sky-300">{{ formatNumber(status.skipped) }}</p>
                        </div>
                        <div class="rounded-xl border border-amber-200 p-3 dark:border-amber-900/50">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-amber-600 dark:text-amber-300">Konflik</p>
                            <p class="mt-1 text-xl font-bold text-amber-700 dark:text-amber-300">{{ formatNumber(status.conflicts) }}</p>
                        </div>
                        <div class="rounded-xl border border-rose-200 p-3 dark:border-rose-900/50">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-rose-600 dark:text-rose-300">Gagal</p>
                            <p class="mt-1 text-xl font-bold text-rose-700 dark:text-rose-300">{{ formatNumber(status.failed) }}</p>
                        </div>
                    </div>

                    <div class="flex flex-wrap gap-2 text-xs">
                        <Tag severity="secondary">{{ formatNumber(status.eligible_employees) }} karyawan unik</Tag>
                        <Tag severity="secondary">{{ formatNumber(status.employees_with_documents) }} punya dokumen</Tag>
                        <Tag severity="secondary">{{ formatNumber(status.employees_without_reference) }} tanpa ID dokumen</Tag>
                        <Tag v-if="Number(status.duplicate_references) > 0" severity="warn">
                            {{ formatNumber(status.duplicate_references) }} ID dokumen duplikat
                        </Tag>
                        <Tag v-if="Number(status.batch_failed_jobs) > 0" severity="danger">
                            {{ formatNumber(status.batch_failed_jobs) }} job gagal
                        </Tag>
                    </div>

                    <Message v-if="status.status === 'completed'" severity="success" :closable="false">
                        Copy dokumen selesai. Seluruh karyawan telah diproses tanpa kegagalan atau konflik file.
                    </Message>
                    <Message v-else-if="status.status === 'completed_with_errors'" severity="warn" :closable="false">
                        Copy selesai dengan catatan. Periksa konflik atau kegagalan di bawah, lalu jalankan ulang proses
                        untuk mencoba file yang belum tersalin.
                    </Message>
                    <Message v-else-if="status.status === 'failed'" severity="error" :closable="false">
                        Proses copy gagal. Periksa catatan worker, lalu jalankan ulang setelah masalah diperbaiki.
                    </Message>

                    <div v-if="status.failures?.length" class="overflow-hidden rounded-2xl border border-slate-200 dark:border-slate-800">
                        <div class="border-b border-slate-200 bg-slate-50 px-4 py-3 dark:border-slate-800 dark:bg-slate-950/40">
                            <p class="text-sm font-bold text-slate-900 dark:text-white">Catatan kegagalan dan konflik</p>
                            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">
                                Maksimal 50 catatan terbaru ditampilkan.
                            </p>
                        </div>
                        <div class="max-h-80 divide-y divide-slate-100 overflow-y-auto dark:divide-slate-800">
                            <div
                                v-for="(failure, index) in status.failures"
                                :key="`${failure.type}-${failure.path || index}-${index}`"
                                class="grid gap-1 px-4 py-3 text-xs md:grid-cols-[90px_minmax(0,1fr)]"
                            >
                                <Tag
                                    :severity="failure.type === 'conflict' ? 'warn' : 'danger'"
                                    :value="failure.type === 'conflict' ? 'Konflik' : failure.type === 'job' ? 'Job' : 'Gagal'"
                                    class="h-fit"
                                />
                                <div class="min-w-0">
                                    <p class="break-all font-mono font-semibold text-slate-800 dark:text-slate-100">
                                        {{ failure.path || failure.employee || "Worker job" }}
                                    </p>
                                    <p class="mt-1 leading-5 text-slate-500 dark:text-slate-400">{{ failure.message }}</p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </template>
        </Card>
    </div>
</template>
