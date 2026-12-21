<script setup>
import { computed, ref } from "vue";
import { Head, Link, useForm, router, usePage } from "@inertiajs/vue3";
import { useConfirm } from "primevue/useconfirm";
import AdminLayout from "@/Layouts/AdminLayout.vue";
import PageHeader from "@/Components/Admin/PageHeader.vue";
import StatCard from "@/Components/Admin/StatCard.vue";
import FormField from "@/Components/Admin/FormField.vue";
import EmptyState from "@/Components/Admin/EmptyState.vue";

const props = defineProps({
    periods: { type: Object, required: true },
    stats: { type: Object, required: true },
});

const confirm = useConfirm();
const page = usePage();
const dialogVisible = ref(false);
const currency = new Intl.NumberFormat("id-ID", {
    style: "currency",
    currency: "IDR",
    maximumFractionDigits: 0,
});

const now = new Date();
const periodName = new Intl.DateTimeFormat("id-ID", { month: "long", year: "numeric" }).format(now);
const firstDay = new Date(now.getFullYear(), now.getMonth(), 1).toISOString().slice(0, 10);
const lastDay = new Date(now.getFullYear(), now.getMonth() + 1, 0).toISOString().slice(0, 10);
const payDay = new Date(now.getFullYear(), now.getMonth() + 1, 25).toISOString().slice(0, 10);

const form = useForm({
    name: `Payroll ${periodName}`,
    period_month: `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, "0")}`,
    start_date: firstDay,
    end_date: lastDay,
    pay_date: payDay,
    notes: "",
});

const canCreate = computed(() => props.stats.activeEmployees > 0);
const canMutate = computed(() => (
    Number(page.props.auth?.user?.role) >= 7
    || !page.props.auth?.can?.mutationLocked
));

function openCreate() {
    form.clearErrors();
    dialogVisible.value = true;
}

function syncPeriodMonth() {
    const [year, month] = form.period_month.split("-").map(Number);
    const periodDate = new Date(year, month - 1, 1);
    const endDate = new Date(year, month, 0);
    form.name = `Payroll ${new Intl.DateTimeFormat("id-ID", { month: "long", year: "numeric" }).format(periodDate)}`;
    form.start_date = periodDate.toISOString().slice(0, 10);
    form.end_date = endDate.toISOString().slice(0, 10);
    form.pay_date = new Date(year, month, 25).toISOString().slice(0, 10);
}

function save() {
    form.post(route("admin.payroll.store"), {
        onSuccess: () => {
            dialogVisible.value = false;
        },
    });
}

function removePeriod(period) {
    confirm.require({
        message: `Hapus periode ${period.name}? Seluruh item payroll draft akan dihapus.`,
        header: "Hapus periode payroll?",
        icon: "pi pi-exclamation-triangle",
        rejectLabel: "Batal",
        acceptLabel: "Hapus",
        rejectClass: "p-button-secondary p-button-outlined",
        acceptClass: "p-button-danger",
        accept: () => router.delete(route("admin.payroll.destroy", period.id)),
    });
}

function goToPage(page) {
    router.get(route("admin.payroll.index"), { page }, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
}

function onPage(event) {
    goToPage(event.page + 1);
}

function statusSeverity(status) {
    return { draft: "secondary", processed: "info", paid: "success" }[status] || "secondary";
}

function formatDate(value) {
    if (!value) {
        return "-";
    }

    return new Intl.DateTimeFormat("id-ID", {
        day: "numeric",
        month: "short",
        year: "numeric",
    }).format(new Date(`${value}T00:00:00`));
}
</script>

<template>
    <Head title="Payroll" />

    <AdminLayout>
        <div class="space-y-6">
            <PageHeader
                title="Payroll"
                description="Buat periode, hitung komponen gaji karyawan aktif, proses, lalu tandai pembayaran."
                eyebrow="Operasi penggajian"
            >
                <template #actions>
                    <Button v-if="canMutate" label="Buat periode" icon="pi pi-plus" severity="danger" :disabled="!canCreate" @click="openCreate" />
                </template>
            </PageHeader>

            <Message v-if="!canCreate" severity="warn" :closable="false">
                Belum ada karyawan aktif. Import atau aktifkan karyawan sebelum membuat periode payroll.
            </Message>

            <div class="grid grid-cols-2 gap-3 sm:gap-4 xl:grid-cols-4">
                <StatCard label="Karyawan Aktif" :value="stats.activeEmployees.toLocaleString('id-ID')" description="PKWT dan PKWTT" icon="pi pi-users" tone="brand" />
                <StatCard label="Periode Draft" :value="stats.draftPeriods.toLocaleString('id-ID')" description="Belum diproses" icon="pi pi-file-edit" tone="amber" />
                <StatCard label="Diproses" :value="stats.processedPeriods.toLocaleString('id-ID')" description="Siap dibayarkan" icon="pi pi-check-circle" tone="sky" />
                <StatCard label="Dibayar Tahun Ini" :value="currency.format(stats.paidThisYear)" description="Total bersih payroll" icon="pi pi-wallet" tone="emerald" />
            </div>

            <Card class="overflow-hidden border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                <template #title>
                    <div class="px-1">
                        <h2 class="text-base font-bold text-slate-950 dark:text-white">Riwayat periode payroll</h2>
                        <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">{{ periods.total.toLocaleString("id-ID") }} periode tercatat</p>
                    </div>
                </template>
                <template #content>
                    <div class="space-y-3 sm:hidden">
                        <EmptyState
                            v-if="!periods.data.length"
                            title="Belum ada periode payroll"
                            description="Buat periode pertama setelah data karyawan tersedia."
                            icon="pi pi-wallet"
                        />

                        <template v-else>
                            <article
                                v-for="period in periods.data"
                                :key="period.id"
                                class="overflow-hidden rounded-2xl border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900"
                            >
                                <div class="p-4">
                                    <div class="flex items-start justify-between gap-3">
                                        <div class="min-w-0">
                                            <h3 class="break-words font-bold leading-6 text-slate-950 dark:text-white">{{ period.name }}</h3>
                                            <p class="mt-1 text-xs leading-5 text-slate-500 dark:text-slate-400">
                                                {{ period.period_month }} · {{ period.items_count }} karyawan
                                            </p>
                                        </div>
                                        <Tag :severity="statusSeverity(period.status)">{{ period.status_label }}</Tag>
                                    </div>

                                    <dl class="mt-4 grid grid-cols-2 gap-3 rounded-xl bg-slate-50 p-3 text-sm dark:bg-slate-950/40">
                                        <div class="col-span-2">
                                            <dt class="text-xs font-medium text-slate-500 dark:text-slate-400">Rentang</dt>
                                            <dd class="mt-1 font-semibold text-slate-800 dark:text-slate-100">
                                                {{ formatDate(period.start_date) }} – {{ formatDate(period.end_date) }}
                                            </dd>
                                        </div>
                                        <div>
                                            <dt class="text-xs font-medium text-slate-500 dark:text-slate-400">Tanggal bayar</dt>
                                            <dd class="mt-1 font-semibold text-slate-800 dark:text-slate-100">{{ formatDate(period.pay_date) }}</dd>
                                        </div>
                                        <div>
                                            <dt class="text-xs font-medium text-slate-500 dark:text-slate-400">Total bersih</dt>
                                            <dd class="mt-1 break-words font-extrabold text-emerald-700 dark:text-emerald-300">{{ currency.format(period.total_net) }}</dd>
                                        </div>
                                    </dl>
                                </div>

                                <div class="flex items-center gap-2 border-t border-slate-200 bg-slate-50/70 p-3 dark:border-slate-800 dark:bg-slate-950/40">
                                    <Link :href="route('admin.payroll.show', period.id)" class="min-w-0 flex-1">
                                        <Button label="Lihat payroll" icon="pi pi-eye" severity="secondary" outlined class="h-11 w-full" />
                                    </Link>
                                    <Button
                                        v-if="canMutate && period.status === 'draft'"
                                        icon="pi pi-trash"
                                        severity="danger"
                                        outlined
                                        class="!h-11 !w-11"
                                        :aria-label="`Hapus ${period.name}`"
                                        @click="removePeriod(period)"
                                    />
                                </div>
                            </article>

                            <div v-if="periods.last_page > 1" class="flex items-center justify-between gap-3 pt-1">
                                <Button
                                    label="Sebelumnya"
                                    icon="pi pi-chevron-left"
                                    size="small"
                                    severity="secondary"
                                    outlined
                                    class="h-11"
                                    :disabled="periods.current_page <= 1"
                                    @click="goToPage(periods.current_page - 1)"
                                />
                                <span class="whitespace-nowrap text-xs font-medium text-slate-500 dark:text-slate-400">
                                    {{ periods.current_page }} / {{ periods.last_page }}
                                </span>
                                <Button
                                    label="Berikutnya"
                                    icon="pi pi-chevron-right"
                                    icon-pos="right"
                                    size="small"
                                    severity="secondary"
                                    outlined
                                    class="h-11"
                                    :disabled="periods.current_page >= periods.last_page"
                                    @click="goToPage(periods.current_page + 1)"
                                />
                            </div>
                        </template>
                    </div>

                    <div class="hidden sm:block">
                        <DataTable :value="periods.data" :paginator="true" :rows="periods.per_page" :total-records="periods.total" :first="(periods.current_page - 1) * periods.per_page" :lazy="true" @page="onPage">
                            <template #empty>
                                <EmptyState title="Belum ada periode payroll" description="Buat periode pertama setelah data karyawan tersedia." icon="pi pi-wallet" />
                            </template>
                            <Column field="name" header="Periode" style="min-width: 220px">
                                <template #body="{ data }">
                                    <p class="font-semibold text-slate-900 dark:text-white">{{ data.name }}</p>
                                    <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ data.period_month }} · {{ data.items_count }} karyawan</p>
                                </template>
                            </Column>
                            <Column header="Rentang" style="min-width: 190px">
                                <template #body="{ data }">{{ data.start_date }} → {{ data.end_date }}</template>
                            </Column>
                            <Column field="pay_date" header="Bayar" style="min-width: 120px" />
                            <Column header="Status" style="min-width: 110px">
                                <template #body="{ data }"><Tag :severity="statusSeverity(data.status)">{{ data.status_label }}</Tag></template>
                            </Column>
                            <Column field="total_gross" header="Bruto" style="min-width: 145px">
                                <template #body="{ data }">{{ currency.format(data.total_gross) }}</template>
                            </Column>
                            <Column field="total_deductions" header="Potongan" style="min-width: 145px">
                                <template #body="{ data }">{{ currency.format(data.total_deductions) }}</template>
                            </Column>
                            <Column field="total_net" header="Bersih" style="min-width: 145px">
                                <template #body="{ data }"><span class="font-bold text-slate-900 dark:text-white">{{ currency.format(data.total_net) }}</span></template>
                            </Column>
                            <Column header="Aksi" style="width: 110px">
                                <template #body="{ data }">
                                    <div class="flex justify-end gap-1">
                                        <Link :href="route('admin.payroll.show', data.id)">
                                            <Button icon="pi pi-eye" text rounded severity="secondary" aria-label="Lihat payroll" />
                                        </Link>
                                        <Button v-if="canMutate && data.status === 'draft'" icon="pi pi-trash" text rounded severity="danger" aria-label="Hapus payroll" @click="removePeriod(data)" />
                                    </div>
                                </template>
                            </Column>
                        </DataTable>
                    </div>
                </template>
            </Card>
        </div>

        <Dialog v-model:visible="dialogVisible" modal header="Buat periode payroll" class="w-full max-w-xl">
            <form class="space-y-4" @submit.prevent="save">
                <FormField label="Nama Periode" :error="form.errors.name" required>
                    <InputText v-model="form.name" class="w-full" />
                </FormField>
                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField label="Bulan Payroll" :error="form.errors.period_month" required>
                        <InputText v-model="form.period_month" type="month" class="w-full" @change="syncPeriodMonth" />
                    </FormField>
                    <FormField label="Tanggal Bayar" :error="form.errors.pay_date" required>
                        <InputText v-model="form.pay_date" type="date" class="w-full" />
                    </FormField>
                </div>
                <FormField label="Catatan" :error="form.errors.notes">
                    <Textarea v-model="form.notes" rows="3" class="w-full" />
                </FormField>
                <Message severity="info" :closable="false">
                    Sistem akan menghitung gaji pokok, gaji tetap, overtime, tunjangan, bonus, BPJS, dan potongan untuk seluruh karyawan aktif.
                </Message>
                <div class="flex justify-end gap-2">
                    <Button type="button" label="Batal" severity="secondary" text @click="dialogVisible = false" />
                    <Button type="submit" label="Buat dan hitung" icon="pi pi-calculator" severity="danger" :loading="form.processing" />
                </div>
            </form>
        </Dialog>
    </AdminLayout>
</template>
