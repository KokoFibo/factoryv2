<script setup>
import { computed, ref } from "vue";
import { useForm } from "@inertiajs/vue3";
import EmptyState from "@/Components/Admin/EmptyState.vue";
import FormField from "@/Components/Admin/FormField.vue";

const props = defineProps({
    employees: { type: Array, required: true },
});

const dialogVisible = ref(false);
const selectedEmployee = ref(null);
const form = useForm({
    reason: "",
});
const recoverableCount = computed(() => props.employees.filter(
    (employee) => employee.can_recover,
).length);

function statusSeverity(status) {
    return {
        PKWT: "info",
        PKWTT: "success",
        Dirumahkan: "warn",
    }[status] || "secondary";
}

function formatDate(value) {
    if (!value) {
        return "-";
    }

    const [year, month, day] = value.split("-");

    return `${day}/${month}/${year}`;
}

function openRecovery(employee) {
    selectedEmployee.value = employee;
    form.clearErrors();
    form.reason = "";
    dialogVisible.value = true;
}

function closeRecovery() {
    dialogVisible.value = false;
    selectedEmployee.value = null;
    form.reset();
    form.clearErrors();
}

function submitRecovery() {
    if (!selectedEmployee.value) {
        return;
    }

    form.post(
        route("admin.developer-settings.blacklist-recovery.store", {
            karyawan: selectedEmployee.value.uuid,
        }),
        {
            preserveScroll: true,
            onSuccess: () => closeRecovery(),
        },
    );
}
</script>

<template>
    <div>
    <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
        <template #title>
            <div class="flex flex-col gap-3 px-1 sm:flex-row sm:items-start sm:justify-between">
                <div>
                    <h2 class="text-base font-bold text-slate-950 dark:text-white">Pemulihan Karyawan Blacklist</h2>
                    <p class="mt-1 max-w-3xl text-xs leading-5 text-slate-500 dark:text-slate-400">
                        Buat ulang akun Presensi dengan email sebelum Blacklist. Password acak tidak dikirim;
                        karyawan harus menggunakan fitur Lupa Password untuk membuat password baru.
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Tag severity="danger">{{ employees.length }} blacklist</Tag>
                    <Tag severity="success">{{ recoverableCount }} dapat dipulihkan</Tag>
                </div>
            </div>
        </template>
        <template #content>
            <Message severity="warn" :closable="false" class="mb-4">
                Tindakan ini membuat akun Presensi baru. Password lama, session, passkey, dan konfigurasi 2FA lama tidak dipulihkan.
            </Message>

            <DataTable
                :value="employees"
                paginator
                :rows="10"
                :rows-per-page-options="[10, 25, 50]"
                scrollable
            >
                <template #empty>
                    <EmptyState
                        title="Tidak ada karyawan Blacklist"
                        description="Karyawan yang di-blacklist akan muncul di sini."
                        icon="pi pi-shield"
                    />
                </template>
                <Column header="Karyawan" style="min-width: 210px">
                    <template #body="{ data }">
                        <p class="font-semibold text-slate-900 dark:text-white">{{ data.name }}</p>
                        <p class="mt-0.5 text-xs text-slate-500">NIP {{ data.nip }}</p>
                    </template>
                </Column>
                <Column header="Penempatan" style="min-width: 180px">
                    <template #body="{ data }">
                        <p class="font-semibold text-slate-700 dark:text-slate-200">{{ data.company_name }}</p>
                        <p class="mt-0.5 text-xs text-slate-500">{{ data.department_name || "-" }}</p>
                    </template>
                </Column>
                <Column header="Status sebelum" style="min-width: 125px">
                    <template #body="{ data }">
                        <Tag
                            v-if="data.previous_status"
                            :value="data.previous_status"
                            :severity="statusSeverity(data.previous_status)"
                        />
                        <span v-else class="text-xs text-slate-400">Tidak tersedia</span>
                    </template>
                </Column>
                <Column header="Email sebelum Blacklist" style="min-width: 230px">
                    <template #body="{ data }">
                        <span class="break-all text-xs font-semibold text-slate-700 dark:text-slate-200">
                            {{ data.previous_email || "-" }}
                        </span>
                    </template>
                </Column>
                <Column header="Tanggal Blacklist" style="min-width: 130px">
                    <template #body="{ data }">{{ formatDate(data.blacklisted_at) }}</template>
                </Column>
                <Column header="Aksi" frozen align-frozen="right" style="min-width: 250px">
                    <template #body="{ data }">
                        <div class="flex flex-col items-end gap-1">
                            <Button
                                label="Buat Ulang Akun"
                                icon="pi pi-refresh"
                                size="small"
                                severity="danger"
                                outlined
                                :disabled="!data.can_recover"
                                :title="data.unavailable_reason || 'Buat ulang akun Presensi'"
                                @click="openRecovery(data)"
                            />
                            <p
                                v-if="!data.can_recover"
                                class="max-w-56 text-right text-[11px] leading-4 text-amber-600 dark:text-amber-400"
                            >
                                {{ data.unavailable_reason }}
                            </p>
                        </div>
                    </template>
                </Column>
            </DataTable>
        </template>
    </Card>

    <Dialog
        v-model:visible="dialogVisible"
        header="Buat Ulang Akun Presensi"
        modal
        :style="{ width: 'min(94vw, 600px)' }"
        @hide="closeRecovery"
    >
        <form v-if="selectedEmployee" class="space-y-4 pt-2" @submit.prevent="submitRecovery">
            <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200">
                <p class="font-bold">{{ selectedEmployee.name }} · NIP {{ selectedEmployee.nip }}</p>
                <p class="mt-1">
                    Status akan kembali ke <strong>{{ selectedEmployee.previous_status }}</strong>
                    menggunakan email <strong>{{ selectedEmployee.previous_email }}</strong>.
                </p>
                <p class="mt-2 text-xs leading-5">
                    Akun dibuat dengan password acak yang tidak ditampilkan atau dikirim. Minta karyawan membuka fitur
                    <strong>Lupa Password</strong> untuk membuat password baru.
                </p>
            </div>

            <FormField label="Alasan pemulihan" :error="form.errors.reason" required>
                <Textarea
                    v-model="form.reason"
                    rows="4"
                    auto-resize
                    placeholder="Jelaskan alasan Blacklist dianggap keliru..."
                    fluid
                />
            </FormField>

            <Message v-if="form.errors.recovery" severity="error" size="small" :closable="false">
                {{ form.errors.recovery }}
            </Message>

            <div class="flex justify-end gap-2">
                <Button
                    type="button"
                    label="Batal"
                    severity="secondary"
                    text
                    :disabled="form.processing"
                    @click="closeRecovery"
                />
                <Button
                    type="submit"
                    label="Buat Ulang Akun"
                    icon="pi pi-refresh"
                    severity="danger"
                    :loading="form.processing"
                />
            </div>
        </form>
    </Dialog>
    </div>
</template>
