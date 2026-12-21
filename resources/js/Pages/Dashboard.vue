<script setup>
import { Head } from "@inertiajs/vue3";
import AdminLayout from "@/Layouts/AdminLayout.vue";
import PageHeader from "@/Components/Admin/PageHeader.vue";
import DashboardOverviewPanels from "@/Components/Admin/DashboardOverviewPanels.vue";
import DashboardAbsenceRiskPanel from "@/Components/Admin/DashboardAbsenceRiskPanel.vue";

defineProps({
    stats: { type: Object, required: true },
    today: { type: String, required: true },
    dashboardMonth: { type: Object, required: true },
    educationStats: { type: Object, required: true },
    employeeHighlights: { type: Object, required: true },
});
</script>

<template>
    <Head title="Dashboard" />

    <AdminLayout>
        <div class="space-y-6">
            <PageHeader
                title="Dashboard"
                description="Pantau ringkasan karyawan, pendidikan, dan aktivitas bulanan dari satu tempat."
                eyebrow="Ringkasan operasional"
            >
                <template #actions>
                    <Tag severity="secondary" class="h-10 border border-slate-200 bg-white px-3.5 dark:border-slate-800 dark:bg-slate-900">
                        <i class="pi pi-calendar mr-2 text-xs" />
                        {{ today }}
                    </Tag>
                </template>
            </PageHeader>

            <DashboardOverviewPanels
                :stats="stats"
                :education-stats="educationStats"
                :employee-highlights="employeeHighlights"
            />

            <DashboardAbsenceRiskPanel
                v-if="$page.props.auth?.can?.absenceRisk"
                :today="today"
            />
        </div>
    </AdminLayout>
</template>
