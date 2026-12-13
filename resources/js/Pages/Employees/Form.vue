<script setup>
import { computed, reactive, ref } from "vue";
import { Head, Link, useForm } from "@inertiajs/vue3";
import AdminLayout from "@/Layouts/AdminLayout.vue";
import PageHeader from "@/Components/Admin/PageHeader.vue";
import FormField from "@/Components/Admin/FormField.vue";
import EmployeeFileGallery from "@/Components/Admin/EmployeeFileGallery.vue";

const props = defineProps({
    employee: { type: Object, default: null },
    salaryRestricted: { type: Boolean, default: false },
    files: { type: Array, default: () => [] },
    documentsError: { type: String, default: "" },
    options: { type: Object, required: true },
});

const editing = computed(() => Boolean(props.employee?.uuid));
const section = ref("pribadi");

const defaults = {
    nama: "",
    email: "",
    hp: "",
    telepon: "",
    tempat_lahir: "",
    tanggal_lahir: "",
    gender: "",
    status_pernikahan: "",
    golongan_darah: "",
    agama: "",
    etnis_id: null,
    jenis_identitas: "KTP",
    no_identitas: "",
    alamat_identitas: "",
    alamat_tinggal_sekarang: "",
    status_karyawan: "PKWT",
    tanggal_bergabung: "",
    tanggal_resigned: "",
    tanggal_blacklist: "",
    company_id: null,
    directorate_id: null,
    department_id: null,
    jabatan_id: null,
    job_grade_id: null,
    outsource: "OS",
    leave_supervisor_nip: "",
    leave_manager_nip: "",
    nama_bank: "",
    nomor_rekening: "",
    metode_penggajian: "monthly",
    gaji_pokok: null,
    gaji_tetap: null,
    gaji_overtime: null,
    gaji_shift_malam_satpam: null,
    thr_amount: null,
    thr_period: "",
    tunjangan_jabatan: null,
    tunjangan_bahasa: null,
    tunjangan_skill: null,
    tunjangan_lembur_sabtu: null,
    tunjangan_lama_kerja: null,
    tunjangan_housing: null,
    iuran_air: 0,
    denda: null,
    iuran_locker: null,
    gaji_bpjs: null,
    potongan_jht: false,
    potongan_jp: false,
    potongan_jkk: false,
    potongan_jkm: false,
    potongan_kesehatan: false,
    no_npwp: "",
    ptkp: "",
    nama_contact_darurat: "",
    nama_contact_darurat_2: "",
    contact_darurat_1: "",
    contact_darurat_2: "",
    hubungan_1: "",
    hubungan_2: "",
    tanggungan: null,
    pendidikan: "",
    jurusan: "",
    nama_kampus: "",
};

const initialData = reactive({
    ...defaults,
    ...(props.employee || {}),
});

const form = useForm({ ...initialData });

const emailChangeLocked = computed(() => (
    editing.value
    && (
        !["PKWT", "PKWTT", "Dirumahkan"].includes(props.employee?.status_karyawan)
        || !["PKWT", "PKWTT", "Dirumahkan"].includes(form.status_karyawan)
    )
));

const baseSalaryField = computed(() => (
    form.metode_penggajian === "hourly"
        ? {
            label: "Tarif per Jam",
            hint: "Nominal Rupiah untuk setiap jam kerja.",
        }
        : {
            label: "Gaji Pokok",
            hint: "Nominal Rupiah per bulan.",
        }
));

const isBriBank = computed(() => form.nama_bank === "BRI");
const isKtpIdentity = computed(() => form.jenis_identitas === "KTP");

function normalizeIdentityNumber(event) {
    if (!isKtpIdentity.value) {
        return;
    }

    const digits = String(event.target.value ?? "").replace(/\D/g, "").slice(0, 16);
    form.no_identitas = digits;
    event.target.value = digits;
}

function normalizeBankAccount(event) {
    if (!isBriBank.value) {
        return;
    }

    const digits = String(event.target.value ?? "").replace(/\D/g, "").slice(0, 15);
    form.nomor_rekening = digits;
    event.target.value = digits;
}

function normalizeNpwp(event) {
    const digits = String(event.target.value ?? "").replace(/\D/g, "").slice(0, 16);
    form.no_npwp = digits;
    event.target.value = digits;
}

const tabs = [
    { value: "pribadi", label: "Data Pribadi", icon: "pi pi-user" },
    { value: "identitas", label: "Identitas", icon: "pi pi-id-card" },
    { value: "kepegawaian", label: "Kepegawaian", icon: "pi pi-briefcase" },
    { value: "payroll", label: "Payroll", icon: "pi pi-wallet" },
];

const allowanceFields = [
    ["tunjangan_jabatan", "Tunjangan Jabatan"],
    ["tunjangan_bahasa", "Tunjangan Bahasa"],
    ["tunjangan_skill", "Tunjangan Skill"],
    ["tunjangan_lembur_sabtu", "Tunjangan Lembur Sabtu"],
    ["tunjangan_lama_kerja", "Tunjangan Lama Kerja"],
    ["tunjangan_housing", "Tunjangan Housing"],
];

const deductionFields = [
    ["potongan_jht", "Potongan JHT", "Jaminan Hari Tua"],
    ["potongan_jp", "Potongan JP", "Jaminan Pensiun"],
    ["potongan_jkk", "Potongan JKK", "Jaminan Kecelakaan Kerja"],
    ["potongan_jkm", "Potongan JKM", "Jaminan Kematian"],
    ["potongan_kesehatan", "Potongan Kesehatan", "Jaminan kesehatan"],
];

function submit() {
    const requiredFields = [
        ["company_id", "Company wajib dipilih."],
        ["directorate_id", "Directorate wajib dipilih."],
        ["department_id", "Department wajib dipilih."],
        ["jabatan_id", "Jabatan wajib dipilih."],
        ["metode_penggajian", "Metode penggajian wajib dipilih."],
        ...(canEditPayrollField("gaji_pokok")
            ? [["gaji_pokok", "Gaji pokok wajib diisi."]]
            : []),
        ["gaji_overtime", "Gaji overtime wajib diisi."],
    ];

    form.clearErrors(requiredFields.map(([field]) => field));
    const missingFields = requiredFields.filter(([field]) => (
        form[field] === null || form[field] === ""
    ));

    if (missingFields.length) {
        for (const [field, message] of missingFields) {
            form.setError(field, message);
        }

        const placementMissing = missingFields.some(([field]) => (
            ["company_id", "directorate_id", "department_id", "jabatan_id"].includes(field)
        ));
        section.value = placementMissing ? "kepegawaian" : "payroll";

        return;
    }

    if (editing.value) {
        form.put(route("admin.employees.update", props.employee.uuid));

        return;
    }

    form.post(route("admin.employees.store"));
}

function canEditPayrollField(field) {
    return !props.salaryRestricted || !["gaji_pokok", "gaji_tetap"].includes(field);
}
</script>

<template>
    <Head :title="editing ? 'Edit Karyawan' : 'Tambah Karyawan'" />

    <AdminLayout>
        <form class="space-y-6" @submit.prevent="submit">
            <PageHeader
                :title="editing ? 'Edit Karyawan' : 'Tambah Karyawan'"
                description="Lengkapi data personal, penempatan, dan komponen penggajian karyawan."
                eyebrow="Employee profile"
            >
                <template #actions>
                    <Link :href="route('admin.employees.index')">
                        <Button label="Kembali" icon="pi pi-arrow-left" severity="secondary" outlined />
                    </Link>
                </template>
            </PageHeader>

            <Message v-if="Object.keys(form.errors).length" severity="error" :closable="false">
                Periksa kembali kolom bertanda merah sebelum menyimpan.
            </Message>

            <nav class="grid grid-cols-2 gap-2 rounded-2xl border border-slate-200/80 bg-white p-2 shadow-sm dark:border-slate-800 dark:bg-slate-900 md:grid-cols-4" aria-label="Tahapan formulir">
                <Button
                    v-for="tab in tabs"
                    :key="tab.value"
                    type="button"
                    :label="tab.label"
                    :icon="tab.icon"
                    class="justify-start"
                    :severity="section === tab.value ? 'primary' : 'secondary'"
                    :text="section !== tab.value"
                    @click="section = tab.value"
                />
            </nav>

            <section v-show="section === 'pribadi'" class="space-y-6">
                <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                    <template #title>
                        <div class="px-1">
                            <h2 class="text-base font-bold text-slate-950 dark:text-white">Data Pribadi</h2>
                            <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">Informasi dasar, kelahiran, pendidikan, dan kontak darurat.</p>
                        </div>
                    </template>
                    <template #content>
                        <div class="space-y-7">
                            <div>
                                <h3 class="mb-4 text-sm font-bold text-slate-800 dark:text-slate-100">Informasi dasar</h3>
                                <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3">
                                    <FormField label="Nama Lengkap" :error="form.errors.nama" required class="lg:col-span-2">
                                        <InputText v-model="form.nama" placeholder="Nama lengkap karyawan" class="w-full" />
                                    </FormField>
                                    <FormField
                                        label="Email"
                                        :error="form.errors.email"
                                        :hint="emailChangeLocked ? 'Email hanya dapat diubah untuk status PKWT, PKWTT, atau Dirumahkan.' : ''"
                                    >
                                        <InputText v-model="form.email" type="email" placeholder="nama@perusahaan.com" class="w-full" :disabled="emailChangeLocked" />
                                    </FormField>
                                    <FormField label="No. HP" :error="form.errors.hp">
                                        <InputText v-model="form.hp" placeholder="08xxxxxxxxxx" class="w-full" />
                                    </FormField>
                                    <FormField label="Telepon" :error="form.errors.telepon">
                                        <InputText v-model="form.telepon" placeholder="Nomor telepon" class="w-full" />
                                    </FormField>
                                </div>
                            </div>

                            <Divider />

                            <div>
                                <h3 class="mb-4 text-sm font-bold text-slate-800 dark:text-slate-100">Kelahiran & gender</h3>
                                <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3">
                                    <FormField label="Tempat Lahir" :error="form.errors.tempat_lahir" required>
                                        <InputText v-model="form.tempat_lahir" placeholder="Kota kelahiran" class="w-full" />
                                    </FormField>
                                    <FormField label="Tanggal Lahir" :error="form.errors.tanggal_lahir" required>
                                        <InputText v-model="form.tanggal_lahir" type="date" class="w-full" />
                                    </FormField>
                                    <FormField label="Gender" :error="form.errors.gender" required>
                                        <Select v-model="form.gender" :options="options.genders" option-label="label" option-value="value" placeholder="Pilih gender" class="w-full" />
                                    </FormField>
                                </div>
                            </div>

                            <Divider />

                            <div>
                                <h3 class="mb-4 text-sm font-bold text-slate-800 dark:text-slate-100">Profil pribadi & pendidikan</h3>
                                <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3">
                                    <FormField label="Status Pernikahan" :error="form.errors.status_pernikahan">
                                        <Select v-model="form.status_pernikahan" :options="options.maritalStatuses" option-label="label" option-value="value" placeholder="Pilih status" class="w-full" />
                                    </FormField>
                                    <FormField label="Agama" :error="form.errors.agama">
                                        <Select v-model="form.agama" :options="options.religions" option-label="label" option-value="value" placeholder="Pilih agama" class="w-full" />
                                    </FormField>
                                    <FormField label="Etnis" :error="form.errors.etnis_id" required>
                                        <Select v-model="form.etnis_id" :options="options.etnis" option-label="label" option-value="value" filter placeholder="Pilih etnis" class="w-full" />
                                    </FormField>
                                    <FormField label="Golongan Darah" :error="form.errors.golongan_darah">
                                        <Select v-model="form.golongan_darah" :options="options.bloodTypes" option-label="label" option-value="value" placeholder="Pilih golongan" class="w-full" />
                                    </FormField>
                                    <FormField label="Pendidikan Terakhir" :error="form.errors.pendidikan" required>
                                        <Select v-model="form.pendidikan" :options="options.educations" option-label="label" option-value="value" placeholder="Pilih pendidikan" class="w-full" />
                                    </FormField>
                                    <FormField label="Nama Sekolah/Kampus" :error="form.errors.nama_kampus">
                                        <InputText v-model="form.nama_kampus" placeholder="Nama sekolah atau kampus" class="w-full" />
                                    </FormField>
                                    <FormField
                                        v-if="!['Tidak Bersekolah', 'SD', 'SMP'].includes(form.pendidikan)"
                                        label="Jurusan"
                                        :error="form.errors.jurusan"
                                    >
                                        <InputText v-model="form.jurusan" placeholder="Jurusan pendidikan" class="w-full" />
                                    </FormField>
                                </div>
                            </div>

                            <Divider />

                            <div>
                                <h3 class="mb-4 text-sm font-bold text-slate-800 dark:text-slate-100">Kontak darurat</h3>
                                <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3">
                                    <FormField label="Nama Kontak Darurat 1" :error="form.errors.nama_contact_darurat">
                                        <InputText v-model="form.nama_contact_darurat" placeholder="Nama kontak" class="w-full" />
                                    </FormField>
                                    <FormField label="HP Kontak Darurat 1" :error="form.errors.contact_darurat_1">
                                        <InputText v-model="form.contact_darurat_1" placeholder="08xxxxxxxxxx" class="w-full" />
                                    </FormField>
                                    <FormField label="Hubungan 1" :error="form.errors.hubungan_1">
                                        <InputText v-model="form.hubungan_1" placeholder="Contoh: Orang tua" class="w-full" />
                                    </FormField>
                                    <FormField label="Nama Kontak Darurat 2" :error="form.errors.nama_contact_darurat_2">
                                        <InputText v-model="form.nama_contact_darurat_2" placeholder="Nama kontak" class="w-full" />
                                    </FormField>
                                    <FormField label="HP Kontak Darurat 2" :error="form.errors.contact_darurat_2">
                                        <InputText v-model="form.contact_darurat_2" placeholder="08xxxxxxxxxx" class="w-full" />
                                    </FormField>
                                    <FormField label="Hubungan 2" :error="form.errors.hubungan_2">
                                        <InputText v-model="form.hubungan_2" placeholder="Contoh: Saudara" class="w-full" />
                                    </FormField>
                                </div>
                            </div>
                        </div>
                    </template>
                </Card>
            </section>

            <section v-show="section === 'identitas'">
                <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                    <template #title>
                        <div class="px-1">
                            <h2 class="text-base font-bold text-slate-950 dark:text-white">Identitas</h2>
                            <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">Dokumen identitas dan alamat karyawan.</p>
                        </div>
                    </template>
                    <template #content>
                        <div class="grid grid-cols-1 gap-5 sm:grid-cols-2">
                            <FormField label="Jenis Identitas" :error="form.errors.jenis_identitas" required>
                                <Select v-model="form.jenis_identitas" :options="options.identityTypes" option-label="label" option-value="value" class="w-full" />
                            </FormField>
                            <FormField
                                label="Nomor Identitas"
                                :error="form.errors.no_identitas"
                                :hint="isKtpIdentity ? 'KTP harus tepat 16 digit angka.' : 'SIM/Paspor mengikuti format dokumen.'"
                                required
                            >
                                <InputText
                                    v-model="form.no_identitas"
                                    :inputmode="isKtpIdentity ? 'numeric' : 'text'"
                                    :maxlength="isKtpIdentity ? 16 : 50"
                                    placeholder="Nomor KTP / SIM / Paspor"
                                    class="w-full"
                                    @input="normalizeIdentityNumber"
                                />
                            </FormField>
                            <FormField label="Alamat Sesuai Identitas" :error="form.errors.alamat_identitas" required>
                                <Textarea v-model="form.alamat_identitas" rows="4" placeholder="Alamat pada dokumen identitas" class="w-full" />
                            </FormField>
                            <FormField label="Alamat Tinggal Sekarang" :error="form.errors.alamat_tinggal_sekarang" required>
                                <Textarea v-model="form.alamat_tinggal_sekarang" rows="4" placeholder="Alamat domisili saat ini" class="w-full" />
                            </FormField>
                        </div>
                    </template>
                </Card>
            </section>

            <section v-show="section === 'kepegawaian'">
                <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                    <template #title>
                        <div class="px-1">
                            <h2 class="text-base font-bold text-slate-950 dark:text-white">Data Kepegawaian</h2>
                            <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">Status kontrak, struktur organisasi, dan rekening payroll.</p>
                        </div>
                    </template>
                    <template #content>
                        <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3">
                            <FormField label="Status Karyawan" :error="form.errors.status_karyawan" required>
                                <Select v-model="form.status_karyawan" :options="options.statuses" option-label="label" option-value="value" class="w-full" />
                            </FormField>
                            <FormField label="Tanggal Bergabung" :error="form.errors.tanggal_bergabung" required>
                                <InputText v-model="form.tanggal_bergabung" type="date" class="w-full" />
                            </FormField>
                            <FormField label="Company" :error="form.errors.company_id" required>
                                <Select v-model="form.company_id" :options="options.companies" option-label="label" option-value="value" filter class="w-full" />
                            </FormField>
                            <FormField label="Directorate" :error="form.errors.directorate_id" required>
                                <Select v-model="form.directorate_id" :options="options.directorates" option-label="label" option-value="value" filter class="w-full" />
                            </FormField>
                            <FormField label="Department" :error="form.errors.department_id" required>
                                <Select v-model="form.department_id" :options="options.departments" option-label="label" option-value="value" filter class="w-full" />
                            </FormField>
                            <FormField label="Jabatan" :error="form.errors.jabatan_id" required>
                                <Select v-model="form.jabatan_id" :options="options.jabatans" option-label="label" option-value="value" filter class="w-full" />
                            </FormField>
                            <FormField label="Job Grade" :error="form.errors.job_grade_id">
                                <Select v-model="form.job_grade_id" :options="options.jobGrades" option-label="label" option-value="value" filter show-clear class="w-full" />
                            </FormField>
                            <FormField label="Status Outsource" :error="form.errors.outsource" required>
                                <Select v-model="form.outsource" :options="options.outsourceTypes" option-label="label" option-value="value" class="w-full" />
                            </FormField>
                            <FormField label="NIP Supervisor Cuti" :error="form.errors.leave_supervisor_nip" hint="Akun Presensi akan diberi role 3.">
                                <InputText v-model="form.leave_supervisor_nip" inputmode="numeric" placeholder="Opsional" class="w-full" />
                            </FormField>
                            <FormField label="NIP Manager Cuti" :error="form.errors.leave_manager_nip" hint="Akun Presensi akan diberi role 4.">
                                <InputText v-model="form.leave_manager_nip" inputmode="numeric" placeholder="Wajib untuk pengajuan PWA" class="w-full" />
                            </FormField>
                            <FormField label="Nama Bank" :error="form.errors.nama_bank">
                                <Select v-model="form.nama_bank" :options="options.banks" option-label="label" option-value="value" show-clear class="w-full" />
                            </FormField>
                            <FormField
                                label="Nomor Rekening"
                                :error="form.errors.nomor_rekening"
                                :hint="isBriBank ? 'Nomor rekening BRI harus tepat 15 digit angka jika diisi.' : ''"
                            >
                                <InputText
                                    v-model="form.nomor_rekening"
                                    :inputmode="isBriBank ? 'numeric' : 'text'"
                                    :maxlength="isBriBank ? 15 : 30"
                                    placeholder="Nomor rekening"
                                    class="w-full"
                                    @input="normalizeBankAccount"
                                />
                            </FormField>
                            <FormField v-if="form.status_karyawan === 'Resigned'" label="Tanggal Resigned" :error="form.errors.tanggal_resigned" required>
                                <InputText v-model="form.tanggal_resigned" type="date" class="w-full" />
                            </FormField>
                            <FormField v-if="form.status_karyawan === 'Blacklist'" label="Tanggal Blacklist" :error="form.errors.tanggal_blacklist" required>
                                <InputText v-model="form.tanggal_blacklist" type="date" class="w-full" />
                            </FormField>
                        </div>
                    </template>
                </Card>
            </section>

            <section v-show="section === 'payroll'" class="space-y-6">
                <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                    <template #title>
                        <div class="px-1">
                            <h2 class="text-base font-bold text-slate-950 dark:text-white">Data Payroll</h2>
                            <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">Gaji, tunjangan, iuran, dan potongan karyawan.</p>
                        </div>
                    </template>
                    <template #content>
                        <div class="space-y-7">
                            <div>
                                <h3 class="mb-4 text-sm font-bold text-slate-800 dark:text-slate-100">Komponen utama</h3>
                                <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3">
                                    <FormField label="Metode Penggajian" :error="form.errors.metode_penggajian" required>
                                        <Select
                                            v-model="form.metode_penggajian"
                                            :options="options.payrollMethods"
                                            option-label="label"
                                            option-value="value"
                                            placeholder="Pilih metode penggajian"
                                            class="w-full"
                                        />
                                    </FormField>
                                    <FormField
                                        :label="baseSalaryField.label"
                                        :error="form.errors.gaji_pokok"
                                        :required="canEditPayrollField('gaji_pokok')"
                                        :hint="canEditPayrollField('gaji_pokok') ? baseSalaryField.hint : ''"
                                    >
                                        <InputNumber
                                            v-if="canEditPayrollField('gaji_pokok')"
                                            v-model="form.gaji_pokok"
                                            mode="currency"
                                            currency="IDR"
                                            locale="id-ID"
                                            :min="0"
                                            class="w-full"
                                            input-class="w-full"
                                        />
                                        <div v-else class="relative">
                                            <InputText model-value="••••••" disabled aria-label="Gaji pokok disembunyikan" class="w-full pr-10" />
                                            <i class="pi pi-lock pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-sm text-amber-500" aria-hidden="true" />
                                        </div>
                                    </FormField>
                                    <FormField
                                        label="Gaji Tetap"
                                        :error="form.errors.gaji_tetap"
                                        :hint="canEditPayrollField('gaji_tetap') ? 'Tambahan di luar gaji pokok.' : ''"
                                    >
                                        <InputNumber
                                            v-if="canEditPayrollField('gaji_tetap')"
                                            v-model="form.gaji_tetap"
                                            mode="currency"
                                            currency="IDR"
                                            locale="id-ID"
                                            :min="0"
                                            class="w-full"
                                            input-class="w-full"
                                        />
                                        <div v-else class="relative">
                                            <InputText model-value="••••••" disabled aria-label="Gaji tetap disembunyikan" class="w-full pr-10" />
                                            <i class="pi pi-lock pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-sm text-amber-500" aria-hidden="true" />
                                        </div>
                                    </FormField>
                                    <FormField label="Gaji Overtime" :error="form.errors.gaji_overtime" required>
                                        <InputNumber v-model="form.gaji_overtime" mode="currency" currency="IDR" locale="id-ID" :min="0" class="w-full" input-class="w-full" />
                                    </FormField>
                                    <FormField label="THR" :error="form.errors.thr_amount" hint="Dibayarkan satu kali pada periode THR.">
                                        <InputNumber v-model="form.thr_amount" mode="currency" currency="IDR" locale="id-ID" :min="0" class="w-full" input-class="w-full" />
                                    </FormField>
                                    <FormField label="Periode THR" :error="form.errors.thr_period">
                                        <InputText v-model="form.thr_period" type="month" class="w-full" />
                                    </FormField>
                                    <FormField label="Gaji Shift Malam Satpam" :error="form.errors.gaji_shift_malam_satpam">
                                        <InputNumber v-model="form.gaji_shift_malam_satpam" mode="currency" currency="IDR" locale="id-ID" :min="0" class="w-full" input-class="w-full" />
                                    </FormField>
                                    <FormField label="Nomor NPWP" :error="form.errors.no_npwp" hint="Opsional. Jika diisi, harus tepat 16 digit angka.">
                                        <InputText
                                            v-model="form.no_npwp"
                                            inputmode="numeric"
                                            maxlength="16"
                                            placeholder="Nomor NPWP"
                                            class="w-full"
                                            @input="normalizeNpwp"
                                        />
                                    </FormField>
                                    <FormField label="PTKP" :error="form.errors.ptkp">
                                        <Select v-model="form.ptkp" :options="options.ptkp" option-label="label" option-value="value" placeholder="Pilih PTKP" show-clear class="w-full" />
                                    </FormField>
                                </div>
                            </div>

                            <Divider />

                            <div>
                                <h3 class="mb-4 text-sm font-bold text-slate-800 dark:text-slate-100">Tunjangan</h3>
                                <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3">
                                    <FormField
                                        v-for="[field, label] in allowanceFields"
                                        :key="field"
                                        :label="label"
                                        :error="form.errors[field]"
                                    >
                                        <InputNumber v-model="form[field]" mode="currency" currency="IDR" locale="id-ID" :min="0" class="w-full" input-class="w-full" />
                                    </FormField>
                                </div>
                            </div>

                            <Divider />

                            <div>
                                <h3 class="mb-4 text-sm font-bold text-slate-800 dark:text-slate-100">Potongan & BPJS</h3>
                                <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3">
                                    <FormField label="Iuran Air" :error="form.errors.iuran_air" required>
                                        <InputNumber v-model="form.iuran_air" mode="currency" currency="IDR" locale="id-ID" :min="0" class="w-full" input-class="w-full" />
                                    </FormField>
                                    <FormField label="Denda" :error="form.errors.denda">
                                        <InputNumber v-model="form.denda" mode="currency" currency="IDR" locale="id-ID" :min="0" class="w-full" input-class="w-full" />
                                    </FormField>
                                    <FormField label="Iuran Locker" :error="form.errors.iuran_locker">
                                        <InputNumber v-model="form.iuran_locker" mode="currency" currency="IDR" locale="id-ID" :min="0" class="w-full" input-class="w-full" />
                                    </FormField>
                                    <FormField label="Gaji BPJS" :error="form.errors.gaji_bpjs">
                                        <InputNumber v-model="form.gaji_bpjs" mode="currency" currency="IDR" locale="id-ID" :min="0" class="w-full" input-class="w-full" />
                                    </FormField>
                                    <FormField label="Jumlah Tanggungan BPJS" :error="form.errors.tanggungan">
                                        <InputNumber v-model="form.tanggungan" :min="0" class="w-full" input-class="w-full" />
                                    </FormField>
                                </div>
                            </div>

                            <Divider />

                            <div>
                                <h3 class="mb-4 text-sm font-bold text-slate-800 dark:text-slate-100">Jenis potongan</h3>
                                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                    <label
                                        v-for="[field, label, description] in deductionFields"
                                        :key="field"
                                        class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200/80 p-4 transition hover:bg-slate-50 dark:border-slate-800 dark:hover:bg-slate-950/40"
                                    >
                                        <Checkbox v-model="form[field]" binary />
                                        <span>
                                            <span class="block text-sm font-semibold text-slate-800 dark:text-slate-100">{{ label }}</span>
                                            <span class="mt-0.5 block text-xs text-slate-500 dark:text-slate-400">Aktifkan {{ description.toLowerCase() }}.</span>
                                        </span>
                                    </label>
                                </div>
                            </div>
                        </div>
                    </template>
                </Card>
            </section>

            <EmployeeFileGallery
                v-if="editing"
                :employee="employee"
                :files="files"
                :error="documentsError"
                :documents="options.documents"
                :upload-max-mb="options.documentUploadMaxMb"
                editable
            />

            <div class="sticky bottom-4 z-10 flex flex-col gap-3 rounded-2xl border border-slate-200/80 bg-white/95 p-3 shadow-xl shadow-slate-950/5 backdrop-blur sm:flex-row sm:items-center sm:justify-between dark:border-slate-800 dark:bg-slate-900/95">
                <p class="px-2 text-xs text-slate-500 dark:text-slate-400">
                    Data wajib ditandai bintang merah. Nominal disimpan dalam Rupiah.
                </p>
                <div class="flex items-center justify-end gap-2">
                    <Link :href="route('admin.employees.index')">
                        <Button type="button" label="Batal" severity="secondary" text />
                    </Link>
                    <Button
                        type="submit"
                        :label="editing ? 'Simpan Perubahan' : 'Simpan Karyawan'"
                        icon="pi pi-check"
                        :loading="form.processing"
                    />
                </div>
            </div>
        </form>
    </AdminLayout>
</template>
