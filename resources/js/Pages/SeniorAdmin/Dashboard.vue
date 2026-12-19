<script setup>
import { Head } from "@inertiajs/vue3";
import AdminLayout from "@/Layouts/AdminLayout.vue";
import DashboardOverviewPanels from "@/Components/Admin/DashboardOverviewPanels.vue";
import DashboardRiskPanels from "@/Components/Admin/DashboardRiskPanels.vue";
import PageHeader from "@/Components/Admin/PageHeader.vue";
import PayrollAuditPanel from "@/Components/Admin/SuperAdmin/PayrollAuditPanel.vue";

defineProps({
    roleName: { type: String, required: true },
    today: { type: String, required: true },
    stats: { type: Object, required: true },
    dashboardMonth: { type: Object, required: true },
    educationStats: { type: Object, required: true },
    employeeHighlights: { type: Object, required: true },
    auditLogs: { type: Object, required: true },
    auditFilters: { type: Object, required: true },
    auditEventOptions: { type: Array, required: true },
    auditCategoryOptions: { type: Array, required: true },
});
</script>

<template>
    <Head title="Senior Admin Dashboard" />

    <AdminLayout>
        <div class="space-y-6">
            <PageHeader
                title="Senior Admin Dashboard"
                description="Pantau jejak perubahan gaji, payroll, bonus, potongan, dan data karyawan."
                eyebrow="Senior control center"
            >
                <template #actions>
                    <Tag severity="info" class="h-10 px-3.5">{{ roleName }}</Tag>
                    <Tag severity="secondary" class="h-10 border border-slate-200 bg-white px-3.5 dark:border-slate-800 dark:bg-slate-900">
                        {{ today }}
                    </Tag>
                </template>
            </PageHeader>

            <DashboardOverviewPanels
                :stats="stats"
                :education-stats="educationStats"
                :employee-highlights="employeeHighlights"
            />

            <DashboardRiskPanels
                :dashboard-month="dashboardMonth"
                :today="today"
            />

            <PayrollAuditPanel
                :logs="auditLogs"
                :filters="auditFilters"
                :event-options="auditEventOptions"
                :category-options="auditCategoryOptions"
                page-route="admin.senior-admin-dashboard.index"
            />
        </div>
    </AdminLayout>
</template>
