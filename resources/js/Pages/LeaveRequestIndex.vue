<script setup>
import { computed, ref, watch } from "vue";
import { Head, router, useForm } from "@inertiajs/vue3";
import { useConfirm } from "primevue/useconfirm";
import AdminLayout from "@/Layouts/AdminLayout.vue";
import PageHeader from "@/Components/Admin/PageHeader.vue";
import EmptyState from "@/Components/Admin/EmptyState.vue";
import FormField from "@/Components/Admin/FormField.vue";
import EmployeeAutocomplete from "@/Components/Admin/EmployeeAutocomplete.vue";

const props = defineProps({
    leaveRequests: { type: Object, required: true },
    filters: { type: Object, required: true },
    types: { type: Array, required: true },
    canManage: { type: Boolean, required: true },
    leavePolicy: { type: Object, required: true },
    leaveBalanceYears: { type: Array, required: true },
    canAdjustLeaveBalance: { type: Boolean, required: true },
});

const confirm = useConfirm();
const dialogVisible = ref(false);
const balanceDialogVisible = ref(false);
const editingRequest = ref(null);
const selectedEmployee = ref(null);
const selectedBalanceEmployee = ref(null);
const attachmentFile = ref(null);
const attachmentInputKey = ref(0);
const balancePreview = ref(null);
const balancePreviewLoading = ref(false);
const balancePreviewError = ref("");
const search = ref(props.filters.search);
const typeFilter = ref(props.filters.type);
const form = useForm({
    karyawan_id: null,
    type: "leave",
    starts_on: "",
    ends_on: "",
    reason: "",
    notes: "",
    use_annual_leave: true,
    attachment: null,
});
const balanceForm = useForm({
    karyawan_id: null,
    year: props.leaveBalanceYears[0] ?? new Date().getFullYear(),
    days: 0,
    reason: "",
});

const filterOptions = computed(() => [
    { value: "", label: "Semua jenis" },
    ...props.types,
]);
const payrollMethodFilter = computed(() => (
    props.leavePolicy.payroll_methods === "monthly_hourly" ? "" : "monthly"
));

function openCreate() {
    editingRequest.value = null;
    selectedEmployee.value = null;
    attachmentFile.value = null;
    form.reset();
    form.clearErrors();
    form.type = "leave";
    form.use_annual_leave = true;
    balancePreview.value = null;
    attachmentInputKey.value++;
    dialogVisible.value = true;
}

function openBalanceAdjustment() {
    selectedBalanceEmployee.value = null;
    balanceForm.reset();
    balanceForm.clearErrors();
    balanceForm.year = props.leaveBalanceYears[0] ?? new Date().getFullYear();
    balanceForm.days = 0;
    balanceForm.reason = "";
    balanceDialogVisible.value = true;
}

function saveBalanceAdjustment() {
    balanceForm.karyawan_id = selectedBalanceEmployee.value?.value ?? null;
    balanceForm.post(route("admin.leave-requests.leave-balance-adjustments.store"), {
        preserveScroll: true,
        onSuccess: () => {
            balanceDialogVisible.value = false;
        },
    });
}

function openEdit(row) {
    editingRequest.value = row;
    selectedEmployee.value = {
        value: row.employee.id,
        label: `${row.employee.nip} - ${row.employee.name}`,
    };
    attachmentFile.value = null;
    form.clearErrors();
    form.karyawan_id = row.employee.id;
    form.type = row.type;
    form.starts_on = row.starts_on;
    form.ends_on = row.ends_on;
    form.reason = row.reason;
    form.notes = row.notes ?? "";
    form.use_annual_leave = row.use_annual_leave;
    form.attachment = null;
    balancePreview.value = null;
    attachmentInputKey.value++;
    dialogVisible.value = true;
}

function updateEmployee(employee) {
    selectedEmployee.value = employee;
    form.karyawan_id = employee?.value ?? null;
}

function updateType(type) {
    form.type = type;
    form.use_annual_leave = type === "leave";
}

function chooseAttachment(event) {
    attachmentFile.value = event.target.files?.[0] ?? null;
    form.attachment = attachmentFile.value;
}

function save() {
    const options = {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            dialogVisible.value = false;
        },
    };

    if (editingRequest.value) {
        form.transform((data) => ({
            ...data,
            _method: "put",
        })).post(route("admin.leave-requests.update", editingRequest.value.id), options);

        return;
    }

    form.transform((data) => data).post(route("admin.leave-requests.store"), options);
}

function removeRequest(row) {
    confirm.require({
        message: `Hapus ${row.type_label.toLocaleLowerCase("id-ID")} ${row.employee.name} tanggal ${formatDate(row.starts_on)} - ${formatDate(row.ends_on)}? Attendance terkait juga akan dihapus.`,
        header: "Hapus pengajuan?",
        icon: "pi pi-exclamation-triangle",
        rejectLabel: "Batal",
        acceptLabel: "Hapus",
        rejectClass: "p-button-secondary p-button-outlined",
        acceptClass: "p-button-danger",
        accept: () => router.delete(
            route("admin.leave-requests.destroy", row.id),
            { preserveScroll: true },
        ),
    });
}

function applyFilters() {
    router.get(route("admin.leave-requests.index"), {
        search: search.value,
        type: typeFilter.value,
    }, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}

function goToPage(page) {
    router.get(route("admin.leave-requests.index"), {
        search: search.value,
        type: typeFilter.value,
        page,
    }, {
        preserveState: true,
        preserveScroll: true,
    });
}

function formatDate(value) {
    if (!value) {
        return "-";
    }

    const [year, month, day] = value.split("-");

    return `${day}/${month}/${year}`;
}

function typeSeverity(type) {
    return {
        leave: "secondary",
        sick: "warn",
        permission: "info",
    }[type] || "secondary";
}

function payrollStatusLabel(status) {
    return {
        paid: "Dibayar",
        partial: "Dibayar sebagian",
    }[status] || "Tidak dibayar";
}

function payrollStatusSeverity(status) {
    return {
        paid: "success",
        partial: "warn",
    }[status] || "danger";
}

watch(
    () => [form.karyawan_id, form.starts_on, form.ends_on, form.type, form.use_annual_leave],
    () => loadBalancePreview(),
);

async function loadBalancePreview() {
    balancePreviewError.value = "";

    if (!form.karyawan_id || !form.starts_on || !form.ends_on) {
        balancePreview.value = null;

        return;
    }

    balancePreviewLoading.value = true;

    try {
        const query = new URLSearchParams({
            karyawan_id: form.karyawan_id,
            starts_on: form.starts_on,
            ends_on: form.ends_on,
            type: form.type,
            use_annual_leave: form.use_annual_leave ? "1" : "0",
        });
        const response = await fetch(`${route("admin.leave-requests.balance-preview")}?${query}`, {
            headers: {
                Accept: "application/json",
                "X-Requested-With": "XMLHttpRequest",
            },
            credentials: "same-origin",
        });
        const payload = await response.json();

        if (!response.ok) {
            balancePreview.value = null;
            balancePreviewError.value = payload.errors
                ? Object.values(payload.errors).flat()[0]
                : payload.message || "Saldo cuti tidak dapat dihitung.";

            return;
        }

        balancePreview.value = payload;
    } catch {
        balancePreview.value = null;
        balancePreviewError.value = "Saldo cuti tidak dapat dihubungi.";
    } finally {
        balancePreviewLoading.value = false;
    }
}
</script>

<template>
    <Head title="Cuti, Sakit & Izin" />

    <AdminLayout>
        <div class="space-y-6">
            <PageHeader
                title="Cuti, Sakit & Izin"
                description="Input manual ketidakhadiran karyawan Non OS dan sinkronisasi ke attendance."
                eyebrow="Ketidakhadiran karyawan"
            >
                <template #actions>
                    <div class="flex flex-wrap gap-2">
                        <Button
                            v-if="canAdjustLeaveBalance"
                            label="Koreksi Saldo"
                            icon="pi pi-sliders-h"
                            severity="secondary"
                            outlined
                            @click="openBalanceAdjustment"
                        />
                        <Button v-if="canManage" label="Tambah pengajuan" icon="pi pi-plus" @click="openCreate" />
                    </div>
                </template>
            </PageHeader>

            <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                <template #content>
                    <form class="mb-5 grid gap-3 sm:grid-cols-[minmax(0,1fr)_220px_auto]" @submit.prevent="applyFilters">
                        <InputText v-model="search" placeholder="Cari nama atau NIP karyawan" class="w-full" />
                        <Select v-model="typeFilter" :options="filterOptions" option-label="label" option-value="value" class="w-full" />
                        <Button type="submit" label="Cari" icon="pi pi-search" />
                    </form>

                    <div class="space-y-3 sm:hidden">
                        <EmptyState
                            v-if="!leaveRequests.data.length"
                            title="Belum ada pengajuan"
                            description="Tambahkan cuti, sakit, atau izin untuk karyawan bulanan."
                            icon="pi pi-calendar-plus"
                        />

                        <template v-else>
                            <article
                                v-for="request in leaveRequests.data"
                                :key="request.id"
                                class="overflow-hidden rounded-2xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900"
                            >
                                <div class="p-4">
                                    <div class="flex items-start justify-between gap-3">
                                        <div class="min-w-0">
                                            <h3 class="break-words font-bold leading-6 text-slate-950 dark:text-white">
                                                {{ request.employee.name }}
                                            </h3>
                                            <p class="mt-1 text-xs leading-5 text-slate-500 dark:text-slate-400">
                                                {{ request.employee.nip }} · {{ request.employee.company || "Tanpa company" }}
                                            </p>
                                            <p class="mt-0.5 text-xs leading-5 text-slate-500 dark:text-slate-400">
                                                {{ request.employee.department || "-" }} · {{ request.employee.position || "-" }}
                                            </p>
                                        </div>
                                        <Tag :value="request.type_label" :severity="typeSeverity(request.type)" />
                                    </div>

                                    <div class="mt-4 rounded-xl bg-slate-50 p-3 dark:bg-slate-950/40">
                                        <div class="flex items-start gap-3">
                                            <span class="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-white text-slate-600 shadow-sm dark:bg-slate-900 dark:text-slate-300">
                                                <i class="pi pi-calendar" />
                                            </span>
                                            <div class="min-w-0">
                                                <p class="font-semibold leading-5 text-slate-900 dark:text-white">
                                                    {{ formatDate(request.starts_on) }}
                                                    <span v-if="request.starts_on !== request.ends_on">– {{ formatDate(request.ends_on) }}</span>
                                                </p>
                                                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">
                                                    {{ request.total_days }} hari kerja
                                                </p>
                                            </div>
                                        </div>
                                    </div>

                                    <div class="mt-3 flex flex-wrap gap-2">
                                        <Tag :severity="request.use_annual_leave ? 'success' : 'secondary'">
                                            {{ request.use_annual_leave ? `Potong cuti tahunan · ${request.annual_leave_days} hari` : "Tidak memotong cuti tahunan" }}
                                        </Tag>
                                        <Tag :severity="payrollStatusSeverity(request.payroll_status)">
                                            Payroll: {{ payrollStatusLabel(request.payroll_status) }}
                                        </Tag>
                                    </div>

                                    <div v-if="request.reason || request.notes" class="mt-4 space-y-2">
                                        <p v-if="request.reason" class="text-sm leading-6 text-slate-700 dark:text-slate-200">
                                            {{ request.reason }}
                                        </p>
                                        <p v-if="request.notes" class="text-xs leading-5 text-slate-500 dark:text-slate-400">
                                            {{ request.notes }}
                                        </p>
                                    </div>

                                    <a
                                        v-if="request.attachment_url"
                                        :href="request.attachment_url"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="mt-4 inline-flex min-h-11 items-center gap-2 rounded-xl border border-sky-200 px-3 text-sm font-semibold text-sky-700 dark:border-sky-500/30 dark:text-sky-300"
                                    >
                                        <i class="pi pi-paperclip" />
                                        {{ request.attachment_name || "Lihat lampiran" }}
                                    </a>
                                </div>

                                <div v-if="canManage" class="flex items-center gap-2 border-t border-slate-200 bg-slate-50/70 p-3 dark:border-slate-800 dark:bg-slate-950/40">
                                    <Button label="Edit pengajuan" icon="pi pi-pencil" severity="secondary" outlined class="h-11 flex-1" @click="openEdit(request)" />
                                    <Button icon="pi pi-trash" severity="danger" outlined class="!h-11 !w-11" :aria-label="`Hapus ${request.type_label} ${request.employee.name}`" @click="removeRequest(request)" />
                                </div>
                            </article>
                        </template>
                    </div>

                    <div class="hidden sm:block">
                        <DataTable :value="leaveRequests.data" scrollable>
                        <template #empty>
                            <EmptyState title="Belum ada pengajuan" description="Tambahkan Cuti, Sakit, atau Izin untuk karyawan bulanan." icon="pi pi-calendar-plus" />
                        </template>
                        <Column header="Karyawan" frozen style="min-width: 230px">
                            <template #body="{ data }">
                                <p class="font-semibold text-slate-900 dark:text-white">{{ data.employee.name }}</p>
                                <p class="mt-0.5 text-xs text-slate-500">{{ data.employee.nip }} · {{ data.employee.company || "Tanpa Company" }}</p>
                                <p class="text-[11px] text-slate-400">{{ data.employee.department || "-" }} · {{ data.employee.position || "-" }}</p>
                            </template>
                        </Column>
                        <Column header="Jenis" style="min-width: 110px">
                            <template #body="{ data }">
                                <Tag :value="data.type_label" :severity="typeSeverity(data.type)" />
                            </template>
                        </Column>
                        <Column header="Tanggal" style="min-width: 190px">
                            <template #body="{ data }">
                                {{ formatDate(data.starts_on) }}
                                <span v-if="data.starts_on !== data.ends_on"> - {{ formatDate(data.ends_on) }}</span>
                            </template>
                        </Column>
                        <Column field="total_days" header="Hari kerja" style="min-width: 100px" />
                        <Column header="Potong Cuti Tahunan" style="min-width: 180px">
                            <template #body="{ data }">
                                <Tag :severity="data.use_annual_leave ? 'success' : 'secondary'">
                                    {{ data.use_annual_leave ? `Ya · ${data.annual_leave_days} hari` : "Tidak" }}
                                </Tag>
                            </template>
                        </Column>
                        <Column header="Payroll" style="min-width: 110px">
                            <template #body="{ data }">
                                <Tag :severity="data.payroll_status === 'paid' ? 'success' : data.payroll_status === 'partial' ? 'warn' : 'danger'">
                                    {{ data.payroll_status === "paid" ? "Dibayar" : data.payroll_status === "partial" ? "Sebagian" : "Tidak dibayar" }}
                                </Tag>
                            </template>
                        </Column>
                        <Column header="Alasan" style="min-width: 240px">
                            <template #body="{ data }">
                                <p class="line-clamp-2">{{ data.reason }}</p>
                                <p v-if="data.notes" class="mt-1 line-clamp-1 text-xs text-slate-400">{{ data.notes }}</p>
                            </template>
                        </Column>
                        <Column header="Lampiran" style="min-width: 150px">
                            <template #body="{ data }">
                                <a
                                    v-if="data.attachment_url"
                                    :href="data.attachment_url"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="inline-flex items-center gap-1 text-xs font-semibold text-sky-600 hover:underline dark:text-sky-300"
                                >
                                    <i class="pi pi-paperclip" />
                                    {{ data.attachment_name || "Lihat lampiran" }}
                                </a>
                                <span v-else class="text-xs text-slate-400">-</span>
                            </template>
                        </Column>
                        <Column header="Diinput" style="min-width: 150px">
                            <template #body="{ data }">
                                <p class="text-xs font-medium text-slate-600 dark:text-slate-300">{{ data.created_by || "-" }}</p>
                            </template>
                        </Column>
                        <Column v-if="canManage" header="Aksi" style="width: 110px" align-frozen="right">
                            <template #body="{ data }">
                                <div class="flex justify-end gap-1">
                                    <Button icon="pi pi-pencil" text rounded severity="secondary" aria-label="Edit pengajuan" @click="openEdit(data)" />
                                    <Button icon="pi pi-trash" text rounded severity="danger" aria-label="Hapus pengajuan" @click="removeRequest(data)" />
                                </div>
                            </template>
                        </Column>
                        </DataTable>
                    </div>

                    <div v-if="leaveRequests.last_page > 1" class="mt-4 flex items-center justify-between gap-3">
                        <p class="text-xs text-slate-500">
                            Halaman {{ leaveRequests.current_page }} dari {{ leaveRequests.last_page }}
                        </p>
                        <div class="flex gap-2">
                            <Button label="Sebelumnya" size="small" severity="secondary" outlined :disabled="leaveRequests.current_page <= 1" @click="goToPage(leaveRequests.current_page - 1)" />
                            <Button label="Berikutnya" size="small" severity="secondary" outlined :disabled="leaveRequests.current_page >= leaveRequests.last_page" @click="goToPage(leaveRequests.current_page + 1)" />
                        </div>
                    </div>
                </template>
            </Card>
        </div>

        <Dialog
            v-model:visible="dialogVisible"
            modal
            :header="editingRequest ? 'Edit pengajuan' : 'Tambah pengajuan'"
            class="w-full max-w-2xl"
        >
            <form class="space-y-4" @submit.prevent="save">
                <FormField label="Karyawan bulanan" :error="form.errors.karyawan_id" required>
                    <EmployeeAutocomplete
                        :model-value="selectedEmployee"
                        :payroll-method="payrollMethodFilter"
                        :eligible-for-leave-on="form.starts_on"
                        placeholder="Cari karyawan aktif yang berhak"
                        @update:model-value="updateEmployee"
                    />
                    <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">
                        Hanya karyawan dengan masa kerja lebih dari 1 tahun pada tanggal mulai yang dapat dipilih.
                    </p>
                </FormField>
                <div class="grid gap-4 sm:grid-cols-3">
                    <FormField label="Jenis" :error="form.errors.type" required>
                        <Select
                            :model-value="form.type"
                            :options="types"
                            option-label="label"
                            option-value="value"
                            class="w-full"
                            @update:model-value="updateType"
                        />
                    </FormField>
                    <FormField label="Tanggal mulai" :error="form.errors.starts_on" required>
                        <InputText v-model="form.starts_on" type="date" class="w-full" />
                    </FormField>
                    <FormField label="Tanggal selesai" :error="form.errors.ends_on" required>
                        <InputText v-model="form.ends_on" type="date" class="w-full" />
                    </FormField>
                </div>
                <label class="flex items-start gap-3 rounded-xl border border-slate-200 p-3 dark:border-slate-700">
                    <Checkbox
                        v-model="form.use_annual_leave"
                        binary
                    />
                    <span>
                        <span class="block text-sm font-semibold text-slate-800 dark:text-slate-100">
                            Potong cuti tahunan
                        </span>
                        <span class="block text-xs text-slate-500">
                            Centang agar pengajuan dihitung dibayar menggunakan saldo cuti tahunan.
                            Jika tidak dicentang, seluruh hari kerja dihitung tidak dibayar.
                        </span>
                        <span v-if="form.errors.use_annual_leave" class="mt-1 block text-xs font-medium text-red-600">
                            {{ form.errors.use_annual_leave }}
                        </span>
                    </span>
                </label>
                <div v-if="balancePreviewError" class="rounded-xl border border-red-200 bg-red-50 p-3 text-xs text-red-700 dark:border-red-500/20 dark:bg-red-500/5 dark:text-red-300">
                    {{ balancePreviewError }}
                </div>
                <div v-else-if="balancePreviewLoading" class="rounded-xl border border-slate-200 p-3 text-xs text-slate-500 dark:border-slate-700">
                    Menghitung saldo cuti...
                </div>
                <div v-else-if="balancePreview" class="rounded-xl border border-sky-200 bg-sky-50/70 p-3 text-xs leading-6 text-sky-900 dark:border-sky-500/20 dark:bg-sky-500/5 dark:text-sky-100">
                    <p class="font-semibold">
                        Hari kerja {{ balancePreview.working_days }} ·
                        Dibayar {{ balancePreview.paid_days }} ·
                        Tidak dibayar {{ balancePreview.unpaid_days }}
                    </p>
                    <p v-for="balance in balancePreview.balances" :key="balance.year">
                        Saldo {{ balance.year }}: {{ balance.available_days }} hari,
                        dipakai request ini {{ balance.used_for_request }} hari.
                    </p>
                </div>
                <FormField label="Alasan" :error="form.errors.reason" required>
                    <Textarea v-model="form.reason" rows="3" class="w-full" placeholder="Alasan cuti, sakit, atau izin" />
                </FormField>
                <FormField label="Catatan tambahan" :error="form.errors.notes">
                    <Textarea v-model="form.notes" rows="2" class="w-full" placeholder="Opsional" />
                </FormField>
                <FormField label="Lampiran" :error="form.errors.attachment" hint="Opsional. JPG, PNG, atau PDF maksimal 5 MB.">
                    <input
                        :key="attachmentInputKey"
                        type="file"
                        accept=".jpg,.jpeg,.png,.pdf"
                        class="block w-full cursor-pointer rounded-xl border border-dashed border-slate-300 bg-white px-4 py-4 text-sm text-slate-600 file:mr-4 file:cursor-pointer file:rounded-lg file:border-0 file:bg-slate-900 file:px-4 file:py-2 file:text-sm file:font-semibold file:text-white hover:border-slate-400 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-300 dark:file:bg-slate-100 dark:file:text-slate-900"
                        @change="chooseAttachment"
                    />
                    <p v-if="editingRequest?.attachment_name" class="mt-2 text-xs text-slate-500">
                        Lampiran saat ini: {{ editingRequest.attachment_name }}. Pilih file baru untuk mengganti.
                    </p>
                </FormField>
                <p class="rounded-xl border border-sky-200 bg-sky-50/70 p-3 text-xs leading-5 text-sky-800 dark:border-sky-500/20 dark:bg-sky-500/5 dark:text-sky-200">
                    Hari Minggu dan libur nasional dilewati. Attendance yang sudah ada pada tanggal terpilih akan menolak proses simpan.
                </p>
                <div class="flex justify-end gap-2 pt-2">
                    <Button type="button" label="Batal" severity="secondary" text @click="dialogVisible = false" />
                    <Button type="submit" label="Simpan" icon="pi pi-check" :loading="form.processing" />
                </div>
            </form>
        </Dialog>

        <Dialog v-model:visible="balanceDialogVisible" modal header="Koreksi Saldo Cuti" class="w-full max-w-lg">
            <form class="space-y-4" @submit.prevent="saveBalanceAdjustment">
                <Message v-if="!leaveBalanceYears.length" severity="warn" :closable="false">
                    Belum ada kebijakan cuti tahunan. Tambahkan kebijakan terlebih dahulu di Developer Settings.
                </Message>
                <FormField label="Karyawan" :error="balanceForm.errors.karyawan_id" required>
                    <EmployeeAutocomplete
                        v-model="selectedBalanceEmployee"
                        payroll-method="monthly"
                        placeholder="Cari karyawan bulanan"
                    />
                </FormField>
                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField label="Tahun" :error="balanceForm.errors.year" required>
                        <Select v-model="balanceForm.year" :options="leaveBalanceYears" class="w-full" />
                    </FormField>
                    <FormField label="Perubahan hari" :error="balanceForm.errors.days" hint="Gunakan nilai negatif untuk mengurangi." required>
                        <InputNumber
                            v-model="balanceForm.days"
                            :min="-366"
                            :max="366"
                            :max-fraction-digits="1"
                            class="w-full"
                            input-class="w-full"
                        />
                    </FormField>
                </div>
                <FormField label="Alasan" :error="balanceForm.errors.reason" required>
                    <Textarea v-model="balanceForm.reason" rows="3" class="w-full" />
                </FormField>
                <div class="flex justify-end gap-2">
                    <Button type="button" label="Batal" severity="secondary" text @click="balanceDialogVisible = false" />
                    <Button
                        type="submit"
                        label="Simpan Koreksi"
                        icon="pi pi-check"
                        severity="success"
                        :loading="balanceForm.processing"
                        :disabled="!leaveBalanceYears.length"
                    />
                </div>
            </form>
        </Dialog>
    </AdminLayout>
</template>
