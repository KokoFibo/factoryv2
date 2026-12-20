<script setup>
const props = defineProps({
    page: { type: String, required: true },
    column: { type: Object, required: true },
    data: { type: Object, required: true },
});

const currency = new Intl.NumberFormat("id-ID", {
    style: "currency",
    currency: "IDR",
    maximumFractionDigits: 0,
});

function value() {
    return props.data.extra_values?.[props.column.key]
        ?? props.column.value?.split(".").reduce((current, key) => current?.[key], props.data)
        ?? props.data[props.column.key];
}

function formatDate(input) {
    if (!input) {
        return "-";
    }

    const [year, month, day] = String(input).split("-");

    return `${day}/${month}/${year}`;
}

function employeeStatusSeverity(status) {
    return {
        PKWT: "info",
        PKWTT: "success",
        Dirumahkan: "warn",
        Resigned: "secondary",
        Blacklist: "danger",
    }[status] || "secondary";
}

function attendanceStatusSeverity(status) {
    return {
        present: "success",
        late: "info",
        leave: "info",
        sick: "warn",
        permission: "info",
        absent: "danger",
        remote: "info",
    }[status] || "secondary";
}
</script>

<template>
    <template v-if="page === 'employees'">
        <div v-if="column.key === 'job_grade'">
            <template v-if="data.job_grade">
                <p class="font-semibold text-slate-800 dark:text-slate-100">{{ data.job_grade.grade }}</p>
                <p class="text-xs text-slate-400">{{ data.job_grade.name }}</p>
            </template>
            <span v-else>-</span>
        </div>
        <Tag v-else-if="column.key === 'status'" :severity="employeeStatusSeverity(data.status)" class="whitespace-nowrap">
            {{ data.status_label || "-" }}
        </Tag>
        <template v-else-if="column.key === 'metode_penggajian'">{{ data.metode_penggajian_label || "-" }}</template>
        <span v-else-if="column.key === 'gaji_pokok' && data.salary_restricted" class="inline-flex items-center gap-1.5 font-semibold text-amber-600 dark:text-amber-300">
            <i class="pi pi-lock text-xs" /> ••••••
        </span>
        <template v-else-if="column.type === 'currency' || column.type === 'masked-currency'">
            {{ value() == null ? "-" : currency.format(Number(value())) }}
        </template>
        <template v-else-if="column.type === 'date'">{{ formatDate(value()) }}</template>
        <template v-else>{{ value() ?? "-" }}</template>
    </template>

    <template v-else-if="page === 'attendance'">
        <div v-if="column.key === 'status'" class="flex flex-wrap gap-1">
            <Tag :severity="attendanceStatusSeverity(data.status)" class="!px-2 !py-0.5 !text-xs !leading-4">{{ data.status_label }}</Tag>
            <Tag v-if="data.requires_review" severity="danger" class="!px-2 !py-0.5 !text-xs !leading-4">Review</Tag>
            <Tag v-else-if="data.review_resolved_at" severity="success" class="!px-2 !py-0.5 !text-xs !leading-4">Done review</Tag>
        </div>
        <div v-else-if="column.key === 'schedule'">
            <span class="inline-flex rounded-md px-2 py-0.5 text-[11px] font-semibold leading-4" :class="data.shift === 'night' ? 'bg-indigo-50 text-indigo-700 dark:bg-indigo-500/10 dark:text-indigo-300' : 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-300'">
                {{ data.shift_label || "-" }}
            </span>
            <p class="mt-1 text-xs text-slate-500">{{ data.schedule_label || "-" }}</p>
            <p v-if="data.expected_check_in || data.expected_check_out" class="mt-1 text-xs text-slate-400">
                {{ data.expected_check_in || "-" }} → {{ data.expected_check_out || "-" }}
            </p>
        </div>
        <div v-else-if="column.key === 'punch'" class="flex flex-wrap gap-1">
            <Tag severity="secondary" class="!px-2 !py-0.5 !text-xs !leading-4">{{ data.raw_punch_count || 0 }} raw</Tag>
            <Tag v-if="data.effective_punch_count" severity="info" class="!px-2 !py-0.5 !text-xs !leading-4">{{ data.effective_punch_count }} efektif</Tag>
            <Tag v-if="data.has_missing_punch" severity="danger" class="!px-2 !py-0.5 !text-xs !leading-4">Missed</Tag>
        </div>
        <div v-else-if="column.key === 'review'">
            <p class="font-semibold">{{ data.monthly_review_count || 0 }} kali</p>
            <Tag v-if="data.monthly_review_count > 3" severity="danger">Denda {{ data.monthly_review_count - 3 }} jam</Tag>
        </div>
        <div v-else-if="column.key === 'difference'" class="space-y-1">
            <Tag v-if="data.late_minutes" severity="info" class="!px-2 !py-0.5 !text-xs !leading-4">Terlambat {{ data.late_minutes }}m</Tag>
            <Tag v-if="data.early_leave_minutes" severity="info" class="!px-2 !py-0.5 !text-xs !leading-4">Keluar lebih cepat {{ data.early_leave_minutes }}m</Tag>
            <Tag v-else-if="(data.late_fields || []).includes('second_out')" severity="info" class="!px-2 !py-0.5 !text-xs !leading-4">Keluar lebih cepat</Tag>
            <span v-if="!data.late_minutes && !data.early_leave_minutes && !(data.late_fields || []).includes('second_out')" class="text-xs text-slate-400">Dalam jadwal</span>
        </div>
        <Tag
            v-else-if="column.key === 'payroll_method'"
            :severity="data.payroll_method === 'hourly' ? 'info' : data.payroll_method === 'monthly' ? 'success' : 'secondary'"
            class="!px-2 !py-0.5 !text-xs !leading-4"
        >
            {{ data.payroll_method_label || "-" }}
        </Tag>
        <p v-else-if="column.key === 'notes'" class="line-clamp-2 whitespace-normal break-words text-xs leading-4 text-slate-600 dark:text-slate-300">
            {{ data.comparison_notes || data.notes || "-" }}
        </p>
        <span
            v-else-if="column.type === 'time'"
            :class="(data.late_fields || []).includes(column.key) ? 'font-semibold text-blue-600 dark:text-blue-300' : ''"
        >
            {{ value() || "—" }}
        </span>
        <template v-else-if="column.type === 'hours'">{{ value() ?? 0 }} jam</template>
        <template v-else-if="column.type === 'minutes'">{{ Number(value() || 0).toLocaleString("id-ID") }} menit</template>
        <template v-else>{{ value() ?? "-" }}</template>
    </template>

    <template v-else>
        <div v-if="column.key === 'employee'">
            <p class="font-semibold text-slate-900 dark:text-white">{{ data.employee.name }}</p>
            <p class="text-xs text-slate-400">{{ data.employee.nip }} · {{ data.employee.position || "-" }}</p>
        </div>
        <template v-else-if="column.key === 'department'">{{ data.employee.department || "-" }}</template>
        <div v-else-if="column.key === 'days'">
            <p class="font-semibold">{{ data.work_days }}</p>
            <p v-if="data.attendance_exempt" class="text-[11px] text-sky-600 dark:text-sky-300">Tanpa presensi</p>
            <p v-else class="text-[11px] text-emerald-600 dark:text-emerald-300">Cuti {{ data.paid_leave_days }}</p>
            <p v-if="data.unpaid_leave_days > 0" class="text-[11px] text-amber-600 dark:text-amber-300">Tidak dibayar {{ data.unpaid_leave_days }}</p>
        </div>
        <template v-else-if="column.key === 'overtime'">{{ data.overtime_hours }} jam</template>
        <div v-else-if="column.key === 'bonus_thr'">
            <p class="font-semibold">{{ currency.format(data.bonus + data.thr_salary) }}</p>
            <p
                v-for="(adjustment, index) in data.adjustments.filter((item) => item.type === 'bonus')"
                :key="`bonus-${index}-${adjustment.name}`"
                class="mt-1 text-[11px] text-emerald-600 dark:text-emerald-300"
            >
                {{ adjustment.name }} · {{ currency.format(adjustment.amount) }}
            </p>
        </div>
        <template v-else-if="column.key === 'bpjs_employee'">{{ currency.format(data.bpjs_employee + data.dependent_health) }}</template>
        <div v-else-if="column.key === 'deductions'">
            <p class="font-semibold">{{ currency.format(data.total_deductions) }}</p>
            <p
                v-for="(adjustment, index) in data.adjustments.filter((item) => item.type === 'deduction')"
                :key="`deduction-${index}-${adjustment.name}`"
                class="mt-1 text-[11px] text-amber-600 dark:text-amber-300"
            >
                {{ adjustment.name }} · {{ currency.format(adjustment.amount) }}
            </p>
        </div>
        <span v-else-if="column.key === 'net_salary'" class="font-extrabold text-slate-950 dark:text-white">{{ currency.format(data.net_salary) }}</span>
        <template v-else-if="column.type === 'currency'">{{ currency.format(Number(value() || 0)) }}</template>
        <template v-else-if="column.type === 'percent'">{{ Number(value() || 0).toLocaleString("id-ID") }}%</template>
        <template v-else-if="column.type === 'number'">{{ Number(value() || 0).toLocaleString("id-ID") }}</template>
        <template v-else>{{ value() ?? "-" }}</template>
    </template>
</template>
