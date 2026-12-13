<script setup>
import { ref } from "vue";
import { Head, router, useForm } from "@inertiajs/vue3";
import AdminLayout from "@/Layouts/AdminLayout.vue";
import PageHeader from "@/Components/Admin/PageHeader.vue";
import EmptyState from "@/Components/Admin/EmptyState.vue";
import FormField from "@/Components/Admin/FormField.vue";

defineProps({
    requests: { type: Object, required: true },
});

const rejecting = ref(null);
const approving = ref(null);
const confirming = ref(false);
const rejectForm = useForm({ note: "" });

function openConfirm(request) {
    approving.value = request;
}

function confirmRequest() {
    const request = approving.value;
    confirming.value = true;
    router.post(route("admin.leave-requests.confirm", request.id), {}, {
        preserveScroll: true,
        onSuccess: () => {
            approving.value = null;
        },
        onFinish: () => {
            confirming.value = false;
        },
    });
}

function openReject(request) {
    rejecting.value = request;
    rejectForm.reset();
    rejectForm.clearErrors();
}

function submitReject() {
    rejectForm.post(route("admin.leave-requests.reject-pending", rejecting.value.id), {
        preserveScroll: true,
        onSuccess: () => {
            rejecting.value = null;
        },
    });
}

function formatDate(value) {
    return new Intl.DateTimeFormat("id-ID").format(new Date(`${value}T00:00:00`));
}

function goToPage(page) {
    router.get(route("admin.leave-requests.pending"), { page }, {
        preserveState: true,
        preserveScroll: true,
    });
}
</script>

<template>
    <Head title="Approval Cuti" />
    <AdminLayout>
        <div class="space-y-6">
            <PageHeader
                title="Approval Cuti & Izin"
                description="Request yang sudah disetujui Manager dan menunggu konfirmasi HR."
                eyebrow="Pending HR"
            />

            <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                <template #content>
                    <DataTable :value="requests.data" scrollable>
                        <template #empty>
                            <EmptyState title="Tidak ada request pending" description="Request baru akan muncul setelah disetujui Manager." icon="pi pi-check-circle" />
                        </template>
                        <Column header="Karyawan" frozen style="min-width: 230px">
                            <template #body="{ data }">
                                <p class="font-semibold text-slate-900 dark:text-white">{{ data.employee.name }}</p>
                                <p class="mt-0.5 text-xs text-slate-500">NIP {{ data.employee.nip }} · {{ data.employee.company || "-" }}</p>
                                <p class="text-[11px] text-slate-400">{{ data.employee.department || "-" }} · {{ data.employee.position || "-" }}</p>
                            </template>
                        </Column>
                        <Column header="Jenis" style="min-width: 100px">
                            <template #body="{ data }"><Tag :value="data.type_label" severity="info" /></template>
                        </Column>
                        <Column header="Tanggal" style="min-width: 190px">
                            <template #body="{ data }">
                                {{ formatDate(data.starts_on) }}
                                <span v-if="data.starts_on !== data.ends_on"> - {{ formatDate(data.ends_on) }}</span>
                                <p class="text-xs text-slate-400">{{ data.total_days }} hari kerja</p>
                            </template>
                        </Column>
                        <Column field="reason" header="Alasan" style="min-width: 240px" />
                        <Column header="Lampiran" style="min-width: 140px">
                            <template #body="{ data }">
                                <a v-if="data.attachment_url" :href="data.attachment_url" target="_blank" rel="noopener noreferrer" class="text-sky-600 hover:underline">
                                    {{ data.attachment_name || "Lihat" }}
                                </a>
                                <span v-else class="text-xs text-slate-400">-</span>
                            </template>
                        </Column>
                        <Column header="Aksi" frozen align-frozen="right" style="width: 190px">
                            <template #body="{ data }">
                                <div class="flex justify-end gap-2">
                                    <Button label="Confirm" icon="pi pi-check" size="small" @click="openConfirm(data)" />
                                    <Button label="Reject" icon="pi pi-times" size="small" severity="danger" outlined @click="openReject(data)" />
                                </div>
                            </template>
                        </Column>
                    </DataTable>
                    <div v-if="requests.last_page > 1" class="mt-4 flex items-center justify-between gap-3">
                        <p class="text-xs text-slate-500">Halaman {{ requests.current_page }} dari {{ requests.last_page }}</p>
                        <div class="flex gap-2">
                            <Button label="Sebelumnya" size="small" severity="secondary" outlined :disabled="requests.current_page <= 1" @click="goToPage(requests.current_page - 1)" />
                            <Button label="Berikutnya" size="small" severity="secondary" outlined :disabled="requests.current_page >= requests.last_page" @click="goToPage(requests.current_page + 1)" />
                        </div>
                    </div>
                </template>
            </Card>
        </div>

        <Dialog :visible="Boolean(approving)" modal header="Konfirmasi pengajuan" class="w-full max-w-lg" @update:visible="(value) => !value && (approving = null)">
            <div v-if="approving" class="space-y-4 pt-2">
                <p class="text-sm leading-6 text-slate-600 dark:text-slate-300">
                    Konfirmasi {{ approving.type_label }} untuk
                    <strong class="text-slate-900 dark:text-white">{{ approving.employee.name }}</strong>
                    tanggal {{ formatDate(approving.starts_on) }} sampai {{ formatDate(approving.ends_on) }}?
                </p>
                <p class="rounded-xl bg-emerald-50 p-3 text-xs leading-5 text-emerald-800 dark:bg-emerald-500/10 dark:text-emerald-200">
                    Setelah dikonfirmasi, attendance, saldo cuti, dan draft payroll akan disinkronkan.
                </p>
                <div class="flex justify-end gap-2">
                    <Button type="button" label="Batal" severity="secondary" text @click="approving = null" />
                    <Button label="Confirm" icon="pi pi-check" severity="success" :loading="confirming" @click="confirmRequest" />
                </div>
            </div>
        </Dialog>

        <Dialog :visible="Boolean(rejecting)" modal header="Tolak pengajuan" class="w-full max-w-lg" @update:visible="(value) => !value && (rejecting = null)">
            <form class="space-y-4" @submit.prevent="submitReject">
                <FormField label="Alasan penolakan" :error="rejectForm.errors.note" required>
                    <Textarea v-model="rejectForm.note" rows="4" class="w-full" />
                </FormField>
                <div class="flex justify-end gap-2">
                    <Button type="button" label="Batal" severity="secondary" text @click="rejecting = null" />
                    <Button type="submit" label="Tolak request" icon="pi pi-times" severity="danger" :loading="rejectForm.processing" />
                </div>
            </form>
        </Dialog>
    </AdminLayout>
</template>
