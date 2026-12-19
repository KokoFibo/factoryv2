<script setup>
import { onMounted, ref } from "vue";
import EmptyState from "@/Components/Admin/EmptyState.vue";
import DashboardAbsenceRiskPanel from "@/Components/Admin/DashboardAbsenceRiskPanel.vue";

const props = defineProps({
    dashboardMonth: { type: Object, required: true },
    today: { type: String, required: true },
});

const currentYear = Number(props.dashboardMonth.value.slice(0, 4));
const turnover = ref({
    items: [],
    totals: { opening: 0, joined: 0, left: 0, closing: 0, turnover_rate: 0.0 },
});
const turnoverPeriod = ref({
    mode: "yearly",
    year: currentYear,
    month: null,
    label: `Tahun ${currentYear}`,
});
const selectedTurnoverMode = ref("yearly");
const selectedYear = ref(currentYear);
const selectedMonthNumber = ref(Number(props.dashboardMonth.value.slice(5, 7)));
const turnoverLoading = ref(true);
const turnoverError = ref("");
const halfDay = ref({
    record_count: 0,
    employee_count: 0,
    records: [],
});
const halfDayLoading = ref(true);
const halfDayError = ref("");
const birthdayDistribution = ref({ total: 0, months: [] });
const birthdayLoading = ref(true);
const birthdayError = ref("");
const turnoverPeriodOptions = [
    { label: "Tahunan", value: "yearly" },
    { label: "Bulanan", value: "monthly" },
];
const monthOptions = [
    "Januari",
    "Februari",
    "Maret",
    "April",
    "Mei",
    "Juni",
    "Juli",
    "Agustus",
    "September",
    "Oktober",
    "November",
    "Desember",
].map((label, index) => ({ label, value: index + 1 }));
const yearOptions = Array.from({ length: 13 }, (_, index) => {
    const year = currentYear - 10 + index;

    return { label: String(year), value: year };
});

onMounted(() => {
    void loadTurnover();
    void loadHalfDay();
    void loadBirthdayDistribution();
});

async function fetchJson(url) {
    const response = await fetch(url, {
        headers: {
            Accept: "application/json",
            "X-Requested-With": "XMLHttpRequest",
        },
        credentials: "same-origin",
    });

    if (!response.ok) {
        throw new Error("Data dashboard gagal dimuat.");
    }

    return response.json();
}

async function loadTurnover() {
    turnoverLoading.value = true;
    turnoverError.value = "";

    try {
        const url = new URL(route("admin.dashboard.data.turnover"));
        url.searchParams.set("turnover_period", selectedTurnoverMode.value);
        url.searchParams.set("year", String(selectedYear.value));

        if (selectedTurnoverMode.value === "monthly") {
            url.searchParams.set(
                "month",
                `${selectedYear.value}-${String(selectedMonthNumber.value).padStart(2, "0")}`,
            );
        }

        const data = await fetchJson(url);
        turnover.value = data.turnoverByCompany;
        turnoverPeriod.value = data.turnoverPeriod;
    } catch (exception) {
        turnoverError.value = exception instanceof Error
            ? exception.message
            : "Turnover gagal dimuat.";
    } finally {
        turnoverLoading.value = false;
    }
}

async function loadHalfDay() {
    halfDayLoading.value = true;
    halfDayError.value = "";

    try {
        const url = new URL(route("admin.dashboard.data.half-day"));
        url.searchParams.set("month", props.dashboardMonth.value);
        const data = await fetchJson(url);
        halfDay.value = data.halfDayAttendance;
    } catch (exception) {
        halfDayError.value = exception instanceof Error
            ? exception.message
            : "Data setengah hari gagal dimuat.";
    } finally {
        halfDayLoading.value = false;
    }
}

async function loadBirthdayDistribution() {
    birthdayLoading.value = true;
    birthdayError.value = "";

    try {
        const data = await fetchJson(route("admin.dashboard.data.birthday-distribution"));
        birthdayDistribution.value = data.birthdayDistribution;
    } catch (exception) {
        birthdayError.value = exception instanceof Error
            ? exception.message
            : "Distribusi ulang tahun gagal dimuat.";
    } finally {
        birthdayLoading.value = false;
    }
}

function halfDayStatusSeverity(status) {
    return status === "late" ? "warn" : "success";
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

function formatPercentage(value) {
    return `${Number(value || 0).toLocaleString("id-ID", {
        maximumFractionDigits: 1,
    })}%`;
}
</script>

<template>
    <div class="space-y-6">
        <DashboardAbsenceRiskPanel :today="today" />

        <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
            <template #title>
                <div class="flex flex-col gap-3 px-1 sm:flex-row sm:items-start sm:justify-between">
                    <div>
                        <h2 class="text-base font-bold text-slate-950 dark:text-white">Turnover per company</h2>
                        <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">
                            Turnover memakai karyawan Resigned dan Blacklist untuk periode tahunan atau bulanan.
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <Select
                            v-model="selectedTurnoverMode"
                            :options="turnoverPeriodOptions"
                            option-label="label"
                            option-value="value"
                            aria-label="Jenis periode turnover"
                            class="w-28"
                            @change="loadTurnover"
                        />
                        <Select
                            v-if="selectedTurnoverMode === 'monthly'"
                            v-model="selectedMonthNumber"
                            :options="monthOptions"
                            option-label="label"
                            option-value="value"
                            aria-label="Bulan turnover"
                            class="w-32"
                            @change="loadTurnover"
                        />
                        <Select
                            v-model="selectedYear"
                            :options="yearOptions"
                            option-label="label"
                            option-value="value"
                            aria-label="Tahun turnover"
                            class="w-24"
                            @change="loadTurnover"
                        />
                        <Tag severity="secondary">Rate total {{ turnover.totals.turnover_rate }}%</Tag>
                        <Tag severity="contrast">{{ turnoverPeriod.label }}</Tag>
                    </div>
                </div>
            </template>
            <template #content>
                <ProgressBar v-if="turnoverLoading" mode="indeterminate" class="mb-3 h-1" />
                <Message v-if="turnoverError" severity="error" :closable="false" class="mb-3">
                    {{ turnoverError }}
                </Message>
                <DataTable :value="turnover.items" size="small" scrollable>
                    <template #empty>
                        <EmptyState title="Belum ada data turnover" description="Belum ada karyawan pada periode ini." icon="pi pi-building" />
                    </template>
                    <Column field="company_name" header="Company" style="min-width: 180px" />
                    <Column field="opening" :header="selectedTurnoverMode === 'yearly' ? 'Awal Tahun' : 'Awal Bulan'" style="min-width: 95px" />
                    <Column field="joined" :header="selectedTurnoverMode === 'yearly' ? 'Masuk Tahun' : 'Masuk Bulan'" style="min-width: 100px" />
                    <Column field="left" :header="selectedTurnoverMode === 'yearly' ? 'Keluar Tahun' : 'Keluar Bulan'" style="min-width: 100px" />
                    <Column field="closing" :header="selectedTurnoverMode === 'yearly' ? 'Akhir Tahun' : 'Akhir Bulan'" style="min-width: 95px" />
                    <Column header="Turnover" style="min-width: 90px">
                        <template #body="{ data }">
                            <span class="font-semibold" :class="data.turnover_rate > 0 ? 'text-amber-700 dark:text-amber-300' : 'text-slate-500'">
                                {{ data.turnover_rate }}%
                            </span>
                        </template>
                    </Column>
                </DataTable>
            </template>
        </Card>

        <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
            <template #title>
                <div class="flex flex-col gap-3 px-1 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h2 class="text-base font-bold text-slate-950 dark:text-white">Karyawan masuk setengah hari</h2>
                        <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">
                            Jam kerja sebelum potongan keterlambatan kurang dari 50% maksimum jam kerja reguler.
                            <span class="font-semibold">{{ dashboardMonth.label }}</span>
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <Tag severity="warn">{{ halfDay.employee_count }} karyawan</Tag>
                        <Tag severity="secondary">{{ halfDay.record_count }} record</Tag>
                    </div>
                </div>
            </template>
            <template #content>
                <ProgressBar v-if="halfDayLoading" mode="indeterminate" class="mb-3 h-1" />
                <Message v-if="halfDayError" severity="error" :closable="false" class="mb-3">
                    {{ halfDayError }}
                </Message>
                <DataTable :value="halfDay.records" paginator :rows="8" :rows-per-page-options="[8, 15, 25]" scrollable>
                    <template #empty>
                        <EmptyState title="Tidak ada kerja setengah hari" description="Tidak ada jam kerja di bawah 50% maksimum jadwal reguler." icon="pi pi-clock" />
                    </template>
                    <Column header="Tanggal" style="min-width: 115px">
                        <template #body="{ data }">{{ formatDate(data.attendance_date) }}</template>
                    </Column>
                    <Column header="Karyawan" style="min-width: 190px">
                        <template #body="{ data }">
                            <p class="font-semibold text-slate-900 dark:text-white">{{ data.employee_name }}</p>
                            <p class="mt-0.5 text-xs text-slate-500">{{ data.employee_nip }} · {{ data.company_name }}</p>
                        </template>
                    </Column>
                    <Column header="Jam sebelum potongan" style="min-width: 145px">
                        <template #body="{ data }"><span class="font-semibold">{{ data.base_hours_before_penalty }} jam</span></template>
                    </Column>
                    <Column header="Potongan terlambat" style="min-width: 135px">
                        <template #body="{ data }">{{ data.late_penalty_hours }} jam</template>
                    </Column>
                    <Column header="Jam tercatat" style="min-width: 110px">
                        <template #body="{ data }">{{ data.worked_hours }} jam</template>
                    </Column>
                    <Column header="Status" style="min-width: 90px">
                        <template #body="{ data }"><Tag :severity="halfDayStatusSeverity(data.status)">{{ data.status }}</Tag></template>
                    </Column>
                </DataTable>
            </template>
        </Card>

        <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
            <template #title>
                <div class="px-1">
                    <h2 class="text-base font-bold text-slate-950 dark:text-white">Distribusi ulang tahun karyawan</h2>
                    <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">
                        Persentase dari {{ birthdayDistribution.total.toLocaleString("id-ID") }} karyawan aktif yang memiliki tanggal lahir.
                    </p>
                </div>
            </template>
            <template #content>
                <ProgressBar v-if="birthdayLoading" mode="indeterminate" class="mb-4 h-1" />
                <Message v-if="birthdayError" severity="error" :closable="false" class="mb-4">
                    {{ birthdayError }}
                </Message>
                <div
                    v-if="birthdayDistribution.months.length"
                    class="grid grid-cols-1 gap-x-6 gap-y-4 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4"
                >
                    <div v-for="item in birthdayDistribution.months" :key="item.month">
                        <div class="flex items-baseline justify-between gap-3">
                            <span class="text-xs font-semibold text-slate-700 dark:text-slate-200">{{ item.label }}</span>
                            <span class="text-xs font-bold tabular-nums text-slate-900 dark:text-white">
                                {{ item.total.toLocaleString("id-ID") }}
                                <span class="font-medium text-slate-400">({{ formatPercentage(item.percentage) }})</span>
                            </span>
                        </div>
                        <div class="mt-1.5 h-2 overflow-hidden rounded-full bg-slate-100 dark:bg-slate-800">
                            <div
                                class="h-full rounded-full bg-amber-500"
                                :style="{ width: `${Math.max(item.total > 0 ? 2 : 0, item.percentage)}%` }"
                            />
                        </div>
                    </div>
                </div>
                <EmptyState
                    v-else-if="!birthdayLoading"
                    title="Belum ada data tanggal lahir"
                    description="Persentase ulang tahun belum dapat dihitung untuk karyawan aktif."
                    icon="pi pi-calendar"
                />
            </template>
        </Card>
    </div>
</template>
