<script setup>
import { computed, nextTick, ref, watch } from "vue";
import { router, useForm } from "@inertiajs/vue3";
import { useConfirm } from "primevue/useconfirm";
import FormField from "@/Components/Admin/FormField.vue";
import EmptyState from "@/Components/Admin/EmptyState.vue";

const props = defineProps({
    overrides: { type: Array, required: true },
    options: { type: Object, required: true },
});

const confirm = useConfirm();
const dialogVisible = ref(false);
const editingOverride = ref(null);
const selectedOverrides = ref([]);
const syncDialogVisible = ref(false);
const originalDayType = ref(null);
const originalCompanyId = ref(null);
const previewLoading = ref(false);
const previewError = ref("");
const previewBaseline = ref({});
let previewRequestSequence = 0;

const form = useForm({
    company_id: null,
    company_ids: [],
    calendar_date: "",
    name: "",
    is_holiday_pay: true,
    schedule_day_type: null,
    notes: "",
    override_work_hours: false,
    work_schedule_overrides: [],
});
const syncForm = useForm({
    calendar_override_ids: [],
    target_tenants: [],
});
const selectedCompanyCount = computed(() => form.company_ids?.length ?? 0);
const isGlobalScope = computed(() => (
    editingOverride.value
        ? normalizeNullableId(form.company_id) === null
        : selectedCompanyCount.value === 0
));
const companySelectionError = computed(() => (
    form.errors.company_ids
    || Object.entries(form.errors).find(([key]) => key.startsWith("company_ids."))?.[1]
    || ""
));
const workScheduleError = computed(() => (
    form.errors.work_schedule_overrides
    || Object.entries(form.errors).find(([key]) => key.startsWith("work_schedule_overrides"))?.[1]
    || ""
));
const syncTargets = computed(() => props.options.syncTargets ?? []);

function openSyncDialog() {
    if (selectedOverrides.value.length === 0) {
        return;
    }

    syncForm.reset();
    syncForm.clearErrors();
    syncForm.calendar_override_ids = selectedOverrides.value.map((override) => override.id);
    syncForm.target_tenants = [];
    syncDialogVisible.value = true;
}

function submitSync() {
    if (syncForm.target_tenants.length === 0) {
        syncForm.setError("target_tenants", "Pilih minimal satu tenant tujuan.");
        return;
    }

    syncForm.post(route("admin.developer-settings.calendar-overrides.sync-to-tenants"), {
        preserveScroll: true,
        onSuccess: () => {
            syncDialogVisible.value = false;
            selectedOverrides.value = [];
            syncForm.reset();
        },
    });
}

function openCreate() {
    editingOverride.value = null;
    originalDayType.value = null;
    originalCompanyId.value = null;
    form.reset();
    form.clearErrors();
    form.is_holiday_pay = true;
    form.company_ids = [];
    form.override_work_hours = false;
    form.work_schedule_overrides = [];
    previewBaseline.value = {};
    previewError.value = "";
    dialogVisible.value = true;
}

function openEdit(override) {
    editingOverride.value = override;
    originalDayType.value = override.schedule_day_type;
    originalCompanyId.value = override.company_id;
    form.clearErrors();
    form.company_id = override.company_id;
    form.company_ids = [override.company_id];
    form.calendar_date = override.calendar_date;
    form.name = override.name ?? "";
    form.is_holiday_pay = override.is_holiday_pay;
    form.schedule_day_type = override.schedule_day_type;
    form.notes = override.notes ?? "";
    form.override_work_hours = Boolean(override.has_work_schedule_override);
    form.work_schedule_overrides = [];
    previewBaseline.value = {};
    previewError.value = "";
    dialogVisible.value = true;

    if (form.override_work_hours) {
        nextTick(loadWorkSchedulePreview);
    }
}

function clearCompanies() {
    form.company_ids = [];
}

function previewCompanyIds() {
    return editingOverride.value
        ? [form.company_id].filter((companyId) => companyId !== null && companyId !== "")
        : [...(form.company_ids ?? [])];
}

function normalizedBreaks(breaks) {
    return (breaks ?? []).map((item) => ({
        break_out: item.break_out,
        break_in: item.break_in,
        break_out_day_offset: Number(item.break_out_day_offset ?? 0),
        break_in_day_offset: Number(item.break_in_day_offset ?? 0),
    }));
}

function normalizePreviewRow(row) {
    return {
        ...row,
        check_out_day_offset: Number(row.check_out_day_offset ?? 0),
        standard_work_hours: Number(row.standard_work_hours ?? 8),
        expected_punch_count: Number(row.expected_punch_count ?? 4),
        overtime_starts_at: row.overtime_starts_at || null,
        overtime_ends_at: row.overtime_ends_at || null,
        breaks: normalizedBreaks(row.breaks),
        uniform_confirmed: false,
    };
}

function workScheduleKey(row) {
    return [
        row.company_id,
        row.schedule_profile,
        row.scope_key,
        row.shift,
    ].join("|");
}

function editableScheduleValues(row) {
    return {
        check_in: row.check_in,
        check_out: row.check_out,
        check_out_day_offset: Number(row.check_out_day_offset ?? 0),
        standard_work_hours: Number(row.standard_work_hours ?? 8),
        breaks: normalizedBreaks(row.breaks),
    };
}

function scheduleSnapshot(row) {
    return JSON.stringify(editableScheduleValues(row));
}

function isRowChanged(row) {
    if (row.has_company_variations) {
        return row.uniform_confirmed;
    }

    return row.is_override
        || scheduleSnapshot(row) !== previewBaseline.value[workScheduleKey(row)];
}

function confirmUniformCompanySchedule(row) {
    const firstVariation = row.company_variations?.[0];

    if (firstVariation) {
        row.check_in = firstVariation.check_in;
        row.check_out = firstVariation.check_out;
        row.check_out_day_offset = Number(firstVariation.check_out_day_offset ?? 0);
        row.standard_work_hours = Number(firstVariation.standard_work_hours ?? 8);
        row.expected_punch_count = Number(firstVariation.expected_punch_count ?? 4);
        row.overtime_starts_at = firstVariation.overtime_starts_at || null;
        row.overtime_ends_at = firstVariation.overtime_ends_at || null;
        row.notes = firstVariation.notes || null;
        row.breaks = normalizedBreaks(firstVariation.breaks);
    }

    row.uniform_confirmed = true;
}

async function loadWorkSchedulePreview() {
    const requestSequence = ++previewRequestSequence;

    if (!form.override_work_hours) {
        form.work_schedule_overrides = [];
        previewBaseline.value = {};
        previewError.value = "";
        previewLoading.value = false;
        return;
    }

    const companyIds = previewCompanyIds();
    previewError.value = "";

    if (!form.calendar_date || !form.schedule_day_type) {
        form.work_schedule_overrides = [];
        previewBaseline.value = {};
        previewError.value = "Pilih tanggal dan dasar tipe hari untuk menampilkan jam kerja.";
        previewLoading.value = false;
        return;
    }

    const params = new URLSearchParams();
    companyIds.forEach((companyId) => params.append("company_ids[]", companyId));
    params.set("calendar_date", form.calendar_date);
    params.set("schedule_day_type", form.schedule_day_type);

    if (
        editingOverride.value
        && normalizeNullableId(form.company_id) === normalizeNullableId(originalCompanyId.value)
        && form.schedule_day_type === originalDayType.value
    ) {
        params.set("calendar_override_id", editingOverride.value.id);
    }

    previewLoading.value = true;

    try {
        const response = await fetch(
            `${route("admin.developer-settings.calendar-overrides.work-schedule-preview")}?${params}`,
            {
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                },
                credentials: "same-origin",
            },
        );

        if (!response.ok) {
            throw new Error("Gagal memuat jadwal kerja.");
        }

        const payload = await response.json();

        if (requestSequence !== previewRequestSequence) {
            return;
        }

        const rows = (payload.schedules ?? []).map(normalizePreviewRow);
        form.work_schedule_overrides = rows;
        previewBaseline.value = Object.fromEntries(
            rows.map((row) => [workScheduleKey(row), scheduleSnapshot(row)]),
        );
    } catch (error) {
        if (requestSequence !== previewRequestSequence) {
            return;
        }

        form.work_schedule_overrides = [];
        previewBaseline.value = {};
        previewError.value = error.message || "Gagal memuat jadwal kerja.";
    } finally {
        if (requestSequence === previewRequestSequence) {
            previewLoading.value = false;
        }
    }
}

function normalizeNullableId(value) {
    return value === null || value === undefined || value === ""
        ? null
        : Number(value);
}

function addBreak(row) {
    row.breaks.push({
        break_out: "11:00",
        break_in: "12:00",
        break_out_day_offset: 0,
        break_in_day_offset: 0,
    });
}

function removeBreak(row, index) {
    row.breaks.splice(index, 1);
}

function rowError(index, field) {
    return form.errors[`work_schedule_overrides.${index}.${field}`] ?? "";
}

function serializedWorkSchedules() {
    return form.work_schedule_overrides
        .filter(isRowChanged)
        .map((row) => ({
            company_id: row.company_id,
            schedule_profile: row.schedule_profile,
            scope_type: row.scope_type,
            directorate_id: row.directorate_id,
            department_id: row.department_id,
            shift: row.shift,
            ...editableScheduleValues(row),
            expected_punch_count: Number(row.expected_punch_count ?? 4),
            overtime_starts_at: row.overtime_starts_at || null,
            overtime_ends_at: row.overtime_ends_at || null,
            notes: row.notes || null,
        }));
}

function save() {
    const workSchedules = form.override_work_hours ? serializedWorkSchedules() : [];

    if (form.override_work_hours && workSchedules.length === 0) {
        form.setError(
            "work_schedule_overrides",
            "Ubah minimal satu jadwal atau matikan pilihan ubah jam kerja.",
        );
        return;
    }

    form.transform((data) => {
        const common = {
            calendar_date: data.calendar_date,
            name: data.name || null,
            is_holiday_pay: data.is_holiday_pay,
            schedule_day_type: data.schedule_day_type || null,
            notes: data.notes || null,
            override_work_hours: data.override_work_hours,
            work_schedule_overrides: workSchedules,
        };

        return editingOverride.value
            ? { ...common, company_id: data.company_id }
            : { ...common, company_ids: data.company_ids };
    });

    const options = {
        preserveScroll: true,
        onSuccess: () => {
            dialogVisible.value = false;
        },
    };

    if (editingOverride.value) {
        form.put(
            route("admin.developer-settings.calendar-overrides.update", editingOverride.value.id),
            options,
        );

        return;
    }

    form.post(route("admin.developer-settings.calendar-overrides.store"), options);
}

function removeOverride(override) {
    const workHoursNote = override.has_work_schedule_override
        ? " Pengecualian jam kerja dan istirahat pada tanggal ini juga akan dihapus."
        : "";

    confirm.require({
        message: `Hapus pengecualian ${override.company_name || "company"} tanggal ${formatDate(override.calendar_date)}?${workHoursNote}`,
        header: "Hapus pengecualian kalender?",
        icon: "pi pi-exclamation-triangle",
        rejectLabel: "Batal",
        acceptLabel: "Hapus",
        rejectClass: "p-button-secondary p-button-outlined",
        acceptClass: "p-button-danger",
        accept: () => router.delete(
            route("admin.developer-settings.calendar-overrides.destroy", override.id),
            { preserveScroll: true },
        ),
    });
}

function formatDate(value) {
    if (!value) {
        return "-";
    }

    const [year, month, day] = value.split("-");

    return `${day}/${month}/${year}`;
}

watch(
    () => [
        form.override_work_hours,
        form.calendar_date,
        form.schedule_day_type,
        form.company_id,
        (form.company_ids ?? []).join(","),
    ],
    () => {
        if (dialogVisible.value) {
            loadWorkSchedulePreview();
        }
    },
);
</script>

<template>
    <div>
        <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
            <template #title>
                <div class="flex flex-col gap-3 px-1 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h2 class="text-base font-bold text-slate-950 dark:text-white">Pengecualian kalender perusahaan</h2>
                        <p class="mt-1 max-w-3xl text-xs font-normal leading-5 text-slate-500 dark:text-slate-400">
                            Libur nasional tetap global. Di sini company dapat menjadikan tanggal tertentu sebagai hari kerja,
                            atau menetapkan libur perusahaan sendiri. Scope directorate dan department sudah didukung oleh perhitungan database.
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <Button
                            label="Copy / kirim ke tenant"
                            icon="pi pi-send"
                            severity="info"
                            outlined
                            :disabled="selectedOverrides.length === 0"
                            @click="openSyncDialog"
                        />
                        <Button label="Tambah pengecualian" icon="pi pi-plus" @click="openCreate" />
                    </div>
                </div>
            </template>
            <template #content>
                <DataTable
                    v-model:selection="selectedOverrides"
                    :value="props.overrides"
                    data-key="id"
                    selection-mode="multiple"
                    paginator
                    :rows="10"
                    :rows-per-page-options="[10, 25, 50]"
                    scrollable
                >
                    <template #empty>
                        <EmptyState title="Belum ada pengecualian kalender" description="Tambahkan aturan untuk company yang tanggal liburnya berbeda." icon="pi pi-calendar" />
                    </template>
                    <Column selection-mode="multiple" style="width: 3rem" />
                    <Column header="Tanggal" style="min-width: 120px">
                        <template #body="{ data }">{{ formatDate(data.calendar_date) }}</template>
                    </Column>
                    <Column field="scope_label" header="Scope" style="min-width: 190px" />
                    <Column field="name" header="Nama" style="min-width: 190px">
                        <template #body="{ data }">{{ data.name || "-" }}</template>
                    </Column>
                    <Column header="Perlakuan" style="min-width: 165px">
                        <template #body="{ data }">
                            <div class="flex flex-col items-start gap-1">
                                <Tag :severity="data.is_holiday_pay ? 'danger' : 'success'">
                                    {{ data.is_holiday_pay ? "Libur x2" : "Hari kerja" }}
                                </Tag>
                                <Tag v-if="data.has_work_schedule_override" severity="info" icon="pi pi-clock">
                                    Jam kerja khusus
                                </Tag>
                                <Tag v-if="data.sync_uuid" severity="contrast" icon="pi pi-sync">
                                    Tersinkron v{{ data.sync_revision }}
                                </Tag>
                            </div>
                        </template>
                    </Column>
                    <Column header="Dasar jadwal" style="min-width: 145px">
                        <template #body="{ data }">{{ data.schedule_day_type_label || "Otomatis" }}</template>
                    </Column>
                    <Column field="notes" header="Catatan" style="min-width: 240px">
                        <template #body="{ data }">{{ data.notes || "-" }}</template>
                    </Column>
                    <Column header="Aksi" style="width: 110px" align-frozen="right">
                        <template #body="{ data }">
                            <div class="flex justify-end gap-1">
                                <Button icon="pi pi-pencil" text rounded severity="secondary" aria-label="Edit pengecualian" @click="openEdit(data)" />
                                <Button icon="pi pi-trash" text rounded severity="danger" aria-label="Hapus pengecualian" @click="removeOverride(data)" />
                            </div>
                        </template>
                    </Column>
                </DataTable>
            </template>
        </Card>

        <Dialog v-model:visible="dialogVisible" :header="editingOverride ? 'Edit pengecualian kalender' : 'Tambah pengecualian kalender'" modal class="w-full max-w-5xl">
            <form class="space-y-4" @submit.prevent="save">
                <FormField
                    v-if="editingOverride"
                    label="Company"
                    :error="form.errors.company_id"
                hint="Kosongkan untuk berlaku pada semua company."
                >
                    <Select
                        v-model="form.company_id"
                        :options="options.companies"
                        option-label="label"
                        option-value="value"
                    placeholder="Semua company"
                        filter
                    show-clear
                        class="w-full"
                    />
                </FormField>
                <FormField
                    v-else
                    label="Company"
                    :error="companySelectionError"
                hint="Kosongkan untuk berlaku pada semua company tanpa perlu mengedit masing-masing."
                >
                    <MultiSelect
                        v-model="form.company_ids"
                        :options="options.companies"
                        option-label="label"
                        option-value="value"
                    placeholder="Semua company"
                        filter
                        display="chip"
                        :max-selected-labels="2"
                        selected-items-label="{0} company dipilih"
                        :show-toggle-all="true"
                        :invalid="Boolean(companySelectionError)"
                        class="w-full"
                    />
                    <div class="mt-2 flex flex-wrap items-center justify-between gap-2">
                        <span class="text-xs text-slate-500 dark:text-slate-400">
                            {{ selectedCompanyCount === 0
                                ? `Berlaku untuk semua company (${options.companies.length} company)`
                                : `${selectedCompanyCount} company dipilih` }}
                        </span>
                        <div class="flex items-center gap-1">
                            <Button
                                type="button"
                                label="Gunakan semua company"
                                icon="pi pi-times"
                                severity="secondary"
                                text
                                size="small"
                                :disabled="selectedCompanyCount === 0"
                                @click="clearCompanies"
                            />
                        </div>
                    </div>
                </FormField>
                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField label="Tanggal" :error="form.errors.calendar_date" required>
                        <InputText v-model="form.calendar_date" type="date" class="w-full" />
                    </FormField>
                    <FormField label="Perlakuan" :error="form.errors.is_holiday_pay" required>
                        <Select
                            v-model="form.is_holiday_pay"
                            :options="[
                                { value: false, label: 'Hari kerja biasa' },
                                { value: true, label: 'Libur, jam kerja x2' },
                            ]"
                            option-label="label"
                            option-value="value"
                            class="w-full"
                        />
                    </FormField>
                </div>
                <FormField label="Nama pengecualian" :error="form.errors.name">
                    <InputText v-model="form.name" class="w-full" placeholder="Contoh: Libur nasional diganti hari kerja" />
                </FormField>
                <FormField label="Dasar tipe hari" :error="form.errors.schedule_day_type">
                    <Select
                        v-model="form.schedule_day_type"
                        :options="options.dayTypes"
                        option-label="label"
                        option-value="value"
                        placeholder="Otomatis"
                        show-clear
                        class="w-full"
                    />
                </FormField>
                <p class="text-xs leading-5 text-slate-500 dark:text-slate-400">
                    Jika libur x2 dan dasar tipe hari kosong, sistem memakai ketentuan Minggu-Kamis.
                    Jika hari kerja dan kosong, sistem memakai hari aktual.
                </p>

                <section class="rounded-xl border border-slate-200 p-4 dark:border-slate-800">
                    <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                        <div>
                            <p class="text-sm font-semibold text-slate-900 dark:text-white">Ubah jam kerja pada tanggal ini</p>
                            <p class="mt-1 max-w-2xl text-xs leading-5 text-slate-500 dark:text-slate-400">
                                Opsional. Jika aktif, aturan yang diubah hanya dipakai untuk pengisian dan perhitungan attendance
                                pada tanggal ini. Jadwal regular tidak berubah.
                                <span v-if="isGlobalScope">
                                    Karena company kosong, baris company-wide disatukan. Perubahan pada baris tersebut
                                    berlaku seragam untuk semua company tanpa perlu mengedit masing-masing.
                                </span>
                            </p>
                        </div>
                        <ToggleSwitch v-model="form.override_work_hours" />
                    </div>
                    <p v-if="form.errors.override_work_hours" class="mt-2 text-xs font-medium text-red-600">
                        {{ form.errors.override_work_hours }}
                    </p>

                    <div v-if="form.override_work_hours" class="mt-4 space-y-3">
                        <Message v-if="previewError" severity="warn" :closable="false">
                            {{ previewError }}
                        </Message>
                        <div v-if="previewLoading" class="flex items-center gap-2 rounded-lg border border-slate-200 p-4 text-sm text-slate-500 dark:border-slate-800 dark:text-slate-400">
                            <i class="pi pi-spin pi-spinner" />
                            Memuat jadwal regular yang berlaku...
                        </div>
                        <div v-else-if="form.work_schedule_overrides.length > 0" class="max-h-[55vh] space-y-3 overflow-y-auto pr-1">
                            <article
                                v-for="(row, rowIndex) in form.work_schedule_overrides"
                                :key="`${row.company_id}-${row.schedule_profile}-${row.scope_key}-${row.shift}`"
                                class="rounded-xl border border-slate-200 p-4 dark:border-slate-800"
                            >
                                <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
                                    <div>
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span class="text-sm font-semibold text-slate-900 dark:text-white">{{ row.shift_label }}</span>
                                            <Tag :severity="row.shift === 'night' ? 'secondary' : 'info'">
                                                {{ row.schedule_profile_label }}
                                            </Tag>
                                            <Tag v-if="row.is_override" severity="warning">Khusus tanggal ini</Tag>
                                        </div>
                                        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">
                                            {{ row.company_name }} · {{ row.scope_label }}
                                        </p>
                                    </div>
                                    <span
                                        v-if="row.has_company_variations && !row.uniform_confirmed"
                                        class="text-xs font-medium text-amber-600 dark:text-amber-400"
                                    >
                                        Jam kerja regular berbeda antarcompany
                                    </span>
                                    <span v-else class="text-xs font-medium text-slate-500 dark:text-slate-400">
                                        {{ row.check_in }}–{{ row.check_out }}
                                        {{ Number(row.check_out_day_offset) === 1 ? " (+1 hari)" : Number(row.check_out_day_offset) === 2 ? " (+2 hari)" : "" }}
                                        · maks. {{ row.standard_work_hours }} jam
                                        · {{ row.breaks.length }} istirahat
                                    </span>
                                </div>

                                <div
                                    v-if="row.has_company_variations && !row.uniform_confirmed"
                                    class="mt-3 rounded-lg border border-amber-200 bg-amber-50/60 p-3 dark:border-amber-900/60 dark:bg-amber-950/20"
                                >
                                    <p class="text-xs leading-5 text-amber-800 dark:text-amber-300">
                                        Jadwal regular setiap company berbeda. Tidak ada perubahan yang disimpan sampai Anda
                                        memilih untuk menyamakan jam kerja pada tanggal ini.
                                    </p>
                                    <div class="mt-2 space-y-1">
                                        <p
                                            v-for="variation in row.company_variations"
                                            :key="variation.company_id"
                                            class="text-xs text-slate-600 dark:text-slate-300"
                                        >
                                            <span class="font-semibold">{{ variation.company_name }}:</span>
                                            {{ variation.check_in }}–{{ variation.check_out }}
                                            · maks. {{ variation.standard_work_hours }} jam
                                            · {{ variation.breaks.length }} istirahat
                                        </p>
                                    </div>
                                    <Button
                                        type="button"
                                        label="Samakan untuk semua company"
                                        icon="pi pi-check-circle"
                                        severity="warn"
                                        size="small"
                                        class="mt-3"
                                        @click="confirmUniformCompanySchedule(row)"
                                    />
                                </div>

                                <div
                                    v-if="!row.has_company_variations || row.uniform_confirmed"
                                    class="mt-3 grid gap-3 sm:grid-cols-4"
                                >
                                    <FormField label="Jam masuk" :error="rowError(rowIndex, 'check_in')" required>
                                        <InputText v-model="row.check_in" type="time" class="w-full" />
                                    </FormField>
                                    <FormField label="Jam pulang" :error="rowError(rowIndex, 'check_out')" required>
                                        <InputText v-model="row.check_out" type="time" class="w-full" />
                                    </FormField>
                                    <FormField label="Akhir shift" :error="rowError(rowIndex, 'check_out_day_offset')" required>
                                        <Select
                                            v-model="row.check_out_day_offset"
                                            :options="[
                                                { value: 0, label: 'Hari sama' },
                                                { value: 1, label: '+1 hari' },
                                                { value: 2, label: '+2 hari' },
                                            ]"
                                            option-label="label"
                                            option-value="value"
                                            class="w-full"
                                        />
                                    </FormField>
                                    <FormField label="Maks. jam kerja" :error="rowError(rowIndex, 'standard_work_hours')" required>
                                        <InputNumber
                                            v-model="row.standard_work_hours"
                                            :min="0.5"
                                            :max="24"
                                            :step="0.5"
                                            :min-fraction-digits="0"
                                            :max-fraction-digits="1"
                                            class="w-full"
                                            input-class="w-full"
                                        />
                                    </FormField>
                                </div>

                                <div
                                    v-if="!row.has_company_variations || row.uniform_confirmed"
                                    class="mt-4 space-y-2 border-t border-slate-200 pt-3 dark:border-slate-800"
                                >
                                    <div class="flex items-center justify-between gap-2">
                                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">
                                            Istirahat
                                        </p>
                                        <Button
                                            type="button"
                                            label="Tambah istirahat"
                                            icon="pi pi-plus"
                                            severity="secondary"
                                            size="small"
                                            outlined
                                            @click="addBreak(row)"
                                        />
                                    </div>
                                    <p v-if="row.breaks.length === 0" class="text-xs text-slate-500 dark:text-slate-400">
                                        Tidak ada istirahat pada shift ini.
                                    </p>
                                    <div
                                        v-for="(item, breakIndex) in row.breaks"
                                        :key="breakIndex"
                                        class="grid gap-2 rounded-lg border border-slate-200 p-3 dark:border-slate-800 sm:grid-cols-[1fr_1fr_auto_auto_auto]"
                                    >
                                        <FormField label="Keluar" :error="rowError(rowIndex, `breaks.${breakIndex}.break_out`)">
                                            <InputText v-model="item.break_out" type="time" class="w-full" />
                                        </FormField>
                                        <FormField label="Masuk" :error="rowError(rowIndex, `breaks.${breakIndex}.break_in`)">
                                            <InputText v-model="item.break_in" type="time" class="w-full" />
                                        </FormField>
                                        <FormField label="Hari keluar">
                                            <Select
                                                v-model="item.break_out_day_offset"
                                                :options="[
                                                    { value: 0, label: 'Hari sama' },
                                                    { value: 1, label: '+1 hari' },
                                                    { value: 2, label: '+2 hari' },
                                                ]"
                                                option-label="label"
                                                option-value="value"
                                                class="w-full"
                                            />
                                        </FormField>
                                        <FormField label="Hari masuk">
                                            <Select
                                                v-model="item.break_in_day_offset"
                                                :options="[
                                                    { value: 0, label: 'Hari sama' },
                                                    { value: 1, label: '+1 hari' },
                                                    { value: 2, label: '+2 hari' },
                                                ]"
                                                option-label="label"
                                                option-value="value"
                                                class="w-full"
                                            />
                                        </FormField>
                                        <Button
                                            type="button"
                                            icon="pi pi-trash"
                                            text
                                            rounded
                                            severity="danger"
                                            class="self-end"
                                            aria-label="Hapus istirahat"
                                            @click="removeBreak(row, breakIndex)"
                                        />
                                    </div>
                                </div>
                            </article>
                        </div>
                        <Message v-if="workScheduleError" severity="error" :closable="false">
                            {{ workScheduleError }}
                        </Message>
                        <p v-else-if="!previewLoading && !previewError" class="text-xs leading-5 text-slate-500 dark:text-slate-400">
                            Hanya baris yang diubah yang disimpan sebagai salinan khusus tanggal ini. Baris lain tetap mengikuti jadwal regular.
                        </p>
                    </div>
                </section>

                <FormField label="Catatan" :error="form.errors.notes">
                    <Textarea v-model="form.notes" rows="3" class="w-full" placeholder="Alasan perubahan kalender company" />
                </FormField>
                <div class="flex justify-end gap-2 pt-2">
                    <Button type="button" label="Batal" severity="secondary" text @click="dialogVisible = false" />
                    <Button
                        type="submit"
                        label="Simpan"
                        icon="pi pi-check"
                        :loading="form.processing"
                        :disabled="previewLoading"
                    />
                </div>
            </form>
        </Dialog>

        <Dialog v-model:visible="syncDialogVisible" header="Copy / kirim pengecualian ke tenant" modal class="w-full max-w-lg">
            <form class="space-y-4" @submit.prevent="submitSync">
                <Message severity="warn" :closable="false">
                    {{ selectedOverrides.length }} pengecualian dipilih. Data pengecualian, jam kerja khusus,
                    dan istirahat pada tenant tujuan akan ditimpa dengan data terbaru dari tenant ini.
                </Message>
                <FormField
                    label="Tenant tujuan"
                    :error="syncForm.errors.target_tenants || Object.values(syncForm.errors)[0]"
                    required
                >
                    <div class="grid gap-2">
                        <label
                            v-for="target in syncTargets"
                            :key="target.value"
                            :for="`calendar-sync-target-${target.value}`"
                            class="flex cursor-pointer items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm dark:border-slate-800"
                        >
                            <Checkbox
                                v-model="syncForm.target_tenants"
                                :input-id="`calendar-sync-target-${target.value}`"
                                :value="target.value"
                            />
                            <span>{{ target.label }}</span>
                        </label>
                    </div>
                </FormField>
                <p class="text-xs leading-5 text-slate-500 dark:text-slate-400">
                    Salinan di tenant tujuan tetap dapat diedit. Pengiriman berikutnya dari tenant mana pun
                    akan menimpa salinan yang dipilih.
                </p>
                <div class="flex justify-end gap-2 pt-2">
                    <Button type="button" label="Batal" severity="secondary" text @click="syncDialogVisible = false" />
                    <Button
                        type="submit"
                        label="Kirim dan timpa"
                        icon="pi pi-send"
                        severity="warn"
                        :loading="syncForm.processing"
                    />
                </div>
            </form>
        </Dialog>
    </div>
</template>
