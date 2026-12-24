<script setup>
import { computed, ref, watch } from "vue";
import { router } from "@inertiajs/vue3";
import Button from "primevue/button";
import Dialog from "primevue/dialog";
import Message from "primevue/message";
import Select from "primevue/select";

const props = defineProps({
    visible: { type: Boolean, default: false },
    employee: { type: Object, required: true },
    destinations: { type: Object, default: () => ({}) },
});
const emit = defineEmits(["update:visible"]);

const targetTenant = ref("");
const preflight = ref(null);
const loading = ref(false);
const submitting = ref(false);
const error = ref("");
const supervisorNip = ref(null);
const managerNip = ref(null);
const confirmation = ref("");
const operation = ref(null);
let pollTimer = null;

const destinationOptions = computed(() => Object.entries(props.destinations).map(([value, option]) => ({
    value,
    label: option.label,
})));
const approverOptions = computed(() => (preflight.value?.target_approvers || []).map((item) => ({
    value: item.nip,
    label: `${item.nip} · ${item.nama}`,
})));
const canSubmit = computed(() => (
    preflight.value?.eligible
    && confirmation.value.trim() === props.employee.nama
    && !submitting.value
));

watch(() => props.visible, (visible) => {
    if (!visible) {
        stopPolling();
    }
});

function xsrfToken() {
    return decodeURIComponent(
        document.cookie
            .split("; ")
            .find((cookie) => cookie.startsWith("XSRF-TOKEN="))
            ?.split("=")
            .slice(1)
            .join("=") ?? "",
    );
}

function requestHeaders() {
    return {
        Accept: "application/json",
        "Content-Type": "application/json",
        "X-Requested-With": "XMLHttpRequest",
        "X-XSRF-TOKEN": xsrfToken(),
    };
}

async function runPreflight() {
    preflight.value = null;
    error.value = "";
    supervisorNip.value = null;
    managerNip.value = null;

    if (!targetTenant.value) {
        return;
    }

    loading.value = true;

    try {
        const response = await fetch(
            route("admin.employees.migration.preflight", { karyawan: props.employee.uuid }),
            {
                method: "POST",
                credentials: "same-origin",
                headers: requestHeaders(),
                body: JSON.stringify({ target_tenant: targetTenant.value }),
            },
        );
        const payload = await response.json().catch(() => ({}));

        if (!response.ok) {
            throw new Error(payload.message || "Preflight migrasi gagal.");
        }

        preflight.value = payload;
    } catch (exception) {
        error.value = exception.message;
    } finally {
        loading.value = false;
    }
}

async function submitMigration() {
    if (!canSubmit.value) {
        return;
    }

    submitting.value = true;
    error.value = "";

    try {
        const response = await fetch(
            route("admin.employees.migration.store", { karyawan: props.employee.uuid }),
            {
                method: "POST",
                credentials: "same-origin",
                headers: requestHeaders(),
                body: JSON.stringify({
                    target_tenant: targetTenant.value,
                    supervisor_nip: supervisorNip.value,
                    manager_nip: managerNip.value,
                }),
            },
        );
        const payload = await response.json().catch(() => ({}));

        if (!response.ok) {
            throw new Error(payload.message || "Migrasi gagal dijadwalkan.");
        }

        operation.value = payload.operation;
        schedulePolling();
    } catch (exception) {
        error.value = exception.message;
        submitting.value = false;
    }
}

function schedulePolling() {
    stopPolling();
    pollTimer = window.setInterval(pollStatus, 1200);
    pollStatus();
}

function stopPolling() {
    if (pollTimer !== null) {
        window.clearInterval(pollTimer);
        pollTimer = null;
    }
}

async function pollStatus() {
    if (!operation.value?.operation_id) {
        return;
    }

    try {
        const response = await fetch(
            route("admin.employee-migrations.status", { operation: operation.value.operation_id }),
            {
                credentials: "same-origin",
                headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" },
            },
        );
        const payload = await response.json();

        if (!response.ok) {
            throw new Error(payload.message || "Status migrasi tidak dapat dibaca.");
        }

        operation.value = payload;

        if (["completed", "rolled_back"].includes(payload.status)) {
            stopPolling();
            submitting.value = false;
            emit("update:visible", false);
            router.visit(route("admin.employee-migrations.index"));
        } else if (["failed", "needs_attention"].includes(payload.status)) {
            stopPolling();
            submitting.value = false;
            error.value = payload.error_message || "Migrasi gagal.";
        }
    } catch (exception) {
        stopPolling();
        submitting.value = false;
        error.value = exception.message;
    }
}
</script>

<template>
    <Dialog
        :visible="visible"
        header="Migrasi Karyawan"
        modal
        :style="{ width: 'min(96vw, 780px)' }"
        @update:visible="emit('update:visible', $event)"
    >
        <div class="grid gap-4 pt-2">
            <Message v-if="error" severity="error" :closable="false">{{ error }}</Message>
            <Message severity="warn" :closable="false">
                Data sumber akan diarsipkan, user Presensi dipindahkan, dan NIP karyawan berubah menjadi NIP baru
                di tenant tujuan. Rollback hanya dapat dilakukan selama data tujuan belum berubah.
            </Message>

            <label v-if="!operation" class="grid gap-2">
                <span class="text-xs font-semibold">Database tujuan</span>
                <Select
                    v-model="targetTenant"
                    :options="destinationOptions"
                    option-label="label"
                    option-value="value"
                    placeholder="Pilih tenant tujuan"
                    fluid
                    @change="runPreflight"
                />
            </label>

            <div v-if="loading" class="flex items-center gap-2 text-sm text-slate-500">
                <i class="pi pi-spin pi-spinner" /> Menyiapkan preflight...
            </div>

            <template v-if="preflight">
                <div class="rounded-xl border border-slate-200 p-4 text-sm dark:border-slate-700">
                    <div class="grid gap-2 sm:grid-cols-2">
                        <p><strong>NIP sumber:</strong> {{ employee.nip }}</p>
                        <p><strong>NIP tujuan:</strong> {{ preflight.candidate_target_nip }}</p>
                        <p><strong>Bonus/potongan:</strong> {{ preflight.counts.payroll_adjustments }}</p>
                        <p><strong>Absensi:</strong> {{ preflight.counts.attendance_records }}</p>
                        <p><strong>Cuti:</strong> {{ preflight.counts.leave_requests }}</p>
                    </div>
                </div>

                <Message v-for="warning in preflight.warnings" :key="warning" severity="warn" :closable="false">
                    {{ warning }}
                </Message>
                <Message v-for="blocker in preflight.blockers" :key="blocker" severity="error" :closable="false">
                    {{ blocker }}
                </Message>

                <template v-if="preflight.eligible">
                    <div v-if="employee.leave_supervisor_nip !== null" class="grid gap-2">
                        <span class="text-xs font-semibold">Supervisor tujuan</span>
                        <Select v-model="supervisorNip" :options="approverOptions" filter fluid />
                    </div>
                    <div v-if="employee.leave_manager_nip !== null" class="grid gap-2">
                        <span class="text-xs font-semibold">Manager tujuan</span>
                        <Select v-model="managerNip" :options="approverOptions" filter fluid />
                    </div>

                    <label class="grid gap-2">
                        <span class="text-xs font-semibold">
                            Ketik nama lengkap <strong>{{ employee.nama }}</strong> untuk konfirmasi
                        </span>
                        <input
                            v-model="confirmation"
                            class="w-full rounded-lg border border-slate-300 bg-transparent px-3 py-2 text-sm"
                            autocomplete="off"
                        />
                    </label>
                </template>
            </template>

            <div v-if="operation" class="rounded-xl bg-slate-50 p-4 text-sm dark:bg-slate-900">
                Status: <strong>{{ operation.status }}</strong>
            </div>

            <div class="flex justify-end gap-2">
                <Button label="Tutup" severity="secondary" text :disabled="submitting" @click="emit('update:visible', false)" />
                <Button
                    label="Migrasikan Karyawan"
                    icon="pi pi-send"
                    severity="danger"
                    :disabled="!canSubmit || submitting || operation !== null"
                    :loading="submitting"
                    @click="submitMigration"
                />
            </div>
        </div>
    </Dialog>
</template>
