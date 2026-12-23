<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from "vue";
import { Link, usePage } from "@inertiajs/vue3";
import { isAdminNavigationActive } from "@/Components/Admin/adminNavigation.js";

defineProps({
    items: {
        type: Array,
        required: true,
    },
});

const page = usePage();
const root = ref(null);
const openItemKey = ref(null);

function toggleItem(item) {
    openItemKey.value = openItemKey.value === item.key ? null : item.key;
}

function closeMenu() {
    openItemKey.value = null;
}

function handlePointerDown(event) {
    if (openItemKey.value && !root.value?.contains(event.target)) {
        closeMenu();
    }
}

function handleKeydown(event) {
    if (event.key === "Escape") {
        closeMenu();
    }
}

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

function childClass(item) {
    const active = isAdminNavigationActive(item);

    if (item.hasNotification) {
        return active
            ? "bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-200"
            : "bg-emerald-50 text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-300";
    }

    return active
        ? "bg-brand-50 text-brand-700 dark:bg-brand-500/10 dark:text-brand-100"
        : "text-slate-600 hover:bg-slate-100 hover:text-slate-950 dark:text-slate-300 dark:hover:bg-slate-800 dark:hover:text-white";
}

watch(() => page.url, closeMenu);
onMounted(() => {
    document.addEventListener("pointerdown", handlePointerDown);
    document.addEventListener("keydown", handleKeydown);
});
onBeforeUnmount(() => {
    document.removeEventListener("pointerdown", handlePointerDown);
    document.removeEventListener("keydown", handleKeydown);
});
</script>

<template>
    <nav
        ref="root"
        class="hidden min-w-0 items-center gap-0.5 xl:flex"
        aria-label="Navigasi utama admin"
    >
        <template v-for="item in items" :key="item.key">
            <div v-if="item.children?.length" class="relative">
                <button
                    type="button"
                    class="inline-flex h-10 items-center gap-1 whitespace-nowrap rounded-xl px-2.5 text-[13px] font-semibold transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40"
                    :class="itemClass(item)"
                    :aria-expanded="openItemKey === item.key"
                    aria-haspopup="true"
                    :aria-controls="`header-nav-${item.key}`"
                    @click="toggleItem(item)"
                >
                    <span>{{ item.label }}</span>
                    <i
                        class="pi pi-chevron-down text-[9px] transition-transform"
                        :class="openItemKey === item.key ? 'rotate-180' : ''"
                    />
                </button>

                <Transition
                    enter-active-class="transition duration-150 ease-out"
                    enter-from-class="-translate-y-1 opacity-0"
                    enter-to-class="translate-y-0 opacity-100"
                    leave-active-class="transition duration-100 ease-in"
                    leave-from-class="translate-y-0 opacity-100"
                    leave-to-class="-translate-y-1 opacity-0"
                >
                    <div
                        v-if="openItemKey === item.key"
                        :id="`header-nav-${item.key}`"
                        class="absolute left-0 top-full z-50 mt-2 w-64 rounded-2xl border border-slate-200 bg-white p-2 shadow-xl shadow-slate-950/10 dark:border-slate-700 dark:bg-slate-900"
                    >
                        <Link
                            v-for="child in item.children"
                            :key="child.routeName"
                            :href="route(child.routeName)"
                            prefetch
                            class="flex min-h-10 items-center gap-3 rounded-xl px-3 py-2 text-[13px] font-semibold transition"
                            :class="childClass(child)"
                            :aria-current="isAdminNavigationActive(child) ? 'page' : undefined"
                            @click="closeMenu"
                        >
                            <i :class="child.icon" class="w-4 text-center text-sm" />
                            <span class="min-w-0 flex-1 truncate">{{ child.label }}</span>
                            <span
                                v-if="child.hasNotification"
                                class="grid h-5 min-w-5 place-items-center rounded-full bg-emerald-600 px-1.5 text-[10px] font-extrabold text-white"
                            >
                                {{ child.notificationCount }}
                            </span>
                        </Link>
                    </div>
                </Transition>
            </div>

            <Link
                v-else
                :href="route(item.routeName)"
                prefetch
                class="relative inline-flex h-10 items-center gap-1.5 whitespace-nowrap rounded-xl px-2.5 text-[13px] font-semibold transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500/40"
                :class="itemClass(item)"
                :aria-current="isAdminNavigationActive(item) ? 'page' : undefined"
                @click="closeMenu"
            >
                <span>{{ item.label }}</span>
                <span
                    v-if="item.hasNotification"
                    class="grid h-5 min-w-5 place-items-center rounded-full bg-emerald-600 px-1.5 text-[10px] font-extrabold text-white"
                >
                    {{ item.notificationCount }}
                </span>
            </Link>
        </template>
    </nav>
</template>
