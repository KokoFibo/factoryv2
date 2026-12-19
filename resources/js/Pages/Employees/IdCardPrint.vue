<script setup>
import { computed, onBeforeUnmount, onMounted } from "vue";
import { Head } from "@inertiajs/vue3";

const props = defineProps({
    nama: { type: String, required: true },
    nip: { type: String, required: true },
    department: { type: String, required: true },
    jabatan: { type: String, required: true },
});

let printTimer = null;

const nameStyle = computed(() => ({
    fontSize: fitFontSize(props.nama, 20, 10.5, 7),
}));
const departmentStyle = computed(() => ({
    fontSize: fitFontSize(props.department, 12, 7.5, 5.5),
}));
const jabatanStyle = computed(() => ({
    fontSize: fitFontSize(props.jabatan, 12, 7.5, 5.5),
}));

function fitFontSize(value, comfortableLength, baseSize, minimumSize) {
    const overflowLength = Math.max(0, String(value ?? "").length - comfortableLength);

    return `${Math.max(minimumSize, baseSize - (overflowLength * 0.25))}pt`;
}

function printCard() {
    window.print();
}

function closePage() {
    window.close();
}

onMounted(() => {
    document.documentElement.classList.add("employee-id-card-printing");
    document.body.classList.add("employee-id-card-printing");
    printTimer = window.setTimeout(() => window.print(), 350);
});

onBeforeUnmount(() => {
    window.clearTimeout(printTimer);
    document.documentElement.classList.remove("employee-id-card-printing");
    document.body.classList.remove("employee-id-card-printing");
});
</script>

<template>
    <Head title="Cetak ID Card Karyawan" />

    <main class="employee-id-card-page">
        <div class="employee-id-card-screen-toolbar">
            <div>
                <p class="font-bold text-slate-900">ID Card Karyawan · 54 × 85 mm</p>
                <p class="mt-1 leading-5 text-slate-500">
                    Aplikasi mencetak Nama, NIP, Department, dan Jabatan beserta labelnya. Gunakan skala 100% dan
                    margin None pada kartu preprint.
                </p>
            </div>
            <div class="employee-id-card-screen-actions">
                <Button label="Cetak" icon="pi pi-print" size="small" @click="printCard" />
                <Button label="Tutup" severity="secondary" outlined size="small" @click="closePage" />
            </div>
        </div>

        <article class="employee-id-card" aria-label="ID Card Karyawan">
            <p class="employee-id-card__name" :style="nameStyle">
                {{ props.nama }}
            </p>
            <div class="employee-id-card__row employee-id-card__row--nip">
                <span class="employee-id-card__label">NIP</span>
                <span class="employee-id-card__colon">:</span>
                <span class="employee-id-card__value">{{ props.nip }}</span>
            </div>
            <div class="employee-id-card__row employee-id-card__row--department">
                <span class="employee-id-card__label">Department</span>
                <span class="employee-id-card__colon">:</span>
                <span class="employee-id-card__value" :style="departmentStyle">{{ props.department }}</span>
            </div>
            <div class="employee-id-card__row employee-id-card__row--jabatan">
                <span class="employee-id-card__label">Jabatan</span>
                <span class="employee-id-card__colon">:</span>
                <span class="employee-id-card__value" :style="jabatanStyle">{{ props.jabatan }}</span>
            </div>
        </article>
    </main>
</template>
