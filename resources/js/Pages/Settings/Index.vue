<script setup>
import { ref } from "vue";
import { Head, useForm } from "@inertiajs/vue3";
import AdminLayout from "@/Layouts/AdminLayout.vue";
import PageHeader from "@/Components/Admin/PageHeader.vue";

const props = defineProps({
    tablePages: { type: Object, required: true },
});

const showConfiguration = ref(false);
const dragged = ref(null);
const form = useForm({
    pages: Object.fromEntries(
        Object.entries(props.tablePages).map(([key, page]) => [
            key,
            {
                items: page.columns.map((column) => ({ ...column })),
            },
        ]),
    ),
});

function submit() {
    form.put(route("admin.settings.update"), {
        preserveScroll: true,
    });
}

function resetPage(pageKey) {
    form.pages[pageKey].items = props.tablePages[pageKey].default_columns.map((column) => ({ ...column }));
}

function startDrag(event, pageKey, index, column) {
    if (column.sticky) {
        event.preventDefault();

        return;
    }

    event.dataTransfer.effectAllowed = "move";
    event.dataTransfer.setData("text/plain", column.key);
    dragged.value = { pageKey, index };
}

function dropAt(pageKey, index, column) {
    if (!dragged.value || dragged.value.pageKey !== pageKey || column.sticky) {
        dragged.value = null;

        return;
    }

    const items = form.pages[pageKey].items;
    const [moved] = items.splice(dragged.value.index, 1);
    items.splice(index, 0, moved);
    dragged.value = null;
}

function moveItem(pageKey, index, offset) {
    const items = form.pages[pageKey].items;
    const target = index + offset;

    if (
        target < 0
        || target >= items.length
        || items[index].sticky
        || items[target].sticky
    ) {
        return;
    }

    [items[index], items[target]] = [items[target], items[index]];
}

function pageError(pageKey) {
    return form.errors[`pages.${pageKey}.items`];
}
</script>

<template>
    <Head title="Settings" />

    <AdminLayout>
        <form class="space-y-6" @submit.prevent="submit">
            <PageHeader
                title="Pengaturan"
                description="Atur kolom tabel frontend bila diperlukan."
                eyebrow="Application settings"
            >
                <template #actions>
                    <Button
                        type="button"
                        :label="showConfiguration ? 'Tutup pengaturan kolom' : 'Atur kolom tabel'"
                        :icon="showConfiguration ? 'pi pi-times' : 'pi pi-table'"
                        severity="danger"
                        @click="showConfiguration = !showConfiguration"
                    />
                    <Button
                        v-if="showConfiguration"
                        type="submit"
                        label="Simpan semua kolom"
                        icon="pi pi-check"
                        severity="danger"
                        :loading="form.processing"
                    />
                </template>
            </PageHeader>

            <Card v-if="!showConfiguration" class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900">
                <template #content>
                    <div class="flex flex-col items-start gap-4 p-2 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <h2 class="text-base font-bold text-slate-950 dark:text-white">Kolom tabel disembunyikan</h2>
                            <p class="mt-1 max-w-2xl text-sm text-slate-500 dark:text-slate-400">
                                Klik tombol Atur kolom tabel untuk memilih visibility dan urutan kolom Karyawan, Attendance, dan Payroll.
                            </p>
                        </div>
                        <Button type="button" label="Atur kolom tabel" icon="pi pi-table" @click="showConfiguration = true" />
                    </div>
                </template>
            </Card>

            <Message v-if="showConfiguration && Object.keys(form.errors).length" severity="error" :closable="false">
                Periksa kembali konfigurasi kolom yang ditandai.
            </Message>

            <div v-if="showConfiguration" class="grid gap-6 xl:grid-cols-3">
                <Card
                    v-for="page in tablePages"
                    :key="page.key"
                    class="border border-slate-200/80 bg-white dark:border-slate-800 dark:bg-slate-900"
                >
                    <template #title>
                        <div class="flex items-start justify-between gap-3 px-1">
                            <div class="min-w-0">
                                <h2 class="text-base font-bold text-slate-950 dark:text-white">{{ page.label }}</h2>
                                <p class="mt-1 text-xs font-normal leading-5 text-slate-500 dark:text-slate-400">{{ page.description }}</p>
                            </div>
                            <Button
                                type="button"
                                label="Reset default"
                                icon="pi pi-refresh"
                                size="small"
                                severity="secondary"
                                outlined
                                class="shrink-0 whitespace-nowrap"
                                @click="resetPage(page.key)"
                            />
                        </div>
                    </template>
                    <template #content>
                        <Message v-if="pageError(page.key)" severity="error" :closable="false" class="mb-3">
                            {{ pageError(page.key) }}
                        </Message>

                        <div class="space-y-2">
                            <div
                                v-for="(column, index) in form.pages[page.key].items"
                                :key="column.key"
                                class="flex items-center gap-2 rounded-xl border border-slate-200 bg-white p-2.5 transition dark:border-slate-700 dark:bg-slate-900"
                                :class="{
                                    'border-sky-300 bg-sky-50/70 dark:border-sky-500/40 dark:bg-sky-500/10': column.sticky,
                                    'opacity-60': dragged?.pageKey === page.key && dragged?.index === index,
                                }"
                                :draggable="!column.sticky"
                                @dragstart="startDrag($event, page.key, index, column)"
                                @dragover.prevent
                                @drop.prevent="dropAt(page.key, index, column)"
                            >
                                <i
                                    :class="column.sticky ? 'pi pi-lock' : 'pi pi-bars cursor-grab active:cursor-grabbing'"
                                    class="shrink-0 text-sm text-slate-400"
                                    aria-hidden="true"
                                />

                                <div class="min-w-0 flex-1">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <p class="truncate text-sm font-semibold text-slate-900 dark:text-white">{{ column.label }}</p>
                                        <Tag v-if="column.sticky" severity="info" class="!px-2 !py-0.5 !text-[10px]">Sticky {{ column.sticky }}</Tag>
                                        <Tag v-else-if="!column.visible" severity="secondary" class="!px-2 !py-0.5 !text-[10px]">Default tersembunyi</Tag>
                                    </div>
                                    <p class="truncate text-[11px] text-slate-400">
                                        {{ column.key }}
                                        <template v-if="column.sort"> · sortable</template>
                                    </p>
                                </div>

                                <div class="flex shrink-0 items-center gap-1">
                                    <Button
                                        type="button"
                                        icon="pi pi-arrow-up"
                                        text
                                        rounded
                                        size="small"
                                        severity="secondary"
                                        :disabled="column.sticky || index === 0 || form.pages[page.key].items[index - 1]?.sticky"
                                        aria-label="Naikkan kolom"
                                        @click="moveItem(page.key, index, -1)"
                                    />
                                    <Button
                                        type="button"
                                        icon="pi pi-arrow-down"
                                        text
                                        rounded
                                        size="small"
                                        severity="secondary"
                                        :disabled="column.sticky || index === form.pages[page.key].items.length - 1 || form.pages[page.key].items[index + 1]?.sticky"
                                        aria-label="Turunkan kolom"
                                        @click="moveItem(page.key, index, 1)"
                                    />
                                    <Checkbox v-model="column.visible" binary :disabled="column.required" />
                                </div>
                            </div>
                        </div>
                    </template>
                </Card>
            </div>

            <div v-if="showConfiguration" class="flex justify-end">
                <Button type="submit" label="Simpan semua kolom" icon="pi pi-check" severity="danger" :loading="form.processing" />
            </div>
        </form>
    </AdminLayout>
</template>
