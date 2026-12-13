<script setup>
import { computed, reactive, ref, watch } from "vue";
import { useForm } from "@inertiajs/vue3";
import Button from "primevue/button";
import Checkbox from "primevue/checkbox";
import Column from "primevue/column";
import DataTable from "primevue/datatable";
import Dialog from "primevue/dialog";
import InputText from "primevue/inputtext";
import Message from "primevue/message";
import Select from "primevue/select";
import SelectButton from "primevue/selectbutton";
import Tag from "primevue/tag";
import Textarea from "primevue/textarea";
import { useConfirm } from "primevue/useconfirm";
import FormField from "@/Components/Admin/FormField.vue";

const props = defineProps({
    visible: { type: Boolean, default: false },
    options: { type: Object, required: true },
    campaigns: { type: Array, default: () => [] },
});
const emit = defineEmits(["update:visible"]);
const confirm = useConfirm();

const loading = ref(false);
const tableError = ref("");
const recipients = ref([]);
const selectedIds = ref(new Set());
const total = ref(0);
const currentPage = ref(1);
const lastPage = ref(1);
const perPage = 25;
const filterOptions = reactive({
    directorates: [],
    departments: [],
    jabatans: [],
});
let loadTimer = null;

const form = useForm({
    title: "",
    body: "",
    action_url: "/",
    selection_mode: "all_filtered",
    selected_ids: [],
    search: "",
    company_id: null,
    directorate_id: null,
    department_id: null,
    jabatan_id: null,
});

const selectionModeOptions = [
    { value: "all_filtered", label: "Semua hasil filter/search" },
    { value: "selected", label: "Pilih manual" },
];
const targetCount = computed(() => (
    form.selection_mode === "all_filtered" ? total.value : selectedIds.value.size
));
const canSubmit = computed(() => targetCount.value > 0 && !form.processing);

function close() {
    emit("update:visible", false);
}

function recipientQuery(page = 1) {
    return new URLSearchParams({
        search: form.search ?? "",
        company_id: form.company_id ?? "",
        directorate_id: form.directorate_id ?? "",
        department_id: form.department_id ?? "",
        jabatan_id: form.jabatan_id ?? "",
        page: String(page),
        per_page: String(perPage),
    }).toString();
}

async function loadRecipients(page = 1) {
    if (!props.visible) {
        return;
    }

    loading.value = true;
    tableError.value = "";

    try {
        const response = await fetch(
            `${route("admin.employees.notifications.recipients")}?${recipientQuery(page)}`,
            {
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                },
                credentials: "same-origin",
            },
        );
        const payload = await response.json().catch(() => ({}));

        if (!response.ok) {
            throw new Error(payload.message || "Penerima tidak dapat dimuat.");
        }

        recipients.value = payload.employees || [];
        total.value = Number(payload.total || 0);
        currentPage.value = Number(payload.current_page || 1);
        lastPage.value = Number(payload.last_page || 1);
        Object.assign(filterOptions, payload.filter_options || {});
    } catch (error) {
        tableError.value = error.message;
    } finally {
        loading.value = false;
    }
}

function scheduleLoad() {
    window.clearTimeout(loadTimer);
    loadTimer = window.setTimeout(() => loadRecipients(1), 300);
}

function clearManualSelection() {
    selectedIds.value = new Set();
}

function toggleEmployee(employeeId) {
    if (form.selection_mode !== "selected") {
        return;
    }

    const next = new Set(selectedIds.value);
    if (next.has(employeeId)) {
        next.delete(employeeId);
    } else {
        next.add(employeeId);
    }
    selectedIds.value = next;
}

function selectCurrentPage() {
    const next = new Set(selectedIds.value);
    recipients.value.forEach((employee) => next.add(employee.id));
    selectedIds.value = next;
}

function isEmployeeSelected(employeeId) {
    return form.selection_mode === "all_filtered" || selectedIds.value.has(employeeId);
}

function changePage(page) {
    const next = Math.min(lastPage.value, Math.max(1, page));
    if (next !== currentPage.value) {
        loadRecipients(next);
    }
}

function submit() {
    confirm.require({
        header: "Kirim notifikasi sekarang?",
        message: `Notifikasi akan dibuat untuk ${targetCount.value.toLocaleString("id-ID")} karyawan. Web Push diproses melalui queue.`,
        icon: "pi pi-send",
        rejectLabel: "Batal",
        acceptLabel: "Kirim Notifikasi",
        rejectClass: "p-button-secondary p-button-outlined",
        accept: send,
    });
}

function send() {
    form.selected_ids = form.selection_mode === "selected"
        ? [...selectedIds.value]
        : [];
    form.post(route("admin.employees.notifications.store"), {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            clearManualSelection();
            total.value = 0;
            recipients.value = [];
            close();
        },
    });
}

function statusSeverity(status) {
    return ({
        queued: "info",
        processing: "warn",
        completed: "success",
        failed: "danger",
    }[status] || "secondary");
}

function statusLabel(status) {
    return ({
        queued: "Menunggu worker",
        processing: "Diproses",
        completed: "Selesai",
        failed: "Gagal",
    }[status] || status);
}

function formatDate(value) {
    if (!value) {
        return "-";
    }

    return new Intl.DateTimeFormat("id-ID", {
        dateStyle: "medium",
        timeStyle: "short",
    }).format(new Date(value));
}

watch(
    () => form.company_id,
    (value, previous) => {
        if (previous !== undefined && value !== previous) {
            form.directorate_id = null;
            form.department_id = null;
            form.jabatan_id = null;
        }
    },
);

watch(
    () => form.directorate_id,
    (value, previous) => {
        if (previous !== undefined && value !== previous) {
            form.department_id = null;
            form.jabatan_id = null;
        }
    },
);

watch(
    () => form.department_id,
    (value, previous) => {
        if (previous !== undefined && value !== previous) {
            form.jabatan_id = null;
        }
    },
);

watch(
    () => form.selection_mode,
    (value) => {
        if (value === "selected" && selectedIds.value.size === 0) {
            clearManualSelection();
        }
    },
);

watch(
    () => [
        props.visible,
        form.search,
        form.company_id,
        form.directorate_id,
        form.department_id,
        form.jabatan_id,
    ],
    () => {
        if (!props.visible) {
            return;
        }

        if (form.selection_mode === "selected") {
            clearManualSelection();
        }
        scheduleLoad();
    },
    { immediate: true },
);
</script>

<template>
    <Dialog
        :visible="visible"
        modal
        header="Kirim Notifikasi Karyawan"
        class="w-full max-w-6xl"
        @update:visible="(value) => !value && close()"
    >
        <form class="space-y-5 pt-1" @submit.prevent="submit">
            <div class="rounded-2xl border border-sky-200 bg-sky-50 p-4 text-sm leading-6 text-sky-900 dark:border-sky-900/60 dark:bg-sky-950/40 dark:text-sky-200">
                Notifikasi in-app langsung dibuat setelah disimpan. Web Push diproses oleh queue worker per batch agar request admin tetap cepat.
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <FormField label="Judul" :error="form.errors.title" required>
                    <InputText v-model="form.title" maxlength="120" fluid />
                </FormField>
                <FormField label="URL saat notifikasi dibuka" :error="form.errors.action_url" hint="Gunakan path internal, misalnya / atau /leave.">
                    <InputText v-model="form.action_url" maxlength="255" fluid />
                </FormField>
            </div>

            <FormField label="Isi notifikasi" :error="form.errors.body" required>
                <Textarea v-model="form.body" rows="4" maxlength="2000" auto-resize fluid />
            </FormField>

            <section class="rounded-2xl border border-slate-200 p-4 dark:border-slate-800">
                <div class="flex flex-col gap-1">
                    <h3 class="text-sm font-extrabold text-slate-950 dark:text-white">Cari penerima</h3>
                    <p class="text-xs text-slate-500 dark:text-slate-400">
                        Kosongkan filter untuk mencari seluruh karyawan aktif berdasarkan NIP atau nama.
                    </p>
                </div>
                <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
                    <FormField label="Cari NIP atau nama" :error="form.errors.search">
                        <InputText v-model="form.search" maxlength="100" placeholder="Contoh: 882 atau Budi" fluid />
                    </FormField>
                    <FormField label="Company" :error="form.errors.company_id">
                        <Select v-model="form.company_id" :options="options.companies" option-label="label" option-value="value" show-clear fluid />
                    </FormField>
                    <FormField label="Directorate" :error="form.errors.directorate_id">
                        <Select v-model="form.directorate_id" :options="filterOptions.directorates" option-label="label" option-value="value" show-clear fluid />
                    </FormField>
                    <FormField label="Department" :error="form.errors.department_id">
                        <Select v-model="form.department_id" :options="filterOptions.departments" option-label="label" option-value="value" show-clear fluid />
                    </FormField>
                    <FormField label="Jabatan" :error="form.errors.jabatan_id">
                        <Select v-model="form.jabatan_id" :options="filterOptions.jabatans" option-label="label" option-value="value" show-clear fluid />
                    </FormField>
                </div>
            </section>

            <section class="rounded-2xl border border-slate-200 dark:border-slate-800">
                <div class="flex flex-col gap-4 border-b border-slate-200 p-4 dark:border-slate-800 lg:flex-row lg:items-end lg:justify-between">
                    <FormField label="Mode pemilihan" :error="form.errors.selection_mode">
                        <SelectButton
                            v-model="form.selection_mode"
                            :options="selectionModeOptions"
                            option-label="label"
                            option-value="value"
                            :allow-empty="false"
                        />
                    </FormField>
                    <div class="flex flex-wrap items-center justify-end gap-2">
                        <template v-if="form.selection_mode === 'selected'">
                            <Button type="button" size="small" label="Pilih halaman ini" icon="pi pi-check-square" severity="secondary" outlined @click="selectCurrentPage" />
                            <Button type="button" size="small" label="Kosongkan" icon="pi pi-times" severity="secondary" text @click="clearManualSelection" />
                        </template>
                        <div class="rounded-xl bg-emerald-50 px-3 py-2 text-sm font-bold text-emerald-800">
                            {{ targetCount.toLocaleString("id-ID") }} penerima
                        </div>
                    </div>
                </div>

                <DataTable
                    :value="recipients"
                    :loading="loading"
                    data-key="id"
                    size="small"
                    scrollable
                    scroll-height="24rem"
                    class="text-sm"
                >
                    <Column header="" style="width: 3rem">
                        <template #body="{ data }">
                            <Checkbox
                                :model-value="isEmployeeSelected(data.id)"
                                binary
                                :disabled="form.selection_mode === 'all_filtered'"
                                @update:model-value="toggleEmployee(data.id)"
                            />
                        </template>
                    </Column>
                    <Column field="nip" header="NIP" frozen style="min-width: 7rem" />
                    <Column field="name" header="Nama" frozen style="min-width: 13rem" />
                    <Column field="company" header="Company" style="min-width: 10rem" />
                    <Column field="directorate" header="Directorate" style="min-width: 11rem" />
                    <Column field="department" header="Department" style="min-width: 11rem" />
                    <Column field="jabatan" header="Jabatan" style="min-width: 10rem" />
                    <Column field="status" header="Status" style="min-width: 7rem" />
                </DataTable>

                <div class="flex flex-col gap-3 border-t border-slate-200 p-4 dark:border-slate-800 sm:flex-row sm:items-center sm:justify-between">
                    <p class="text-xs text-slate-500 dark:text-slate-400">
                        Halaman {{ currentPage }} dari {{ lastPage }} · {{ total.toLocaleString("id-ID") }} hasil filter
                    </p>
                    <div class="flex gap-2">
                        <Button type="button" size="small" label="Sebelumnya" icon="pi pi-chevron-left" severity="secondary" outlined :disabled="currentPage <= 1 || loading" @click="changePage(currentPage - 1)" />
                        <Button type="button" size="small" label="Berikutnya" icon="pi pi-chevron-right" icon-pos="right" severity="secondary" outlined :disabled="currentPage >= lastPage || loading" @click="changePage(currentPage + 1)" />
                    </div>
                </div>
                <Message v-if="tableError" severity="error" :closable="false" class="m-4">{{ tableError }}</Message>
            </section>

            <FormField v-if="form.selection_mode === 'selected'" label="Penerima terpilih" :error="form.errors.selected_ids">
                <p class="rounded-xl bg-slate-50 px-3 py-2 text-sm font-semibold text-slate-700 dark:bg-slate-950/40 dark:text-slate-200">
                    {{ selectedIds.size.toLocaleString("id-ID") }} karyawan dipilih. Pilihan tersimpan saat berpindah halaman.
                </p>
            </FormField>

            <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                <Button type="button" label="Batal" severity="secondary" text @click="close" />
                <Button
                    type="submit"
                    :label="targetCount ? `Kirim ke ${targetCount.toLocaleString('id-ID')} karyawan` : 'Kirim notifikasi'"
                    icon="pi pi-send"
                    :loading="form.processing"
                    :disabled="!canSubmit"
                />
            </div>
        </form>

        <div v-if="campaigns.length" class="mt-8 border-t border-slate-200 pt-5 dark:border-slate-800">
            <h3 class="text-sm font-extrabold text-slate-950 dark:text-white">Pengiriman terbaru</h3>
            <div class="mt-3 max-h-72 space-y-2 overflow-y-auto pr-1">
                <article
                    v-for="campaign in campaigns"
                    :key="campaign.id"
                    class="rounded-xl border border-slate-200 p-3 dark:border-slate-800"
                >
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p class="truncate text-sm font-bold text-slate-900 dark:text-white">{{ campaign.title }}</p>
                            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">
                                {{ formatDate(campaign.created_at) }} · {{ campaign.target_count.toLocaleString("id-ID") }} penerima
                                · {{ campaign.pushed_count.toLocaleString("id-ID") }} push berhasil
                            </p>
                        </div>
                        <Tag :value="statusLabel(campaign.status)" :severity="statusSeverity(campaign.status)" rounded />
                    </div>
                </article>
            </div>
        </div>
    </Dialog>
</template>
