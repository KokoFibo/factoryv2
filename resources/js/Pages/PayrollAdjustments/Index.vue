<script setup>
import { computed, reactive, ref, watch } from "vue";
import { Head, router, useForm, usePage } from "@inertiajs/vue3";
import { useConfirm } from "primevue/useconfirm";
import Tooltip from "primevue/tooltip";
import AdminLayout from "@/Layouts/AdminLayout.vue";
import PageHeader from "@/Components/Admin/PageHeader.vue";
import StatCard from "@/Components/Admin/StatCard.vue";
import FormField from "@/Components/Admin/FormField.vue";
import EmptyState from "@/Components/Admin/EmptyState.vue";
import EmployeeAutocomplete from "@/Components/Admin/EmployeeAutocomplete.vue";
import SearchFilterToolbar from "@/Components/Admin/SearchFilterToolbar.vue";

const vTooltip = Tooltip;

const props = defineProps({
    adjustments: { type: Object, required: true },
    filters: { type: Object, required: true },
    stats: { type: Object, required: true },
    options: { type: Object, required: true },
    variables: { type: Array, required: true },
});

const confirm = useConfirm();
const page = usePage();
const dialogVisible = ref(false);
const variableDialogVisible = ref(false);
const editing = ref(null);
const editingVariable = ref(null);
const selectedEmployee = ref(null);
const filtersExpanded = ref(false);
const searchTimer = ref(null);
const filterState = reactive({ ...props.filters });
const currency = new Intl.NumberFormat("id-ID", {
    style: "currency",
    currency: "IDR",
    maximumFractionDigits: 0,
});

const statusOptions = [
    { value: "", label: "Semua status" },
    { value: "active", label: "Aktif" },
    { value: "inactive", label: "Nonaktif" },
];

const canMutate = computed(() => (
    Number(page.props.auth?.user?.role) >= 7
    || !page.props.auth?.can?.mutationLocked
));
const activeFilterCount = computed(() => [
    filterState.type,
    filterState.schedule_type,
    filterState.status,
].filter(Boolean).length);

function today() {
    return new Intl.DateTimeFormat("en-CA", {
        year: "numeric",
        month: "2-digit",
        day: "2-digit",
    }).format(new Date());
}

function blankItem() {
    return {
        payroll_variable_id: null,
        type: "deduction",
        amount: null,
        schedule_type: "recurring",
        start_date: today(),
        end_date: "",
        is_active: true,
        notes: "",
    };
}

const form = useForm({
    karyawan_id: null,
    items: [blankItem()],
});

const variableForm = useForm({
    type: "deduction",
    name: "",
});

const dialogTitle = computed(() => editing.value ? "Edit bonus/potongan" : "Tambah bonus/potongan");

function firstVariableFor(type) {
    return props.variables.find((variable) => variable.type === type)?.value ?? null;
}

function variablesFor(item) {
    return props.variables.filter((variable) => variable.type === item.type);
}

function syncVariable(item) {
    if (!variablesFor(item).some((variable) => variable.value === item.payroll_variable_id)) {
        item.payroll_variable_id = firstVariableFor(item.type);
    }

    const selectedVariable = props.variables.find((variable) => variable.value === item.payroll_variable_id);

    if (selectedVariable?.name?.toLowerCase() === "thr") {
        item.schedule_type = "annual";
    }
}

function itemError(index, field) {
    return form.errors[`items.${index}.${field}`]
        || (editing.value ? form.errors[field] : "");
}

watch(
    () => form.items.map((item) => item.schedule_type),
    (schedules) => {
        schedules.forEach((schedule, index) => {
            if (schedule === "one_time" && form.items[index] && !form.items[index].end_date) {
                form.items[index].end_date = form.items[index].start_date;
            }
        });
    },
);

watch(
    () => form.items.map((item) => item.start_date),
    (dates) => {
        dates.forEach((date, index) => {
            if (form.items[index]?.schedule_type === "one_time") {
                form.items[index].end_date = date;
            }
        });
    },
);

function addAdjustmentRow() {
    const item = blankItem();
    item.payroll_variable_id = firstVariableFor(item.type);
    form.items.push(item);
}

function removeAdjustmentRow(index) {
    if (form.items.length > 1) {
        form.items.splice(index, 1);
    }
}

function applyFilters() {
    router.get(route("admin.payroll-adjustments.index"), filterState, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}

function onSearch() {
    window.clearTimeout(searchTimer.value);
    searchTimer.value = window.setTimeout(applyFilters, 300);
}

function resetFilters() {
    window.clearTimeout(searchTimer.value);
    Object.assign(filterState, {
        search: "",
        type: "",
        schedule_type: "",
        status: "",
    });
    applyFilters();
}

function openCreate() {
    editing.value = null;
    selectedEmployee.value = null;
    form.reset();
    form.clearErrors();
    form.items = [blankItem()];
    syncVariable(form.items[0]);
    dialogVisible.value = true;
}

function openEdit(adjustment) {
    editing.value = adjustment;
    selectedEmployee.value = {
        value: adjustment.employee.id,
        label: `${adjustment.employee.nip} - ${adjustment.employee.name}`,
        nip: adjustment.employee.nip,
        nama: adjustment.employee.name,
    };
    form.clearErrors();
    form.karyawan_id = adjustment.employee.id;
    form.items = [{
        payroll_variable_id: adjustment.payroll_variable_id,
        type: adjustment.type,
        amount: adjustment.amount,
        schedule_type: adjustment.schedule_type,
        start_date: adjustment.start_date,
        end_date: adjustment.end_date || "",
        is_active: adjustment.is_active,
        notes: adjustment.notes || "",
    }];
    dialogVisible.value = true;
}

function openVariableManager() {
    editingVariable.value = null;
    variableForm.reset();
    variableForm.clearErrors();
    variableForm.type = "deduction";
    variableForm.name = "";
    variableDialogVisible.value = true;
}

function editVariable(variable) {
    editingVariable.value = variable;
    variableForm.clearErrors();
    variableForm.type = variable.type;
    variableForm.name = variable.name;
}

function resetVariableForm() {
    editingVariable.value = null;
    variableForm.clearErrors();
    variableForm.type = "deduction";
    variableForm.name = "";
}

function saveVariable() {
    const options = {
        preserveScroll: true,
        onSuccess: () => resetVariableForm(),
    };

    if (editingVariable.value) {
        variableForm.put(route("admin.payroll-variables.update", editingVariable.value.value), options);
    } else {
        variableForm.post(route("admin.payroll-variables.store"), options);
    }
}

function removeVariable(variable) {
    confirm.require({
        message: `Hapus nama ${variable.type_label.toLowerCase()} "${variable.name}"?`,
        header: "Hapus nama variable?",
        icon: "pi pi-exclamation-triangle",
        rejectLabel: "Batal",
        acceptLabel: "Hapus",
        rejectClass: "p-button-secondary p-button-outlined",
        acceptClass: "p-button-danger",
        accept: () => router.delete(route("admin.payroll-variables.destroy", variable.value), {
            preserveScroll: true,
        }),
    });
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
        form.transform((data) => ({
            karyawan_id: data.karyawan_id,
            ...data.items[0],
        })).put(route("admin.payroll-adjustments.update", editing.value.id), options);
    } else {
        form.transform((data) => data)
            .post(route("admin.payroll-adjustments.store"), options);
    }
}

function toggle(adjustment) {
    router.patch(route("admin.payroll-adjustments.toggle", adjustment.id), {}, {
        preserveScroll: true,
    });
}

function remove(adjustment) {
    confirm.require({
        message: `Hapus ${adjustment.type_label.toLowerCase()} "${adjustment.name}" untuk NIP ${adjustment.employee.nip}?`,
        header: "Hapus variable?",
        icon: "pi pi-exclamation-triangle",
        rejectLabel: "Batal",
        acceptLabel: "Hapus",
        rejectClass: "p-button-secondary p-button-outlined",
        acceptClass: "p-button-danger",
        accept: () => router.delete(route("admin.payroll-adjustments.destroy", adjustment.id), {
            preserveScroll: true,
        }),
    });
}

function onPage(event) {
    router.get(route("admin.payroll-adjustments.index"), {
        ...filterState,
        page: event.page + 1,
    }, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}

function periodLabel(adjustment) {
    return adjustment.end_date
        ? `${adjustment.start_date} → ${adjustment.end_date}`
        : `${adjustment.start_date} → seterusnya`;
}
</script>

<template>
    <Head title="Bonus & Potongan" />

    <AdminLayout>
        <div class="space-y-6">
            <PageHeader
                title="Bonus & Potongan"
                description="Atur variable bonus dan potongan per karyawan dengan jadwal sekali atau berulang setiap bulan."
                eyebrow="Payroll variables"
            >
                <template #actions>
                    <Button v-if="canMutate" v-tooltip.bottom="'Buka pengelolaan variable bonus dan potongan'" label="Kelola variable" icon="pi pi-list" severity="secondary" outlined @click="openVariableManager" />
                    <Button v-if="canMutate" v-tooltip.bottom="'Tambahkan transaksi bonus atau potongan'" label="Tambah data" icon="pi pi-plus" severity="danger" @click="openCreate" />
                </template>
            </PageHeader>

            <Message v-if="$page.props.errors?.adjustment" severity="error" :closable="false">
                {{ $page.props.errors.adjustment }}
            </Message>
            <Message v-if="$page.props.errors?.variable" severity="error" :closable="false">
                {{ $page.props.errors.variable }}
            </Message>

            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
                <StatCard label="Variable Aktif" :value="stats.active.toLocaleString('id-ID')" description="Akan dihitung pada payroll" icon="pi pi-check-circle" tone="emerald" />
                <StatCard label="One-time" :value="stats.oneTime.toLocaleString('id-ID')" description="Maksimal satu kali" icon="pi pi-bolt" tone="amber" />
                <StatCard label="Recurring" :value="stats.recurring.toLocaleString('id-ID')" description="Maksimal sekali per bulan" icon="pi pi-replay" tone="sky" />
                <StatCard label="Tahunan" :value="stats.annual.toLocaleString('id-ID')" description="THR dan bonus tahunan" icon="pi pi-calendar" tone="amber" />
                <StatCard label="Payroll Draft" :value="stats.draftPeriods.toLocaleString('id-ID')" description="Otomatis disinkronkan" icon="pi pi-refresh" tone="brand" />
            </div>

            <Card class="overflow-hidden border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                <template #title>
                    <div class="px-1">
                        <h2 class="text-base font-bold text-slate-950 dark:text-white">Daftar transaksi bonus & potongan</h2>
                        <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">
                            Satu karyawan dapat memiliki beberapa bonus dan potongan aktif sekaligus.
                        </p>
                    </div>
                </template>

                <template #content>
                    <div class="mb-5">
                        <SearchFilterToolbar
                            v-model="filterState.search"
                            v-model:expanded="filtersExpanded"
                            panel-id="payroll-adjustment-filter-panel"
                            placeholder="Cari NIP, nama, atau variable"
                            :filter-count="activeFilterCount"
                            clear-tooltip="Hapus kata pencarian"
                            :filter-tooltip="filtersExpanded ? 'Sembunyikan filter' : 'Tampilkan filter'"
                            @search="onSearch"
                        >
                            <div class="mb-3 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                <p class="text-xs font-medium text-slate-500 dark:text-slate-400">
                                    Persempit transaksi berdasarkan jenis, jadwal, atau status.
                                </p>
                                <Button
                                    v-tooltip.bottom="'Hapus semua filter yang aktif'"
                                    label="Reset filter"
                                    icon="pi pi-filter-slash"
                                    severity="secondary"
                                    text
                                    size="small"
                                    @click="resetFilters"
                                />
                            </div>
                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
                                <Select
                                    v-model="filterState.type"
                                    :options="options.types"
                                    option-label="label"
                                    option-value="value"
                                    placeholder="Semua jenis"
                                    show-clear
                                    class="h-11 w-full"
                                    @update:model-value="applyFilters"
                                />
                                <Select
                                    v-model="filterState.schedule_type"
                                    :options="options.schedules"
                                    option-label="label"
                                    option-value="value"
                                    placeholder="Semua jadwal"
                                    show-clear
                                    class="h-11 w-full"
                                    @update:model-value="applyFilters"
                                />
                                <Select
                                    v-model="filterState.status"
                                    :options="statusOptions"
                                    option-label="label"
                                    option-value="value"
                                    placeholder="Semua status"
                                    class="h-11 w-full"
                                    @update:model-value="applyFilters"
                                />
                            </div>
                        </SearchFilterToolbar>
                    </div>

                    <DataTable
                        :value="adjustments.data"
                        :paginator="true"
                        :rows="adjustments.per_page"
                        :total-records="adjustments.total"
                        :first="(adjustments.current_page - 1) * adjustments.per_page"
                        :lazy="true"
                        scrollable
                        @page="onPage"
                    >
                        <template #empty>
                            <EmptyState title="Belum ada transaksi" description="Tambahkan bonus atau potongan pertama untuk karyawan." icon="pi pi-percentage" />
                        </template>
                        <Column header="Karyawan" style="min-width: 230px">
                            <template #body="{ data }">
                                <p class="font-semibold text-slate-900 dark:text-white">{{ data.employee.name }}</p>
                                <p class="text-xs text-slate-400">NIP {{ data.employee.nip }}</p>
                            </template>
                        </Column>
                        <Column header="Variable" style="min-width: 190px">
                            <template #body="{ data }">
                                <p class="font-semibold text-slate-800 dark:text-slate-100">{{ data.name }}</p>
                                <p class="mt-1 text-xs text-slate-400">{{ data.notes || "Tanpa catatan" }}</p>
                            </template>
                        </Column>
                        <Column header="Jenis" style="min-width: 110px">
                            <template #body="{ data }">
                                <Tag :severity="data.type === 'bonus' ? 'success' : 'warn'">{{ data.type_label }}</Tag>
                            </template>
                        </Column>
                        <Column header="Nominal" style="min-width: 140px">
                            <template #body="{ data }"><span class="font-semibold">{{ currency.format(data.amount) }}</span></template>
                        </Column>
                        <Column header="Jadwal" style="min-width: 170px">
                            <template #body="{ data }">
                                <p class="font-medium">{{ data.schedule_label }}</p>
                                <p class="mt-1 text-xs text-slate-400">{{ periodLabel(data) }}</p>
                            </template>
                        </Column>
                        <Column header="Terpakai" style="min-width: 95px">
                            <template #body="{ data }">{{ data.applications_count }}x</template>
                        </Column>
                        <Column header="Status" style="min-width: 100px">
                            <template #body="{ data }">
                                <Tag :severity="data.is_active ? 'success' : 'secondary'">{{ data.is_active ? "Aktif" : "Nonaktif" }}</Tag>
                            </template>
                        </Column>
                        <Column header="Aksi" style="width: 160px">
                            <template #body="{ data }">
                                <div v-if="canMutate" class="flex justify-end gap-1">
                                    <Button v-tooltip.bottom="'Edit transaksi bonus/potongan'" icon="pi pi-pencil" text rounded severity="secondary" aria-label="Edit" @click="openEdit(data)" />
                                    <Button v-tooltip.bottom="data.is_active ? 'Nonaktifkan dan hitung ulang payroll draft' : 'Aktifkan dan hitung ulang payroll draft'" :icon="data.is_active ? 'pi pi-pause' : 'pi pi-play'" text rounded severity="secondary" :aria-label="data.is_active ? 'Nonaktifkan' : 'Aktifkan'" @click="toggle(data)" />
                                    <Button v-tooltip.bottom="'Hapus transaksi bonus/potongan'" icon="pi pi-trash" text rounded severity="danger" aria-label="Hapus" @click="remove(data)" />
                                </div>
                            </template>
                        </Column>
                    </DataTable>
                </template>
            </Card>
        </div>

        <Dialog v-model:visible="dialogVisible" modal :header="dialogTitle" class="w-full max-w-2xl">
            <form class="space-y-4" @submit.prevent="save">
                <FormField label="Karyawan" :error="form.errors.karyawan_id" required>
                    <EmployeeAutocomplete v-model="selectedEmployee" placeholder="Cari NIP atau nama karyawan" />
                </FormField>

                <div class="space-y-4">
                    <article
                        v-for="(item, index) in form.items"
                        :key="index"
                        class="space-y-4 rounded-2xl border border-slate-200 p-4 dark:border-slate-700"
                    >
                        <div class="flex items-center justify-between gap-3">
                            <div>
                                <h3 class="text-sm font-bold text-slate-900 dark:text-white">Bonus / Potongan {{ index + 1 }}</h3>
                                <p class="mt-1 text-xs text-slate-400">Setiap baris memiliki nama, nominal, dan jadwal sendiri.</p>
                            </div>
                            <Button
                                v-if="!editing && form.items.length > 1"
                                v-tooltip.bottom="'Hapus baris bonus/potongan ini'"
                                type="button"
                                icon="pi pi-trash"
                                text
                                rounded
                                severity="danger"
                                aria-label="Hapus baris"
                                @click="removeAdjustmentRow(index)"
                            />
                        </div>

                        <div class="grid gap-4 sm:grid-cols-2">
                            <FormField label="Jenis" :error="itemError(index, 'type')" required>
                                <Select
                                    v-model="item.type"
                                    :options="options.types"
                                    option-label="label"
                                    option-value="value"
                                    class="w-full"
                                    @change="syncVariable(item)"
                                />
                            </FormField>
                            <FormField label="Nama Variable" :error="itemError(index, 'payroll_variable_id')" required>
                                <Select
                                    v-model="item.payroll_variable_id"
                                    :options="variablesFor(item)"
                                    option-label="name"
                                    option-value="value"
                                    placeholder="Pilih nama bonus/potongan"
                                    class="w-full"
                                    @change="syncVariable(item)"
                                />
                            </FormField>
                        </div>

                        <div class="grid gap-4 sm:grid-cols-2">
                            <FormField label="Nominal" :error="itemError(index, 'amount')" required>
                                <InputNumber v-model="item.amount" mode="currency" currency="IDR" locale="id-ID" :min="1" class="w-full" input-class="w-full" />
                            </FormField>
                            <FormField label="Jadwal" :error="itemError(index, 'schedule_type')" required>
                                <SelectButton
                                    v-model="item.schedule_type"
                                    :options="options.schedules"
                                    option-label="label"
                                    option-value="value"
                                    class="payroll-schedule-select w-full"
                                />
                            </FormField>
                        </div>

                        <div class="grid gap-4 sm:grid-cols-2">
                            <FormField label="Tanggal mulai" :error="itemError(index, 'start_date')" required>
                                <InputText v-model="item.start_date" type="date" class="w-full" />
                            </FormField>
                            <FormField
                                label="Tanggal akhir"
                                :error="itemError(index, 'end_date')"
                                :hint="item.schedule_type === 'recurring' ? 'Kosongkan untuk berjalan terus.' : 'One-time hanya diterapkan satu kali.'"
                            >
                                <InputText v-model="item.end_date" type="date" class="w-full" :disabled="item.schedule_type === 'one_time'" />
                            </FormField>
                        </div>

                        <FormField label="Catatan" :error="itemError(index, 'notes')">
                            <Textarea v-model="item.notes" rows="2" class="w-full" placeholder="Detail atau referensi bonus/potongan" />
                        </FormField>

                        <label class="flex items-center gap-3 rounded-xl border border-slate-200 p-3 dark:border-slate-700">
                            <Checkbox v-model="item.is_active" binary />
                            <span>
                                <span class="block text-sm font-semibold text-slate-800 dark:text-slate-100">Aktifkan baris ini</span>
                                <span class="block text-xs text-slate-500">Baris aktif akan dihitung pada payroll draft berikutnya.</span>
                            </span>
                        </label>
                    </article>
                </div>

                <Button
                    v-if="!editing"
                    v-tooltip.bottom="'Tambah baris bonus dan potongan'"
                    type="button"
                    label="Tambah baris"
                    icon="pi pi-plus"
                    severity="secondary"
                    outlined
                    class="w-full"
                    @click="addAdjustmentRow"
                />

                <Message severity="info" :closable="false" class="payroll-schedule-note">
                    Recurring diterapkan sekali per bulan. Sekali diterapkan satu kali. THR/tahunan diterapkan sekali per tahun pada bulan tanggal mulai.
                </Message>

                <div class="flex justify-end gap-2">
                    <Button v-tooltip.bottom="'Tutup tanpa menyimpan perubahan'" type="button" label="Batal" severity="secondary" text @click="dialogVisible = false" />
                    <Button v-tooltip.bottom="editing ? 'Simpan perubahan transaksi' : 'Simpan transaksi bonus/potongan'" type="submit" :label="editing ? 'Simpan perubahan' : 'Simpan data'" icon="pi pi-check" severity="danger" :loading="form.processing" />
                </div>
            </form>
        </Dialog>

        <Dialog v-model:visible="variableDialogVisible" modal header="Kelola variable bonus & potongan" class="w-full max-w-3xl">
            <div class="space-y-4">
                <Message v-if="$page.props.errors?.variable" severity="error" :closable="false">
                    {{ $page.props.errors.variable }}
                </Message>

                <form class="grid gap-3 rounded-2xl border border-slate-200 p-4 dark:border-slate-700 sm:grid-cols-[180px_1fr_auto]" @submit.prevent="saveVariable">
                    <FormField label="Jenis" :error="variableForm.errors.type" required>
                        <Select v-model="variableForm.type" :options="options.types" option-label="label" option-value="value" class="w-full" />
                    </FormField>
                    <FormField label="Nama variable" :error="variableForm.errors.name" required>
                        <InputText v-model="variableForm.name" class="w-full" placeholder="Contoh: Potongan Sepatu" />
                    </FormField>
                    <div class="flex items-end gap-2">
                        <Button
                            v-tooltip.bottom="editingVariable ? 'Simpan nama variable' : 'Tambah nama variable'"
                            type="submit"
                            :label="editingVariable ? 'Simpan' : 'Tambah'"
                            :icon="editingVariable ? 'pi pi-check' : 'pi pi-plus'"
                            severity="danger"
                            :loading="variableForm.processing"
                        />
                        <Button v-if="editingVariable" v-tooltip.bottom="'Batalkan perubahan nama variable'" type="button" icon="pi pi-times" severity="secondary" outlined aria-label="Batal edit" @click="resetVariableForm" />
                    </div>
                </form>

                <DataTable :value="variables" data-key="value" scrollable>
                    <template #empty>
                        <EmptyState title="Belum ada nama variable" description="Tambahkan nama bonus atau potongan di form atas." icon="pi pi-list" />
                    </template>
                    <Column header="Jenis" style="min-width: 120px">
                        <template #body="{ data }">
                            <Tag :severity="data.type === 'bonus' ? 'success' : 'warn'">{{ data.type_label }}</Tag>
                        </template>
                    </Column>
                    <Column field="name" header="Nama variable" style="min-width: 220px" />
                    <Column header="Aksi" style="width: 120px">
                        <template #body="{ data }">
                            <div v-if="canMutate" class="flex justify-end gap-1">
                                <Button v-tooltip.bottom="'Edit nama bonus/potongan'" icon="pi pi-pencil" text rounded severity="secondary" aria-label="Edit nama" @click="editVariable(data)" />
                                <Button v-tooltip.bottom="'Hapus nama bonus/potongan'" icon="pi pi-trash" text rounded severity="danger" aria-label="Hapus nama" @click="removeVariable(data)" />
                            </div>
                        </template>
                    </Column>
                </DataTable>
            </div>
        </Dialog>

    </AdminLayout>
</template>
