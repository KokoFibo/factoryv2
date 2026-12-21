<script setup>
import { computed, onMounted, reactive, ref, watch } from "vue";
import { Link, router, usePage } from "@inertiajs/vue3";
import { useConfirm } from "primevue/useconfirm";
import EmptyState from "@/Components/Admin/EmptyState.vue";

defineProps({
    today: { type: String, required: true },
});

const confirm = useConfirm();
const page = usePage();
const employees = ref([]);
const loading = ref(true);
const loadError = ref("");
const absenceFilters = reactive({
    search: "",
    company: "",
    department: "",
    duration: "",
});
const absencePagination = reactive({
    first: 0,
    rows: 10,
});
const selectedEmployees = ref([]);
const employmentAction = reactive({
    id: null,
    status: "",
});
const bulkEmploymentStatusAction = ref("");
const employmentActionError = ref("");
const durationOptions = [
    { label: "4–7 hari kerja", value: "4-7" },
    { label: "8–14 hari kerja", value: "8-14" },
    { label: ">14 hari kerja", value: "15+" },
];
const canManageEmploymentStatus = computed(() => {
    const role = Number(page.props.auth?.user?.role ?? 0);

    return (
        role >= 5
        && role <= 8
        && (role >= 7 || !page.props.auth?.can?.mutationLocked)
    );
});
const isEmploymentBusy = computed(() => Boolean(
    employmentAction.id || bulkEmploymentStatusAction.value,
));
const bulkFeedback = computed(() => page.props.flash?.employment_bulk_feedback ?? null);
const companyOptions = computed(() => [...new Set(
    employees.value.map((employee) => employee.company_name).filter(Boolean),
)].sort((left, right) => left.localeCompare(right, "id"))
    .map((company) => ({ label: company, value: company })));
const departmentOptions = computed(() => [...new Set(
    employees.value.map((employee) => departmentName(employee)).filter(Boolean),
)].sort((left, right) => left.localeCompare(right, "id"))
    .map((department) => ({ label: department, value: department })));
const filteredEmployees = computed(() => {
    const search = absenceFilters.search.trim().toLowerCase();

    return employees.value.filter((employee) => {
        if (
            search
            && !String(employee.nama).toLowerCase().includes(search)
            && !String(employee.nip).includes(search)
        ) {
            return false;
        }

        if (absenceFilters.company && employee.company_name !== absenceFilters.company) {
            return false;
        }

        if (absenceFilters.department && departmentName(employee) !== absenceFilters.department) {
            return false;
        }

        if (absenceFilters.duration === "4-7") {
            return employee.absent_working_days >= 4 && employee.absent_working_days <= 7;
        }

        if (absenceFilters.duration === "8-14") {
            return employee.absent_working_days >= 8 && employee.absent_working_days <= 14;
        }

        if (absenceFilters.duration === "15+") {
            return employee.absent_working_days >= 15;
        }

        return true;
    });
});
const currentPageEmployees = computed(() => filteredEmployees.value.slice(
    absencePagination.first,
    absencePagination.first + absencePagination.rows,
));
const allCurrentPageSelected = computed(() => (
    currentPageEmployees.value.length > 0
    && currentPageEmployees.value.every((employee) => (
        selectedEmployees.value.some((selected) => selected.uuid === employee.uuid)
    ))
));
const hasFilters = computed(() => Boolean(
    absenceFilters.search.trim()
    || absenceFilters.company
    || absenceFilters.department
    || absenceFilters.duration,
));
const filterKey = computed(() => [
    absenceFilters.search,
    absenceFilters.company,
    absenceFilters.department,
    absenceFilters.duration,
].join("|"));

watch(filterKey, () => {
    selectedEmployees.value = [];
    absencePagination.first = 0;
});
watch(() => absencePagination.first, () => {
    selectedEmployees.value = [];
});
watch(() => absencePagination.rows, () => {
    absencePagination.first = 0;
    selectedEmployees.value = [];
});
watch(() => filteredEmployees.value.length, (total) => {
    const lastPageFirst = Math.max(
        0,
        Math.floor(Math.max(0, total - 1) / absencePagination.rows) * absencePagination.rows,
    );

    if (absencePagination.first > lastPageFirst) {
        absencePagination.first = lastPageFirst;
    }
});

onMounted(() => {
    void loadEmployees();
});

function departmentName(employee) {
    return employee.department_name || "Tanpa Department";
}

function formatDate(value) {
    if (!value) {
        return "-";
    }

    const [year, month, day] = String(value).split("-").map(Number);

    return new Intl.DateTimeFormat("id-ID", {
        day: "numeric",
        month: "short",
        year: "numeric",
    }).format(new Date(year, month - 1, day));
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

function openWhatsApp(employee) {
    const number = normalizedWhatsAppNumber(employee.hp);

    if (number) {
        window.open(`https://wa.me/${number}`, "_blank", "noopener,noreferrer");
    }
}

function resetFilters() {
    absenceFilters.search = "";
    absenceFilters.company = "";
    absenceFilters.department = "";
    absenceFilters.duration = "";
}

function toggleCurrentPageSelection(event) {
    selectedEmployees.value = event.checked ? [...currentPageEmployees.value] : [];
}

async function loadEmployees(refresh = false) {
    loading.value = true;
    loadError.value = "";

    try {
        const url = new URL(route("admin.dashboard.data.absence-risk"), window.location.origin);

        if (refresh) {
            url.searchParams.set("refresh", "1");
        }

        const response = await fetch(url, {
            headers: {
                Accept: "application/json",
                "X-Requested-With": "XMLHttpRequest",
            },
            credentials: "same-origin",
        });

        if (!response.ok) {
            throw new Error("Daftar karyawan tidak masuk gagal dimuat.");
        }

        const data = await response.json();
        employees.value = data.absenceRisk ?? [];
    } catch (exception) {
        loadError.value = exception instanceof Error
            ? exception.message
            : "Daftar karyawan tidak masuk gagal dimuat.";
    } finally {
        loading.value = false;
    }
}

function confirmTerminalStatus(employee, status) {
    const isBlacklist = status === "Blacklist";
    const consequences = isBlacklist
        ? "Akun Presensi akan dinonaktifkan permanen. Status Blacklist hanya dapat dipulihkan developer melalui Developer Settings."
        : "Akun Presensi akan dinonaktifkan permanen. Karyawan hanya dapat diaktifkan kembali melalui fitur reinstate.";

    confirm.require({
        message: `${employee.nama} akan ditandai ${status} per ${usePage().props.today}. ${consequences}`,
        header: isBlacklist ? "Konfirmasi Blacklist Karyawan?" : "Konfirmasi Resign Karyawan?",
        icon: "pi pi-exclamation-triangle",
        rejectLabel: "Batal",
        acceptLabel: isBlacklist ? "Blacklist Karyawan" : "Resign Karyawan",
        rejectClass: "p-button-secondary p-button-outlined",
        acceptClass: "p-button-danger",
        accept: () => terminateEmployee(employee, status),
    });
}

function confirmBulkTerminalStatus(status) {
    if (!selectedEmployees.value.length) {
        return;
    }

    const selected = [...selectedEmployees.value];
    const isBlacklist = status === "Blacklist";

    confirm.require({
        message: `${selected.length} karyawan akan ditandai ${status} per ${usePage().props.today}. Akun Presensi karyawan yang berhasil diproses akan dinonaktifkan permanen.`,
        header: isBlacklist ? "Konfirmasi Blacklist Karyawan Terpilih?" : "Konfirmasi Resign Karyawan Terpilih?",
        icon: "pi pi-exclamation-triangle",
        rejectLabel: "Batal",
        acceptLabel: `${isBlacklist ? "Blacklist" : "Resign"} ${selected.length} Karyawan`,
        rejectClass: "p-button-secondary p-button-outlined",
        acceptClass: "p-button-danger",
        accept: () => terminateSelectedEmployees(selected, status),
    });
}

function terminateEmployee(employee, status) {
    if (isEmploymentBusy.value || !canManageEmploymentStatus.value) {
        return;
    }

    employmentActionError.value = "";
    employmentAction.id = employee.id;
    employmentAction.status = status;
    const routeName = status === "Blacklist"
        ? "admin.employees.blacklist"
        : "admin.employees.resign";

    router.post(route(routeName, { karyawan: employee.uuid }), {}, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            selectedEmployees.value = selectedEmployees.value.filter(
                (selected) => selected.uuid !== employee.uuid,
            );
            void loadEmployees(true);
        },
        onError: (errors) => {
            employmentActionError.value = errors.status_karyawan
                || errors.tanggal_bergabung
                || "Status karyawan gagal diperbarui. Periksa kembali data karyawan.";
        },
        onFinish: () => {
            employmentAction.id = null;
            employmentAction.status = "";
        },
    });
}

function terminateSelectedEmployees(selected, status) {
    if (isEmploymentBusy.value || !canManageEmploymentStatus.value || !selected.length) {
        return;
    }

    employmentActionError.value = "";
    bulkEmploymentStatusAction.value = status;

    router.post(route("admin.employees.employment-status.bulk"), {
        employee_ids: selected.map((employee) => employee.uuid),
        status,
    }, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: (responsePage) => {
            const failedIds = new Set(
                responsePage.props.flash?.employment_bulk_feedback?.failed_items
                    ?.map((item) => item.uuid)
                ?? [],
            );
            selectedEmployees.value = selectedEmployees.value.filter(
                (employee) => failedIds.has(employee.uuid),
            );
            void loadEmployees(true);
        },
        onError: (errors) => {
            employmentActionError.value = Object.values(errors)[0]
                || "Status karyawan terpilih gagal diperbarui.";
        },
        onFinish: () => {
            bulkEmploymentStatusAction.value = "";
        },
    });
}
</script>

<template>
    <Card class="border border-rose-200/80 bg-white dark:border-rose-500/30 dark:bg-slate-900">
        <template #title>
            <div class="flex flex-wrap items-center justify-between gap-3 px-1">
                <div>
                    <h2 class="text-base font-bold text-slate-950 dark:text-white">Karyawan tidak masuk &gt;3 hari</h2>
                    <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">
                        Karyawan aktif tanpa kehadiran lebih dari tiga hari kerja berturut-turut.
                    </p>
                </div>
                <Tag severity="danger">
                    <template v-if="hasFilters">{{ filteredEmployees.length }} dari {{ employees.length }}</template>
                    <template v-else>{{ employees.length }}</template>
                    karyawan
                </Tag>
            </div>
        </template>
        <template #content>
            <ProgressBar v-if="loading" mode="indeterminate" class="mb-4 h-1" />
            <Message v-if="loadError || employmentActionError" severity="error" size="small" :closable="false" class="mb-4">
                {{ loadError || employmentActionError }}
            </Message>
            <Message v-if="bulkFeedback" :severity="bulkFeedback.type" size="small" :closable="false" class="mb-4">
                <div>
                    <p class="font-semibold">{{ bulkFeedback.title }}</p>
                    <p class="mt-1 text-xs">{{ bulkFeedback.message }}</p>
                    <ul
                        v-if="bulkFeedback.failed_items?.length"
                        class="mt-2 max-h-40 list-disc space-y-1 overflow-y-auto pl-5 text-xs"
                    >
                        <li v-for="item in bulkFeedback.failed_items" :key="item.uuid">
                            <span class="font-semibold">{{ item.name }}</span>: {{ item.reason }}
                        </li>
                    </ul>
                </div>
            </Message>
            <div class="mb-4 grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-[minmax(220px,1.4fr)_repeat(3,minmax(150px,1fr))_auto]">
                <InputText v-model="absenceFilters.search" placeholder="Cari nama atau NIP" aria-label="Cari nama atau NIP karyawan" class="w-full" />
                <Select v-model="absenceFilters.company" :options="companyOptions" option-label="label" option-value="value" placeholder="Semua company" aria-label="Filter company" show-clear class="w-full" />
                <Select v-model="absenceFilters.department" :options="departmentOptions" option-label="label" option-value="value" placeholder="Semua department" aria-label="Filter department" show-clear class="w-full" />
                <Select v-model="absenceFilters.duration" :options="durationOptions" option-label="label" option-value="value" placeholder="Semua durasi" aria-label="Filter durasi ketidakhadiran" show-clear class="w-full" />
                <Button label="Reset" icon="pi pi-filter-slash" severity="secondary" outlined :disabled="!hasFilters" @click="resetFilters" />
            </div>
            <div
                v-if="canManageEmploymentStatus"
                class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl bg-slate-50 px-4 py-3 dark:bg-slate-950/40"
            >
                <p class="text-sm font-semibold text-slate-700 dark:text-slate-200">
                    {{ selectedEmployees.length }} karyawan dipilih
                </p>
                <div class="flex flex-wrap gap-2">
                    <Button
                        label="Resign Terpilih"
                        icon="pi pi-user-minus"
                        size="small"
                        severity="warn"
                        outlined
                        :loading="bulkEmploymentStatusAction === 'Resigned'"
                        :disabled="!selectedEmployees.length || isEmploymentBusy"
                        @click="confirmBulkTerminalStatus('Resigned')"
                    />
                    <Button
                        label="Blacklist Terpilih"
                        icon="pi pi-ban"
                        size="small"
                        severity="danger"
                        outlined
                        :loading="bulkEmploymentStatusAction === 'Blacklist'"
                        :disabled="!selectedEmployees.length || isEmploymentBusy"
                        @click="confirmBulkTerminalStatus('Blacklist')"
                    />
                </div>
            </div>
            <DataTable
                :key="filterKey"
                :value="filteredEmployees"
                v-model:selection="selectedEmployees"
                v-model:first="absencePagination.first"
                v-model:rows="absencePagination.rows"
                :select-all="allCurrentPageSelected"
                data-key="uuid"
                paginator
                :rows-per-page-options="[10, 25, 50]"
                scrollable
                @select-all-change="toggleCurrentPageSelection"
            >
                <template #empty>
                    <EmptyState
                        :title="hasFilters ? 'Tidak ada hasil filter' : 'Tidak ada karyawan yang memenuhi kriteria'"
                        :description="hasFilters ? 'Ubah atau reset filter untuk melihat karyawan lainnya.' : 'Tidak ditemukan karyawan aktif tanpa kehadiran lebih dari tiga hari kerja.'"
                        icon="pi pi-user-check"
                    />
                </template>
                <Column v-if="canManageEmploymentStatus" selection-mode="multiple" frozen align-frozen="left" style="width: 3rem" />
                <Column header="Karyawan" style="min-width: 220px">
                    <template #body="{ data }">
                        <Link :href="route('admin.employees.show', { karyawan: data.uuid })" class="font-semibold text-slate-900 hover:text-brand-600 dark:text-white dark:hover:text-brand-300">
                            {{ data.nama }}
                        </Link>
                        <p class="mt-0.5 text-xs text-slate-500">{{ data.nip }}</p>
                    </template>
                </Column>
                <Column header="Penempatan" style="min-width: 190px">
                    <template #body="{ data }">
                        <p class="font-semibold text-slate-700 dark:text-slate-200">{{ data.company_name }}</p>
                        <p class="mt-0.5 text-xs text-slate-500">{{ data.department_name || "-" }}</p>
                    </template>
                </Column>
                <Column header="Status" style="min-width: 95px">
                    <template #body="{ data }"><Tag :value="data.status" severity="info" /></template>
                </Column>
                <Column header="Tidak masuk" style="min-width: 130px">
                    <template #body="{ data }"><span class="font-bold text-rose-700 dark:text-rose-300">{{ data.absent_working_days }} hari kerja</span></template>
                </Column>
                <Column header="Terakhir hadir" style="min-width: 125px">
                    <template #body="{ data }">{{ data.last_attendance_date ? formatDate(data.last_attendance_date) : "-" }}</template>
                </Column>
                <Column header="Aksi" frozen align-frozen="right" style="min-width: 310px">
                    <template #body="{ data }">
                        <div class="flex items-center justify-end gap-1">
                            <Button
                                v-if="normalizedWhatsAppNumber(data.hp)"
                                label="WhatsApp"
                                icon="pi pi-whatsapp"
                                size="small"
                                text
                                severity="success"
                                @click="openWhatsApp(data)"
                            />
                            <Button
                                v-if="canManageEmploymentStatus"
                                label="Resign"
                                icon="pi pi-user-minus"
                                size="small"
                                text
                                severity="warn"
                                :loading="employmentAction.id === data.id && employmentAction.status === 'Resigned'"
                                :disabled="isEmploymentBusy"
                                @click="confirmTerminalStatus(data, 'Resigned')"
                            />
                            <Button
                                v-if="canManageEmploymentStatus"
                                label="Blacklist"
                                icon="pi pi-ban"
                                size="small"
                                text
                                severity="danger"
                                :loading="employmentAction.id === data.id && employmentAction.status === 'Blacklist'"
                                :disabled="isEmploymentBusy"
                                @click="confirmTerminalStatus(data, 'Blacklist')"
                            />
                        </div>
                    </template>
                </Column>
            </DataTable>
        </template>
    </Card>
</template>
