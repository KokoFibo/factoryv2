<script setup>
import { ref } from "vue";
import { Head, Link, router } from "@inertiajs/vue3";
import AdminLayout from "@/Layouts/AdminLayout.vue";
import PageHeader from "@/Components/Admin/PageHeader.vue";

const props = defineProps({
    batch: { type: Object, required: true },
    records: { type: Object, required: true },
    columns: { type: Array, required: true },
    filters: { type: Object, required: true },
    filterOptions: { type: Object, required: true },
});

const currency = new Intl.NumberFormat("id-ID", {
    style: "currency",
    currency: "IDR",
    maximumFractionDigits: 4,
});
const numberFormat = new Intl.NumberFormat("id-ID", { maximumFractionDigits: 4 });
const filterForm = ref({
    search: props.filters.search || "",
    company: props.filters.company || "",
    department: props.filters.department || "",
    status: props.filters.status || "",
    ptkp: props.filters.ptkp || "",
    ter: props.filters.ter || "",
});

function toOptions(values) {
    return values.map((value) => ({ value, label: value }));
}

function applyFilters() {
    router.get(route("admin.payroll-history.show", props.batch.id), filterForm.value, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}

function resetFilters() {
    filterForm.value = {
        search: "",
        company: "",
        department: "",
        status: "",
        ptkp: "",
        ter: "",
    };
    applyFilters();
}

function onPage(event) {
    router.get(
        route("admin.payroll-history.show", props.batch.id),
        { ...filterForm.value, page: event.page + 1 },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}

function exportBatch() {
    window.location.assign(route("admin.payroll-history.export", props.batch.id));
}

function displayValue(record, column) {
    const value = record.values?.[column.key];

    if (value === null || value === undefined || value === "") {
        return "-";
    }

    if (column.type === "boolean") {
        return value ? "Yes" : "-";
    }

    if (column.type === "money") {
        return currency.format(Number(value));
    }

    if (column.type === "decimal" || column.type === "number") {
        return numberFormat.format(Number(value));
    }

    if (column.type === "percent") {
        return `${numberFormat.format(Number(value))}%`;
    }

    return value;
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

function statusSeverity(status) {
    return {
        completed: "success",
        superseded: "warn",
        failed: "danger",
    }[status] || "secondary";
}
</script>

<template>
    <Head :title="`Payroll Historis ${batch.period_label}`" />

    <AdminLayout>
        <div class="space-y-6">
            <PageHeader
                :title="`Payroll Historis ${batch.period_label}`"
                description="Data payroll lengkap dari sistem lama. Read-only dan berasal dari file Excel yang diimport."
                eyebrow="Arsip read-only"
            >
                <template #actions>
                    <Link :href="route('admin.payroll-history.index')">
                        <Button label="Kembali" icon="pi pi-arrow-left" severity="secondary" outlined />
                    </Link>
                    <Button label="Export Excel Asli" icon="pi pi-file-excel" severity="success" @click="exportBatch" />
                </template>
            </PageHeader>

            <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                <template #content>
                    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                        <div class="rounded-xl bg-slate-50 p-4 dark:bg-slate-800/60">
                            <p class="text-xs font-medium text-slate-500">File Sumber</p>
                            <p class="mt-1 break-all text-sm font-semibold text-slate-900 dark:text-white">{{ batch.original_filename }}</p>
                        </div>
                        <div class="rounded-xl bg-slate-50 p-4 dark:bg-slate-800/60">
                            <p class="text-xs font-medium text-slate-500">Status Pembayaran</p>
                            <div class="mt-2 flex flex-wrap gap-2">
                                <Tag :severity="statusSeverity(batch.status)">{{ batch.status_label }}</Tag>
                                <Tag severity="success">Sudah dibayar</Tag>
                            </div>
                            <p class="mt-1 text-xs text-slate-400">{{ formatDateTime(batch.paid_at) }}</p>
                        </div>
                        <div class="rounded-xl bg-slate-50 p-4 dark:bg-slate-800/60">
                            <p class="text-xs font-medium text-slate-500">Jumlah Karyawan</p>
                            <p class="mt-1 text-lg font-extrabold text-slate-900 dark:text-white">{{ batch.employee_count.toLocaleString("id-ID") }}</p>
                            <p class="text-xs text-slate-400">{{ batch.row_count.toLocaleString("id-ID") }} baris data</p>
                        </div>
                        <div class="rounded-xl bg-slate-50 p-4 dark:bg-slate-800/60">
                            <p class="text-xs font-medium text-slate-500">Total Gaji</p>
                            <p class="mt-1 text-lg font-extrabold text-emerald-700 dark:text-emerald-300">{{ currency.format(batch.total_salary) }}</p>
                            <p class="text-xs text-slate-400">Kolom AT — Total</p>
                        </div>
                    </div>
                </template>
            </Card>

            <Card class="overflow-hidden border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                <template #title>
                    <div class="px-1">
                        <h2 class="text-base font-bold text-slate-950 dark:text-white">Detail Payroll</h2>
                        <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">
                            Seluruh {{ columns.length }} kolom format lama ditampilkan sesuai urutan sumber.
                        </p>
                    </div>
                </template>
                <template #content>
                    <div class="mb-5 grid gap-3 md:grid-cols-3 xl:grid-cols-6 xl:items-end">
                        <label class="space-y-1.5 text-xs font-semibold text-slate-600 dark:text-slate-300">
                            <span>Cari Karyawan</span>
                            <InputText v-model="filterForm.search" placeholder="Nama atau ID" class="w-full" @keyup.enter="applyFilters" />
                        </label>
                        <label class="space-y-1.5 text-xs font-semibold text-slate-600 dark:text-slate-300">
                            <span>Company</span>
                            <Select v-model="filterForm.company" :options="toOptions(filterOptions.companies)" option-label="label" option-value="value" placeholder="Semua" show-clear class="w-full" />
                        </label>
                        <label class="space-y-1.5 text-xs font-semibold text-slate-600 dark:text-slate-300">
                            <span>Department</span>
                            <Select v-model="filterForm.department" :options="toOptions(filterOptions.departments)" option-label="label" option-value="value" placeholder="Semua" show-clear class="w-full" />
                        </label>
                        <label class="space-y-1.5 text-xs font-semibold text-slate-600 dark:text-slate-300">
                            <span>Status</span>
                            <Select v-model="filterForm.status" :options="toOptions(filterOptions.statuses)" option-label="label" option-value="value" placeholder="Semua" show-clear class="w-full" />
                        </label>
                        <label class="space-y-1.5 text-xs font-semibold text-slate-600 dark:text-slate-300">
                            <span>PTKP</span>
                            <Select v-model="filterForm.ptkp" :options="toOptions(filterOptions.ptkps)" option-label="label" option-value="value" placeholder="Semua" show-clear class="w-full" />
                        </label>
                        <div class="flex gap-2">
                            <Button label="Terapkan" icon="pi pi-filter" severity="secondary" @click="applyFilters" />
                            <Button label="Reset" severity="secondary" text @click="resetFilters" />
                        </div>
                    </div>

                    <DataTable
                        :value="records.data"
                        lazy
                        paginator
                        :rows="records.per_page"
                        :total-records="records.total"
                        :first="(records.current_page - 1) * records.per_page"
                        scrollable
                        scroll-height="720px"
                        data-key="id"
                        @page="onPage"
                    >
                        <template #empty>
                            <p class="py-8 text-center text-sm text-slate-500">Tidak ada data yang cocok dengan filter.</p>
                        </template>
                        <Column
                            v-for="column in columns"
                            :key="column.key"
                            :header="column.header"
                            :style="{ minWidth: `${column.width}px` }"
                        >
                            <template #body="{ data }">
                                <span class="whitespace-nowrap text-xs text-slate-700 dark:text-slate-200">
                                    {{ displayValue(data, column) }}
                                </span>
                            </template>
                        </Column>
                        <Column header="Validasi" style="min-width: 160px">
                            <template #body="{ data }">
                                <Tag :severity="data.validationStatus === 'valid' ? 'success' : 'warn'">
                                    {{ data.validationStatus === "valid" ? "Cocok" : "Ada selisih" }}
                                </Tag>
                            </template>
                        </Column>
                    </DataTable>
                </template>
            </Card>
        </div>
    </AdminLayout>
</template>
