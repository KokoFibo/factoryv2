<script setup>
import { computed, ref, watch } from "vue";
import { Link } from "@inertiajs/vue3";
import StatCard from "@/Components/Admin/StatCard.vue";
import EmptyState from "@/Components/Admin/EmptyState.vue";
import DashboardEmployeeDocumentCompletenessPanel from "@/Components/Admin/DashboardEmployeeDocumentCompletenessPanel.vue";

const props = defineProps({
    stats: { type: Object, required: true },
    educationStats: { type: Object, required: true },
    employeeHighlights: { type: Object, required: true },
});

const activeCategory = ref("birthdays");
const highlights = ref(normalizeHighlights(props.employeeHighlights));
const selectedMonth = ref(props.employeeHighlights.month.value);
const loading = ref(false);
const error = ref("");
const dashboardDateFormatter = new Intl.DateTimeFormat("id-ID", {
    day: "numeric",
    month: "short",
    year: "numeric",
});
const monthlyCategories = computed(() => [
    {
        key: "birthdays",
        employeesKey: "birthdays",
        label: "Ulang Tahun",
        icon: "pi pi-gift",
        iconClass: "bg-amber-50 text-amber-700 dark:bg-amber-500/10 dark:text-amber-300",
        dateField: "tanggal_lahir",
        count: highlights.value.birthdays.length,
        emptyTitle: "Tidak ada ulang tahun",
        emptyDescription: `Tidak ada karyawan aktif yang berulang tahun pada ${highlights.value.month.label}.`,
    },
    {
        key: "new_employees",
        employeesKey: "new_employees",
        label: "Karyawan Baru",
        icon: "pi pi-user-plus",
        iconClass: "bg-emerald-50 text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-300",
        dateField: "tanggal_bergabung",
        count: highlights.value.new_employees.length,
        emptyTitle: "Belum ada karyawan baru",
        emptyDescription: `Tidak ada karyawan yang bergabung pada ${highlights.value.month.label}.`,
    },
    {
        key: "resigned_employees",
        employeesKey: "resigned_employees",
        label: "Resign",
        icon: "pi pi-user-minus",
        iconClass: "bg-rose-50 text-rose-700 dark:bg-rose-500/10 dark:text-rose-300",
        dateField: "tanggal_resigned",
        count: highlights.value.resigned_employees.length,
        emptyTitle: "Tidak ada karyawan resign",
        emptyDescription: `Tidak ada karyawan yang resign pada ${highlights.value.month.label}.`,
    },
    {
        key: "blacklisted_employees",
        employeesKey: "blacklisted_employees",
        label: "Blacklist",
        icon: "pi pi-ban",
        iconClass: "bg-slate-900 text-white dark:bg-slate-100 dark:text-slate-950",
        dateField: "tanggal_blacklist",
        count: highlights.value.blacklisted_employees.length,
        emptyTitle: "Tidak ada karyawan blacklist",
        emptyDescription: `Tidak ada karyawan yang di-blacklist pada ${highlights.value.month.label}.`,
    },
]);
const activeMonthlyCategory = computed(() => (
    monthlyCategories.value.find((category) => category.key === activeCategory.value)
    ?? monthlyCategories.value[0]
));
const activeMonthlyEmployees = computed(() => (
    highlights.value[activeMonthlyCategory.value.employeesKey] ?? []
));

watch(
    () => props.employeeHighlights,
    (value) => {
        highlights.value = normalizeHighlights(value);
        selectedMonth.value = value.month.value;
    },
);

function normalizeHighlights(value) {
    return {
        ...value,
        birthdays: Array.isArray(value.birthdays) ? value.birthdays : [],
        new_employees: Array.isArray(value.new_employees) ? value.new_employees : [],
        resigned_employees: Array.isArray(value.resigned_employees) ? value.resigned_employees : [],
        blacklisted_employees: Array.isArray(value.blacklisted_employees)
            ? value.blacklisted_employees
            : [],
    };
}

function formatDate(value) {
    if (!value) {
        return "-";
    }

    const [year, month, day] = String(value).split("-").map(Number);

    return dashboardDateFormatter.format(new Date(year, month - 1, day));
}

function formatPercentage(value) {
    return `${Number(value || 0).toLocaleString("id-ID", {
        maximumFractionDigits: 1,
    })}%`;
}

async function refreshMonthlyEmployees() {
    loading.value = true;
    error.value = "";

    try {
        const url = new URL(route("admin.dashboard.data.monthly-employees"));
        url.searchParams.set("employee_month", selectedMonth.value);
        const response = await fetch(url, {
            headers: {
                Accept: "application/json",
                "X-Requested-With": "XMLHttpRequest",
            },
            credentials: "same-origin",
        });

        if (!response.ok) {
            throw new Error("Daftar karyawan bulanan gagal dimuat.");
        }

        highlights.value = normalizeHighlights(await response.json());
        selectedMonth.value = highlights.value.month.value;
    } catch (exception) {
        error.value = exception instanceof Error
            ? exception.message
            : "Daftar karyawan bulanan gagal dimuat.";
    } finally {
        loading.value = false;
    }
}
</script>

<template>
    <div class="space-y-6">
        <section aria-labelledby="dashboard-summary-heading">
            <div class="mb-3 flex items-center justify-between gap-4">
                <h2 id="dashboard-summary-heading" class="text-lg font-bold tracking-tight text-slate-950 dark:text-white">
                    Ringkasan utama
                </h2>
            </div>

            <div class="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-3 xl:grid-cols-5">
                <StatCard
                    label="Total Karyawan"
                    :value="stats.employees.toLocaleString('id-ID')"
                    description="Seluruh status karyawan"
                    icon="pi pi-users"
                    tone="brand"
                />
                <StatCard
                    label="Kehadiran Hari Ini"
                    :value="stats.attendanceToday.toLocaleString('id-ID')"
                    :description="`${stats.attendanceLateToday} terlambat`"
                    icon="pi pi-clock"
                    tone="emerald"
                />
                <StatCard
                    label="Karyawan Aktif"
                    :value="stats.activeEmployees.toLocaleString('id-ID')"
                    description="Status PKWT dan PKWTT"
                    icon="pi pi-user-check"
                    tone="sky"
                />
                <StatCard
                    label="Resigned"
                    :value="stats.resignedEmployees.toLocaleString('id-ID')"
                    description="Total status resigned"
                    icon="pi pi-user-minus"
                    tone="amber"
                />
                <StatCard
                    class="col-span-2 sm:col-span-1"
                    label="Blacklist"
                    :value="stats.blacklistedEmployees.toLocaleString('id-ID')"
                    description="Total status blacklist"
                    icon="pi pi-ban"
                    tone="rose"
                />
            </div>
        </section>

        <DashboardEmployeeDocumentCompletenessPanel />

        <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
            <template #title>
                <div class="px-1">
                    <h2 class="text-base font-bold text-slate-950 dark:text-white">Statistik pendidikan</h2>
                    <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">
                        {{ educationStats.total.toLocaleString("id-ID") }} karyawan aktif berdasarkan pendidikan.
                    </p>
                </div>
            </template>
            <template #content>
                <div v-if="educationStats.items.length" class="grid gap-4 lg:grid-cols-2 xl:grid-cols-3">
                    <div v-for="item in educationStats.items" :key="item.level">
                        <div class="flex items-center justify-between gap-3">
                            <span class="text-xs font-semibold text-slate-700 dark:text-slate-200">{{ item.level }}</span>
                            <span class="text-xs font-bold tabular-nums text-slate-900 dark:text-white">
                                {{ item.total.toLocaleString("id-ID") }}
                                <span class="font-normal text-slate-400">({{ formatPercentage(item.percentage) }})</span>
                            </span>
                        </div>
                        <div class="mt-1.5 h-2 overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
                            <div class="h-full rounded-full bg-brand-500" :style="{ width: `${Math.max(item.percentage, item.total > 0 ? 2 : 0)}%` }" />
                        </div>
                    </div>
                </div>
                <EmptyState v-else title="Belum ada data pendidikan" description="Data pendidikan karyawan aktif belum tersedia." icon="pi pi-graduation-cap" />
            </template>
        </Card>

        <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
            <template #title>
                <div class="flex flex-col gap-3 px-1 sm:flex-row sm:items-start sm:justify-between">
                    <div>
                        <h2 class="text-base font-bold text-slate-950 dark:text-white">Daftar Karyawan Bulanan</h2>
                        <p class="mt-1 text-xs font-normal leading-5 text-slate-500 dark:text-slate-400">
                            Ulang tahun, karyawan baru, resign, dan blacklist pada bulan terpilih.
                        </p>
                    </div>
                    <Select
                        v-model="selectedMonth"
                        :options="highlights.month_options"
                        option-label="label"
                        option-value="value"
                        aria-label="Bulan daftar karyawan"
                        class="w-full sm:w-52"
                        @change="refreshMonthlyEmployees"
                    />
                </div>
            </template>

            <template #content>
                <ProgressBar v-if="loading" mode="indeterminate" class="mb-3 h-1" />
                <Message v-if="error" severity="error" :closable="false" class="mb-3">{{ error }}</Message>

                <div class="space-y-4">
                    <div class="grid grid-cols-2 gap-2 sm:grid-cols-4" role="tablist" aria-label="Kategori daftar karyawan bulanan">
                        <button
                            v-for="category in monthlyCategories"
                            :key="category.key"
                            type="button"
                            role="tab"
                            :aria-selected="activeCategory === category.key"
                            :class="[
                                'min-w-0 rounded-xl border px-3 py-2.5 text-left transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/50',
                                activeCategory === category.key
                                    ? 'border-brand-500 bg-brand-50 text-brand-800 shadow-sm dark:border-brand-400/60 dark:bg-brand-500/10 dark:text-brand-200'
                                    : 'border-slate-200 bg-white text-slate-700 hover:border-slate-300 hover:bg-slate-50 dark:border-slate-800 dark:bg-slate-950/30 dark:text-slate-200 dark:hover:border-slate-700',
                            ]"
                            @click="activeCategory = category.key"
                        >
                            <span class="flex min-w-0 items-center gap-2">
                                <span
                                    class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg"
                                    :class="category.iconClass"
                                >
                                    <i :class="category.icon" class="text-xs" />
                                </span>
                                <span class="min-w-0">
                                    <span class="block truncate text-xs font-bold">{{ category.label }}</span>
                                    <span class="mt-0.5 block text-[11px] opacity-70">{{ category.count }} karyawan</span>
                                </span>
                            </span>
                        </button>
                    </div>

                    <div
                        role="tabpanel"
                        class="overflow-hidden rounded-2xl border border-slate-200 dark:border-slate-800"
                    >
                        <div class="flex items-center justify-between gap-3 border-b border-slate-200 bg-slate-50/70 px-3 py-2.5 dark:border-slate-800 dark:bg-slate-950/30 sm:px-4">
                            <p class="text-sm font-bold text-slate-900 dark:text-white">
                                {{ activeMonthlyCategory.label }} {{ highlights.month.label }}
                            </p>
                            <Tag severity="secondary">{{ activeMonthlyEmployees.length }} karyawan</Tag>
                        </div>

                        <div
                            v-if="activeMonthlyEmployees.length"
                            class="max-h-[28rem] space-y-2 overflow-y-auto p-3 sm:p-4"
                        >
                            <Link
                                v-for="employee in activeMonthlyEmployees"
                                :key="employee.id"
                                :href="route('admin.employees.show', { karyawan: employee.uuid })"
                                class="grid grid-cols-[auto_minmax(0,1fr)] items-center gap-3 rounded-xl border border-slate-200/80 px-3 py-3 transition hover:border-brand-200 hover:bg-brand-50/40 dark:border-slate-800 dark:hover:border-brand-500/25 dark:hover:bg-brand-500/5 sm:grid-cols-[auto_minmax(0,1fr)_auto]"
                            >
                                <span
                                    class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl"
                                    :class="activeMonthlyCategory.iconClass"
                                >
                                    <i :class="activeMonthlyCategory.icon" />
                                </span>
                                <span class="min-w-0">
                                    <span class="block truncate text-sm font-semibold text-slate-900 dark:text-white">
                                        {{ employee.nama }}
                                    </span>
                                    <span class="mt-0.5 block truncate text-xs text-slate-500">
                                        {{ employee.nip }} · {{ employee.company_name }}
                                    </span>
                                    <span class="mt-1 block text-[11px] font-semibold text-slate-500 sm:hidden">
                                        {{ formatDate(employee[activeMonthlyCategory.dateField]) }}
                                    </span>
                                </span>
                                <span class="hidden shrink-0 whitespace-nowrap text-xs font-semibold text-slate-500 sm:block">
                                    {{ formatDate(employee[activeMonthlyCategory.dateField]) }}
                                </span>
                            </Link>
                        </div>

                        <div v-else class="p-4">
                            <EmptyState
                                :title="activeMonthlyCategory.emptyTitle"
                                :description="activeMonthlyCategory.emptyDescription"
                                :icon="activeMonthlyCategory.icon"
                            />
                        </div>
                    </div>
                </div>
            </template>
        </Card>
    </div>
</template>
