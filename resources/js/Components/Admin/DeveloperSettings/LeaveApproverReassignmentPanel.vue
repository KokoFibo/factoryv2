<script setup>
import { computed, ref, watch } from "vue";
import { useForm } from "@inertiajs/vue3";
import AutoComplete from "primevue/autocomplete";
import Button from "primevue/button";
import Message from "primevue/message";
import Select from "primevue/select";
import Textarea from "primevue/textarea";
import FormField from "@/Components/Admin/FormField.vue";

const props = defineProps({
    assignments: { type: Object, required: true },
});

const form = useForm({
    role_type: "manager",
    old_nip: null,
    replacement_nip: "",
    reason: "",
});
const replacement = ref(null);
const replacementSuggestions = ref([]);
const replacementLoading = ref(false);
const oldApproverOptions = computed(() => (props.assignments[form.role_type] || []).map((item) => ({
    ...item,
    label: `${item.nip} - ${item.name} · ${item.assigned_employee_count} karyawan · ${item.pending_request_count} pending`,
})));
const selectedOldApprover = computed(() => oldApproverOptions.value.find(
    (item) => Number(item.nip) === Number(form.old_nip),
) ?? null);
const replacementValue = computed({
    get: () => replacement.value,
    set: (value) => {
        replacement.value = value;
    },
});

async function searchReplacement(event) {
    const query = String(event.query ?? "").trim();
    replacementLoading.value = true;

    try {
        const response = await fetch(
            `${route("admin.developer-settings.leave-approvers.options")}?${new URLSearchParams({ search: query })}`,
            {
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                },
                credentials: "same-origin",
            },
        );
        replacementSuggestions.value = response.ok ? await response.json() : [];
    } finally {
        replacementLoading.value = false;
    }
}

function submit() {
    form.replacement_nip = replacement.value?.nip ?? "";
    form.post(route("admin.developer-settings.leave-approvers.reassign"), {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            replacement.value = null;
            replacementSuggestions.value = [];
        },
    });
}

watch(
    () => form.role_type,
    () => {
        form.old_nip = null;
        replacement.value = null;
        replacementSuggestions.value = [];
        form.clearErrors();
    },
);
</script>

<template>
    <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
        <template #title>
            <div class="px-1">
                <h2 class="text-base font-bold text-slate-950 dark:text-white">Manager dan Supervisor Cuti Saat Ini</h2>
                <p class="mt-1 max-w-3xl text-xs leading-5 text-slate-500 dark:text-slate-400">
                    Daftar berikut menunjukkan approver yang masih digunakan, jumlah karyawan, dan request pending.
                    Pilih approver lama dari daftar saat melakukan pemindahan.
                </p>
            </div>
        </template>
        <template #content>
            <div class="grid gap-4 lg:grid-cols-2">
                <section class="rounded-xl border border-slate-200 p-4 dark:border-slate-800">
                    <div class="flex items-center justify-between gap-3">
                        <h3 class="text-sm font-extrabold text-slate-950 dark:text-white">Manager</h3>
                        <Tag severity="info">{{ assignments.manager.length }} NIP</Tag>
                    </div>
                    <div class="mt-3 max-h-72 space-y-2 overflow-y-auto pr-1">
                        <article
                            v-for="item in assignments.manager"
                            :key="`manager-${item.nip}`"
                            class="rounded-lg bg-slate-50 p-3 dark:bg-slate-950/40"
                        >
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-bold text-slate-900 dark:text-white">{{ item.name }}</p>
                                    <p class="text-xs text-slate-500 dark:text-slate-400">NIP {{ item.nip }}</p>
                                </div>
                                <Tag v-if="item.also_supervisor" value="Juga Supervisor" severity="warn" />
                            </div>
                            <p class="mt-2 text-xs text-slate-600 dark:text-slate-300">
                                {{ item.assigned_employee_count.toLocaleString("id-ID") }} karyawan ·
                                {{ item.pending_request_count.toLocaleString("id-ID") }} request pending
                            </p>
                        </article>
                        <p v-if="!assignments.manager.length" class="py-6 text-center text-sm text-slate-400">
                            Belum ada Manager Cuti.
                        </p>
                    </div>
                </section>

                <section class="rounded-xl border border-slate-200 p-4 dark:border-slate-800">
                    <div class="flex items-center justify-between gap-3">
                        <h3 class="text-sm font-extrabold text-slate-950 dark:text-white">Supervisor</h3>
                        <Tag severity="success">{{ assignments.supervisor.length }} NIP</Tag>
                    </div>
                    <div class="mt-3 max-h-72 space-y-2 overflow-y-auto pr-1">
                        <article
                            v-for="item in assignments.supervisor"
                            :key="`supervisor-${item.nip}`"
                            class="rounded-lg bg-slate-50 p-3 dark:bg-slate-950/40"
                        >
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-bold text-slate-900 dark:text-white">{{ item.name }}</p>
                                    <p class="text-xs text-slate-500 dark:text-slate-400">NIP {{ item.nip }}</p>
                                </div>
                                <Tag v-if="item.also_manager" value="Juga Manager" severity="warn" />
                            </div>
                            <p class="mt-2 text-xs text-slate-600 dark:text-slate-300">
                                {{ item.assigned_employee_count.toLocaleString("id-ID") }} karyawan ·
                                {{ item.pending_request_count.toLocaleString("id-ID") }} request pending
                            </p>
                        </article>
                        <p v-if="!assignments.supervisor.length" class="py-6 text-center text-sm text-slate-400">
                            Belum ada Supervisor Cuti.
                        </p>
                    </div>
                </section>
            </div>

            <div class="my-6 border-t border-slate-200 dark:border-slate-800" />

            <form class="grid gap-4 lg:grid-cols-2" @submit.prevent="submit">
                <FormField label="Jenis approver" :error="form.errors.role_type" required>
                    <Select
                        v-model="form.role_type"
                        :options="[
                            { value: 'manager', label: 'Manager' },
                            { value: 'supervisor', label: 'Supervisor' },
                        ]"
                        option-label="label"
                        option-value="value"
                        fluid
                    />
                </FormField>
                <FormField
                    label="Approver lama"
                    :error="form.errors.old_nip"
                    hint="Pilih dari Manager/Supervisor yang masih memiliki assignment atau request pending."
                    required
                >
                    <Select
                        v-model="form.old_nip"
                        :options="oldApproverOptions"
                        option-label="label"
                        option-value="nip"
                        filter
                        fluid
                    />
                </FormField>
                <FormField
                    label="Karyawan pengganti"
                    :error="form.errors.replacement_nip"
                    hint="Cari NIP atau nama. Manager/Supervisor lain dan seluruh karyawan aktif dapat dipilih."
                    required
                >
                    <AutoComplete
                        v-model="replacementValue"
                        :suggestions="replacementSuggestions"
                        option-label="label"
                        :loading="replacementLoading"
                        force-selection
                        fluid
                        @complete="searchReplacement"
                    />
                </FormField>
                <FormField label="Alasan pemindahan" :error="form.errors.reason">
                    <Textarea v-model="form.reason" rows="2" auto-resize fluid />
                </FormField>

                <div
                    v-if="selectedOldApprover"
                    class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 lg:col-span-2"
                >
                    Assignment yang dipindahkan dari <strong>{{ selectedOldApprover.name }} ({{ selectedOldApprover.nip }})</strong>:
                    {{ selectedOldApprover.assigned_employee_count.toLocaleString("id-ID") }} karyawan dan
                    {{ selectedOldApprover.pending_request_count.toLocaleString("id-ID") }} request pending.
                </div>

                <Message
                    v-if="form.errors.leave_manager_nip || form.errors.leave_supervisor_nip || form.errors.roles"
                    severity="error"
                    :closable="false"
                    class="lg:col-span-2"
                >
                    {{ form.errors.leave_manager_nip || form.errors.leave_supervisor_nip || form.errors.roles }}
                </Message>

                <div class="rounded-xl border border-sky-200 bg-sky-50 p-4 text-xs leading-5 text-sky-800 lg:col-span-2">
                    Role pengganti langsung diubah menjadi 4 untuk Manager atau 3 untuk Supervisor. Role approver lama
                    dihitung ulang menjadi 1 jika tidak lagi memiliki assignment Manager/Supervisor.
                    Jika pengganti sebelumnya adalah bawahan approver lama, assignment untuk dirinya sendiri dikosongkan.
                </div>

                <div class="flex justify-end lg:col-span-2">
                    <Button
                        type="submit"
                        label="Pindahkan assignment"
                        icon="pi pi-arrow-right-arrow-left"
                        severity="success"
                        :loading="form.processing"
                        :disabled="!form.old_nip || !replacement"
                    />
                </div>
            </form>
        </template>
    </Card>
</template>
