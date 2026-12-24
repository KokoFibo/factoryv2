<script setup>
import { computed, ref, watch } from "vue";
import { Head, router, useForm } from "@inertiajs/vue3";
import { useConfirm } from "primevue/useconfirm";
import AdminLayout from "@/Layouts/AdminLayout.vue";
import PageHeader from "@/Components/Admin/PageHeader.vue";
import StatCard from "@/Components/Admin/StatCard.vue";
import FormField from "@/Components/Admin/FormField.vue";
import EmptyState from "@/Components/Admin/EmptyState.vue";
import AttendanceBulkCorrectionPanel from "@/Components/Admin/DeveloperSettings/AttendanceBulkCorrectionPanel.vue";
import AnnualLeavePolicyPanel from "@/Components/Admin/DeveloperSettings/AnnualLeavePolicyPanel.vue";
import AttendanceCleanupPanel from "@/Components/Admin/DeveloperSettings/AttendanceCleanupPanel.vue";
import BlacklistRecoveryPanel from "@/Components/Admin/DeveloperSettings/BlacklistRecoveryPanel.vue";
import CalendarOverridePanel from "@/Components/Admin/DeveloperSettings/CalendarOverridePanel.vue";
import DeveloperSettingsNavigation from "@/Components/Admin/DeveloperSettings/DeveloperSettingsNavigation.vue";
import EmployeeDocumentCopyPanel from "@/Components/Admin/DeveloperSettings/EmployeeDocumentCopyPanel.vue";
import LegacySalaryHistoryPanel from "@/Components/Admin/DeveloperSettings/LegacySalaryHistoryPanel.vue";
import LeaveApproverReassignmentPanel from "@/Components/Admin/DeveloperSettings/LeaveApproverReassignmentPanel.vue";
import PayrollAdjustmentImportPanel from "@/Components/Admin/DeveloperSettings/PayrollAdjustmentImportPanel.vue";
import PayrollAttendanceExemptionPanel from "@/Components/Admin/DeveloperSettings/PayrollAttendanceExemptionPanel.vue";
import RegularWorkSchedulePanel from "@/Components/Admin/DeveloperSettings/RegularWorkSchedulePanel.vue";
import ServerHealthMonitor from "@/Components/Admin/DeveloperSettings/ServerHealthMonitor.vue";
import SpecialWorkSchedulePanel from "@/Components/Admin/DeveloperSettings/SpecialWorkSchedulePanel.vue";

const props = defineProps({
    resource: { type: String, required: true },
    config: { type: Object, required: true },
    resources: { type: Array, required: true },
    records: { type: Object, required: true },
    filters: { type: Object, required: true },
    preview: { type: Object, required: true },
    sourceDatabase: { type: String, default: "" },
    migrationResult: { type: Object, default: null },
    masterCopyResult: { type: Object, default: null },
    attendanceCleanupMonths: { type: Array, required: true },
    attendanceCleanupResult: { type: Object, default: null },
    payrollAdjustmentImportResult: { type: Object, default: null },
    legacySalaryHistoryResult: { type: Object, default: null },
    attendanceExemptions: { type: Array, required: true },
    calendarOverrides: { type: Array, required: true },
    specialWorkSchedules: { type: Array, required: true },
    regularWorkSchedules: { type: Array, required: true },
    scheduleGuide: { type: Object, required: true },
    attendanceBulkOptions: { type: Object, required: true },
    initialSection: { type: String, default: "master" },
    workCalendarOptions: { type: Object, required: true },
    counts: { type: Object, required: true },
    adminSalaryLimit: { type: Number, required: true },
    attendanceToleranceMinutes: { type: Number, required: true },
    attendanceRequiredPunchCount: { type: Number, required: true },
    applicationSettings: { type: Object, required: true },
    employeeIdCardEnabled: { type: Boolean, default: false },
    leavePolicySettings: { type: Object, required: true },
    activeEmployeeCount: { type: Number, required: true },
    bulkLeaveAssignment: { type: Object, required: true },
    leaveApproverAssignments: { type: Object, required: true },
    annualLeavePolicies: { type: Array, required: true },
    blacklistRecoveryEmployees: { type: Array, required: true },
});

const confirm = useConfirm();
const section = ref(props.initialSection);
const mobileNavigationOpen = ref(false);
const search = ref(props.filters.search);
const perPage = ref(props.filters.perPage);
const searchTimer = ref(null);
const dialogVisible = ref(false);
const editingRecord = ref(null);
const copying = ref(false);
const copyingMasterData = ref(false);
const mappingReviewed = ref(false);
const salaryLimitForm = useForm({
    admin_salary_limit: props.adminSalaryLimit,
});
const attendanceToleranceForm = useForm({
    attendance_tolerance_minutes: props.attendanceToleranceMinutes,
});
const requiredPunchCountForm = useForm({
    attendance_required_punch_count: props.attendanceRequiredPunchCount,
});
const requiredPunchCountOptions = [
    { label: "Wajib 4 punch", value: 4 },
    { label: "Cukup 2 punch", value: 2 },
];
const applicationSettingsForm = useForm({
    company_name: props.applicationSettings.company_name,
    jp_salary_cap: props.applicationSettings.jp_salary_cap,
    jkk_company_rate: props.applicationSettings.jkk_company_rate,
    employee_migration_enabled: Boolean(props.applicationSettings.employee_migration_enabled),
});
const employeeIdCardForm = useForm({
    enabled: Boolean(props.employeeIdCardEnabled),
});
const leavePolicyForm = useForm({
    employee_request_enabled: Boolean(props.leavePolicySettings.employee_request_enabled),
    approval_mode: props.leavePolicySettings.approval_mode,
    payroll_methods: props.leavePolicySettings.payroll_methods,
});
const bulkLeaveAssignmentForm = useForm({
    manager_nip: props.bulkLeaveAssignment.manager_nip ?? null,
    supervisor_nip: props.bulkLeaveAssignment.supervisor_nip ?? null,
});

const resourceVisuals = {
    companies: { label: "Company", caption: "Entitas perusahaan", icon: "pi pi-building" },
    directorates: { label: "Directorate", caption: "Penempatan", icon: "pi pi-sitemap" },
    departments: { label: "Department", caption: "Struktur divisi", icon: "pi pi-building" },
    jabatans: { label: "Jabatan", caption: "Posisi kerja", icon: "pi pi-briefcase" },
    etnis: { label: "Etnis", caption: "Data etnis", icon: "pi pi-globe" },
    "job-grades": { label: "Job Grade", caption: "Level jabatan", icon: "pi pi-layers" },
};

const masterResourceItems = computed(() => props.resources.map((item) => ({
    value: item.value,
    label: resourceVisuals[item.value]?.label ?? item.label,
    caption: resourceVisuals[item.value]?.caption ?? "Master data",
    icon: resourceVisuals[item.value]?.icon ?? "pi pi-database",
})));

const navigationGroups = [
    {
        label: "Sistem",
        items: [
            { key: "server-health", section: "server-health", label: "Server Health", caption: "Monitoring layanan", icon: "pi pi-server" },
            { key: "application-settings", section: "application-settings", label: "Pengaturan Aplikasi", caption: "Organisasi & aturan utama", icon: "pi pi-sliders-h" },
        ],
    },
    {
        label: "Data Referensi",
        items: [
            { key: "master", section: "master", label: "Master Data", caption: "Referensi aplikasi", icon: "pi pi-database" },
        ],
    },
    {
        label: "Karyawan & Rekrutmen",
        items: [
            { key: "import", section: "import", label: "Copy Karyawan", caption: "Mapping & migrasi", icon: "pi pi-cloud-download" },
            { key: "employee-document-copy", section: "employee-document-copy", label: "Copy Dokumen Karyawan", caption: "SOURCE → TENANT", icon: "pi pi-copy" },
            { key: "blacklist-recovery", section: "blacklist-recovery", label: "Pemulihan Blacklist", caption: "Buat ulang akun Presensi", icon: "pi pi-refresh" },
        ],
    },
    {
        label: "Payroll",
        items: [
            { key: "payroll-adjustment-import", section: "payroll-adjustment-import", label: "Import Bonus & Potongan", caption: "Transaksi dari source", icon: "pi pi-database" },
            { key: "legacy-salary-history", section: "legacy-salary-history", label: "Riwayat Gaji Lama", caption: "Data payrolls source", icon: "pi pi-history" },
        ],
    },
    {
        label: "Presensi",
        items: [
            { key: "attendance-bulk", section: "attendance-bulk", label: "Koreksi Presensi", caption: "Bulk punch & kalkulasi", icon: "pi pi-pencil" },
            { key: "attendance-exemptions", section: "attendance-exemptions", label: "Tanpa Presensi", caption: "Payroll penuh tanpa punch", icon: "pi pi-user-minus" },
            { key: "attendance-cleanup", section: "attendance-cleanup", label: "Bersihkan Presensi", caption: "Hapus rekap per bulan", icon: "pi pi-trash" },
        ],
    },
    {
        label: "Jadwal Kerja",
        items: [
            { key: "calendar-overrides", section: "calendar-overrides", label: "Pengecualian Kalender", caption: "Libur per company", icon: "pi pi-calendar-clock" },
            { key: "regular-work-schedules", section: "regular-work-schedules", label: "Jadwal Reguler", caption: "Jam kerja tetap", icon: "pi pi-calendar" },
            { key: "work-schedules", section: "work-schedules", label: "Jadwal Ramadan", caption: "Periode khusus", icon: "pi pi-clock" },
        ],
    },
    {
        label: "Cuti",
        items: [
            { key: "leave-settings", section: "leave-settings", label: "Pengaturan Cuti", caption: "Kebijakan & atasan", icon: "pi pi-calendar-plus" },
        ],
    },
];

const emptyValues = () => Object.fromEntries(
    props.config.fields.map((field) => [field.name, ""]),
);

const form = useForm({
    values: emptyValues(),
});

const previewData = computed(() => props.preview?.data);
const previewSummary = computed(() => previewData.value?.summary ?? {});
const sourceDatabaseLabel = computed(() => props.sourceDatabase || "configured source database");

watch(
    () => props.resource,
    () => {
        search.value = props.filters.search;
        perPage.value = props.filters.perPage;
        form.defaults({ values: emptyValues() });
        form.reset();
        form.clearErrors();
    },
);

function navigate(query = {}) {
    router.get(route("admin.developer-settings.index"), {
        resource: props.resource,
        search: search.value,
        perPage: perPage.value,
        ...query,
    }, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}

function onSearch() {
    window.clearTimeout(searchTimer.value);
    searchTimer.value = window.setTimeout(() => navigate({ page: 1 }), 300);
}

function selectSection(item) {
    mobileNavigationOpen.value = false;
    section.value = item.section;
}

function selectMasterResource(resourceValue) {
    section.value = "master";
    mobileNavigationOpen.value = false;

    if (resourceValue !== props.resource) {
        search.value = "";
        router.get(route("admin.developer-settings.index"), {
            resource: resourceValue,
            perPage: perPage.value,
        });
    }
}

function saveSalaryLimit() {
    salaryLimitForm.put(route("admin.developer-settings.admin-salary-limit.update"), {
        preserveScroll: true,
    });
}

function saveAttendanceTolerance() {
    attendanceToleranceForm.put(
        route("admin.developer-settings.attendance-tolerance.update"),
        { preserveScroll: true },
    );
}

function saveRequiredPunchCount() {
    requiredPunchCountForm.put(
        route("admin.developer-settings.attendance-required-punch-count.update"),
        { preserveScroll: true },
    );
}

function saveApplicationSettings() {
    applicationSettingsForm.put(
        route("admin.developer-settings.application-settings.update"),
        { preserveScroll: true },
    );
}

function saveEmployeeIdCardSetting(enabled) {
    employeeIdCardForm.enabled = Boolean(enabled);
    employeeIdCardForm.clearErrors();
    employeeIdCardForm.put(route("admin.developer-settings.employee-id-card.update"), {
        preserveScroll: true,
        preserveState: true,
        onError: () => {
            employeeIdCardForm.enabled = Boolean(props.employeeIdCardEnabled);
        },
    });
}

function saveLeavePolicy() {
    leavePolicyForm.put(route("admin.developer-settings.leave-policy.update"), {
        preserveScroll: true,
    });
}

function saveBulkLeaveAssignment() {
    bulkLeaveAssignmentForm.put(route("admin.developer-settings.bulk-leave-assignment.update"), {
        preserveScroll: true,
    });
}

function openCreate() {
    editingRecord.value = null;
    form.defaults({ values: emptyValues() });
    form.reset();
    form.clearErrors();
    dialogVisible.value = true;
}

function openEdit(record) {
    editingRecord.value = record;
    form.clearErrors();
    form.values = Object.fromEntries(
        props.config.fields.map((field) => [field.name, record.values[field.name] ?? ""]),
    );
    dialogVisible.value = true;
}

function save() {
    form.transform((data) => data.values);

    const options = {
        preserveScroll: true,
        onSuccess: () => {
            dialogVisible.value = false;
            editingRecord.value = null;
        },
    };

    if (editingRecord.value) {
        form.put(
            route("admin.developer-settings.master.update", {
                resource: props.resource,
                record: editingRecord.value.id,
            }),
            options,
        );

        return;
    }

    form.post(
        route("admin.developer-settings.master.store", { resource: props.resource }),
        options,
    );
}

function deleteRecord(record) {
    confirm.require({
        message: record.karyawans_count > 0
            ? `${record.name} masih digunakan oleh ${record.karyawans_count} karyawan. Relasi karyawan akan menjadi kosong.`
            : `${record.name} akan dihapus secara permanen.`,
        header: "Hapus master data?",
        icon: "pi pi-exclamation-triangle",
        rejectLabel: "Batal",
        acceptLabel: "Hapus",
        rejectClass: "p-button-secondary p-button-outlined",
        acceptClass: "p-button-danger",
        accept: () => {
            router.delete(
                route("admin.developer-settings.master.destroy", {
                    resource: props.resource,
                    record: record.id,
                }),
                { preserveScroll: true },
            );
        },
    });
}

function copyEmployees() {
    if (!mappingReviewed.value) {
        return;
    }

    confirm.require({
        message: `Data karyawan akan disinkronkan berdasarkan NIP dari ${sourceDatabaseLabel.value}. Karyawan baru ditambahkan, karyawan yang sudah ada diperbarui tanpa dihapus, dan data target yang tidak ada di source tetap dipertahankan. Attendance, payroll item, bonus/potongan manual, serta riwayat penerapannya tidak dihapus. Iuran Air source disinkronkan ke Bonus & Potongan; nilai nol atau karyawan nonaktif hanya menonaktifkan adjustment otomatis tanpa menghapus riwayat.`,
        header: "Sinkronkan data karyawan?",
        icon: "pi pi-database",
        rejectLabel: "Batal",
        acceptLabel: "Sinkronkan",
        accept: () => {
            copying.value = true;
            router.post(route("admin.developer-settings.copy"), {}, {
                onFinish: () => {
                    copying.value = false;
                },
            });
        },
    });
}

function copyMasterData() {
    confirm.require({
        message: `Semua Company, Directorate, Department, Jabatan, dan Job Grade di database target akan dihapus permanen sebelum disalin ulang dari ${sourceDatabaseLabel.value}. Data kalender dengan company terkait dapat ikut terhapus, dan referensi master pada karyawan akan menjadi kosong sampai Copy Karyawan dijalankan.`,
        header: "Ganti seluruh 5 tabel master?",
        icon: "pi pi-exclamation-triangle",
        rejectLabel: "Batal",
        acceptLabel: "Hapus & Copy",
        rejectClass: "p-button-secondary p-button-outlined",
        acceptClass: "p-button-danger",
        accept: () => {
            copyingMasterData.value = true;
            router.post(route("admin.developer-settings.copy-master-data"), {}, {
                preserveScroll: true,
                onFinish: () => {
                    copyingMasterData.value = false;
                },
            });
        },
    });
}

</script>

<template>
    <Head title="Developer Settings" />

    <AdminLayout>
        <div class="space-y-6">
            <PageHeader
                title="Developer Settings"
                description="Pusat utilitas internal untuk migrasi data dan pengelolaan master data aplikasi."
                eyebrow="Engineering workspace"
            >
                <template #actions>
                    <Tag severity="warn" class="h-10 px-3.5">
                        <span class="mr-2 h-1.5 w-1.5 rounded-full bg-amber-500" />
                        Developer only
                    </Tag>
                </template>
            </PageHeader>

            <div class="grid gap-6 lg:grid-cols-[260px_minmax(0,1fr)] lg:items-start">
                <div class="lg:hidden">
                    <Button
                        type="button"
                        :label="mobileNavigationOpen ? 'Tutup Menu Developer' : 'Menu Developer'"
                        :icon="mobileNavigationOpen ? 'pi pi-chevron-up' : 'pi pi-bars'"
                        severity="secondary"
                        outlined
                        class="w-full justify-between"
                        :aria-expanded="mobileNavigationOpen"
                        aria-controls="mobile-developer-navigation"
                        @click="mobileNavigationOpen = !mobileNavigationOpen"
                    />
                    <Transition
                        enter-active-class="transition duration-150 ease-out"
                        enter-from-class="-translate-y-1 opacity-0"
                        enter-to-class="translate-y-0 opacity-100"
                        leave-active-class="transition duration-100 ease-in"
                        leave-from-class="translate-y-0 opacity-100"
                        leave-to-class="-translate-y-1 opacity-0"
                    >
                        <div
                            v-if="mobileNavigationOpen"
                            id="mobile-developer-navigation"
                            class="mt-3 rounded-2xl border border-slate-200/80 bg-slate-50/70 p-3 dark:border-slate-800 dark:bg-slate-950/30"
                        >
                            <DeveloperSettingsNavigation
                                :groups="navigationGroups"
                                :active-section="section"
                                :source-database="sourceDatabase"
                                :counts="counts"
                                @select="selectSection"
                            />
                        </div>
                    </Transition>
                </div>

                <aside class="hidden lg:sticky lg:top-4 lg:block lg:self-start">
                    <DeveloperSettingsNavigation
                        :groups="navigationGroups"
                        :active-section="section"
                        :source-database="sourceDatabase"
                        :counts="counts"
                        class="lg:max-h-[calc(100vh-2rem)] lg:overflow-y-auto lg:pr-1"
                        @select="selectSection"
                    />
                </aside>

                <div class="min-w-0 space-y-6">
                    <section v-show="section === 'application-settings'" class="space-y-4">
                        <div class="px-1">
                            <h2 class="text-lg font-bold tracking-tight text-slate-950 dark:text-white">Pengaturan Aplikasi</h2>
                            <p class="mt-1 text-xs leading-5 text-slate-500 dark:text-slate-400">
                                Parameter organisasi, payroll, dan aturan utama yang dipakai langsung oleh aplikasi.
                            </p>
                        </div>

            <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                <template #title>
                    <div class="px-1">
                        <h2 class="text-base font-bold text-slate-950 dark:text-white">Parameter organisasi & payroll</h2>
                        <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">
                            Parameter ini dipakai langsung oleh aplikasi dan perhitungan payroll.
                        </p>
                    </div>
                </template>
                <template #content>
                    <form class="grid gap-4 lg:grid-cols-3" @submit.prevent="saveApplicationSettings">
                        <FormField label="Nama Organisasi" :error="applicationSettingsForm.errors.company_name" required>
                            <InputText v-model="applicationSettingsForm.company_name" class="h-11 w-full" />
                        </FormField>
                        <FormField label="Batas Upah JP" :error="applicationSettingsForm.errors.jp_salary_cap" required>
                            <InputNumber
                                v-model="applicationSettingsForm.jp_salary_cap"
                                mode="currency"
                                currency="IDR"
                                locale="id-ID"
                                :min="0"
                                class="w-full"
                                input-class="w-full"
                            />
                        </FormField>
                        <FormField label="Tarif JKK Perusahaan (%)" :error="applicationSettingsForm.errors.jkk_company_rate" required>
                            <InputNumber
                                v-model="applicationSettingsForm.jkk_company_rate"
                                :min="0"
                                :max="100"
                                :min-fraction-digits="0"
                                :max-fraction-digits="4"
                                suffix="%"
                                class="w-full"
                                input-class="w-full"
                            />
                        </FormField>
                        <div class="lg:col-span-3 flex items-center justify-between gap-4 rounded-xl border border-slate-200 p-4 dark:border-slate-700">
                            <div>
                                <p class="text-sm font-semibold text-slate-900 dark:text-white">Aktifkan Migrasi Karyawan</p>
                                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">
                                    Jika aktif, role 5–8 dapat memigrasikan dan membatalkan migrasi karyawan.
                                </p>
                            </div>
                            <ToggleSwitch v-model="applicationSettingsForm.employee_migration_enabled" />
                        </div>
                        <div class="lg:col-span-3 flex justify-end">
                            <Button type="submit" label="Simpan parameter" icon="pi pi-check" severity="primary" :loading="applicationSettingsForm.processing" />
                        </div>
                    </form>
                </template>
            </Card>

            <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                <template #title>
                    <div class="px-1">
                        <h2 class="text-base font-bold text-slate-950 dark:text-white">Ketentuan punch karyawan reguler</h2>
                        <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">
                            Ketentuan ini berlaku untuk karyawan reguler, baik penggajian hourly maupun monthly. Security dan QC Aging tetap mengikuti aturan masing-masing. Jadwal khusus dapat menentukan sendiri kebutuhan 2 atau 4 punch.
                        </p>
                    </div>
                </template>
                <template #content>
                    <form class="flex flex-col gap-3 sm:flex-row sm:items-end" @submit.prevent="saveRequiredPunchCount">
                        <FormField label="Minimum punch karyawan reguler" :error="requiredPunchCountForm.errors.attendance_required_punch_count" class="flex-1" required>
                            <Select
                                v-model="requiredPunchCountForm.attendance_required_punch_count"
                                :options="requiredPunchCountOptions"
                                option-label="label"
                                option-value="value"
                                class="w-full"
                            />
                        </FormField>
                        <Button type="submit" label="Simpan ketentuan punch" icon="pi pi-check" severity="primary" :loading="requiredPunchCountForm.processing" />
                    </form>
                </template>
            </Card>

            <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                <template #title>
                    <div class="px-1">
                        <h2 class="text-base font-bold text-slate-950 dark:text-white">Batas sensor gaji Admin</h2>
                        <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">
                            Di halaman Employees, role Admin tidak dapat melihat atau mengubah gaji pokok dan gaji tetap karyawan yang gaji pokoknya melebihi batas ini. Komponen payroll lain tetap dapat diakses.
                        </p>
                    </div>
                </template>
                <template #content>
                    <form class="flex flex-col gap-3 sm:flex-row sm:items-end" @submit.prevent="saveSalaryLimit">
                        <FormField label="Batas Sensor Gaji" :error="salaryLimitForm.errors.admin_salary_limit" class="flex-1" required>
                            <InputNumber
                                v-model="salaryLimitForm.admin_salary_limit"
                                mode="currency"
                                currency="IDR"
                                locale="id-ID"
                                :min="0"
                                class="w-full"
                                input-class="w-full"
                            />
                        </FormField>
                        <Button type="submit" label="Simpan batas" icon="pi pi-check" severity="primary" :loading="salaryLimitForm.processing" />
                    </form>
                </template>
            </Card>

            <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                <template #title>
                    <div class="px-1">
                        <h2 class="text-base font-bold text-slate-950 dark:text-white">Toleransi keterlambatan attendance</h2>
                        <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">
                            Toleransi hanya berlaku untuk first in, second in, dan overtime in. Seluruh punch out tidak memiliki toleransi.
                        </p>
                    </div>
                </template>
                <template #content>
                    <form class="flex flex-col gap-3 sm:flex-row sm:items-end" @submit.prevent="saveAttendanceTolerance">
                        <FormField label="Toleransi punch masuk (menit)" :error="attendanceToleranceForm.errors.attendance_tolerance_minutes" class="flex-1" required>
                            <InputNumber
                                v-model="attendanceToleranceForm.attendance_tolerance_minutes"
                                :min="0"
                                :max="120"
                                class="w-full"
                                input-class="w-full"
                            />
                        </FormField>
                        <Button type="submit" label="Simpan toleransi" icon="pi pi-check" severity="primary" :loading="attendanceToleranceForm.processing" />
                    </form>
                </template>
            </Card>

            <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                <template #title>
                    <div class="px-1">
                        <h2 class="text-base font-bold text-slate-950 dark:text-white">ID Card Karyawan</h2>
                        <p class="mt-1 text-xs font-normal leading-5 text-slate-500 dark:text-slate-400">
                            Mengaktifkan tombol cetak ID Card pada kolom Aksi halaman Employee. Ukuran cetak 54 × 85 mm,
                            hanya memuat NIP, Department, dan Jabatan. Default nonaktif.
                        </p>
                    </div>
                </template>
                <template #content>
                    <div class="flex flex-col gap-5 rounded-2xl border border-slate-200/80 bg-slate-50/70 p-4 sm:flex-row sm:items-center sm:justify-between dark:border-slate-800 dark:bg-slate-950/30">
                        <div class="flex items-start gap-3">
                            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-700 dark:bg-brand-500/10 dark:text-brand-300">
                                <i class="pi pi-id-card" />
                            </span>
                            <div>
                                <p class="text-sm font-semibold text-slate-900 dark:text-white">Cetak ID Card karyawan</p>
                                <p class="mt-1 text-xs leading-5 text-slate-500 dark:text-slate-400">
                                    Tersedia untuk Admin, Senior Admin, Super Admin, dan Developer saat fitur aktif.
                                </p>
                            </div>
                        </div>
                        <div class="flex items-center gap-3">
                            <Tag :severity="employeeIdCardForm.enabled ? 'success' : 'secondary'">
                                {{ employeeIdCardForm.processing ? "MENYIMPAN" : (employeeIdCardForm.enabled ? "AKTIF" : "NONAKTIF") }}
                            </Tag>
                            <ToggleSwitch
                                :model-value="employeeIdCardForm.enabled"
                                :disabled="employeeIdCardForm.processing"
                                aria-label="Aktifkan cetak ID Card karyawan"
                                @update:model-value="saveEmployeeIdCardSetting"
                            />
                        </div>
                    </div>
                    <Message v-if="employeeIdCardForm.errors.enabled" severity="error" :closable="false" class="mt-3">
                        {{ employeeIdCardForm.errors.enabled }}
                    </Message>
                </template>
            </Card>
                    </section>

            <section v-if="section === 'server-health'" class="space-y-4">
                <ServerHealthMonitor />
            </section>

            <section v-show="section === 'blacklist-recovery'" class="space-y-4">
                <BlacklistRecoveryPanel :employees="blacklistRecoveryEmployees" />
            </section>

            <section v-show="section === 'employee-document-copy'" class="space-y-4">
                <EmployeeDocumentCopyPanel :active="section === 'employee-document-copy'" />
            </section>

            <section v-show="section === 'payroll-adjustment-import'" class="space-y-4">
                <PayrollAdjustmentImportPanel
                    :active="section === 'payroll-adjustment-import'"
                    :source-database="sourceDatabase"
                    :result="payrollAdjustmentImportResult"
                />
            </section>

            <section v-show="section === 'legacy-salary-history'" class="space-y-4">
                <LegacySalaryHistoryPanel
                    :active="section === 'legacy-salary-history'"
                    :source-database="sourceDatabase"
                    :result="legacySalaryHistoryResult"
                />
            </section>

            <section v-show="section === 'leave-settings'" class="space-y-4">
                <AnnualLeavePolicyPanel
                    :policies="annualLeavePolicies"
                />
            </section>

            <section v-show="section === 'leave-settings'" class="space-y-4">
                <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                    <template #title>
                        <div class="px-1">
                            <h2 class="text-base font-bold text-slate-950 dark:text-white">Kelayakan pengajuan cuti</h2>
                            <p class="mt-1 text-xs leading-5 text-slate-500 dark:text-slate-400">
                                Karyawan OS selalu ditolak. Karyawan Non OS harus memiliki masa kerja lebih dari satu tahun dan metode penggajian yang diizinkan di bawah ini.
                            </p>
                        </div>
                    </template>
                    <template #content>
                        <form class="grid gap-4 lg:grid-cols-2" @submit.prevent="saveLeavePolicy">
                            <div class="rounded-xl border border-slate-200 p-4 dark:border-slate-700 lg:col-span-2">
                                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                    <div>
                                        <p class="text-sm font-semibold text-slate-900 dark:text-white">Pengajuan cuti mandiri karyawan</p>
                                        <p class="mt-1 text-xs leading-5 text-slate-500 dark:text-slate-400">
                                            Fitur Cuti & Izin manual HR tetap tersedia meskipun pengajuan mandiri dinonaktifkan.
                                        </p>
                                    </div>
                                    <ToggleSwitch v-model="leavePolicyForm.employee_request_enabled" />
                                </div>
                                <p v-if="leavePolicyForm.errors.employee_request_enabled" class="mt-2 text-xs font-medium text-red-600">
                                    {{ leavePolicyForm.errors.employee_request_enabled }}
                                </p>
                            </div>
                            <FormField label="Alur persetujuan" :error="leavePolicyForm.errors.approval_mode" required>
                                <Select
                                    v-model="leavePolicyForm.approval_mode"
                                    :options="[
                                        { value: 'direct_manager', label: 'Langsung ke Manager' },
                                        { value: 'supervisor_then_manager', label: 'Supervisor lalu Manager' },
                                    ]"
                                    option-label="label"
                                    option-value="value"
                                    class="w-full"
                                />
                            </FormField>
                            <FormField label="Metode penggajian Non OS" :error="leavePolicyForm.errors.payroll_methods" required>
                                <Select
                                    v-model="leavePolicyForm.payroll_methods"
                                    :options="[
                                        { value: 'monthly', label: 'Bulanan saja' },
                                        { value: 'monthly_hourly', label: 'Bulanan + Perjam' },
                                    ]"
                                    option-label="label"
                                    option-value="value"
                                    class="w-full"
                                />
                            </FormField>
                            <div class="flex justify-end lg:col-span-2">
                                <Button type="submit" label="Simpan kebijakan" icon="pi pi-check" severity="primary" :loading="leavePolicyForm.processing" />
                            </div>
                        </form>
                    </template>
                </Card>
            </section>

            <section v-show="section === 'leave-settings'" class="space-y-4">
                <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                    <template #title>
                        <div class="flex flex-col gap-3 px-1 sm:flex-row sm:items-start sm:justify-between">
                            <div>
                                <h2 class="text-base font-bold text-slate-950 dark:text-white">Penugasan atasan cuti massal</h2>
                                <p class="mt-1 max-w-3xl text-xs leading-5 text-slate-500 dark:text-slate-400">
                                    Isi NIP Manager dan/atau Supervisor untuk seluruh karyawan aktif, termasuk OS dan Non OS.
                                    Manager dan Supervisor bersifat independen. Assignment lama akan ditimpa.
                                </p>
                            </div>
                            <Tag severity="info">{{ activeEmployeeCount.toLocaleString("id-ID") }} karyawan aktif</Tag>
                        </div>
                    </template>
                    <template #content>
                        <form class="space-y-5" @submit.prevent="saveBulkLeaveAssignment">
                            <div class="grid gap-4 lg:grid-cols-2">
                                <FormField label="NIP Manager Cuti" :error="bulkLeaveAssignmentForm.errors.manager_nip" hint="Opsional. Jika kosong, assignment Manager akan dikosongkan.">
                                    <InputText
                                        v-model="bulkLeaveAssignmentForm.manager_nip"
                                        inputmode="numeric"
                                        placeholder="Contoh: 882"
                                        class="w-full"
                                    />
                                </FormField>
                                <FormField label="NIP Supervisor Cuti" :error="bulkLeaveAssignmentForm.errors.supervisor_nip" hint="Opsional dan independen dari Manager.">
                                    <InputText
                                        v-model="bulkLeaveAssignmentForm.supervisor_nip"
                                        inputmode="numeric"
                                        placeholder="Contoh: 855"
                                        class="w-full"
                                    />
                                </FormField>
                            </div>

                            <div class="grid gap-3 rounded-xl border border-slate-200 p-4 text-xs text-slate-600 dark:border-slate-700 dark:text-slate-300 sm:grid-cols-2">
                                <p>Manager terdeteksi saat ini: <strong>{{ bulkLeaveAssignment.manager_count }} NIP</strong></p>
                                <p>Supervisor terdeteksi saat ini: <strong>{{ bulkLeaveAssignment.supervisor_count }} NIP</strong></p>
                            </div>

                            <Message
                                v-if="bulkLeaveAssignmentForm.errors.leave_bulk_assignment"
                                severity="error"
                                :closable="false"
                            >
                                {{ bulkLeaveAssignmentForm.errors.leave_bulk_assignment }}
                            </Message>

                            <div class="flex justify-end">
                                <Button
                                    type="submit"
                                    label="Terapkan ke semua karyawan aktif"
                                    icon="pi pi-check"
                                    severity="success"
                                    :loading="bulkLeaveAssignmentForm.processing"
                                />
                            </div>
                        </form>
                    </template>
                </Card>
            </section>

            <section v-show="section === 'leave-settings'" class="space-y-4">
                <LeaveApproverReassignmentPanel :assignments="leaveApproverAssignments" />
            </section>

            <section v-show="section === 'calendar-overrides'" class="space-y-4">
                <CalendarOverridePanel
                    :overrides="calendarOverrides"
                    :options="workCalendarOptions"
                />
            </section>

            <section v-show="section === 'work-schedules'" class="space-y-4">
                <SpecialWorkSchedulePanel
                    :schedules="specialWorkSchedules"
                    :options="workCalendarOptions"
                    :schedule-guide="scheduleGuide"
                />
            </section>

            <section v-show="section === 'regular-work-schedules'" class="space-y-4">
                <RegularWorkSchedulePanel
                    :schedules="regularWorkSchedules"
                    :options="workCalendarOptions"
                    :schedule-guide="scheduleGuide"
                />
            </section>

            <section v-show="section === 'attendance-bulk'" class="space-y-4">
                <AttendanceBulkCorrectionPanel :options="attendanceBulkOptions" />
            </section>

            <section v-show="section === 'attendance-exemptions'" class="space-y-4">
                <PayrollAttendanceExemptionPanel :exemptions="attendanceExemptions" />
            </section>

            <section v-show="section === 'attendance-cleanup'" class="space-y-4">
                <AttendanceCleanupPanel
                    :months="attendanceCleanupMonths"
                    :result="attendanceCleanupResult"
                />
            </section>

            <section v-show="section === 'master'" class="space-y-4">
                <div class="rounded-2xl border border-slate-200/80 bg-white p-2 shadow-sm dark:border-slate-800 dark:bg-slate-900">
                    <div class="grid grid-cols-2 gap-2 sm:grid-cols-3 xl:grid-cols-6" role="tablist" aria-label="Jenis master data">
                        <button
                            v-for="item in masterResourceItems"
                            :key="item.value"
                            type="button"
                            role="tab"
                            :aria-selected="props.resource === item.value"
                            :class="[
                                'flex min-w-0 items-center gap-2 rounded-xl border px-3 py-2.5 text-left transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/50',
                                props.resource === item.value
                                    ? 'border-brand-500 bg-brand-50 text-brand-800 shadow-sm dark:border-brand-400/60 dark:bg-brand-500/10 dark:text-brand-200'
                                    : 'border-transparent text-slate-700 hover:border-slate-200 hover:bg-slate-50 dark:text-slate-200 dark:hover:border-slate-800 dark:hover:bg-slate-950/40',
                            ]"
                            @click="selectMasterResource(item.value)"
                        >
                            <span
                                :class="[
                                    'flex h-8 w-8 shrink-0 items-center justify-center rounded-lg',
                                    props.resource === item.value
                                        ? 'bg-brand-100 text-brand-700 dark:bg-brand-500/20 dark:text-brand-200'
                                        : 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-300',
                                ]"
                            >
                                <i :class="item.icon" class="text-xs" />
                            </span>
                            <span class="min-w-0">
                                <span class="block truncate text-xs font-bold">{{ item.label }}</span>
                                <span class="mt-0.5 block truncate text-[11px] opacity-65">{{ item.caption }}</span>
                            </span>
                        </button>
                    </div>
                </div>

                <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                    <template #title>
                        <div class="flex flex-col gap-3 px-1 sm:flex-row sm:items-end sm:justify-between">
                            <div>
                                <h2 class="text-base font-bold text-slate-950 dark:text-white">{{ config.title }}</h2>
                                <p class="mt-1 text-xs font-normal leading-5 text-slate-500 dark:text-slate-400">{{ config.description }}</p>
                            </div>
                            <Button :label="`Tambah ${config.singular}`" icon="pi pi-plus" @click="openCreate" />
                        </div>
                    </template>
                    <template #content>
                        <div class="mb-4 flex flex-col gap-3 sm:flex-row">
                            <div class="relative flex-1">
                                <i class="pi pi-search absolute left-3 top-1/2 z-10 -translate-y-1/2 text-sm text-slate-400" />
                                <InputText v-model="search" placeholder="Cari master data..." class="h-11 w-full pl-9" @update:model-value="onSearch" />
                            </div>
                            <Select
                                v-model="perPage"
                                :options="[5, 10, 25, 50, 100]"
                                class="h-11 w-full sm:w-32"
                                @change="navigate({ page: 1 })"
                            />
                        </div>

                        <DataTable
                            :value="records.data"
                            :paginator="true"
                            :rows="records.per_page"
                            :total-records="records.total"
                            :first="(records.current_page - 1) * records.per_page"
                            :lazy="true"
                            removable-sort
                            @page="(event) => navigate({ page: event.page + 1, perPage: event.rows })"
                        >
                            <template #empty>
                                <EmptyState title="Belum ada master data" description="Tambahkan data baru untuk mulai mengisi referensi aplikasi." />
                            </template>
                            <Column header="Nama" style="min-width: 240px">
                                <template #body="{ data }">
                                    <span class="font-semibold text-slate-900 dark:text-white">{{ data.name }}</span>
                                </template>
                            </Column>
                            <Column header="Dipakai" style="min-width: 110px">
                                <template #body="{ data }">
                                    <Tag :severity="data.karyawans_count > 0 ? 'info' : 'secondary'">
                                        {{ data.karyawans_count.toLocaleString("id-ID") }} karyawan
                                    </Tag>
                                </template>
                            </Column>
                            <Column header="Aksi" style="width: 110px" align-frozen="right">
                                <template #body="{ data }">
                                    <div class="flex justify-end gap-1">
                                        <Button icon="pi pi-pencil" text rounded severity="secondary" aria-label="Edit" @click="openEdit(data)" />
                                        <Button icon="pi pi-trash" text rounded severity="danger" aria-label="Hapus" @click="deleteRecord(data)" />
                                    </div>
                                </template>
                            </Column>
                        </DataTable>
                    </template>
                </Card>

                <Card class="border border-rose-200/80 bg-white dark:border-rose-500/20 dark:bg-slate-900">
                    <template #title>
                        <div class="flex flex-col gap-4 px-1 lg:flex-row lg:items-center lg:justify-between">
                            <div>
                                <h2 class="text-base font-bold text-slate-950 dark:text-white">Sinkronisasi master data referensi</h2>
                                <p class="mt-1 max-w-3xl text-xs font-normal leading-5 text-slate-500 dark:text-slate-400">
                                    Ganti seluruh Company, Directorate, Department, Jabatan, dan Job Grade di database target dengan data terbaru dari <span class="font-mono">{{ props.sourceDatabase || "configured source" }}</span>. Data lama dihapus lebih dahulu dalam transaksi yang sama.
                                </p>
                            </div>
                            <Button
                                label="Ganti 5 tabel"
                                icon="pi pi-copy"
                                severity="danger"
                                :loading="copyingMasterData"
                                @click="copyMasterData"
                            />
                        </div>
                    </template>
                    <template #content>
                        <div class="flex flex-wrap gap-2">
                            <Tag severity="secondary"><i class="pi pi-building mr-1.5" />Company</Tag>
                            <Tag severity="secondary"><i class="pi pi-sitemap mr-1.5" />Directorate</Tag>
                            <Tag severity="secondary"><i class="pi pi-building mr-1.5" />Department</Tag>
                            <Tag severity="secondary"><i class="pi pi-briefcase mr-1.5" />Jabatan</Tag>
                            <Tag severity="secondary"><i class="pi pi-layers mr-1.5" />Job Grade</Tag>
                        </div>

                        <ProgressBar v-if="copyingMasterData" mode="indeterminate" class="mt-4" />

                        <div v-if="masterCopyResult" class="mt-5 overflow-hidden rounded-xl border border-emerald-200 dark:border-emerald-500/20">
                            <DataTable :value="masterCopyResult.statistics" size="small" scrollable>
                                <Column field="label" header="Tabel" style="min-width: 140px" />
                                <Column field="deleted_rows" header="Dihapus" style="min-width: 90px">
                                    <template #body="{ data }">{{ Number(data.deleted_rows ?? 0).toLocaleString("id-ID") }}</template>
                                </Column>
                                <Column field="source_rows" header="Source" style="min-width: 90px">
                                    <template #body="{ data }">{{ data.source_rows.toLocaleString("id-ID") }}</template>
                                </Column>
                                <Column field="created_rows" header="Baru" style="min-width: 80px">
                                    <template #body="{ data }"><span class="font-semibold text-emerald-700 dark:text-emerald-300">{{ data.created_rows.toLocaleString("id-ID") }}</span></template>
                                </Column>
                                <Column field="updated_rows" header="Diperbarui" style="min-width: 105px">
                                    <template #body="{ data }">{{ data.updated_rows.toLocaleString("id-ID") }}</template>
                                </Column>
                                <Column field="skipped_rows" header="Dilewati" style="min-width: 90px">
                                    <template #body="{ data }">{{ data.skipped_rows.toLocaleString("id-ID") }}</template>
                                </Column>
                                <Column field="target_rows" header="Target" style="min-width: 90px">
                                    <template #body="{ data }">{{ data.target_rows.toLocaleString("id-ID") }}</template>
                                </Column>
                            </DataTable>
                        </div>
                    </template>
                </Card>
            </section>

            <section v-show="section === 'import'" class="space-y-4">
                <Message v-if="preview.error" severity="error" :closable="false">{{ preview.error }}</Message>

                <template v-if="previewData">
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                        <StatCard label="Source Rows" :value="previewData.source.row_count.toLocaleString('id-ID')" :description="`${previewData.source.database}.${previewData.source.table}`" icon="pi pi-database" />
                        <StatCard label="Target Rows" :value="previewData.target.row_count.toLocaleString('id-ID')" description="Target karyawans" icon="pi pi-table" tone="sky" />
                        <StatCard label="Mapped Fields" :value="previewSummary.mapped_fields.toLocaleString('id-ID')" description="Kolom memiliki padanan" icon="pi pi-directions" tone="emerald" />
                        <StatCard label="Transformed" :value="previewSummary.transformed_fields.toLocaleString('id-ID')" description="Nilai perlu transformasi" icon="pi pi-sync" tone="amber" />
                    </div>

                    <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                        <template #title>
                            <div class="flex flex-col gap-3 px-1 sm:flex-row sm:items-center sm:justify-between">
                                <div>
                                <h2 class="text-base font-bold text-slate-950 dark:text-white">Field Mapping</h2>
                                <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">Tinjau perubahan nama dan transformasi sebelum menyalin.</p>
                                </div>
                                <label class="flex cursor-pointer items-center gap-2 text-xs font-semibold text-slate-600 dark:text-slate-300">
                                    <Checkbox v-model="mappingReviewed" binary />
                                    Mapping sudah ditinjau
                                </label>
                                <Button
                                    label="Copy Karyawan"
                                    icon="pi pi-cloud-download"
                                    :loading="copying"
                                    :disabled="!mappingReviewed"
                                    @click="copyEmployees"
                                />
                            </div>
                        </template>
                        <template #content>
                            <ProgressBar v-if="copying" mode="indeterminate" class="mb-4" />
                            <DataTable :value="previewData.mappings" paginator :rows="10" :rows-per-page-options="[10, 25, 50]" scrollable scroll-height="520px">
                                <Column field="source_field" header="Source Field" style="min-width: 180px">
                                    <template #body="{ data }">{{ data.source_field || "-" }}</template>
                                </Column>
                                <Column field="target_field" header="Target Field" style="min-width: 180px">
                                    <template #body="{ data }">{{ data.target_field || "-" }}</template>
                                </Column>
                                <Column field="source_type" header="Source Type" style="min-width: 160px">
                                    <template #body="{ data }"><span class="font-mono text-xs">{{ data.source_type || "-" }}</span></template>
                                </Column>
                                <Column field="target_type" header="Target Type" style="min-width: 160px">
                                    <template #body="{ data }"><span class="font-mono text-xs">{{ data.target_type || "-" }}</span></template>
                                </Column>
                                <Column field="status" header="Status" style="min-width: 120px">
                                    <template #body="{ data }">
                                        <Tag
                                            :severity="{
                                                direct: 'success',
                                                renamed: 'info',
                                                transformed: 'warn',
                                                skipped: 'danger',
                                                target_only: 'secondary',
                                            }[data.status] || 'secondary'"
                                        >
                                            {{ data.status }}
                                        </Tag>
                                    </template>
                                </Column>
                                <Column field="note" header="Catatan" style="min-width: 300px" />
                            </DataTable>
                        </template>
                    </Card>

                    <div class="grid gap-4 xl:grid-cols-2">
                        <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                            <template #title><h2 class="px-1 text-base font-bold text-slate-950 dark:text-white">Data Quality</h2></template>
                            <template #content>
                                <div class="space-y-3">
                                    <div v-for="item in previewData.data_quality" :key="item.key" class="flex items-start justify-between gap-4 rounded-xl border border-slate-200/80 p-3 dark:border-slate-800">
                                        <div>
                                            <p class="text-sm font-semibold text-slate-800 dark:text-slate-100">{{ item.label }}</p>
                                            <p class="mt-1 text-xs leading-5 text-slate-500 dark:text-slate-400">{{ item.description }}</p>
                                        </div>
                                        <Tag :severity="item.severity === 'warning' ? 'warn' : 'info'">{{ item.count }}</Tag>
                                    </div>
                                </div>
                            </template>
                        </Card>

                        <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                            <template #title><h2 class="px-1 text-base font-bold text-slate-950 dark:text-white">Reference Data</h2></template>
                            <template #content>
                                <DataTable :value="previewData.reference_data" size="small">
                                    <Column field="label" header="Referensi" />
                                    <Column field="source_count" header="Source" />
                                    <Column field="target_count" header="Target" />
                                </DataTable>
                            </template>
                        </Card>
                    </div>
                </template>

                <Card v-if="migrationResult" class="border border-emerald-200 bg-emerald-50/70 dark:border-emerald-500/20 dark:bg-emerald-500/10">
                    <template #title><h2 class="px-1 text-base font-bold text-emerald-900 dark:text-emerald-100">Hasil copy terakhir</h2></template>
                    <template #content>
                        <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-6">
                            <div v-for="(value, key) in migrationResult.statistics" :key="key">
                                <p class="text-xs text-emerald-700 dark:text-emerald-300">{{ key.replaceAll('_', ' ') }}</p>
                                <p class="mt-1 text-xl font-bold text-emerald-950 dark:text-white">{{ Number(value).toLocaleString("id-ID") }}</p>
                            </div>
                        </div>
                    </template>
                </Card>
            </section>
                </div>
            </div>
        </div>

        <Dialog v-model:visible="dialogVisible" :header="editingRecord ? `Edit ${config.singular}` : `Tambah ${config.singular}`" modal class="w-full max-w-lg">
            <form class="space-y-4" @submit.prevent="save">
                <FormField
                    v-for="field in config.fields"
                    :key="field.name"
                    :label="field.label"
                    :error="form.errors[field.name]"
                    required
                >
                    <InputText v-model="form.values[field.name]" :placeholder="field.placeholder" class="w-full" />
                </FormField>
                <div class="flex justify-end gap-2 pt-3">
                    <Button type="button" label="Batal" severity="secondary" text @click="dialogVisible = false" />
                    <Button type="submit" label="Simpan" icon="pi pi-check" :loading="form.processing" />
                </div>
            </form>
        </Dialog>
    </AdminLayout>
</template>
