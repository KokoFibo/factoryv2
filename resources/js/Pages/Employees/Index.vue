<script setup>
import { computed, reactive, ref } from "vue";
import { Head, Link, router, usePage } from "@inertiajs/vue3";
import { useConfirm } from "primevue/useconfirm";
import AdminLayout from "@/Layouts/AdminLayout.vue";
import PageHeader from "@/Components/Admin/PageHeader.vue";
import FormField from "@/Components/Admin/FormField.vue";
import SearchFilterToolbar from "@/Components/Admin/SearchFilterToolbar.vue";
import EmployeeBankAccountAuditDialog from "@/Components/Admin/EmployeeBankAccountAuditDialog.vue";
import EmployeeNotificationDialog from "@/Components/Admin/EmployeeNotificationDialog.vue";
import FrontendTableCell from "@/Components/Admin/FrontendTableCell.vue";

const props = defineProps({
    karyawans: { type: Object, required: true },
    bankAccountAudit: { type: Object, required: true },
    canManageSalaryAdjustment: { type: Boolean, default: false },
    incompleteEmployees: { type: Array, default: () => [] },
    filters: { type: Object, required: true },
    filterOptions: { type: Object, required: true },
    extraColumns: { type: Array, default: () => [] },
    canSendNotifications: { type: Boolean, default: false },
    notificationCampaigns: { type: Array, default: () => [] },
    notificationAudienceOptions: { type: Object, required: true },
    canPrintIdCard: { type: Boolean, default: false },
});

const confirm = useConfirm();
const page = usePage();
const canExport = computed(() => page.props.auth?.can?.exportEmployees ?? false);
const canExportKhusus = computed(() => page.props.auth?.can?.exportEmployeesKhusus ?? false);
const canMutate = computed(() => (
    Number(page.props.auth?.user?.role) >= 7
    || !page.props.auth?.can?.mutationLocked
));
const canDeleteEmployee = computed(() => (
    Number(page.props.auth?.user?.role) >= 6
    && canMutate.value
));
const loading = ref(false);
const searchTimer = ref(null);
const filtersExpanded = ref(false);
const filters = reactive(normalizedFilterState(props.filters));
const exportMenu = ref(null);
const specialExportDialog = ref(false);
const incompleteDialog = ref(false);
const bankAccountDialogVisible = ref(false);
const notificationDialogVisible = ref(false);
const incompleteCount = computed(() => props.incompleteEmployees.length);
const visibleTableColumns = computed(() => props.extraColumns.filter(
    (column) => !column.sticky && !["employee-actions", "attendance-actions", "payroll-detail"].includes(column.type),
));
const aiPrompt = ref("");
const aiResult = ref(null);
const aiToken = ref("");
const aiLoading = ref(false);
const aiError = ref("");
const activeFilterCount = computed(() => [
    filters.status,
    filters.companyId,
    filters.directorateId,
    filters.departmentId,
    filters.jabatanId,
    filters.payrollMethod,
].filter(Boolean).length);

const previousMonth = new Date(new Date().getFullYear(), new Date().getMonth() - 1, 1);
const specialExport = reactive({
    semuaData: false,
    bulan: previousMonth.getMonth() + 1,
    tahun: previousMonth.getFullYear(),
});

const months = [
    "Januari", "Februari", "Maret", "April", "Mei", "Juni",
    "Juli", "Agustus", "September", "Oktober", "November", "Desember",
].map((label, index) => ({ value: index + 1, label }));

const years = Array.from(
    { length: 12 },
    (_, index) => new Date().getFullYear() - 10 + index,
);

const exportMenuItems = computed(() => {
    const items = [];

    if (canExport.value) {
        items.push({
            label: "Export Excel Karyawan",
            icon: "pi pi-file-excel",
            command: exportEmployees,
        });
    }

    if (canExportKhusus.value) {
        items.push({
            label: "Export Data Khusus",
            icon: "pi pi-file-export",
            command: () => {
                specialExportDialog.value = true;
            },
        });
    }

    return items;
});

const currency = new Intl.NumberFormat("id-ID", {
    style: "currency",
    currency: "IDR",
    maximumFractionDigits: 0,
});

function normalizedFilterState(source) {
    return {
        ...source,
        companyId: filterId(source.companyId),
        directorateId: filterId(source.directorateId),
        departmentId: filterId(source.departmentId),
        jabatanId: filterId(source.jabatanId),
        perPage: Number(source.perPage) || 10,
    };
}

function filterId(value) {
    if (value === null || value === undefined || value === "") {
        return null;
    }

    const id = Number(value);

    return Number.isFinite(id) ? id : null;
}

function employeeStatusSeverity(status) {
    return {
        PKWT: "success",
        PKWTT: "success",
        Dirumahkan: "info",
        Resigned: "warn",
        Blacklist: "danger",
    }[status] || "secondary";
}

function queryState() {
    return {
        search: filters.search || "",
        status: filters.status ?? "",
        companyId: filters.companyId ?? "",
        directorateId: filters.directorateId ?? "",
        departmentId: filters.departmentId ?? "",
        jabatanId: filters.jabatanId ?? "",
        payrollMethod: filters.payrollMethod ?? "",
        perPage: filters.perPage,
        sortField: filters.sortField,
        sortDirection: filters.sortDirection,
        page: 1,
    };
}

function load(resetPage = true) {
    clearAiSearch();
    const query = queryState();

    if (!resetPage) {
        query.page = props.karyawans.current_page;
    }

    router.get(route("admin.employees.index"), query, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        onStart: () => {
            loading.value = true;
        },
        onFinish: () => {
            loading.value = false;
        },
    });
}

function onSearch() {
    window.clearTimeout(searchTimer.value);
    searchTimer.value = window.setTimeout(() => load(true), 300);
}

function resetFilters() {
    window.clearTimeout(searchTimer.value);
    Object.assign(filters, {
        search: "",
        status: "active",
        companyId: null,
        directorateId: null,
        departmentId: null,
        jabatanId: null,
        payrollMethod: "",
        perPage: 10,
        sortField: "nip",
        sortDirection: "desc",
    });
    load(true);
}

function onPage(event) {
    router.get(route("admin.employees.index"), {
        ...queryState(),
        page: event.page + 1,
        perPage: event.rows,
    }, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        onStart: () => {
            loading.value = true;
        },
        onFinish: () => {
            loading.value = false;
        },
    });
}

function onSort(event) {
    filters.sortField = event.sortField || "nip";
    filters.sortDirection = event.sortOrder === 1 ? "asc" : "desc";
    load(true);
}

function deleteEmployee(employee) {
    confirm.require({
        message: `Data ${employee.nama} akan dihapus secara permanen. Tindakan ini tidak dapat dibatalkan.`,
        header: "Hapus data karyawan?",
        icon: "pi pi-exclamation-triangle",
        rejectLabel: "Batal",
        acceptLabel: "Hapus Karyawan",
        rejectClass: "p-button-secondary p-button-outlined",
        acceptClass: "p-button-danger",
        accept: () => {
            router.delete(route("admin.employees.destroy", { karyawan: employee.uuid }), {
                preserveScroll: true,
            });
        },
    });
}

function normalizedWhatsAppNumber(value) {
    const digits = String(value || "").replace(/\D/g, "");

    if (!digits) {
        return "";
    }

    if (digits.startsWith("62")) {
        return digits;
    }

    if (digits.startsWith("0")) {
        return `62${digits.slice(1)}`;
    }

    if (digits.startsWith("8")) {
        return `62${digits}`;
    }

    return digits;
}

function openWhatsApp(value) {
    const number = normalizedWhatsAppNumber(value);

    if (!number) {
        return;
    }

    window.open(`https://wa.me/${number}`, "_blank", "noopener,noreferrer");
}

function printIdCard(employee) {
    window.open(
        route("admin.employees.id-card.print", { karyawan: employee.uuid }),
        "_blank",
        "noopener,noreferrer",
    );
}

function exportEmployees() {
    const query = new URLSearchParams(queryState()).toString();
    window.location.assign(`${route("admin.employees.export")}?${query}`);
}

function xsrfToken() {
    return decodeURIComponent(
        document.cookie
            .split("; ")
            .find((cookie) => cookie.startsWith("XSRF-TOKEN="))
            ?.split("=")
            .slice(1)
            .join("=") ?? "",
    );
}

async function runAiSearch(page = 1, perPage = 25, reuseQuery = false) {
    if (!reuseQuery && aiPrompt.value.trim() === "") {
        aiError.value = "Tulis permintaan AI terlebih dahulu.";

        return;
    }

    aiLoading.value = true;
    aiError.value = "";

    try {
        const response = await fetch(route("admin.employees.ai-search.search"), {
            method: "POST",
            headers: {
                Accept: "application/json",
                "Content-Type": "application/json",
                "X-Requested-With": "XMLHttpRequest",
                "X-XSRF-TOKEN": xsrfToken(),
            },
            body: JSON.stringify({
                prompt: aiPrompt.value.trim(),
                query_token: reuseQuery ? aiToken.value : null,
                page,
                per_page: perPage,
            }),
        });
        const payload = await response.json();

        if (!response.ok) {
            aiError.value = payload.errors
                ? Object.values(payload.errors).flat()[0]
                : payload.message || "AI Search gagal diproses.";

            return;
        }

        aiResult.value = payload;
        aiToken.value = payload.query_token;
    } catch {
        aiError.value = "AI Search tidak dapat dihubungi. Periksa konfigurasi Gemini.";
    } finally {
        aiLoading.value = false;
    }
}

function submitAiSearch() {
    aiToken.value = "";
    runAiSearch(1, 25, false);
}

function clearAiSearch() {
    aiResult.value = null;
    aiToken.value = "";
    aiError.value = "";
}

function onAiPage(event) {
    runAiSearch(event.page + 1, event.rows, true);
}

function exportAiSearch() {
    if (!aiToken.value) {
        return;
    }

    window.location.assign(
        `${route("admin.employees.ai-search.export")}?query_token=${encodeURIComponent(aiToken.value)}`,
    );
}

function toggleExportMenu(event) {
    exportMenu.value.toggle(event);
}

function submitSpecialExport() {
    const query = new URLSearchParams({
        semua_data: specialExport.semuaData ? "1" : "0",
        bulan: String(specialExport.bulan),
        tahun: String(specialExport.tahun),
    }).toString();

    specialExportDialog.value = false;
    window.location.assign(`${route("admin.employees.export-khusus")}?${query}`);
}

function formatDate(value) {
    if (!value) {
        return "-";
    }

    const [year, month, day] = value.split("-");

    return `${day}/${month}/${year}`;
}

function extraColumnLabel(data, column) {
    const value = data.extra_values?.[column.key];

    if (value === null || value === undefined || value === "") {
        return "-";
    }

    if (column.type === "date") {
        return formatDate(String(value));
    }

    if (column.type === "currency") {
        return currency.format(Number(value));
    }

    if (column.type === "number") {
        return Number(value).toLocaleString("id-ID");
    }

    return String(value);
}
</script>

<template>
    <Head title="Employees" />

    <AdminLayout>
        <div class="space-y-6">
            <PageHeader
                title="Employees"
                description="Kelola data karyawan, struktur organisasi, dan informasi penggajian dalam satu tempat."
                eyebrow="People operations"
            >
                <template #actions>
                    <Button
                        v-if="canSendNotifications"
                        label="Kirim Notifikasi"
                        icon="pi pi-send"
                        severity="secondary"
                        outlined
                        @click="notificationDialogVisible = true"
                    />
                    <Link v-if="canManageSalaryAdjustment" :href="route('admin.employees.salary-adjustments.index')">
                        <Button label="Penyesuaian Gaji" icon="pi pi-chart-line" severity="secondary" outlined />
                    </Link>
                    <Button
                        label="Cek Nomor Rekening"
                        icon="pi pi-credit-card"
                        severity="secondary"
                        outlined
                        @click="bankAccountDialogVisible = true"
                    />
                    <Button
                        v-if="canExport || canExportKhusus"
                        label="Export"
                        icon="pi pi-download"
                        icon-pos="right"
                        severity="secondary"
                        outlined
                        aria-haspopup="true"
                        aria-controls="employee-export-menu"
                        @click="toggleExportMenu"
                    />
                    <Menu id="employee-export-menu" ref="exportMenu" :model="exportMenuItems" popup />
                    <Link v-if="canMutate" :href="route('admin.employees.create')">
                        <Button label="Tambah Karyawan" icon="pi pi-plus" />
                    </Link>
                </template>
            </PageHeader>

            <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                <template #title>
                    <div class="px-1">
                        <h2 class="text-base font-bold text-slate-950 dark:text-white">Pencarian & Filter</h2>
                        <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">Filter aktif juga berlaku saat mengekspor data.</p>
                    </div>
                </template>
                <template #content>
                    <SearchFilterToolbar
                        v-model="filters.search"
                        v-model:expanded="filtersExpanded"
                        panel-id="employee-filter-panel"
                        placeholder="Cari nama, email, atau ID karyawan"
                        :filter-count="activeFilterCount"
                        @search="onSearch"
                    >
                        <div class="mb-3 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                            <p class="text-xs font-medium text-slate-500 dark:text-slate-400">
                                Persempit daftar berdasarkan organisasi atau status.
                            </p>
                            <Button
                                label="Reset filter"
                                icon="pi pi-filter-slash"
                                severity="secondary"
                                text
                                size="small"
                                @click="resetFilters"
                            />
                        </div>
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
                            <Select
                                v-model="filters.status"
                                :options="filterOptions.statuses"
                                option-label="label"
                                option-value="value"
                                placeholder="Semua Status"
                                show-clear
                                class="h-11 w-full"
                                @update:model-value="load(true)"
                            />
                            <Select
                                v-model="filters.companyId"
                                :options="filterOptions.companies"
                                option-label="label"
                                option-value="value"
                                placeholder="Semua Company"
                                filter
                                show-clear
                                class="h-11 w-full"
                                @update:model-value="load(true)"
                            />
                            <Select
                                v-model="filters.directorateId"
                                :options="filterOptions.directorates"
                                option-label="label"
                                option-value="value"
                                placeholder="Semua Directorate"
                                filter
                                show-clear
                                class="h-11 w-full"
                                @update:model-value="load(true)"
                            />
                            <Select
                                v-model="filters.departmentId"
                                :options="filterOptions.departments"
                                option-label="label"
                                option-value="value"
                                placeholder="Semua Department"
                                filter
                                show-clear
                                class="h-11 w-full"
                                @update:model-value="load(true)"
                            />
                            <Select
                                v-model="filters.jabatanId"
                                :options="filterOptions.jabatans"
                                option-label="label"
                                option-value="value"
                                placeholder="Semua Jabatan"
                                filter
                                show-clear
                                class="h-11 w-full"
                                @update:model-value="load(true)"
                            />
                            <Select
                                v-model="filters.payrollMethod"
                                :options="filterOptions.payrollMethods"
                                option-label="label"
                                option-value="value"
                                placeholder="Semua Metode Penggajian"
                                show-clear
                                class="h-11 w-full"
                                @update:model-value="load(true)"
                            />
                        </div>
                    </SearchFilterToolbar>

                    <div class="mt-5 border-t border-slate-200 pt-5 dark:border-slate-800">
                        <div class="mb-2 flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                                <p class="text-sm font-bold text-slate-900 dark:text-white">AI Search Employee</p>
                                <p class="text-xs text-slate-500 dark:text-slate-400">
                                    Tekan Enter atau Search. Hasil akan menggantikan tabel di halaman ini.
                                </p>
                            </div>
                            <Button
                                v-if="aiResult"
                                label="Kembali ke daftar normal"
                                icon="pi pi-times"
                                size="small"
                                text
                                severity="secondary"
                                @click="clearAiSearch"
                            />
                        </div>
                        <form class="flex flex-col gap-2 sm:flex-row" @submit.prevent="submitAiSearch">
                            <div class="relative flex-1">
                                <i class="pi pi-sparkles absolute left-3 top-1/2 -translate-y-1/2 text-brand-500" />
                                <InputText
                                    v-model="aiPrompt"
                                    placeholder="Tampilkan karyawan S1 Akuntansi di department Finance"
                                    class="h-11 w-full pl-9"
                                />
                            </div>
                            <Button
                                type="submit"
                                label="Search"
                                icon="pi pi-search"
                                class="h-11 w-full sm:w-auto"
                                :loading="aiLoading"
                            />
                            <Button
                                v-if="aiResult"
                                label="Export Excel"
                                icon="pi pi-file-excel"
                                severity="success"
                                outlined
                                class="h-11 w-full sm:w-auto"
                                @click="exportAiSearch"
                            />
                        </form>
                        <Message v-if="aiError" severity="error" :closable="false" class="mt-3">
                            {{ aiError }}
                        </Message>
                    </div>
                </template>
            </Card>

            <Card class="overflow-hidden border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                <template #title>
                    <div class="flex flex-col gap-3 px-1 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <div class="flex flex-wrap items-center gap-2">
                                <h2 class="text-base font-bold text-slate-950 dark:text-white">
                                    {{ aiResult ? "Hasil AI Search Employee" : "Daftar Karyawan" }}
                                </h2>
                                <Button
                                    v-if="incompleteCount"
                                    :label="`${incompleteCount.toLocaleString('id-ID')} NIP belum lengkap`"
                                    icon="pi pi-exclamation-triangle"
                                    size="small"
                                    severity="danger"
                                    rounded
                                    @click="incompleteDialog = true"
                                />
                            </div>
                            <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">
                                {{ (aiResult?.pagination.total ?? karyawans.total).toLocaleString("id-ID") }} data ditemukan
                            </p>
                        </div>
                        <div class="flex items-center gap-2">
                            <span class="text-xs text-slate-400">Per halaman</span>
                            <Select
                                v-model="filters.perPage"
                                :options="filterOptions.perPage"
                                class="w-24 min-w-24"
                                @update:model-value="load(true)"
                            />
                        </div>
                    </div>
                </template>
                <template #content>
                    <DataTable
                        v-if="aiResult"
                        :value="aiResult.rows"
                        :loading="aiLoading"
                        data-key="row_id"
                        paginator
                        lazy
                        :first="(aiResult.pagination.current_page - 1) * aiResult.pagination.per_page"
                        :rows="aiResult.pagination.per_page"
                        :rows-per-page-options="[15, 25, 50, 100]"
                        :total-records="aiResult.pagination.total"
                        scrollable
                        scroll-height="620px"
                        class="text-sm"
                        @page="onAiPage"
                    >
                        <template #empty>
                            <div class="py-12 text-center">
                                <i class="pi pi-search text-3xl text-slate-300" />
                                <h3 class="mt-3 text-sm font-bold text-slate-900 dark:text-white">Tidak ada hasil AI</h3>
                            </div>
                        </template>
                        <Column
                            v-for="column in aiResult.columns"
                            :key="column.key"
                            :field="column.key"
                            :header="column.label"
                            style="min-width: 145px"
                        >
                            <template #body="{ data }">
                                <span :class="data[column.key] === 'Disembunyikan'
                                    ? 'font-semibold text-amber-600 dark:text-amber-300'
                                    : 'text-slate-700 dark:text-slate-200'">
                                    {{ data[column.key] ?? "-" }}
                                </span>
                            </template>
                        </Column>
                    </DataTable>
                    <DataTable
                        v-else
                        :value="karyawans.data"
                        :loading="loading"
                        :paginator="true"
                        :rows="karyawans.per_page"
                        :total-records="karyawans.total"
                        :first="(karyawans.current_page - 1) * karyawans.per_page"
                        :lazy="true"
                        :sort-field="filters.sortField"
                        :sort-order="filters.sortDirection === 'asc' ? 1 : -1"
                        removable-sort
                        scrollable
                        scroll-height="620px"
                        class="text-sm"
                        @page="onPage"
                        @sort="onSort"
                    >
                        <template #empty>
                            <div class="py-12 text-center">
                                <i class="pi pi-inbox text-3xl text-slate-300" />
                                <h3 class="mt-3 text-sm font-bold text-slate-900 dark:text-white">Belum ada data karyawan</h3>
                                <p class="mt-1 text-xs text-slate-400">Coba ubah filter atau tambahkan karyawan baru.</p>
                            </div>
                        </template>

                        <Column field="nip" header="NIP" sortable frozen align-frozen="left" style="width: 110px; min-width: 110px">
                            <template #body="{ data }">
                                <Link v-if="canMutate" :href="route('admin.employees.edit', { karyawan: data.uuid })" class="font-semibold text-slate-700 hover:text-brand-600 dark:text-slate-200 dark:hover:text-brand-400">
                                    {{ data.nip }}
                                </Link>
                                <span v-else class="font-semibold text-slate-700 dark:text-slate-200">{{ data.nip }}</span>
                            </template>
                        </Column>
                        <Column field="nama" header="Nama" sortable frozen align-frozen="left" style="width: 230px; min-width: 230px">
                            <template #body="{ data }">
                                <div class="min-w-0">
                                    <Link
                                        :href="route('admin.employees.show', { karyawan: data.uuid })"
                                        class="inline-block max-w-full truncate rounded-md px-1.5 py-0.5 font-semibold"
                                        :class="data.is_incomplete
                                            ? 'bg-red-600 text-white dark:bg-red-700'
                                            : 'text-slate-900 dark:text-white'"
                                        :title="data.is_incomplete ? 'Data karyawan belum lengkap' : data.nama"
                                    >
                                        {{ data.nama }}
                                    </Link>
                                    <p class="truncate text-xs text-slate-400">{{ data.email || "-" }}</p>
                                </div>
                            </template>
                        </Column>
                        <Column
                            v-for="column in visibleTableColumns"
                            :key="column.key"
                            :field="column.sort"
                            :header="column.label"
                            :sortable="Boolean(column.sort)"
                            :style="{ minWidth: `${column.width}px` }"
                        >
                            <template #body="{ data }">
                                <FrontendTableCell page="employees" :column="column" :data="data" />
                            </template>
                        </Column>
                        <Column header="Aksi" frozen align-frozen="right" style="min-width: 132px">
                            <template #body="{ data }">
                                <div class="flex flex-col items-end gap-0.5">
                                    <div class="flex items-center justify-end gap-0.5">
                                        <Link :href="route('admin.employees.show', { karyawan: data.uuid })">
                                            <Button icon="pi pi-eye" text rounded severity="secondary" aria-label="Lihat detail karyawan" />
                                        </Link>
                                        <Button
                                            v-if="normalizedWhatsAppNumber(data.hp)"
                                            icon="pi pi-whatsapp"
                                            text
                                            rounded
                                            severity="success"
                                            :aria-label="`Hubungi ${data.nama} melalui WhatsApp`"
                                            :title="`Hubungi ${data.nama} melalui WhatsApp`"
                                            @click="openWhatsApp(data.hp)"
                                        />
                                        <Button
                                            v-if="canPrintIdCard"
                                            icon="pi pi-id-card"
                                            text
                                            rounded
                                            severity="secondary"
                                            aria-label="Cetak ID Card karyawan"
                                            title="Cetak ID Card 54 × 85 mm"
                                            @click="printIdCard(data)"
                                        />
                                    </div>
                                    <div v-if="canMutate || canDeleteEmployee" class="flex items-center justify-end gap-0.5">
                                        <Link v-if="canMutate" :href="route('admin.employees.edit', { karyawan: data.uuid })">
                                            <Button icon="pi pi-pencil" text rounded severity="secondary" aria-label="Edit karyawan" />
                                        </Link>
                                        <Button
                                            v-if="canDeleteEmployee"
                                            icon="pi pi-trash"
                                            text
                                            rounded
                                            severity="danger"
                                            aria-label="Hapus karyawan"
                                            @click="deleteEmployee(data)"
                                        />
                                    </div>
                                </div>
                            </template>
                        </Column>
                    </DataTable>
                </template>
            </Card>

            <Card v-if="aiResult?.query" class="border border-slate-800 bg-slate-950 text-slate-100">
                <template #title>
                    <h2 class="px-1 font-mono text-sm font-bold text-emerald-300">Developer Query</h2>
                </template>
                <template #content>
                    <pre class="overflow-x-auto whitespace-pre-wrap break-words rounded-xl bg-black/40 p-4 text-xs leading-6">{{ aiResult.query.sql }}</pre>
                    <pre class="mt-3 overflow-x-auto rounded-xl bg-black/40 p-4 text-xs text-sky-300">{{ JSON.stringify(aiResult.query.bindings, null, 2) }}</pre>
                </template>
            </Card>
        </div>

        <Dialog
            v-model:visible="incompleteDialog"
            modal
            header="NIP dengan Data Belum Lengkap"
            class="w-full max-w-3xl"
        >
            <div class="space-y-4">
                <p class="text-sm text-slate-500 dark:text-slate-400">
                    Daftar berikut mengikuti filter aktif. Field yang diperiksa: company, directorate, department, jabatan, metode penggajian, gaji pokok, dan gaji overtime.
                </p>
                <div
                    v-if="incompleteEmployees.length"
                    class="grid max-h-[60vh] gap-2 overflow-y-auto pr-1 sm:grid-cols-2 lg:grid-cols-3"
                >
                    <Link
                        v-for="employee in incompleteEmployees"
                        :key="employee.uuid"
                        :href="route('admin.employees.edit', { karyawan: employee.uuid })"
                        class="flex items-center justify-between gap-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 transition hover:border-red-300 hover:bg-red-100 dark:border-red-900/60 dark:bg-red-950/30 dark:hover:bg-red-950/50"
                    >
                        <span class="font-bold text-red-700 dark:text-red-300">{{ employee.nip }}</span>
                        <span class="truncate text-xs text-slate-600 dark:text-slate-300">{{ employee.nama }}</span>
                    </Link>
                </div>
                <div
                    v-else
                    class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-8 text-center text-sm font-semibold text-emerald-700 dark:border-emerald-900/60 dark:bg-emerald-950/30 dark:text-emerald-300"
                >
                    Semua data pada filter aktif sudah lengkap.
                </div>
            </div>
        </Dialog>

        <EmployeeBankAccountAuditDialog
            v-model:visible="bankAccountDialogVisible"
            :audit="bankAccountAudit"
        />

        <EmployeeNotificationDialog
            v-model:visible="notificationDialogVisible"
            :options="notificationAudienceOptions"
            :campaigns="notificationCampaigns"
        />

        <Dialog
            v-model:visible="specialExportDialog"
            modal
            header="Export Data Karyawan Khusus"
            class="w-full max-w-lg"
        >
            <div class="space-y-5">
                <p class="text-sm leading-6 text-slate-500 dark:text-slate-400">
                    Karyawan PKWT, PKWTT, dan Dirumahkan selalu disertakan. Data Resigned dan Blacklist mengikuti periode mulai yang dipilih.
                </p>

                <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-4 dark:border-slate-800">
                    <Checkbox v-model="specialExport.semuaData" binary />
                    <span>
                        <span class="block text-sm font-semibold text-slate-800 dark:text-slate-100">Semua data</span>
                        <span class="mt-1 block text-xs leading-5 text-slate-500 dark:text-slate-400">
                            Sertakan seluruh karyawan Resigned dan Blacklist tanpa batas tanggal.
                        </span>
                    </span>
                </label>

                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField label="Mulai Bulan">
                        <Select
                            v-model="specialExport.bulan"
                            :options="months"
                            option-label="label"
                            option-value="value"
                            class="w-full"
                            :disabled="specialExport.semuaData"
                        />
                    </FormField>
                    <FormField label="Tahun">
                        <Select
                            v-model="specialExport.tahun"
                            :options="years"
                            class="w-full"
                            :disabled="specialExport.semuaData"
                        />
                    </FormField>
                </div>

                <div class="flex justify-end gap-2">
                    <Button label="Batal" severity="secondary" text @click="specialExportDialog = false" />
                    <Button label="Download Excel" icon="pi pi-file-excel" severity="success" @click="submitSpecialExport" />
                </div>
            </div>
        </Dialog>

    </AdminLayout>
</template>
