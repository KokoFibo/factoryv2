<script setup>
import { Head, router } from "@inertiajs/vue3";
import AdminLayout from "@/Layouts/AdminLayout.vue";
import PageHeader from "@/Components/Admin/PageHeader.vue";

defineProps({
    operations: { type: Array, default: () => [] },
});

function rollback(operation) {
    if (!window.confirm("Batalkan migrasi dan kembalikan karyawan ke tenant sumber?")) {
        return;
    }

    router.post(route("admin.employee-migrations.rollback", { operation: operation.operation_id }));
}
</script>

<template>
    <Head title="Riwayat Migrasi Karyawan" />
    <AdminLayout>
        <div class="space-y-6">
            <PageHeader title="Riwayat Migrasi Karyawan" eyebrow="Developer" />
            <Card>
                <template #content>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead>
                                <tr class="border-b">
                                    <th class="p-3">Tenant</th>
                                    <th class="p-3">NIP Lama</th>
                                    <th class="p-3">NIP Baru</th>
                                    <th class="p-3">Status</th>
                                    <th class="p-3">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="item in operations" :key="item.operation_id" class="border-b">
                                    <td class="p-3">{{ item.source_tenant_code }} → {{ item.target_tenant_code }}</td>
                                    <td class="p-3">{{ item.source_nip }}</td>
                                    <td class="p-3">{{ item.target_nip || "-" }}</td>
                                    <td class="p-3">
                                        <Tag :value="item.status" />
                                        <p v-if="item.error_message" class="mt-1 max-w-md text-xs text-red-600">
                                            {{ item.error_message }}
                                        </p>
                                    </td>
                                    <td class="p-3">
                                        <Button
                                            v-if="item.can_rollback"
                                            label="Batalkan Migrasi"
                                            severity="danger"
                                            outlined
                                            @click="rollback(item)"
                                        />
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </template>
            </Card>
        </div>
    </AdminLayout>
</template>
