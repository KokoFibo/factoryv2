<script setup>
defineProps({
    groups: { type: Array, required: true },
    activeSection: { type: String, required: true },
    sourceDatabase: { type: String, default: "" },
    counts: { type: Object, required: true },
});

defineEmits(["select"]);

function formatNumber(value) {
    return Number(value ?? 0).toLocaleString("id-ID");
}
</script>

<template>
    <div class="space-y-4">
        <div class="rounded-2xl border border-slate-200/80 bg-white p-4 shadow-sm dark:border-slate-800 dark:bg-slate-900">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <p class="text-[11px] font-semibold uppercase tracking-[0.14em] text-slate-400">Lingkungan</p>
                    <p class="mt-1 text-sm font-bold text-slate-900 dark:text-white">Developer workspace</p>
                </div>
                <Tag severity="warn">Internal</Tag>
            </div>

            <dl class="mt-4 space-y-2.5 text-xs">
                <div class="flex items-center justify-between gap-3">
                    <dt class="text-slate-500 dark:text-slate-400">Source</dt>
                    <dd class="max-w-[60%] truncate font-mono font-semibold text-slate-800 dark:text-slate-100">
                        {{ sourceDatabase || "Not configured" }}
                    </dd>
                </div>
                <div class="flex items-center justify-between gap-3">
                    <dt class="text-slate-500 dark:text-slate-400">Target</dt>
                    <dd class="font-mono font-semibold text-slate-800 dark:text-slate-100">MySQL</dd>
                </div>
                <div class="flex items-center justify-between gap-3">
                    <dt class="text-slate-500 dark:text-slate-400">Karyawan</dt>
                    <dd class="font-semibold tabular-nums text-slate-800 dark:text-slate-100">
                        {{ formatNumber(counts.employees) }}
                    </dd>
                </div>
                <div class="flex items-center justify-between gap-3">
                    <dt class="text-slate-500 dark:text-slate-400">Aktif</dt>
                    <dd class="font-semibold tabular-nums text-emerald-700 dark:text-emerald-300">
                        {{ formatNumber(counts.activeEmployees) }}
                    </dd>
                </div>
            </dl>
        </div>

        <nav aria-label="Navigasi Developer Settings" class="space-y-4">
            <div v-for="group in groups" :key="group.label" class="space-y-1.5">
                <p class="px-2 text-[10px] font-bold uppercase tracking-[0.16em] text-slate-400 dark:text-slate-500">
                    {{ group.label }}
                </p>
                <div class="space-y-1">
                    <button
                        v-for="item in group.items"
                        :key="item.key"
                        type="button"
                        :aria-current="activeSection === item.section ? 'page' : undefined"
                        :class="[
                            'flex w-full items-start gap-3 rounded-xl border px-3 py-2.5 text-left transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/50',
                            activeSection === item.section
                                ? 'border-brand-500 bg-brand-50 text-brand-800 shadow-sm dark:border-brand-400/60 dark:bg-brand-500/10 dark:text-brand-200'
                                : 'border-transparent text-slate-700 hover:border-slate-200 hover:bg-slate-50 dark:text-slate-200 dark:hover:border-slate-800 dark:hover:bg-slate-950/40',
                        ]"
                        @click="$emit('select', item)"
                    >
                        <span
                            :class="[
                                'mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-lg',
                                activeSection === item.section
                                    ? 'bg-brand-100 text-brand-700 dark:bg-brand-500/20 dark:text-brand-200'
                                    : 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-300',
                            ]"
                        >
                            <i :class="item.icon" class="text-xs" />
                        </span>
                        <span class="min-w-0">
                            <span class="block truncate text-[13px] font-semibold">{{ item.label }}</span>
                            <span class="mt-0.5 block truncate text-[11px] opacity-65">{{ item.caption }}</span>
                        </span>
                    </button>
                </div>
            </div>
        </nav>
    </div>
</template>
