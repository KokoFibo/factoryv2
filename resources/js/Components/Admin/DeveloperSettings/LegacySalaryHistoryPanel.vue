<script setup>
import { ref } from "vue";
import { router } from "@inertiajs/vue3";
import { useConfirm } from "primevue/useconfirm";
import EmptyState from "@/Components/Admin/EmptyState.vue";

const props = defineProps({
    active: { type: Boolean, default: false },
    sourceDatabase: { type: String, default: "" },
    result: { type: Object, default: null },
});

const confirm = useConfirm();
const processing = ref(false);

function preview() {
    processing.value = true;
    router.post(route("admin.developer-settings.legacy-salary-history.preview"), {}, {
        preserveScroll: true,
        onFinish: () => {
            processing.value = false;
        },
    });
}

function runImport() {
    confirm.require({
        message: "Import riwayat gaji dari payroll lama? Data dibaca hanya dari tabel payrolls, riwayat lama dari payrolls_1 akan dibersihkan, dan database sumber tidak diubah.",
        header: "Import riwayat gaji?",
        icon: "pi pi-exclamation-triangle",
        rejectLabel: "Batal",
        acceptLabel: "Ya, import",
        rejectClass: "p-button-secondary p-button-outlined",
        acceptClass: "p-button-danger",
        accept: () => {
            processing.value = true;
            router.post(route("admin.developer-settings.legacy-salary-history.import"), {}, {
                preserveScroll: true,
                onFinish: () => {
                    processing.value = false;
                },
            });
        },
    });
}

function formatNumber(value) {
    return Number(value || 0).toLocaleString("id-ID");
}
</script>

<template>
    <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
        <template #title>
            <div class="flex flex-col gap-3 px-1 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 class="text-base font-bold text-slate-950 dark:text-white">Import riwayat gaji lama</h2>
                    <p class="mt-1 max-w-4xl text-xs leading-5 text-slate-500 dark:text-slate-400">
                        Membaca langsung tabel <span class="font-mono font-semibold">payrolls</span> dari
                        <span class="font-semibold">{{ sourceDatabase || "database source" }}</span>.
                        Tabel sumber lain tidak digunakan.
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button
                        label="Preview"
                        icon="pi pi-search"
                        severity="secondary"
                        outlined
                        :loading="processing"
                        @click="preview"
                    />
                    <Button
                        label="Import"
                        icon="pi pi-download"
                        severity="danger"
                        :disabled="!active || processing"
                        @click="runImport"
                    />
                </div>
            </div>
        </template>
        <template #content>
            <Message v-if="$page.props.errors?.legacy_salary_history" severity="error" :closable="false">
                {{ $page.props.errors.legacy_salary_history }}
            </Message>

            <template v-else-if="result">
                <Message :severity="result.mode === 'import' ? 'success' : 'info'" :closable="false" class="mb-4">
                    {{ result.mode === "import" ? "Import selesai." : "Simulasi selesai. Belum ada riwayat yang ditulis." }}
                </Message>

                <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    <div class="rounded-xl border border-slate-200 p-4 dark:border-slate-700">
                        <p class="text-xs text-slate-500">Payroll source</p>
                        <p class="mt-1 text-2xl font-extrabold text-slate-900 dark:text-white">{{ formatNumber(result.source_rows) }}</p>
                    </div>
                    <div class="rounded-xl border border-slate-200 p-4 dark:border-slate-700">
                        <p class="text-xs text-slate-500">Karyawan cocok</p>
                        <p class="mt-1 text-2xl font-extrabold text-sky-700 dark:text-sky-300">{{ formatNumber(result.matched_employees) }}</p>
                    </div>
                    <div class="rounded-xl border border-slate-200 p-4 dark:border-slate-700">
                        <p class="text-xs text-slate-500">Riwayat yang dibentuk</p>
                        <p class="mt-1 text-2xl font-extrabold text-emerald-700 dark:text-emerald-300">{{ formatNumber(result.history_rows) }}</p>
                    </div>
                    <div class="rounded-xl border border-slate-200 p-4 dark:border-slate-700">
                        <p class="text-xs text-slate-500">NIP tidak ditemukan</p>
                        <p class="mt-1 text-2xl font-extrabold text-amber-700 dark:text-amber-300">{{ formatNumber(result.unmatched_rows) }}</p>
                    </div>
                </div>

                <div v-if="result.mode === 'import'" class="mt-4 flex flex-wrap gap-2">
                    <Tag severity="success">Dibuat: {{ formatNumber(result.created) }}</Tag>
                    <Tag severity="info">Diperbarui: {{ formatNumber(result.updated) }}</Tag>
                    <Tag severity="secondary">Tidak berubah: {{ formatNumber(result.unchanged) }}</Tag>
                    <Tag v-if="Number(result.removed_obsolete) > 0" severity="warn">
                        Riwayat payrolls_1 dibersihkan: {{ formatNumber(result.removed_obsolete) }}
                    </Tag>
                </div>

                <div v-if="result.unmatched_nips?.length" class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-xs text-amber-800 dark:border-amber-500/20 dark:bg-amber-500/10 dark:text-amber-200">
                    NIP tanpa karyawan target: {{ result.unmatched_nips.join(", ") }}
                </div>

                <DataTable :value="result.sample || []" class="mt-5" scrollable>
                    <template #empty>
                        <EmptyState
                            title="Tidak ada contoh riwayat"
                            description="Pastikan payroll lama memiliki gaji pokok dan NIP yang cocok."
                            icon="pi pi-database"
                        />
                    </template>
                    <Column field="employee_nip" header="NIP" frozen style="min-width: 100px" />
                    <Column field="employee_name" header="Karyawan" style="min-width: 210px" />
                    <Column field="period_month" header="Periode" style="min-width: 100px" />
                    <Column field="payroll_method" header="Tipe" style="min-width: 100px" />
                    <Column header="Gaji lama" style="min-width: 150px">
                        <template #body="{ data }">{{ data.old_base_salary === null ? "Awal" : formatNumber(data.old_base_salary) }}</template>
                    </Column>
                    <Column header="Gaji baru" style="min-width: 150px">
                        <template #body="{ data }">{{ formatNumber(data.new_base_salary) }}</template>
                    </Column>
                </DataTable>
            </template>

            <EmptyState
                v-else
                title="Belum ada preview"
                description="Klik Preview untuk membaca payroll lama tanpa menulis data."
                icon="pi pi-history"
            />
        </template>
    </Card>
</template>
