<script setup>
import { Head } from "@inertiajs/vue3";
import AdminLayout from "@/Layouts/AdminLayout.vue";
import PageHeader from "@/Components/Admin/PageHeader.vue";
import NationalHolidayPanel from "@/Components/Admin/NationalHolidayPanel.vue";

defineProps({
    holidays: { type: Array, required: true },
    canManage: { type: Boolean, required: true },
});
</script>

<template>
    <Head title="Libur Nasional" />

    <AdminLayout>
        <div class="space-y-6">
            <PageHeader
                title="Libur Nasional"
                description="Kelola kalender hari libur nasional Indonesia."
                eyebrow="Work calendar"
            />

            <NationalHolidayPanel :holidays="holidays" :can-manage="canManage" />
        </div>
    </AdminLayout>
</template>
