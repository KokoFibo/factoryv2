<script setup>
import { Link } from "@inertiajs/vue3";
import { isAdminNavigationActive } from "@/Components/Admin/adminNavigation.js";

defineProps({
    items: {
        type: Array,
        required: true,
    },
});

const emit = defineEmits(["navigate"]);

function itemClass(item) {
    const active = isAdminNavigationActive(item);

    if (item.hasNotification) {
        return active
            ? "bg-emerald-100 text-emerald-800 ring-1 ring-inset ring-emerald-300 dark:bg-emerald-500/15 dark:text-emerald-200 dark:ring-emerald-500/30"
            : "bg-emerald-50 text-emerald-700 ring-1 ring-inset ring-emerald-200 dark:bg-emerald-500/10 dark:text-emerald-300 dark:ring-emerald-500/20";
    }

    return active
        ? "bg-brand-50 text-brand-700 ring-1 ring-inset ring-brand-100 dark:bg-brand-500/10 dark:text-brand-100 dark:ring-brand-500/20"
        : "text-slate-600 hover:bg-slate-100 hover:text-slate-950 dark:text-slate-300 dark:hover:bg-slate-800 dark:hover:text-white";
}
</script>

<template>
    <nav class="flex-1 overflow-y-auto px-3 py-4" aria-label="Navigasi admin">
        <p class="mb-3 px-3 text-[10px] font-bold uppercase tracking-[0.16em] text-slate-400 dark:text-slate-600">
            Workspace
        </p>

        <div class="space-y-4">
            <template v-for="item in items" :key="item.key">
                <div v-if="item.children?.length">
                    <p class="mb-1.5 flex items-center gap-2 px-3 py-1 text-[10px] font-bold uppercase tracking-[0.14em] text-slate-400 dark:text-slate-500">
                        <i :class="item.icon" class="text-xs" />
                        <span>{{ item.label }}</span>
                    </p>
                    <div class="space-y-1">
                        <Link
                            v-for="child in item.children"
                            :key="child.routeName"
                            :href="route(child.routeName)"
                            prefetch
                            class="group relative flex h-11 items-center gap-3 rounded-xl px-3 text-[13px] font-semibold transition"
                            :class="itemClass(child)"
                            :aria-current="isAdminNavigationActive(child) ? 'page' : undefined"
                            @click="emit('navigate')"
                        >
                            <span
                                v-if="isAdminNavigationActive(child)"
                                class="absolute left-0 top-1/2 h-5 w-[3px] -translate-y-1/2 rounded-r-full"
                                :class="child.hasNotification ? 'bg-emerald-600 dark:bg-emerald-300' : 'bg-brand-600 dark:bg-brand-300'"
                            />
                            <i :class="child.icon" class="w-4 text-center text-base" />
                            <span class="min-w-0 flex-1 truncate">{{ child.label }}</span>
                        </Link>
                    </div>
                </div>

                <Link
                    v-else
                    :href="route(item.routeName)"
                    prefetch
                    class="group relative flex h-11 items-center gap-3 rounded-xl px-3 text-[13px] font-semibold transition"
                    :class="itemClass(item)"
                    :aria-current="isAdminNavigationActive(item) ? 'page' : undefined"
                    @click="emit('navigate')"
                >
                    <span
                        v-if="isAdminNavigationActive(item)"
                        class="absolute left-0 top-1/2 h-5 w-[3px] -translate-y-1/2 rounded-r-full"
                        :class="item.hasNotification ? 'bg-emerald-600 dark:bg-emerald-300' : 'bg-brand-600 dark:bg-brand-300'"
                    />
                    <span class="relative">
                        <i :class="item.icon" class="w-4 text-center text-base" />
                        <span
                            v-if="item.hasNotification"
                            class="absolute -right-2 -top-1 size-2 rounded-full bg-emerald-500 ring-2 ring-white dark:ring-slate-900"
                        />
                    </span>
                    <span class="min-w-0 flex-1 truncate">{{ item.label }}</span>
                    <span
                        v-if="item.hasNotification"
                        class="grid h-5 min-w-5 place-items-center rounded-full bg-emerald-600 px-1.5 text-[10px] font-extrabold text-white"
                    >
                        {{ item.notificationCount }}
                    </span>
                </Link>
            </template>
        </div>
    </nav>
</template>
