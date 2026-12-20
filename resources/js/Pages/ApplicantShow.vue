<script setup>
import { Head, Link } from "@inertiajs/vue3";
import AdminLayout from "@/Layouts/AdminLayout.vue";
import ApplicantFileGallery from "@/Components/Admin/ApplicantFileGallery.vue";
import PageHeader from "@/Components/Admin/PageHeader.vue";

defineProps({
    applicant: { type: Object, required: true },
    statuses: { type: Array, required: true },
    acceptance: { type: Object, default: null },
});
function display(value) {
    return value === null || value === undefined || value === "" ? "-" : value;
}

</script>

<template>
    <Head :title="`Detail ${applicant.nama}`" />

    <AdminLayout>
        <div class="space-y-6">
            <PageHeader
                :title="applicant.nama || applicant.applicant_id"
                :description="`${applicant.applicant_id} · ${applicant.company}`"
                eyebrow="Applicant profile"
            >
                <template #actions>
                    <Tag :severity="applicant.status_severity">{{ applicant.status_label }}</Tag>
                    <Link :href="route('admin.applicants.index')">
                        <Button label="Kembali" icon="pi pi-arrow-left" severity="secondary" outlined />
                    </Link>
                </template>
            </PageHeader>

            <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(340px,0.6fr)]">
                <div class="space-y-6">
                    <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                        <template #title><h2 class="px-1 text-base font-bold text-slate-950 dark:text-white">Data Pribadi</h2></template>
                        <template #content>
                            <dl class="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
                                <div><dt class="text-xs text-slate-400">Nama</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(applicant.nama) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Email</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(applicant.email) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">No. HP</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(applicant.hp) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Telepon</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(applicant.telp) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Bank</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(applicant.nama_bank) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Nomor rekening</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(applicant.nomor_rekening) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Tempat lahir</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(applicant.tempat_lahir) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Tanggal lahir</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(applicant.tgl_lahir) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Gender</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(applicant.gender) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Status pernikahan</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(applicant.status_pernikahan) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Golongan darah</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(applicant.golongan_darah) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Agama</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(applicant.agama) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Etnis</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(applicant.etnis) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">PTKP</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(applicant.ptkp) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Nomor NPWP</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(applicant.no_npwp) }}</dd></div>
                            </dl>
                        </template>
                    </Card>

                    <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                        <template #title><h2 class="px-1 text-base font-bold text-slate-950 dark:text-white">Identitas & Alamat</h2></template>
                        <template #content>
                            <dl class="grid gap-5 sm:grid-cols-2">
                                <div><dt class="text-xs text-slate-400">Jenis identitas</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(applicant.jenis_identitas) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Nomor identitas</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(applicant.no_identitas) }}</dd></div>
                                <div class="sm:col-span-2"><dt class="text-xs text-slate-400">Alamat identitas</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(applicant.alamat_identitas) }}</dd></div>
                                <div class="sm:col-span-2"><dt class="text-xs text-slate-400">Alamat tinggal</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(applicant.alamat_tinggal_sekarang) }}</dd></div>
                            </dl>
                        </template>
                    </Card>

                    <ApplicantFileGallery :files="applicant.files" />
                </div>

                <div class="space-y-6">
                    <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                        <template #title><h2 class="px-1 text-base font-bold text-slate-950 dark:text-white">Kontak Darurat</h2></template>
                        <template #content>
                            <dl class="space-y-4">
                                <div><dt class="text-xs text-slate-400">Kontak 1</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(applicant.nama_contact_darurat) }}</dd><dd class="text-xs text-slate-400">{{ display(applicant.hubungan_1) }} · {{ display(applicant.contact_darurat_1) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Kontak 2</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(applicant.nama_contact_darurat_2) }}</dd><dd class="text-xs text-slate-400">{{ display(applicant.hubungan_2) }} · {{ display(applicant.contact_darurat_2) }}</dd></div>
                            </dl>
                        </template>
                    </Card>

                    <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                        <template #title><h2 class="px-1 text-base font-bold text-slate-950 dark:text-white">Pendidikan</h2></template>
                        <template #content>
                            <dl class="space-y-4">
                                <div><dt class="text-xs text-slate-400">Pendidikan</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(applicant.pendidikan) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Jurusan</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(applicant.jurusan) }}</dd></div>
                                <div><dt class="text-xs text-slate-400">Sekolah/Kampus</dt><dd class="mt-1 font-semibold text-slate-900 dark:text-white">{{ display(applicant.nama_kampus) }}</dd></div>
                            </dl>
                        </template>
                    </Card>
                </div>
            </div>
        </div>
    </AdminLayout>
</template>
