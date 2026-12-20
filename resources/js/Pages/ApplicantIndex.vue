<script setup>
import { computed, reactive, ref } from "vue";
import { Head, Link, router, usePage } from "@inertiajs/vue3";
import { useConfirm } from "primevue/useconfirm";
import AdminLayout from "@/Layouts/AdminLayout.vue";
import PageHeader from "@/Components/Admin/PageHeader.vue";
import FormField from "@/Components/Admin/FormField.vue";
import SearchFilterToolbar from "@/Components/Admin/SearchFilterToolbar.vue";

const props = defineProps({
    applicants: { type: Object, required: true },
    filters: { type: Object, required: true },
    statuses: { type: Array, required: true },
    filterOptions: { type: Object, required: true },
});

const page = usePage();
const confirm = useConfirm();
const loading = ref(false);
const searchTimer = ref(null);
const filtersExpanded = ref(false);
const statusDialog = ref(false);
const selectedApplicant = ref(null);
const selectedStatus = ref("");
const statusError = ref("");
const statusSaving = ref(false);
const filters = reactive({ ...props.filters });
const canDelete = computed(() => page.props.auth?.can?.deleteApplicants ?? false);
const activeFilterCount = computed(() => [
    filters.status,
    filters.gender,
    filters.education,
    filters.dateFrom,
    filters.dateTo,
].filter(Boolean).length);

function queryState(pageNumber = 1) {
    return { ...filters, page: pageNumber };
}

function load(resetPage = true) {
    router.get(route("admin.applicants.index"), queryState(
        resetPage ? 1 : props.applicants.current_page,
    ), {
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
        status: "",
        gender: "",
        education: "",
        dateFrom: "",
        dateTo: "",
        perPage: 10,
        sortField: "created_at",
        sortDirection: "desc",
    });
    load(true);
}

function onPage(event) {
    router.get(route("admin.applicants.index"), {
        ...queryState(event.page + 1),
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
    filters.sortField = event.sortField || "created_at";
    filters.sortDirection = event.sortOrder === 1 ? "asc" : "desc";
    load(true);
}

function openStatusDialog(applicant) {
    selectedApplicant.value = applicant;
    selectedStatus.value = applicant.status;
    statusError.value = "";
    statusDialog.value = true;
}

function saveStatus() {
    statusError.value = "";
    statusSaving.value = true;

    router.patch(route("admin.applicants.status.update", selectedApplicant.value.id), {
        status: selectedStatus.value,
    }, {
        preserveScroll: true,
        onSuccess: () => {
            statusDialog.value = false;
        },
        onError: (errors) => {
            statusError.value = errors.status
                ?? errors.email
                ?? "Status applicant tidak dapat diubah.";
        },
        onFinish: () => {
            statusSaving.value = false;
        },
    });
}

function deleteApplicant(applicant) {
    confirm.require({
        message: `Data ${applicant.nama} dan seluruh gambarnya akan dihapus permanen dari database dan bucket applicant. Tindakan ini tidak dapat dibatalkan.`,
        header: "Hapus applicant permanen?",
        icon: "pi pi-exclamation-triangle",
        rejectLabel: "Batal",
        acceptLabel: "Hapus Permanen",
        rejectClass: "p-button-secondary p-button-outlined",
        acceptClass: "p-button-danger",
        accept: () => {
            router.delete(route("admin.applicants.destroy", applicant.id), {
                preserveScroll: true,
            });
        },
    });
}

</script>

<template>
    <Head title="Applicant" />

    <AdminLayout>
        <div class="space-y-6">
            <PageHeader
                title="Applicant"
                description="Pantau pelamar Yifang Factory, perbarui status rekrutmen, dan terima kandidat sebagai karyawan."
                eyebrow="Recruitment pipeline"
            />

            <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                <template #title>
                    <div class="px-1">
                        <h2 class="text-base font-bold text-slate-950 dark:text-white">Pencarian & Filter</h2>
                        <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">Hanya applicant perusahaan factory yang ditampilkan.</p>
                    </div>
                </template>
                <template #content>
                    <SearchFilterToolbar
                        v-model="filters.search"
                        v-model:expanded="filtersExpanded"
                        panel-id="applicant-filter-panel"
                        placeholder="Cari nama, applicant ID, email, HP, atau NIK"
                        :filter-count="activeFilterCount"
                        @search="onSearch"
                    >
                        <div class="mb-3 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                            <p class="text-xs font-medium text-slate-500 dark:text-slate-400">
                                Persempit pipeline berdasarkan status, profil, atau tanggal melamar.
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
                            <Select v-model="filters.status" :options="statuses" option-label="label" option-value="value" placeholder="Semua status" show-clear class="h-11 w-full" @update:model-value="load(true)" />
                            <Select v-model="filters.gender" :options="filterOptions.genders" placeholder="Semua gender" show-clear class="h-11 w-full" @update:model-value="load(true)" />
                            <Select v-model="filters.education" :options="filterOptions.educations" placeholder="Semua pendidikan" show-clear filter class="h-11 w-full" @update:model-value="load(true)" />
                            <FormField label="Dari tanggal">
                                <InputText v-model="filters.dateFrom" type="date" class="h-11 w-full" @change="load(true)" />
                            </FormField>
                            <FormField label="Sampai tanggal">
                                <InputText v-model="filters.dateTo" type="date" class="h-11 w-full" @change="load(true)" />
                            </FormField>
                        </div>
                    </SearchFilterToolbar>
                </template>
            </Card>

            <Card class="overflow-hidden border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                <template #title>
                    <div class="flex flex-col gap-3 px-1 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <h2 class="text-base font-bold text-slate-950 dark:text-white">Daftar Applicant</h2>
                            <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">{{ applicants.total.toLocaleString("id-ID") }} data ditemukan</p>
                        </div>
                        <div class="flex items-center gap-2">
                            <span class="text-xs text-slate-400">Per halaman</span>
                            <Select v-model="filters.perPage" :options="filterOptions.perPage" class="w-24" @update:model-value="load(true)" />
                        </div>
                    </div>
                </template>
                <template #content>
                    <DataTable :value="applicants.data" :loading="loading" paginator :rows="applicants.per_page" :total-records="applicants.total" :first="(applicants.current_page - 1) * applicants.per_page" lazy :sort-field="filters.sortField" :sort-order="filters.sortDirection === 'asc' ? 1 : -1" removable-sort scrollable scroll-height="640px" class="text-sm" @page="onPage" @sort="onSort">
                        <Column field="applicant_id" header="Applicant ID" sortable frozen align-frozen="left" style="min-width: 150px">
                            <template #body="{ data }"><Link :href="route('admin.applicants.show', data.id)" class="font-semibold text-red-600 dark:text-red-300">{{ data.applicant_id }}</Link></template>
                        </Column>
                        <Column field="nama" header="Nama" sortable style="min-width: 230px">
                            <template #body="{ data }"><p class="font-semibold text-slate-900 dark:text-white">{{ data.nama || "-" }}</p><p class="mt-0.5 text-xs text-slate-400">{{ data.email }}</p></template>
                        </Column>
                        <Column header="Kontak" style="min-width: 140px"><template #body="{ data }">{{ data.hp || "-" }}</template></Column>
                        <Column header="Gender" style="min-width: 115px"><template #body="{ data }">{{ data.gender || "-" }}</template></Column>
                        <Column header="Pendidikan" style="min-width: 120px"><template #body="{ data }">{{ data.education || "-" }}</template></Column>
                        <Column header="Dokumen" style="min-width: 100px"><template #body="{ data }"><span class="inline-flex items-center gap-1.5 text-slate-600 dark:text-slate-300"><i class="pi pi-images text-xs" />{{ data.files_count }}</span></template></Column>
                        <Column field="recruitment_status" header="Status" sortable style="min-width: 155px"><template #body="{ data }"><Tag :severity="data.status_severity">{{ data.status_label }}</Tag></template></Column>
                        <Column field="created_at" header="Melamar" sortable style="min-width: 145px"><template #body="{ data }">{{ data.created_at || "-" }}</template></Column>
                        <Column header="Aksi" frozen align-frozen="right" style="min-width: 150px">
                            <template #body="{ data }">
                                <div class="flex items-center justify-end gap-1">
                                    <Link :href="route('admin.applicants.show', data.id)"><Button icon="pi pi-eye" text rounded severity="secondary" aria-label="Lihat detail applicant" /></Link>
                                    <Button v-if="data.status !== 'accepted'" icon="pi pi-pencil" text rounded severity="warn" aria-label="Edit status applicant" @click="openStatusDialog(data)" />
                                    <Button v-if="canDelete" icon="pi pi-trash" text rounded severity="danger" aria-label="Hapus applicant" @click="deleteApplicant(data)" />
                                </div>
                            </template>
                        </Column>
                    </DataTable>
                </template>
            </Card>
        </div>

        <Dialog v-model:visible="statusDialog" modal header="Edit Status Applicant" class="w-full max-w-lg">
            <div class="space-y-5">
                <div class="rounded-2xl bg-slate-50 p-4 dark:bg-slate-950/40">
                    <p class="text-sm font-bold text-slate-900 dark:text-white">{{ selectedApplicant?.nama }}</p>
                    <p class="mt-1 text-xs text-slate-400">{{ selectedApplicant?.applicant_id }} · {{ selectedApplicant?.email }}</p>
                </div>
                <FormField label="Status rekrutmen" required>
                    <Select v-model="selectedStatus" :options="statuses" option-label="label" option-value="value" class="w-full" @change="statusError = ''" />
                </FormField>
                <Message v-if="selectedStatus === 'accepted'" severity="success" size="small" :closable="false">Status diterima akan membuat karyawan, menyalin gambar, membuat akun Presensi, dan mengirim password sementara.</Message>
                <Message v-if="statusError" severity="error" size="small" :closable="false">{{ statusError }}</Message>
                <div class="flex justify-end gap-2">
                    <Button label="Batal" severity="secondary" text @click="statusDialog = false" />
                    <Button label="Simpan Status" icon="pi pi-check" :loading="statusSaving" @click="saveStatus" />
                </div>
            </div>
        </Dialog>
    </AdminLayout>
</template>
