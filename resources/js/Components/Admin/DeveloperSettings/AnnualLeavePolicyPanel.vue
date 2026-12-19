<script setup>
import { computed, ref } from "vue";
import { router, useForm } from "@inertiajs/vue3";
import { useConfirm } from "primevue/useconfirm";
import EmptyState from "@/Components/Admin/EmptyState.vue";
import FormField from "@/Components/Admin/FormField.vue";

const props = defineProps({
    policies: { type: Array, required: true },
});

const confirm = useConfirm();
const policyDialogVisible = ref(false);
const editingPolicy = ref(null);
const nextYear = computed(() => Math.max(new Date().getFullYear(), ...props.policies.map((policy) => policy.year + 1)));

const policyForm = useForm({
    year: nextYear.value,
    entitlement_days: 12,
    carry_over_max_days: 0,
    notes: "",
});

function openCreate() {
    editingPolicy.value = null;
    policyForm.reset();
    policyForm.clearErrors();
    policyForm.year = nextYear.value;
    policyForm.entitlement_days = 12;
    policyForm.carry_over_max_days = 0;
    policyForm.notes = "";
    policyDialogVisible.value = true;
}

function openEdit(policy) {
    editingPolicy.value = policy;
    policyForm.clearErrors();
    policyForm.year = policy.year;
    policyForm.entitlement_days = policy.entitlement_days;
    policyForm.carry_over_max_days = policy.carry_over_max_days;
    policyForm.notes = policy.notes ?? "";
    policyDialogVisible.value = true;
}

function savePolicy() {
    const options = {
        preserveScroll: true,
        onSuccess: () => {
            policyDialogVisible.value = false;
        },
    };

    if (editingPolicy.value) {
        policyForm.put(route("admin.developer-settings.annual-leave-policies.update", editingPolicy.value.id), options);

        return;
    }

    policyForm.post(route("admin.developer-settings.annual-leave-policies.store"), options);
}

function removePolicy(policy) {
    confirm.require({
        message: `Hapus kebijakan cuti tahun ${policy.year}?`,
        header: "Hapus kebijakan cuti?",
        icon: "pi pi-exclamation-triangle",
        rejectLabel: "Batal",
        acceptLabel: "Hapus",
        rejectClass: "p-button-secondary p-button-outlined",
        acceptClass: "p-button-danger",
        accept: () => router.delete(
            route("admin.developer-settings.annual-leave-policies.destroy", policy.id),
            { preserveScroll: true },
        ),
    });
}

</script>

<template>
    <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
        <template #title>
            <div class="flex flex-col gap-3 px-1 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 class="text-base font-bold text-slate-950 dark:text-white">Kebijakan cuti tahunan</h2>
                    <p class="mt-1 max-w-4xl text-xs leading-5 text-slate-500 dark:text-slate-400">
                        Jatah cuti dapat berbeda tiap tahun. Cuti otomatis memakai saldo; Sakit dan Izin dapat memakai saldo melalui checkbox.
                    </p>
                </div>
                <Button label="Tambah tahun" icon="pi pi-plus" @click="openCreate" />
            </div>
        </template>
        <template #content>
            <Message v-if="$page.props.errors?.policy" severity="error" :closable="false" class="mb-4">
                {{ $page.props.errors.policy }}
            </Message>

            <DataTable :value="policies" scrollable>
                <template #empty>
                    <EmptyState title="Belum ada kebijakan tahunan" description="Tambahkan jatah cuti untuk tahun berjalan." icon="pi pi-calendar" />
                </template>
                <Column field="year" header="Tahun" sortable style="min-width: 100px" />
                <Column header="Jatah" style="min-width: 100px">
                    <template #body="{ data }">{{ data.entitlement_days }} hari</template>
                </Column>
                <Column header="Carry Over" style="min-width: 130px">
                    <template #body="{ data }">{{ data.carry_over_max_days }} hari</template>
                </Column>
                <Column header="Saldo Terbentuk" style="min-width: 140px">
                    <template #body="{ data }">{{ data.balances_count.toLocaleString("id-ID") }} karyawan</template>
                </Column>
                <Column field="notes" header="Catatan" style="min-width: 220px" />
                <Column header="Aksi" style="width: 120px">
                    <template #body="{ data }">
                        <div class="flex justify-end gap-1">
                            <Button icon="pi pi-pencil" text rounded severity="secondary" aria-label="Edit kebijakan" @click="openEdit(data)" />
                            <Button icon="pi pi-trash" text rounded severity="danger" aria-label="Hapus kebijakan" @click="removePolicy(data)" />
                        </div>
                    </template>
                </Column>
            </DataTable>

        </template>
    </Card>

    <Dialog v-model:visible="policyDialogVisible" modal :header="editingPolicy ? 'Edit kebijakan cuti' : 'Tambah kebijakan cuti'" class="w-full max-w-lg">
        <form class="space-y-4" @submit.prevent="savePolicy">
            <FormField label="Tahun" :error="policyForm.errors.year" required>
                <InputNumber v-model="policyForm.year" :min="2000" :max="2100" class="w-full" input-class="w-full" />
            </FormField>
            <FormField label="Jatah cuti tahunan (hari)" :error="policyForm.errors.entitlement_days" required>
                <InputNumber v-model="policyForm.entitlement_days" :min="0" :max="366" :max-fraction-digits="1" class="w-full" input-class="w-full" />
            </FormField>
            <FormField label="Maksimal carry over (hari)" :error="policyForm.errors.carry_over_max_days" required>
                <InputNumber v-model="policyForm.carry_over_max_days" :min="0" :max="366" :max-fraction-digits="1" class="w-full" input-class="w-full" />
            </FormField>
            <FormField label="Catatan" :error="policyForm.errors.notes">
                <Textarea v-model="policyForm.notes" rows="3" class="w-full" />
            </FormField>
            <div class="flex justify-end gap-2">
                <Button type="button" label="Batal" severity="secondary" text @click="policyDialogVisible = false" />
                <Button type="submit" label="Simpan" icon="pi pi-check" severity="primary" :loading="policyForm.processing" />
            </div>
        </form>
    </Dialog>

</template>
