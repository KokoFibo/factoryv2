<script setup>
import { ref, watch } from "vue";
import { Link } from "@inertiajs/vue3";
import StatCard from "@/Components/Admin/StatCard.vue";
import EmptyState from "@/Components/Admin/EmptyState.vue";

const props = defineProps({
    stats: { type: Object, required: true },
    educationStats: { type: Object, required: true },
    employeeHighlights: { type: Object, required: true },
});

const highlights = ref(props.employeeHighlights);
const selectedMonth = ref(props.employeeHighlights.month.value);
const loading = ref(false);
const error = ref("");
const dashboardDateFormatter = new Intl.DateTimeFormat("id-ID", {
    day: "numeric",
    month: "short",
    year: "numeric",
});

watch(
    () => props.employeeHighlights,
    (value) => {
        highlights.value = value;
        selectedMonth.value = value.month.value;
    },
);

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

        highlights.value = await response.json();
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

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5">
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
                    label="Blacklist"
                    :value="stats.blacklistedEmployees.toLocaleString('id-ID')"
                    description="Total status blacklist"
                    icon="pi pi-ban"
                    tone="rose"
                />
            </div>
        </section>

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

        <div class="flex flex-col gap-3 rounded-2xl border border-slate-200/80 bg-white px-4 py-4 shadow-sm dark:border-slate-800 dark:bg-slate-900 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h2 class="text-base font-bold text-slate-950 dark:text-white">Daftar karyawan bulanan</h2>
                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">
                    Ulang tahun, karyawan baru, dan resign untuk bulan terpilih.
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
        <ProgressBar v-if="loading" mode="indeterminate" class="h-1" />
        <Message v-if="error" severity="error" :closable="false">{{ error }}</Message>

        <div class="grid grid-cols-1 gap-4 xl:grid-cols-3">
            <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                <template #title>
                    <div class="px-1">
                        <h2 class="text-base font-bold text-slate-950 dark:text-white">Ulang tahun {{ highlights.month.label }}</h2>
                        <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">
                            {{ highlights.birthdays.length }} karyawan aktif.
                        </p>
                    </div>
                </template>
                <template #content>
                    <div v-if="highlights.birthdays.length" class="max-h-[26rem] space-y-2 overflow-y-auto pr-1">
                        <Link
                            v-for="employee in highlights.birthdays"
                            :key="employee.id"
                            :href="route('admin.employees.show', { karyawan: employee.uuid })"
                            class="flex items-center gap-3 rounded-xl border border-slate-200/80 p-3 transition hover:border-amber-200 hover:bg-amber-50/40 dark:border-slate-800 dark:hover:border-amber-500/20 dark:hover:bg-amber-500/5"
                        >
                            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-amber-50 text-amber-700 dark:bg-amber-500/10 dark:text-amber-300">
                                <i class="pi pi-gift" />
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-sm font-semibold text-slate-900 dark:text-white">{{ employee.nama }}</span>
                                <span class="mt-0.5 block truncate text-xs text-slate-500">{{ employee.nip }} · {{ employee.company_name }}</span>
                            </span>
                            <span class="shrink-0 text-xs font-semibold text-slate-500">{{ formatDate(employee.tanggal_lahir) }}</span>
                        </Link>
                    </div>
                    <EmptyState
                        v-else
                        title="Tidak ada ulang tahun"
                        description="Tidak ada karyawan aktif yang berulang tahun pada bulan ini."
                        icon="pi pi-gift"
                    />
                </template>
            </Card>

            <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                <template #title>
                    <div class="px-1">
                        <h2 class="text-base font-bold text-slate-950 dark:text-white">Karyawan baru</h2>
                        <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">
                            {{ highlights.new_employees.length }} karyawan bergabung pada {{ highlights.month.label }}.
                        </p>
                    </div>
                </template>
                <template #content>
                    <div v-if="highlights.new_employees.length" class="max-h-[26rem] space-y-2 overflow-y-auto pr-1">
                        <Link
                            v-for="employee in highlights.new_employees"
                            :key="employee.id"
                            :href="route('admin.employees.show', { karyawan: employee.uuid })"
                            class="flex items-center gap-3 rounded-xl border border-slate-200/80 p-3 transition hover:border-emerald-200 hover:bg-emerald-50/40 dark:border-slate-800 dark:hover:border-emerald-500/20 dark:hover:bg-emerald-500/5"
                        >
                            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-emerald-50 text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-300">
                                <i class="pi pi-user-plus" />
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-sm font-semibold text-slate-900 dark:text-white">{{ employee.nama }}</span>
                                <span class="mt-0.5 block truncate text-xs text-slate-500">{{ employee.nip }} · {{ employee.company_name }}</span>
                            </span>
                            <span class="shrink-0 text-xs font-semibold text-slate-500">{{ formatDate(employee.tanggal_bergabung) }}</span>
                        </Link>
                    </div>
                    <EmptyState v-else title="Belum ada karyawan baru" description="Tidak ada karyawan yang bergabung pada bulan ini." icon="pi pi-user-plus" />
                </template>
            </Card>

            <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                <template #title>
                    <div class="px-1">
                        <h2 class="text-base font-bold text-slate-950 dark:text-white">Resign</h2>
                        <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">
                            {{ highlights.resigned_employees.length }} karyawan resign pada {{ highlights.month.label }}.
                        </p>
                    </div>
                </template>
                <template #content>
                    <div v-if="highlights.resigned_employees.length" class="max-h-[26rem] space-y-2 overflow-y-auto pr-1">
                        <Link
                            v-for="employee in highlights.resigned_employees"
                            :key="employee.id"
                            :href="route('admin.employees.show', { karyawan: employee.uuid })"
                            class="flex items-center gap-3 rounded-xl border border-slate-200/80 p-3 transition hover:border-rose-200 hover:bg-rose-50/40 dark:border-slate-800 dark:hover:border-rose-500/20 dark:hover:bg-rose-500/5"
                        >
                            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-rose-50 text-rose-700 dark:bg-rose-500/10 dark:text-rose-300">
                                <i class="pi pi-user-minus" />
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-sm font-semibold text-slate-900 dark:text-white">{{ employee.nama }}</span>
                                <span class="mt-0.5 block truncate text-xs text-slate-500">{{ employee.nip }} · {{ employee.company_name }}</span>
                            </span>
                            <span class="shrink-0 text-xs font-semibold text-slate-500">{{ formatDate(employee.tanggal_resigned) }}</span>
                        </Link>
                    </div>
                    <EmptyState v-else title="Tidak ada karyawan resign" description="Tidak ada karyawan yang resign pada bulan ini." icon="pi pi-user-minus" />
                </template>
            </Card>
        </div>
    </div>
</template>
