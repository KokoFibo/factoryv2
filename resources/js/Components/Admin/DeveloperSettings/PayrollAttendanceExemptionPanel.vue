<script setup>
import { ref } from "vue";
import { router, useForm } from "@inertiajs/vue3";
import { useConfirm } from "primevue/useconfirm";
import EmployeeAutocomplete from "@/Components/Admin/EmployeeAutocomplete.vue";
import EmptyState from "@/Components/Admin/EmptyState.vue";
import FormField from "@/Components/Admin/FormField.vue";

defineProps({
    exemptions: { type: Array, required: true },
});

const confirm = useConfirm();
const dialogVisible = ref(false);
const editing = ref(null);
const selectedEmployee = ref(null);
const form = useForm({
    karyawan_id: null,
    starts_on: "",
    ends_on: "",
    is_active: true,
    reason: "",
    notes: "",
});

function openCreate() {
    editing.value = null;
    selectedEmployee.value = null;
    form.reset();
    form.clearErrors();
    form.starts_on = new Date().toISOString().slice(0, 10);
    form.ends_on = "";
    form.is_active = true;
    form.reason = "";
    form.notes = "";
    dialogVisible.value = true;
}

function openEdit(exemption) {
    editing.value = exemption;
    selectedEmployee.value = {
        value: exemption.employee.id,
        label: `${exemption.employee.nip} - ${exemption.employee.name}`,
        nip: exemption.employee.nip,
        nama: exemption.employee.name,
    };
    form.clearErrors();
    form.karyawan_id = exemption.employee.id;
    form.starts_on = exemption.starts_on;
    form.ends_on = exemption.ends_on ?? "";
    form.is_active = exemption.is_active;
    form.reason = exemption.reason;
    form.notes = exemption.notes ?? "";
    dialogVisible.value = true;
}

function save() {
    form.karyawan_id = selectedEmployee.value?.value ?? null;
    const options = {
        preserveScroll: true,
        onSuccess: () => {
            dialogVisible.value = false;
        },
    };

    if (editing.value) {
        form.put(route("admin.developer-settings.attendance-exemptions.update", editing.value.id), options);

        return;
    }

    form.post(route("admin.developer-settings.attendance-exemptions.store"), options);
}

function removeExemption(exemption) {
    confirm.require({
        message: `Hapus exemption ${exemption.employee.name} (${exemption.employee.nip})?`,
        header: "Hapus karyawan tanpa presensi?",
        icon: "pi pi-exclamation-triangle",
        rejectLabel: "Batal",
        acceptLabel: "Hapus",
        rejectClass: "p-button-secondary p-button-outlined",
        acceptClass: "p-button-danger",
        accept: () => router.delete(
            route("admin.developer-settings.attendance-exemptions.destroy", exemption.id),
            { preserveScroll: true },
        ),
    });
}

function periodLabel(exemption) {
    const end = exemption.ends_on
        ? new Intl.DateTimeFormat("id-ID").format(new Date(`${exemption.ends_on}T00:00:00`))
        : "seterusnya";
    const start = new Intl.DateTimeFormat("id-ID").format(new Date(`${exemption.starts_on}T00:00:00`));

    return `${start} → ${end}`;
}
</script>

<template>
    <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
        <template #title>
            <div class="flex flex-col gap-3 px-1 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 class="text-base font-bold text-slate-950 dark:text-white">Karyawan tanpa presensi</h2>
                    <p class="mt-1 max-w-4xl text-xs font-normal leading-5 text-slate-500 dark:text-slate-400">
                        Payroll bulanan dihitung penuh tanpa lembur atau shift malam. Punch dan status tidak hadir diabaikan selama exemption aktif.
                    </p>
                </div>
                <Button label="Tambah karyawan" icon="pi pi-plus" @click="openCreate" />
            </div>
        </template>
        <template #content>
            <Message severity="info" :closable="false" class="mb-4">
                Hanya karyawan aktif dengan penggajian bulanan. Bonus, THR, potongan, BPJS, dan PPh Non-OS tetap dihitung.
            </Message>

            <DataTable :value="exemptions" data-key="id" scrollable>
                <template #empty>
                    <EmptyState title="Belum ada exemption" description="Tambahkan NIP bulanan yang tidak pernah melakukan punch." icon="pi pi-user-minus" />
                </template>
                <Column header="Karyawan" style="min-width: 250px">
                    <template #body="{ data }">
                        <p class="font-semibold text-slate-900 dark:text-white">{{ data.employee.name }}</p>
                        <p class="mt-1 text-xs text-slate-400">NIP {{ data.employee.nip }}</p>
                    </template>
                </Column>
                <Column header="Periode" style="min-width: 230px">
                    <template #body="{ data }">{{ periodLabel(data) }}</template>
                </Column>
                <Column header="Alasan" style="min-width: 240px">
                    <template #body="{ data }">
                        <p>{{ data.reason }}</p>
                        <p v-if="data.notes" class="mt-1 text-xs text-slate-400">{{ data.notes }}</p>
                    </template>
                </Column>
                <Column header="Status" style="min-width: 110px">
                    <template #body="{ data }">
                        <Tag :severity="data.is_active ? 'success' : 'secondary'">{{ data.is_active ? "Aktif" : "Nonaktif" }}</Tag>
                    </template>
                </Column>
                <Column header="Aksi" style="width: 120px">
                    <template #body="{ data }">
                        <div class="flex justify-end gap-1">
                            <Button icon="pi pi-pencil" text rounded severity="secondary" aria-label="Edit exemption" @click="openEdit(data)" />
                            <Button icon="pi pi-trash" text rounded severity="danger" aria-label="Hapus exemption" @click="removeExemption(data)" />
                        </div>
                    </template>
                </Column>
            </DataTable>
        </template>
    </Card>

    <Dialog v-model:visible="dialogVisible" modal :header="editing ? 'Edit karyawan tanpa presensi' : 'Tambah karyawan tanpa presensi'" class="w-full max-w-2xl">
        <form class="space-y-4" @submit.prevent="save">
            <FormField label="Karyawan bulanan" :error="form.errors.karyawan_id" required>
                <EmployeeAutocomplete v-model="selectedEmployee" payroll-method="monthly" placeholder="Cari NIP atau nama karyawan bulanan" />
            </FormField>
            <div class="grid gap-4 sm:grid-cols-2">
                <FormField label="Berlaku mulai" :error="form.errors.starts_on" required>
                    <InputText v-model="form.starts_on" type="date" class="w-full" />
                </FormField>
                <FormField label="Berlaku sampai" :error="form.errors.ends_on" hint="Kosongkan untuk berlaku terus.">
                    <InputText v-model="form.ends_on" type="date" class="w-full" />
                </FormField>
            </div>
            <FormField label="Alasan" :error="form.errors.reason" required>
                <InputText v-model="form.reason" class="w-full" placeholder="Contoh: karyawan tetap tanpa presensi" />
            </FormField>
            <FormField label="Catatan" :error="form.errors.notes">
                <Textarea v-model="form.notes" rows="3" class="w-full" />
            </FormField>
            <label class="flex items-center gap-3 rounded-xl border border-slate-200 p-3 dark:border-slate-700">
                <Checkbox v-model="form.is_active" binary />
                <span>
                    <span class="block text-sm font-semibold text-slate-800 dark:text-slate-100">Aktifkan exemption</span>
                    <span class="block text-xs text-slate-500">Payroll draft akan dihitung ulang setelah disimpan.</span>
                </span>
            </label>
            <div class="flex justify-end gap-2">
                <Button type="button" label="Batal" severity="secondary" text @click="dialogVisible = false" />
                <Button type="submit" :label="editing ? 'Simpan perubahan' : 'Simpan exemption'" icon="pi pi-check" severity="primary" :loading="form.processing" />
            </div>
        </form>
    </Dialog>
</template>
