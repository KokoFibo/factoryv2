<script setup>
import { Head, Link, useForm, usePage } from "@inertiajs/vue3";
import { computed, ref } from "vue";
import Dialog from "primevue/dialog";
import InputText from "primevue/inputtext";
import Select from "primevue/select";
import Textarea from "primevue/textarea";
import AdminLayout from "@/Layouts/AdminLayout.vue";
import EmployeeFileGallery from "@/Components/Admin/EmployeeFileGallery.vue";
import EmployeeMigrationDialog from "@/Components/Admin/EmployeeMigrationDialog.vue";
import PageHeader from "@/Components/Admin/PageHeader.vue";

const props = defineProps({
    employee: { type: Object, required: true },
    salaryRestricted: { type: Boolean, default: false },
    files: { type: Array, default: () => [] },
    documentsError: { type: String, default: "" },
    employmentEvents: { type: Array, default: () => [] },
    canMutateEmployment: { type: Boolean, default: false },
    employeeMigration: { type: Object, default: () => ({ enabled: false, canMigrate: false, destinations: {}, activeOperation: null }) },
});

const page = usePage();
const reinstateDialog = ref(false);
const migrationDialog = ref(false);
const reinstateFeedback = ref(null);
const feedbackDismissed = ref(false);
const canMutate = computed(() => (
    Number(page.props.auth?.user?.role) >= 7
    || !page.props.auth?.can?.mutationLocked
));

const rupiah = new Intl.NumberFormat("id-ID", {
    style: "currency",
    currency: "IDR",
    maximumFractionDigits: 0,
});

function display(value) {
    return value === null || value === undefined || value === "" ? "-" : value;
}

function money(value) {
    return value === null || value === undefined ? "-" : rupiah.format(value);
}

function date(value) {
    if (!value) {
        return "-";
    }

    const [year, month, day] = value.split("-");

    return `${day}/${month}/${year}`;
}

function localToday() {
    const now = new Date();
    const year = now.getFullYear();
    const month = String(now.getMonth() + 1).padStart(2, "0");
    const day = String(now.getDate()).padStart(2, "0");

    return `${year}-${month}-${day}`;
}

const reinstateForm = useForm({
    new_email: "",
    target_status: "PKWT",
    active_from: localToday(),
    reason: "",
});
const reinstateDisplay = computed(() => (
    reinstateFeedback.value
    ?? (feedbackDismissed.value ? null : page.props.flash?.employment_feedback)
));

function openReinstate() {
    reinstateForm.clearErrors();
    reinstateFeedback.value = null;
    reinstateForm.new_email = props.employee.email || "";
    reinstateForm.target_status = "PKWT";
    reinstateForm.active_from = localToday();
    reinstateForm.reason = "";
    reinstateDialog.value = true;
}

function submitReinstate() {
    reinstateFeedback.value = null;
    feedbackDismissed.value = false;
    reinstateForm.post(route("admin.employees.reinstate", { karyawan: props.employee.uuid }), {
        preserveScroll: true,
        onSuccess: () => {
            reinstateDialog.value = false;
        },
        onError: (errors) => {
            reinstateFeedback.value = {
                type: "error",
                title: "Reinstate gagal",
                message: errors.reinstate
                    || errors.new_email
                    || errors.target_status
                    || errors.active_from
                    || "Periksa kembali data reinstate lalu coba lagi.",
            };
        },
    });
}

function dismissReinstateFeedback() {
    reinstateFeedback.value = null;
    feedbackDismissed.value = true;
}

</script>

<template>
    <Head :title="`Detail ${employee.nama}`" />

    <AdminLayout>
        <div class="space-y-6">
            <Message
                v-if="reinstateDisplay"
                :severity="reinstateDisplay.type"
                :closable="true"
                @close="dismissReinstateFeedback"
            >
                <div>
                    <p class="font-semibold">{{ reinstateDisplay.title }}</p>
                    <p class="mt-1 text-xs">{{ reinstateDisplay.message }}</p>
                </div>
            </Message>

            <PageHeader
                :title="employee.nama"
                :description="`${employee.nip} · ${employee.company || 'Factory'}`"
                eyebrow="Employee profile"
            >
                <template #actions>
                    <Link :href="route('admin.employees.index')">
                        <Button label="Kembali" icon="pi pi-arrow-left" severity="secondary" outlined />
                    </Link>
                    <Link v-if="canMutate" :href="route('admin.employees.edit', { karyawan: employee.uuid })">
                        <Button label="Edit Karyawan" icon="pi pi-pencil" />
                    </Link>
                    <Button
                        v-if="canMutateEmployment && employee.status_karyawan === 'Resigned'"
                        label="Reinstate"
                        icon="pi pi-user-plus"
                        severity="success"
                        @click="openReinstate"
                    />
                    <Button
                        v-if="employeeMigration.enabled && employeeMigration.canMigrate"
                        label="Migrasi Karyawan"
                        icon="pi pi-send"
                        severity="danger"
                        outlined
                        @click="migrationDialog = true"
                    />
                </template>
            </PageHeader>

            <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(340px,0.65fr)]">
                <div class="space-y-6">
                    <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                        <template #title>
                            <h2 class="px-1 text-base font-bold text-slate-950 dark:text-white">Data Pribadi</h2>
                        </template>
                        <template #content>
                            <dl class="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
                                <div><dt class="text-xs text-slate-400">Nama</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(employee.nama) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Email</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(employee.email) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">No. HP</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(employee.hp) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Tempat lahir</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(employee.tempat_lahir) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Tanggal lahir</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ date(employee.tanggal_lahir) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Gender</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(employee.gender) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Agama</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(employee.agama) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Etnis</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(employee.etnis) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Golongan darah</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(employee.golongan_darah) }}</dd></div>
                            </dl>
                        </template>
                    </Card>

                    <Card class="border border-sky-200/80 bg-sky-50/40 dark:border-sky-500/30 dark:bg-sky-500/5">
                        <template #title>
                            <div class="px-1">
                                <h2 class="text-base font-bold text-slate-950 dark:text-white">Pendidikan</h2>
                                <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">
                                    Riwayat pendidikan terakhir yang tercatat pada profil karyawan.
                                </p>
                            </div>
                        </template>
                        <template #content>
                            <dl class="grid gap-5 sm:grid-cols-3">
                                <div><dt class="text-xs text-slate-400">Pendidikan terakhir</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(employee.pendidikan) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Jurusan</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(employee.jurusan) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Sekolah/Kampus</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(employee.nama_kampus) }}</dd></div>
                            </dl>
                        </template>
                    </Card>

                    <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                        <template #title>
                            <h2 class="px-1 text-base font-bold text-slate-950 dark:text-white">Identitas & Alamat</h2>
                        </template>
                        <template #content>
                            <dl class="grid gap-5 sm:grid-cols-2">
                                <div><dt class="text-xs text-slate-400">Jenis identitas</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(employee.jenis_identitas) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Nomor identitas</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(employee.no_identitas) }}</dd></div>
                                <div class="sm:col-span-2"><dt class="text-xs text-slate-400">Alamat identitas</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(employee.alamat_identitas) }}</dd></div>
                                <div class="sm:col-span-2"><dt class="text-xs text-slate-400">Alamat tinggal</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(employee.alamat_tinggal_sekarang) }}</dd></div>
                            </dl>
                        </template>
                    </Card>

                    <EmployeeFileGallery
                        :employee="employee"
                        :files="files"
                        :error="documentsError"
                    />
                </div>

                <div class="space-y-6">
                    <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                        <template #title>
                            <h2 class="px-1 text-base font-bold text-slate-950 dark:text-white">Kepegawaian</h2>
                        </template>
                        <template #content>
                            <dl class="space-y-4">
                                <div><dt class="text-xs text-slate-400">NIP</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(employee.nip) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Status</dt><dd class="mt-1"><Tag severity="success">{{ display(employee.status_label) }}</Tag></dd></div>
                                <div><dt class="text-xs text-slate-400">Company</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(employee.company) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Directorate</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(employee.directorate) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Department</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(employee.department) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Jabatan</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(employee.jabatan) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Tanggal bergabung</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ date(employee.tanggal_bergabung) }}</dd></div>
                            </dl>
                        </template>
                    </Card>

                    <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                        <template #title>
                            <h2 class="px-1 text-base font-bold text-slate-950 dark:text-white">Payroll</h2>
                        </template>
                        <template #content>
                            <dl class="space-y-4">
                                <div><dt class="text-xs text-slate-400">Metode</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(employee.metode_penggajian) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Gaji pokok</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ salaryRestricted ? '••••••' : money(employee.gaji_pokok) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Gaji overtime</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ money(employee.gaji_overtime) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">THR</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ money(employee.thr_amount) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Periode THR</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(employee.thr_period) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Bank</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(employee.nama_bank) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Nomor rekening</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(employee.nomor_rekening) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">NPWP</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(employee.no_npwp) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">PTKP</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(employee.ptkp) }}</dd></div>
                            </dl>
                        </template>
                    </Card>
                </div>
            </div>

            <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                <template #title>
                    <div class="px-1">
                        <h2 class="text-base font-bold text-slate-950 dark:text-white">Riwayat Status & Masa Kerja</h2>
                        <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">
                            Snapshot periode kerja, penempatan, kompensasi, dan integrasi PresensiDB.
                        </p>
                    </div>
                </template>
                <template #content>
                    <div v-if="employmentEvents.length" class="divide-y divide-slate-100 dark:divide-slate-800">
                        <article v-for="event in employmentEvents" :key="event.id" class="grid gap-3 py-4 lg:grid-cols-[11rem_1fr_12rem]">
                            <div>
                                <p class="text-sm font-bold text-slate-900 dark:text-white">
                                    {{ event.event_type === 'reinstatement' ? 'Reinstate' : 'Perubahan Status' }}
                                </p>
                                <p class="mt-1 text-xs text-slate-400">{{ date(event.effective_at) }}</p>
                            </div>
                            <div>
                                <div class="flex flex-wrap items-center gap-2">
                                    <Tag :value="event.from_status || 'Baru'" severity="secondary" />
                                    <i class="pi pi-arrow-right text-xs text-slate-400" />
                                    <Tag :value="event.to_status" :severity="event.to_status === 'Blacklist' ? 'danger' : event.to_status === 'Resigned' ? 'warn' : 'success'" />
                                </div>
                                <p v-if="event.reason" class="mt-2 text-xs leading-5 text-slate-500 dark:text-slate-400">{{ event.reason }}</p>
                                <p class="mt-1 text-xs text-slate-400">
                                    Oleh {{ event.changed_by || '-' }} · {{ new Date(event.changed_at).toLocaleString('id-ID') }}
                                </p>
                            </div>
                            <div class="text-xs text-slate-500 dark:text-slate-400">
                                <p>Integrasi: {{ event.integration_status }}</p>
                            </div>
                        </article>
                    </div>
                    <p v-else class="py-8 text-center text-sm text-slate-400">Belum ada riwayat perubahan status.</p>
                </template>
            </Card>
        </div>

        <Dialog v-model:visible="reinstateDialog" header="Reinstate Karyawan" modal :style="{ width: 'min(94vw, 560px)' }">
            <form class="grid gap-4 pt-2 sm:grid-cols-2" @submit.prevent="submitReinstate">
                <Message
                    v-if="reinstateForm.errors.reinstate"
                    severity="error"
                    size="small"
                    :closable="false"
                    class="sm:col-span-2"
                >
                    {{ reinstateForm.errors.reinstate }}
                </Message>
                <label class="grid gap-2 sm:col-span-2">
                    <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Email baru</span>
                    <InputText v-model="reinstateForm.new_email" type="email" fluid />
                    <small v-if="reinstateForm.errors.new_email" class="text-red-600">{{ reinstateForm.errors.new_email }}</small>
                </label>
                <label class="grid gap-2">
                    <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Status baru</span>
                    <Select
                        v-model="reinstateForm.target_status"
                        :options="[{ value: 'PKWT', label: 'PKWT' }, { value: 'PKWTT', label: 'PKWTT' }]"
                        option-label="label"
                        option-value="value"
                        fluid
                    />
                    <small v-if="reinstateForm.errors.target_status" class="text-red-600">{{ reinstateForm.errors.target_status }}</small>
                </label>
                <label class="grid gap-2">
                    <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Mulai aktif</span>
                    <InputText v-model="reinstateForm.active_from" type="date" fluid />
                    <small v-if="reinstateForm.errors.active_from" class="text-red-600">{{ reinstateForm.errors.active_from }}</small>
                </label>
                <label class="grid gap-2 sm:col-span-2">
                    <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">Alasan reinstate</span>
                    <Textarea v-model="reinstateForm.reason" rows="3" auto-resize fluid />
                    <small v-if="reinstateForm.errors.reason" class="text-red-600">{{ reinstateForm.errors.reason }}</small>
                </label>
                <p class="rounded-xl bg-sky-50 p-3 text-xs leading-5 text-sky-700 sm:col-span-2">
                    NIP lama dipertahankan jika masih tersedia pada database company. Jika tidak, layanan PresensiDB menetapkan NIP baru dan payroll menyesuaikannya.
                </p>
                <div class="flex justify-end gap-2 sm:col-span-2">
                    <Button type="button" label="Batal" severity="secondary" text @click="reinstateDialog = false" />
                    <Button type="submit" label="Reinstate" icon="pi pi-check" :loading="reinstateForm.processing" />
                </div>
            </form>
        </Dialog>

        <EmployeeMigrationDialog
            v-model:visible="migrationDialog"
            :employee="employee"
            :destinations="employeeMigration.destinations"
        />

    </AdminLayout>
</template>
