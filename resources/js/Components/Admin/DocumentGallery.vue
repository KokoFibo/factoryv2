<script setup>
import { router, usePage } from "@inertiajs/vue3";
import { computed, onBeforeUnmount, onMounted, ref, watch } from "vue";
import { useConfirm } from "primevue/useconfirm";

const props = defineProps({
    title: { type: String, required: true },
    description: { type: String, required: true },
    files: { type: Array, default: () => [] },
    error: { type: String, default: "" },
    employee: { type: Object, default: null },
    documents: { type: Array, default: () => [] },
    editable: { type: Boolean, default: false },
    uploadMaxMb: { type: Number, default: 10 },
    emptyTitle: { type: String, default: "Belum ada dokumen" },
    emptyDescription: { type: String, default: "" },
});
const emit = defineEmits(["deleted"]);

const page = usePage();
const confirm = useConfirm();
const previewVisible = ref(false);
const activeIndex = ref(0);
const zoom = ref(1);
const playing = ref(false);
const uploading = ref(false);
const uploadProgress = ref(0);
const uploadError = ref("");
const deleteError = ref("");
const uploadAction = ref(null);
const filePicker = ref(null);
const deletingId = ref("");
let playTimer = null;

const previewFiles = computed(() => props.files.filter((file) => isImage(file) || isPdf(file)));
const activeFile = computed(() => previewFiles.value[activeIndex.value] || null);
const activePdfUrl = computed(() => (
    activeFile.value?.url && isPdf(activeFile.value)
        ? `${activeFile.value.url}#toolbar=1&navpanes=1&view=FitH`
        : null
));
const hasSlides = computed(() => previewFiles.value.length > 1);
const currentRole = computed(() => Number(page.props.auth?.user?.role));
const canManageDocuments = computed(() => (
    currentRole.value >= 5
    && currentRole.value <= 8
));
const canBypassMutationLock = computed(() => currentRole.value >= 7);
const canMutateDocuments = computed(() => (
    props.editable
    && canManageDocuments.value
    && (canBypassMutationLock.value || !page.props.auth?.can?.mutationLocked)
));
const canDeleteDocuments = computed(() => (
    Boolean(props.employee?.uuid)
    && canManageDocuments.value
    && (canBypassMutationLock.value || !page.props.auth?.can?.mutationLocked)
));
const zoomLabel = computed(() => `${Math.round(zoom.value * 100)}%`);
const documentGroups = computed(() => {
    if (!props.documents.length) {
        return [{ key: "all", files: props.files, hideHeading: true }];
    }

    const knownTypes = new Set(props.documents.map((document) => document.key));
    const groups = props.documents.map((document) => ({
        ...document,
        files: props.files.filter((file) => file.type === document.key),
    }));
    const otherFiles = props.files.filter((file) => !knownTypes.has(file.type));

    if (otherFiles.length) {
        groups.push({
            key: "lainnya",
            label: "Dokumen Lainnya",
            required: false,
            max_files: otherFiles.length,
            hint: "Dokumen tambahan di luar daftar standar.",
            files: otherFiles,
        });
    }

    return groups;
});

function isImage(file) {
    return (
        String(file.mime_type || "").startsWith("image/")
        || /\.(jpe?g|png|webp)(?:[?#]|$)/i.test(file.original_name || "")
        || /\.(jpe?g|png|webp)(?:[?#]|$)/i.test(file.url || "")
    );
}

function isPdf(file) {
    return (
        file.mime_type === "application/pdf"
        || /\.pdf(?:[?#]|$)/i.test(file.original_name || "")
        || /\.pdf(?:[?#]|$)/i.test(file.url || "")
    );
}

function formatSize(bytes) {
    if (!bytes) {
        return "";
    }

    if (bytes < 1024 * 1024) {
        return `${Math.max(1, Math.round(bytes / 1024))} KB`;
    }

    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

function chooseUpload(type) {
    if (uploading.value) {
        return;
    }

    uploadAction.value = { type };
    uploadError.value = "";
    filePicker.value?.click();
}

function handleFilePicked(event) {
    const [file] = event.target.files || [];
    event.target.value = "";

    if (!file || !uploadAction.value || !props.employee?.uuid) {
        uploadAction.value = null;

        return;
    }

    const target = uploadAction.value;
    const url = route("admin.employees.files.store", props.employee.uuid);

    router.post(
        url,
        {
            type: target.type,
            file,
        },
        {
            forceFormData: true,
            preserveScroll: true,
            onStart: () => {
                uploading.value = true;
                uploadProgress.value = 0;
                uploadError.value = "";
            },
            onProgress: (progress) => {
                uploadProgress.value = progress?.percentage ?? 0;
            },
            onError: (errors) => {
                uploadError.value = Object.values(errors)[0] || "Dokumen gagal diunggah.";
            },
            onFinish: () => {
                uploading.value = false;
                uploadAction.value = null;
            },
        },
    );
}

function openFile(file) {
    if (isImage(file) || isPdf(file)) {
        activeIndex.value = Math.max(0, previewFiles.value.findIndex((item) => item.id === file.id));
        zoom.value = 1;
        previewVisible.value = true;

        return;
    }

    if (file.url) {
        window.open(file.url, "_blank", "noopener,noreferrer");
    }
}

function confirmDeleteDocument(file) {
    confirm.require({
        message: `Dokumen "${file.original_name}" akan dihapus permanen. Tindakan ini tidak dapat dibatalkan.`,
        header: "Hapus dokumen karyawan?",
        icon: "pi pi-exclamation-triangle",
        rejectLabel: "Batal",
        acceptLabel: "Hapus Dokumen",
        rejectClass: "p-button-secondary p-button-outlined",
        acceptClass: "p-button-danger",
        accept: () => deleteDocument(file),
    });
}

function deleteDocument(file) {
    if (!props.employee?.uuid || deletingId.value) {
        return;
    }

    deleteError.value = "";
    deletingId.value = file.id;

    router.delete(route("admin.employees.files.destroy", { karyawan: props.employee.uuid }), {
        data: { path: file.id },
        preserveScroll: true,
        onSuccess: () => emit("deleted", file),
        onError: (errors) => {
            deleteError.value = Object.values(errors)[0] || "Dokumen gagal dihapus.";
        },
        onFinish: () => {
            deletingId.value = "";
        },
    });
}

function closePreview(visible) {
    previewVisible.value = visible;

    if (!visible) {
        playing.value = false;
        zoom.value = 1;
    }
}

function setSlide(index) {
    if (previewFiles.value.length === 0) {
        return;
    }

    activeIndex.value = (index + previewFiles.value.length) % previewFiles.value.length;
    zoom.value = 1;
}

function nextSlide() {
    setSlide(activeIndex.value + 1);
}

function previousSlide() {
    setSlide(activeIndex.value - 1);
}

function setZoom(value) {
    zoom.value = Math.min(4, Math.max(0.5, Math.round(value * 100) / 100));
}

function changeZoom(amount) {
    setZoom(zoom.value + amount);
}

function toggleZoom() {
    setZoom(zoom.value > 1 ? 1 : 2);
}

function handleWheel(event) {
    if (!activeFile.value || !isImage(activeFile.value)) {
        return;
    }

    changeZoom(event.deltaY < 0 ? 0.25 : -0.25);
}

function openCurrentInNewTab() {
    if (activeFile.value?.url) {
        window.open(activeFile.value.url, "_blank", "noopener,noreferrer");
    }
}

function handleKeydown(event) {
    if (!previewVisible.value) {
        return;
    }

    if (event.key === "ArrowLeft") {
        previousSlide();
    } else if (event.key === "ArrowRight") {
        nextSlide();
    } else if (activeFile.value && isImage(activeFile.value) && (event.key === "+" || event.key === "=")) {
        changeZoom(0.25);
    } else if (activeFile.value && isImage(activeFile.value) && event.key === "-") {
        changeZoom(-0.25);
    }
}

function clearPlayTimer() {
    if (playTimer) {
        window.clearInterval(playTimer);
        playTimer = null;
    }
}

watch(playing, (active) => {
    clearPlayTimer();

    if (active && hasSlides.value) {
        playTimer = window.setInterval(nextSlide, 3500);
    }
});

watch(hasSlides, (available) => {
    if (!available) {
        playing.value = false;
    }
});

watch(previewVisible, (visible) => {
    if (!visible) {
        clearPlayTimer();
    }
});

onMounted(() => window.addEventListener("keydown", handleKeydown));
onBeforeUnmount(() => {
    clearPlayTimer();
    window.removeEventListener("keydown", handleKeydown);
});
</script>

<template>
    <div>
        <Card class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
            <template #title>
                <div class="px-1">
                    <h2 class="text-base font-bold text-slate-950 dark:text-white">{{ title }}</h2>
                    <p class="mt-1 text-xs font-normal text-slate-500 dark:text-slate-400">{{ description }}</p>
                </div>
            </template>
            <template #content>
                <div class="space-y-6">
                    <Message v-if="error" severity="error" :closable="false">
                        {{ error }}
                    </Message>

                    <Message v-if="uploadError" severity="error" :closable="false">
                        {{ uploadError }}
                    </Message>
                    <Message v-if="deleteError" severity="error" :closable="false">
                        {{ deleteError }}
                    </Message>

                    <ProgressBar
                        v-if="uploading"
                        :value="uploadProgress"
                        :show-value="false"
                        class="h-1.5"
                    />

                    <section
                        v-for="group in documentGroups"
                        :key="group.key"
                        class="space-y-4 rounded-2xl border border-slate-200/80 p-4 dark:border-slate-800"
                    >
                        <div v-if="!group.hideHeading" class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <h3 class="text-sm font-bold text-slate-900 dark:text-white">{{ group.label }}</h3>
                                    <Tag
                                        :value="group.required ? 'Wajib' : 'Opsional'"
                                        :severity="group.required ? 'danger' : 'secondary'"
                                        rounded
                                    />
                                </div>
                                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ group.hint }}</p>
                            </div>
                            <span class="rounded-full bg-slate-100 px-3 py-1 text-[11px] font-semibold leading-4 text-slate-600 dark:bg-slate-800 dark:text-slate-300">
                                {{ group.files.length }}/{{ group.max_files }} file
                            </span>
                        </div>

                        <div v-if="group.files.length" class="grid grid-cols-2 gap-4 sm:grid-cols-3 xl:grid-cols-4">
                            <article
                                v-for="file in group.files"
                                :key="file.id"
                                class="group overflow-hidden rounded-2xl border border-slate-200 bg-slate-50 text-left dark:border-slate-800 dark:bg-slate-950/40"
                            >
                                <button
                                    type="button"
                                    class="relative flex aspect-[4/3] w-full items-center justify-center overflow-hidden bg-slate-100 dark:bg-slate-900"
                                    :aria-label="`Preview ${file.original_name}`"
                                    @click="openFile(file)"
                                >
                                    <img
                                        v-if="isImage(file) && file.url"
                                        :src="file.url"
                                        :alt="file.type_label"
                                        class="h-full w-full object-cover transition duration-300 group-hover:scale-105"
                                        loading="lazy"
                                    />
                                    <span v-else class="flex flex-col items-center gap-2 text-slate-400">
                                        <i class="pi pi-file-pdf text-3xl" />
                                        <span class="text-[11px] font-semibold uppercase tracking-wide">Buka PDF</span>
                                    </span>
                                    <span class="absolute inset-0 flex items-center justify-center bg-slate-950/0 text-white opacity-0 transition group-hover:bg-slate-950/35 group-hover:opacity-100">
                                        <span class="flex h-10 w-10 items-center justify-center rounded-full bg-slate-950/70">
                                            <i :class="isImage(file) ? 'pi pi-search-plus' : 'pi pi-file-pdf'" />
                                        </span>
                                    </span>
                                </button>
                                <div class="space-y-2 p-3">
                                    <div>
                                        <p class="truncate text-sm font-bold text-slate-800 dark:text-slate-100">{{ file.type_label }}</p>
                                        <p class="mt-1 truncate text-xs text-slate-400">{{ file.original_name }}</p>
                                        <p v-if="file.file_size" class="mt-1 text-[11px] text-slate-400">{{ formatSize(file.file_size) }}</p>
                                    </div>
                                    <div class="flex items-center justify-between gap-2">
                                        <Tag
                                            severity="secondary"
                                            :value="employee?.uuid ? 'Dokumen' : 'Bucket lama · baca saja'"
                                        />
                                        <Button
                                            v-if="canDeleteDocuments"
                                            icon="pi pi-trash"
                                            text
                                            rounded
                                            size="small"
                                            severity="danger"
                                            :loading="deletingId === file.id"
                                            :disabled="Boolean(deletingId)"
                                            :aria-label="`Hapus ${file.original_name}`"
                                            :title="`Hapus ${file.original_name}`"
                                            @click="confirmDeleteDocument(file)"
                                        />
                                    </div>
                                </div>
                            </article>
                        </div>

                        <div
                            v-else
                            class="rounded-xl border border-dashed border-slate-300 px-5 py-7 text-center dark:border-slate-700"
                        >
                            <i class="pi pi-images text-2xl text-slate-300 dark:text-slate-600" />
                            <p class="mt-2 text-sm font-semibold text-slate-700 dark:text-slate-200">{{ emptyTitle }}</p>
                            <p v-if="emptyDescription" class="mt-1 text-xs text-slate-400">{{ emptyDescription }}</p>
                        </div>

                        <div
                            v-if="canMutateDocuments && !group.hideHeading"
                            class="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-slate-50 px-4 py-3 dark:bg-slate-950/40"
                        >
                            <div>
                                <p class="text-xs font-semibold text-slate-700 dark:text-slate-200">
                                    {{ group.files.length >= group.max_files ? "Jumlah maksimum tercapai" : "Tambah atau ganti dokumen" }}
                                </p>
                                <p class="mt-0.5 text-[11px] text-slate-400">
                                    PDF, JPG, PNG, atau WebP · maksimal {{ uploadMaxMb }} MB per file
                                </p>
                            </div>
                            <Button
                                :label="group.files.length >= group.max_files ? 'Jumlah maksimum' : 'Upload Dokumen'"
                                icon="pi pi-cloud-upload"
                                size="small"
                                outlined
                                :disabled="group.files.length >= group.max_files || uploading"
                                @click="chooseUpload(group.key)"
                            />
                        </div>
                    </section>

                    <input
                        ref="filePicker"
                        type="file"
                        accept="image/jpeg,image/png,image/webp,application/pdf,.jpg,.jpeg,.png,.webp,.pdf"
                        class="hidden"
                        @change="handleFilePicked"
                    />
                </div>
            </template>
        </Card>

        <Dialog
            :visible="previewVisible"
            modal
            maximizable
            :header="activeFile?.type_label || 'Preview Dokumen'"
            class="w-full max-w-[min(96vw,1200px)] !border-2 !border-slate-950 !bg-slate-950 !text-white [&_.p-dialog-content]:!bg-slate-950 [&_.p-dialog-header]:!bg-slate-950 [&_.p-dialog-header]:!text-white"
            @update:visible="closePreview"
        >
            <div v-if="activeFile" class="space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-slate-950 px-3 py-2 text-white">
                    <div class="min-w-0">
                        <p class="truncate text-sm font-semibold">{{ activeFile.original_name }}</p>
                        <p class="mt-0.5 text-xs text-slate-400">
                            {{ activeIndex + 1 }} / {{ previewFiles.length }}
                            <template v-if="isImage(activeFile)"> · {{ zoomLabel }}</template>
                        </p>
                    </div>
                    <div class="flex items-center gap-1">
                        <template v-if="isImage(activeFile)">
                            <Button icon="pi pi-minus" text rounded severity="secondary" aria-label="Perkecil gambar" @click="changeZoom(-0.25)" />
                            <Button :label="zoomLabel" text severity="secondary" class="min-w-16" aria-label="Reset zoom" @click="setZoom(1)" />
                            <Button icon="pi pi-plus" text rounded severity="secondary" aria-label="Perbesar gambar" @click="changeZoom(0.25)" />
                        </template>
                        <Button
                            v-if="hasSlides"
                            :icon="playing ? 'pi pi-pause' : 'pi pi-play'"
                            :label="playing ? 'Pause' : 'Slide'"
                            text
                            severity="secondary"
                            @click="playing = !playing"
                        />
                        <Button
                            v-if="activeFile.url"
                            icon="pi pi-external-link"
                            text
                            rounded
                            severity="secondary"
                            aria-label="Buka dokumen di tab baru"
                            @click="openCurrentInNewTab"
                        />
                    </div>
                </div>

                <div
                    class="relative flex min-h-[55vh] items-center justify-center overflow-auto rounded-xl border-2 border-slate-950 p-4"
                    :class="isPdf(activeFile) ? 'bg-slate-200 dark:bg-slate-800' : 'bg-slate-950'"
                    @wheel.prevent="handleWheel"
                >
                    <Button
                        v-if="hasSlides"
                        icon="pi pi-angle-left"
                        rounded
                        severity="secondary"
                        class="!absolute left-3 top-1/2 z-10 -translate-y-1/2"
                        aria-label="Gambar sebelumnya"
                        @click="previousSlide"
                    />
                    <img
                        v-if="isImage(activeFile) && activeFile.url"
                        :src="activeFile.url"
                        :alt="activeFile.type_label"
                        :style="{ transform: `scale(${zoom})` }"
                        class="max-h-[70vh] max-w-full origin-center select-none rounded-lg object-contain ring-2 ring-slate-950 transition-transform duration-200"
                        :class="zoom > 1 ? 'cursor-zoom-out' : 'cursor-zoom-in'"
                        draggable="false"
                        @click="toggleZoom"
                    />
                    <iframe
                        v-else-if="isPdf(activeFile) && activePdfUrl"
                        :src="activePdfUrl"
                        :title="activeFile.type_label"
                        class="h-[70vh] w-full rounded-lg border-2 border-slate-950 bg-white"
                        loading="lazy"
                    />
                    <Button
                        v-if="hasSlides"
                        icon="pi pi-angle-right"
                        rounded
                        severity="secondary"
                        class="!absolute right-3 top-1/2 z-10 -translate-y-1/2"
                        aria-label="Gambar berikutnya"
                        @click="nextSlide"
                    />
                </div>

                <div v-if="hasSlides" class="flex gap-2 overflow-x-auto pb-1">
                    <button
                        v-for="(file, index) in previewFiles"
                        :key="file.id"
                        type="button"
                        class="h-16 w-20 shrink-0 overflow-hidden rounded-lg border-2 bg-slate-100 transition dark:bg-slate-900"
                        :class="index === activeIndex ? 'border-brand-500' : 'border-transparent opacity-65 hover:opacity-100'"
                        :aria-label="`Tampilkan ${file.type_label}`"
                        @click="setSlide(index)"
                    >
                        <img
                            v-if="isImage(file) && file.url"
                            :src="file.url"
                            :alt="file.type_label"
                            class="h-full w-full object-cover"
                            loading="lazy"
                        />
                        <span v-else class="flex h-full w-full flex-col items-center justify-center gap-1 text-slate-400">
                            <i class="pi pi-file-pdf" />
                            <span class="text-[9px] font-semibold uppercase">PDF</span>
                        </span>
                    </button>
                </div>

                <p class="text-center text-xs text-slate-400">
                    <template v-if="isImage(activeFile)">Klik gambar atau gunakan scroll untuk zoom.</template>
                    <template v-else>PDF dibuka menggunakan viewer internal browser.</template>
                    Gunakan tombol panah keyboard atau slide otomatis untuk berpindah dokumen.
                </p>
            </div>
        </Dialog>
    </div>
</template>
