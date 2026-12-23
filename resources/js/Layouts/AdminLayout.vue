<script setup>
import { computed, onMounted, ref, watch } from "vue";
import { Link, router, usePage } from "@inertiajs/vue3";
import { useToast } from "primevue/usetoast";
import HeaderNavigation from "@/Components/Admin/HeaderNavigation.vue";
import SidebarNav from "@/Components/Admin/SidebarNav.vue";
import { buildAdminNavigation } from "@/Components/Admin/adminNavigation.js";
import BrandLogo from "@/Components/BrandLogo.vue";

const page = usePage();
const toast = useToast();
const mobileOpen = ref(false);
const dark = ref(localStorage.getItem("payroll-theme") === "dark");
const userMenu = ref(null);
const approvalNoticeVisible = ref(false);
const approvalNoticeCount = ref(0);
const containedPageRoutes = new Set([
    "admin.employees.create",
    "admin.employees.edit",
    "admin.settings.index",
    "admin.guide.index",
    "profile.edit",
]);

const user = computed(() => page.props.auth?.user ?? {});
const initial = computed(() => (user.value.name || "U").charAt(0).toUpperCase());
const roleName = computed(() => page.props.auth?.roleName || "Administrator");
const companyName = computed(() => page.props.app?.companyName || "Payroll Workspace");
const mutationLocked = computed(() => page.props.auth?.can?.mutationLocked ?? false);
const canBypassMutationLock = computed(() => Number(page.props.auth?.user?.role) >= 7);
const navigationItems = computed(() => buildAdminNavigation(page));
const dashboardRouteName = computed(() => navigationItems.value[0]?.routeName ?? "admin.dashboard");
const isContainedPage = computed(() => containedPageRoutes.has(route().current()));

const userMenuItems = computed(() => [
    {
        label: "Profile",
        icon: "pi pi-user",
        command: () => router.visit(route("profile.edit")),
    },
    {
        separator: true,
    },
    {
        label: "Log Out",
        icon: "pi pi-sign-out",
        command: () => router.post(route("logout")),
    },
]);

function applyTheme() {
    document.documentElement.classList.toggle("app-dark", dark.value);
    localStorage.setItem("payroll-theme", dark.value ? "dark" : "light");
}

function toggleTheme() {
    dark.value = !dark.value;
    applyTheme();
}

function toggleUserMenu(event) {
    userMenu.value.toggle(event);
}

function showFlashToast(toastData) {
    if (!toastData) {
        return;
    }

    toast.add({
        severity: toastData.type === "error" ? "error" : toastData.type === "warning" ? "warn" : "success",
        summary: toastData.title,
        detail: toastData.message,
        life: 4200,
    });
}

function approvalNoticeKey(count) {
    return `payroll.leave-approval-notice-dismissed.${count}`;
}

function clearApprovalNoticeDismissals() {
    for (let index = sessionStorage.length - 1; index >= 0; index -= 1) {
        const key = sessionStorage.key(index);

        if (key?.startsWith("payroll.leave-approval-notice-dismissed.")) {
            sessionStorage.removeItem(key);
        }
    }
}

function dismissApprovalNotice() {
    sessionStorage.setItem(approvalNoticeKey(approvalNoticeCount.value), "1");
    approvalNoticeVisible.value = false;
}

function openLeaveApprovals() {
    dismissApprovalNotice();
    router.visit(route("admin.leave-requests.pending"));
}

onMounted(applyTheme);

watch(
    () => page.props.flash?.toast,
    (toastData) => showFlashToast(toastData),
    { immediate: true },
);

watch(
    () => Number(page.props.notifications?.leave_pending_hr || 0),
    (count) => {
        if (count === 0) {
            clearApprovalNoticeDismissals();
        }

        approvalNoticeCount.value = count;
        approvalNoticeVisible.value = count > 0
            && sessionStorage.getItem(approvalNoticeKey(count)) !== "1";
    },
    { immediate: true },
);
</script>

<template>
    <div class="min-h-screen">
        <Toast position="top-right" />
        <ConfirmDialog />
        <Dialog
            v-model:visible="approvalNoticeVisible"
            modal
            :header="'Notifikasi Approval Cuti'"
            class="w-full max-w-lg"
            @update:visible="(value) => !value && dismissApprovalNotice()"
        >
            <div class="flex gap-4 pt-2">
                <span class="grid h-11 w-11 shrink-0 place-items-center rounded-full bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300">
                    <i class="pi pi-bell text-lg" />
                </span>
                <div>
                    <p class="font-semibold text-slate-900 dark:text-white">
                        {{ approvalNoticeCount }} pengajuan menunggu konfirmasi HR
                    </p>
                    <p class="mt-1 text-sm leading-6 text-slate-500 dark:text-slate-400">
                        Pengajuan cuti telah disetujui Manager dan siap dikonfirmasi.
                    </p>
                </div>
            </div>
            <div class="mt-6 flex justify-end gap-2">
                <Button label="Tutup" severity="secondary" text @click="dismissApprovalNotice" />
                <Button label="Lihat Pengajuan" icon="pi pi-arrow-right" icon-pos="right" severity="success" @click="openLeaveApprovals" />
            </div>
        </Dialog>

        <div
            v-if="mobileOpen"
            class="fixed inset-0 z-40 bg-slate-950/40 backdrop-blur-sm xl:hidden"
            @click="mobileOpen = false"
        />

        <aside
            class="fixed inset-y-0 left-0 z-50 flex w-[300px] max-w-[85vw] flex-col border-r border-slate-200/80 bg-white shadow-xl shadow-slate-950/10 transition-transform duration-300 dark:border-slate-800 dark:bg-slate-900 xl:hidden"
            :class="mobileOpen ? 'translate-x-0' : '-translate-x-full'"
            aria-label="Menu admin"
        >
            <div class="flex h-16 shrink-0 items-center justify-between border-b border-slate-200/80 px-4 dark:border-slate-800">
                <Link :href="route(dashboardRouteName)" class="min-w-0" aria-label="Buka dashboard">
                    <BrandLogo />
                </Link>
                <Button
                    icon="pi pi-times"
                    text
                    rounded
                    severity="secondary"
                    class="!h-11 !w-11"
                    aria-label="Tutup menu"
                    @click="mobileOpen = false"
                />
            </div>

            <SidebarNav :items="navigationItems" @navigate="mobileOpen = false" />

            <div class="flex shrink-0 items-center gap-3 border-t border-slate-200/80 px-4 py-4 dark:border-slate-800">
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400">
                    <i class="pi pi-verified text-sm" />
                </span>
                <span class="min-w-0">
                    <span class="block truncate text-xs font-semibold text-slate-600 dark:text-slate-300">{{ companyName }}</span>
                    <span class="block text-[11px] text-slate-500 dark:text-slate-400">Workspace aman</span>
                </span>
            </div>
        </aside>

        <div class="min-h-screen min-w-0">
            <header class="sticky top-0 z-30 h-16 border-b border-slate-200/80 bg-white/90 backdrop-blur-xl dark:border-slate-800 dark:bg-slate-900/90">
                <div class="grid h-full grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] items-center gap-3 px-4 sm:px-6 xl:px-5 2xl:px-8">
                    <Link
                        :href="route(dashboardRouteName)"
                        class="col-start-1 row-start-1 min-w-0 shrink-0 justify-self-start"
                        aria-label="Buka dashboard"
                    >
                        <span class="2xl:hidden">
                            <BrandLogo compact />
                        </span>
                        <span class="hidden max-w-[240px] 2xl:block">
                            <BrandLogo />
                        </span>
                    </Link>

                    <HeaderNavigation
                        :items="navigationItems"
                        class="col-start-2 row-start-1 justify-self-center"
                    />

                    <div class="col-start-3 row-start-1 flex items-center gap-1.5 justify-self-end">
                        <Button
                            icon="pi pi-bars"
                            text
                            rounded
                            severity="secondary"
                            class="!h-11 !w-11 xl:hidden"
                            aria-label="Buka menu"
                            @click="mobileOpen = true"
                        />
                        <Button
                            :icon="dark ? 'pi pi-sun' : 'pi pi-moon'"
                            text
                            rounded
                            severity="secondary"
                            class="!h-11 !w-11"
                            aria-label="Ganti tema"
                            @click="toggleTheme"
                        />
                        <span class="mx-1 hidden h-6 w-px bg-slate-200 sm:block dark:bg-slate-800" />
                        <Button
                            text
                            rounded
                            class="!h-11 !min-w-11 !px-1.5"
                            aria-haspopup="true"
                            aria-controls="user-menu"
                            :aria-label="`Menu pengguna ${user.name || ''}`.trim()"
                            @click="toggleUserMenu"
                        >
                            <span class="flex items-center gap-2">
                                <Avatar :label="initial" shape="square" class="bg-slate-950 text-white dark:bg-white dark:text-slate-950" />
                                <span class="hidden text-left 2xl:block">
                                    <span class="block max-w-36 truncate text-[13px] font-semibold text-slate-800 dark:text-slate-100">{{ user.name }}</span>
                                    <span class="block text-[11px] font-medium text-slate-400">{{ roleName }}</span>
                                </span>
                                <i class="pi pi-chevron-down hidden text-[10px] text-slate-400 2xl:block" />
                            </span>
                        </Button>
                        <Menu
                            id="user-menu"
                            ref="userMenu"
                            :model="userMenuItems"
                            popup
                            :pt="{
                                itemLink: { class: 'py-1.5' },
                                itemIcon: { class: 'text-[10px]' },
                                itemLabel: { class: 'text-[11px] font-medium leading-none' },
                            }"
                        />
                    </div>
                </div>
            </header>

            <main
                class="mx-auto w-full px-4 py-6 sm:px-6 lg:px-8 lg:py-8"
                :class="isContainedPage ? 'max-w-[1280px]' : 'max-w-[2200px]'"
            >
                <Message
                    v-if="mutationLocked && !canBypassMutationLock"
                    severity="error"
                    :closable="false"
                    class="mb-5"
                >
                    Global mutation lock aktif. Perubahan data dinonaktifkan untuk role selain Super Admin dan Developer.
                </Message>
                <slot />
            </main>
        </div>
    </div>
</template>
