<script setup>
import EmptyState from "@/Components/Admin/EmptyState.vue";

defineProps({
    visible: { type: Boolean, required: true },
    audit: { type: Object, required: true },
});

const emit = defineEmits(["update:visible"]);
</script>

<template>
    <Dialog
        :visible="visible"
        modal
        header="Cek Nomor Rekening Karyawan"
        class="w-full max-w-6xl"
        @update:visible="emit('update:visible', $event)"
    >
        <div class="space-y-5">
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <div class="rounded-2xl border border-rose-200 bg-rose-50/70 p-4 dark:border-rose-500/20 dark:bg-rose-500/5">
                    <p class="text-xs font-semibold uppercase tracking-[0.08em] text-rose-700 dark:text-rose-300">Belum punya rekening</p>
                    <p class="mt-2 text-3xl font-extrabold text-rose-800 dark:text-rose-200">{{ audit.missing_count }}</p>
                </div>
                <div class="rounded-2xl border border-amber-200 bg-amber-50/70 p-4 dark:border-amber-500/20 dark:bg-amber-500/5">
                    <p class="text-xs font-semibold uppercase tracking-[0.08em] text-amber-700 dark:text-amber-300">Rekening duplikat</p>
                    <p class="mt-2 text-3xl font-extrabold text-amber-800 dark:text-amber-200">{{ audit.duplicate_employee_count }}</p>
                </div>
                <div class="rounded-2xl border border-sky-200 bg-sky-50/70 p-4 dark:border-sky-500/20 dark:bg-sky-500/5">
                    <p class="text-xs font-semibold uppercase tracking-[0.08em] text-sky-700 dark:text-sky-300">BRI bukan 15 digit</p>
                    <p class="mt-2 text-3xl font-extrabold text-sky-800 dark:text-sky-200">{{ audit.invalid_bri_count }}</p>
                </div>
            </div>

            <DataTable
                :value="audit.employees"
                paginator
                :rows="10"
                :rows-per-page-options="[10, 25, 50]"
                scrollable
            >
                <template #empty>
                    <EmptyState
                        title="Nomor rekening sudah lengkap"
                        description="Tidak ada nomor rekening kosong, duplikat, atau BRI yang tidak berisi 15 digit."
                        icon="pi pi-check-circle"
                    />
                </template>
                <Column header="Karyawan" frozen style="min-width: 220px">
                    <template #body="{ data }">
                        <p class="font-semibold text-slate-900 dark:text-white">{{ data.employee_name }}</p>
                        <p class="mt-0.5 text-xs text-slate-500">{{ data.nip }} · {{ data.company_name }}</p>
                    </template>
                </Column>
                <Column field="bank_name" header="Bank" style="min-width: 110px" />
                <Column header="Nomor Rekening" style="min-width: 190px">
                    <template #body="{ data }">
                        <span class="font-mono text-xs">{{ data.account_number || "Belum diisi" }}</span>
                    </template>
                </Column>
                <Column header="Temuan" style="min-width: 260px">
                    <template #body="{ data }">
                        <div class="flex flex-wrap gap-1">
                            <Tag
                                v-for="issue in data.issues"
                                :key="issue.code"
                                :severity="issue.code === 'missing' ? 'danger' : issue.code === 'duplicate' ? 'warn' : 'info'"
                            >
                                {{ issue.label }}
                            </Tag>
                        </div>
                    </template>
                </Column>
            </DataTable>
        </div>
    </Dialog>
</template>
