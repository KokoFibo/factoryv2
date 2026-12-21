<script setup>
import { computed } from "vue";
import { Link, usePage } from "@inertiajs/vue3";

defineProps({
    collapsed: { type: Boolean, default: false },
});

const emit = defineEmits(["navigate"]);
const page = usePage();
const pendingLeaveCount = computed(() => Number(page.props.notifications?.leave_pending_hr || 0));
const leaveRequestEnabled = computed(() => Boolean(page.props.notifications?.leave_request_enabled));

const navigation = computed(() => {
    const items = [{ label: "Dashboard", routeName: "admin.dashboard", icon: "pi pi-home" }];

    if (page.props.auth?.can?.superAdmin) {
        items.splice(1, 0, {
            label: "Super Admin",
            routeName: "admin.super-admin-dashboard.index",
            icon: "pi pi-shield",
        });
    }

    if (page.props.auth?.can?.seniorAdmin) {
        items.splice(1, 0, {
            label: "Senior Admin",
            routeName: "admin.senior-admin-dashboard.index",
            icon: "pi pi-verified",
        });
    }

    if (page.props.auth?.can?.managePayroll) {
        items.push(
            {
                label: "Karyawan",
                routeName: "admin.employees.index",
                routePattern: "admin.employees.*",
                icon: "pi pi-users",
            },
            {
                label: "Pelamar",
                routeName: "admin.applicants.index",
                routePattern: "admin.applicants.*",
                icon: "pi pi-id-card",
            },
            { label: "Attendance", routeName: "admin.attendance.index", icon: "pi pi-clock" },
            {
                label: "Libur Nasional",
                routeName: "admin.holidays.index",
                routePattern: "admin.holidays.*",
                icon: "pi pi-calendar",
            },
            {
                label: "Cuti & Izin",
                routeName: "admin.leave-requests.index",
                icon: "pi pi-calendar-plus",
            },
            ...(leaveRequestEnabled.value ? [{
                label: `Approval Cuti${pendingLeaveCount.value ? ` (${pendingLeaveCount.value})` : ""}`,
                routeName: "admin.leave-requests.pending",
                icon: "pi pi-bell",
                hasNotification: pendingLeaveCount.value > 0,
            }] : []),
            {
                label: "Bonus & Potongan",
                routeName: "admin.payroll-adjustments.index",
                routePattern: "admin.payroll-adjustments.*",
                icon: "pi pi-percentage",
            },
        );
    }

    if (page.props.auth?.can?.accessPayroll) {
        items.push({ label: "Payroll", routeName: "admin.payroll.index", icon: "pi pi-wallet" });
    }

    if (page.props.auth?.can?.payrollReports) {
        items.push({ label: "Laporan", routeName: "admin.reports.index", icon: "pi pi-chart-bar" });
    }

    if (page.props.auth?.can?.managePayroll) {
        items.push({ label: "Pengaturan", routeName: "admin.settings.index", icon: "pi pi-cog" });
    }

    if (page.props.auth?.can?.manageUsers) {
        items.push({
            label: "Pengguna",
            routeName: "admin.users.index",
            icon: "pi pi-user-edit",
        });
    }

    items.push({ label: "Panduan", routeName: "admin.guide.index", icon: "pi pi-book" });

    if (page.props.auth?.can?.developer) {
        items.push({
            label: "Developer",
            routeName: "admin.developer-settings.index",
            icon: "pi pi-code",
        });
    }

    return items;
});

const isActive = (item) => (
    route().current(item.routePattern || item.routeName)
);
</script>

<template>
    <nav class="flex-1 space-y-1 overflow-y-auto px-3 py-4" aria-label="Navigasi admin">
        <p v-if="!collapsed" class="mb-3 px-3 text-[10px] font-bold uppercase tracking-[0.16em] text-slate-400 dark:text-slate-600">
            Workspace
        </p>
        <Link
            v-for="item in navigation"
            :key="item.routeName"
            :href="route(item.routeName)"
            prefetch
            :class="[
                'group relative flex h-11 items-center rounded-xl text-[13px] font-semibold transition lg:h-10',
                collapsed ? 'justify-center px-0' : 'gap-3 px-3',
                item.hasNotification
                    ? isActive(item)
                        ? 'bg-emerald-100 text-emerald-800 ring-1 ring-inset ring-emerald-300 dark:bg-emerald-500/15 dark:text-emerald-200 dark:ring-emerald-500/30'
                        : 'bg-emerald-50 text-emerald-700 ring-1 ring-inset ring-emerald-200 dark:bg-emerald-500/10 dark:text-emerald-300 dark:ring-emerald-500/20'
                    : isActive(item)
                        ? 'bg-brand-50 text-brand-700 ring-1 ring-inset ring-brand-100 dark:bg-brand-500/10 dark:text-brand-100 dark:ring-brand-500/20'
                        : 'text-slate-600 hover:bg-slate-100 hover:text-slate-950 dark:text-slate-400 dark:hover:bg-slate-800 dark:hover:text-white',
            ]"
            @click="emit('navigate')"
        >
            <span
                v-if="isActive(item)"
                class="absolute left-0 top-1/2 h-5 w-[3px] -translate-y-1/2 rounded-r-full"
                :class="item.hasNotification ? 'bg-emerald-600 dark:bg-emerald-300' : 'bg-brand-600 dark:bg-brand-300'"
            />
            <span class="relative">
                <i :class="item.icon" class="text-base" />
                <span
                    v-if="item.hasNotification"
                    class="absolute -right-2 -top-1 size-2 rounded-full bg-emerald-500 ring-2 ring-white dark:ring-slate-900"
                />
            </span>
            <span v-if="!collapsed" class="truncate">{{ item.label }}</span>
        </Link>
    </nav>
</template>
