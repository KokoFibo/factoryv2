<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from "vue";

const streamUrl = route("admin.developer-settings.server-health.stream");
const eventSource = ref(null);
const snapshot = ref(null);
const streamState = ref("connecting");
const paused = ref(false);
const errorMessage = ref("");
const backupHistoryPage = ref(1);
const expandedHistoryRunId = ref(null);
const backupHistoryPageSize = 5;

const statusLabel = computed(() => {
    if (paused.value) {
        return "Paused";
    }

    return {
        connected: "Connected",
        connecting: "Connecting",
        disconnected: "Disconnected",
    }[streamState.value] ?? "Disconnected";
});

const statusClasses = computed(() => (
    streamState.value === "connected" && !paused.value
        ? "bg-server-console-accent text-server-console-base"
        : "border border-server-console-border/70 text-server-console-paper/70"
));

const diagnostics = computed(() => {
    const data = snapshot.value;

    if (!data) {
        return null;
    }

    return {
        cpu: data.cpu ?? {},
        load: data.load_average ?? {},
        ram: data.memory?.ram ?? {},
        swap: data.memory?.swap ?? {},
        disk: data.disk ?? {},
    };
});

const awsSnapshot = computed(() => snapshot.value?.aws_s3 ?? null);
const backupSnapshot = computed(() => snapshot.value?.database_backup ?? null);
const previousBackupHistory = computed(() => (
    (backupSnapshot.value?.history ?? []).filter(
        (run) => run.run_id !== backupSnapshot.value?.latest?.run_id,
    )
));
const backupHistoryPageCount = computed(() => (
    Math.max(1, Math.ceil(previousBackupHistory.value.length / backupHistoryPageSize))
));
const paginatedBackupHistory = computed(() => {
    const start = (backupHistoryPage.value - 1) * backupHistoryPageSize;

    return previousBackupHistory.value.slice(start, start + backupHistoryPageSize);
});

const metricCards = computed(() => {
    const data = diagnostics.value;

    if (!data) {
        return [];
    }

    return [
        {
            key: "cpu",
            label: "CPU usage",
            value: formatPercent(data.cpu.usage_percent),
            detail: `${formatNumber(data.cpu.cores ?? 1)} core tersedia`,
            progress: data.cpu.usage_percent,
            icon: "pi pi-bolt",
        },
        {
            key: "load",
            label: "Load average",
            value: [
                formatDecimal(data.load.one),
                formatDecimal(data.load.five),
                formatDecimal(data.load.fifteen),
            ].join(" / "),
            detail: "1 menit / 5 menit / 15 menit",
            progress: null,
            icon: "pi pi-chart-line",
        },
        {
            key: "ram",
            label: "RAM usage",
            value: `${formatGigabytes(data.ram.used_gb)} / ${formatGigabytes(data.ram.total_gb)} GB`,
            detail: formatPercent(data.ram.percent),
            progress: data.ram.percent,
            icon: "pi pi-server",
        },
        {
            key: "swap",
            label: "Swap usage",
            value: `${formatGigabytes(data.swap.used_gb)} / ${formatGigabytes(data.swap.total_gb)} GB`,
            detail: formatPercent(data.swap.percent),
            progress: data.swap.percent,
            icon: "pi pi-database",
        },
        {
            key: "disk",
            label: "Disk space",
            value: `${formatGigabytes(data.disk.used_gb)} / ${formatGigabytes(data.disk.total_gb)} GB`,
            detail: `${formatPercent(data.disk.percent)} · ${data.disk.path || "volume aplikasi"}`,
            progress: data.disk.percent,
            icon: "pi pi-hard-drive",
        },
    ];
});

function connect() {
    closeStream();
    errorMessage.value = "";
    streamState.value = "connecting";

    if (typeof EventSource === "undefined") {
        streamState.value = "disconnected";
        errorMessage.value = "Browser ini tidak mendukung EventSource.";

        return;
    }

    const source = new EventSource(streamUrl, { withCredentials: true });
    eventSource.value = source;

    source.onopen = () => {
        streamState.value = "connected";
        errorMessage.value = "";
    };
    source.onerror = () => {
        streamState.value = "disconnected";
        errorMessage.value = "Stream terputus. Browser akan mencoba tersambung kembali.";
    };
    source.addEventListener("health", (event) => {
        try {
            snapshot.value = JSON.parse(event.data);
            streamState.value = "connected";
            errorMessage.value = "";
        } catch {
            streamState.value = "disconnected";
            errorMessage.value = "Payload metrik server tidak dapat dibaca.";
        }
    });
    source.addEventListener("health-error", (event) => {
        try {
            errorMessage.value = JSON.parse(event.data).message ?? "Metrik server gagal dibaca.";
        } catch {
            errorMessage.value = "Metrik server gagal dibaca.";
        }
    });
}

function closeStream() {
    if (!eventSource.value) {
        return;
    }

    eventSource.value.onopen = null;
    eventSource.value.onerror = null;
    eventSource.value.close();
    eventSource.value = null;
}

function pauseStream() {
    paused.value = true;
    closeStream();
    streamState.value = "disconnected";
    errorMessage.value = "";
}

function resumeStream() {
    paused.value = false;
    connect();
}

function toggleStream() {
    if (paused.value) {
        resumeStream();

        return;
    }

    pauseStream();
}

function handlePageExit() {
    closeStream();
}

function formatNumber(value) {
    return Number(value ?? 0).toLocaleString("id-ID");
}

function formatDecimal(value) {
    if (value === null || value === undefined || Number.isNaN(Number(value))) {
        return "N/A";
    }

    return Number(value).toLocaleString("id-ID", {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
}

function formatPercent(value) {
    if (value === null || value === undefined || Number.isNaN(Number(value))) {
        return "N/A";
    }

    return `${Number(value).toLocaleString("id-ID", {
        maximumFractionDigits: 1,
    })}%`;
}

function formatGigabytes(value) {
    if (value === null || value === undefined || Number.isNaN(Number(value))) {
        return "N/A";
    }

    return Number(value).toLocaleString("id-ID", {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
}

function formatMegabytes(value) {
    return Number(value ?? 0).toLocaleString("id-ID", {
        maximumFractionDigits: 1,
    });
}

function progressWidth(value) {
    return `${Math.max(0, Math.min(100, Number(value) || 0))}%`;
}

function formatUptime(seconds) {
    if (seconds === null || seconds === undefined) {
        return "N/A";
    }

    const totalMinutes = Math.floor(Number(seconds) / 60);
    const days = Math.floor(totalMinutes / 1440);
    const hours = Math.floor((totalMinutes % 1440) / 60);
    const minutes = totalMinutes % 60;

    return `${formatNumber(days)} hari ${formatNumber(hours)} jam ${formatNumber(minutes)} menit`;
}

function formatDateTime(value, timeZone = "Asia/Jakarta") {
    if (!value) {
        return "N/A";
    }

    const date = new Date(value);

    if (Number.isNaN(date.getTime())) {
        return value;
    }

    return new Intl.DateTimeFormat("id-ID", {
        dateStyle: "medium",
        timeStyle: "medium",
        timeZone,
    }).format(date);
}

function formatBytes(value) {
    if (value === null || value === undefined || Number.isNaN(Number(value))) {
        return "Not Available";
    }

    const units = ["B", "KB", "MB", "GB", "TB"];
    let size = Number(value);
    let unitIndex = 0;

    while (size >= 1024 && unitIndex < units.length - 1) {
        size /= 1024;
        unitIndex++;
    }

    return `${size.toLocaleString("id-ID", {
        minimumFractionDigits: unitIndex === 0 ? 0 : 1,
        maximumFractionDigits: unitIndex === 0 ? 0 : 2,
    })} ${units[unitIndex]}`;
}

function formatDuration(seconds) {
    if (seconds === null || seconds === undefined) {
        return "Not Available";
    }

    const total = Math.max(0, Math.round(Number(seconds)));

    if (total < 60) {
        return `${total} detik`;
    }

    const minutes = Math.floor(total / 60);
    const remaining = total % 60;

    return `${minutes} menit ${remaining} detik`;
}

function statusTone(status) {
    if (["success", "connected", "active", "authenticated", "verified"].includes(status)) {
        return "border-emerald-400/40 bg-emerald-400/10 text-emerald-200";
    }

    if (["failed", "error", "disconnected", "access_denied"].includes(status)) {
        return "border-rose-400/40 bg-rose-400/10 text-rose-200";
    }

    if (["warning", "degraded", "incomplete", "pending", "not_verified", "running"].includes(status)) {
        return "border-amber-400/40 bg-amber-400/10 text-amber-200";
    }

    return "border-server-console-border/50 bg-server-console-paper/5 text-server-console-paper/55";
}

function monitorStatusLabel(status) {
    return {
        success: "Success",
        failed: "Failed",
        running: "Running",
        incomplete: "Incomplete",
        unavailable: "Not Available",
        unknown: "Unknown",
        error: "Error",
        pending: "Pending",
        connected: "Connected",
        disconnected: "Disconnected",
        active: "Active",
        inactive: "Inactive",
        authenticated: "Tersedia",
        access_denied: "Access Denied",
        degraded: "Warning",
        not_configured: "Not Configured",
        not_available: "Not Available",
        not_verified: "Not Verified",
        denied: "Denied",
        verified: "Verified",
        present: "Tercatat",
    }[status] ?? (status ? String(status) : "Unknown");
}

function permissionLabel(status) {
    return {
        success: "Allowed",
        denied: "Denied",
        error: "Error",
        not_available: "Not Available",
        not_verified: "Not Verified",
    }[status] ?? monitorStatusLabel(status);
}

function toggleHistoryRun(runId) {
    expandedHistoryRunId.value = expandedHistoryRunId.value === runId ? null : runId;
}

watch(backupHistoryPageCount, (pageCount) => {
    if (backupHistoryPage.value > pageCount) {
        backupHistoryPage.value = pageCount;
    }
});

function serviceClasses(service) {
    if (!service.present) {
        return "border-server-console-border/40 text-server-console-paper/45";
    }

    return service.active
        ? "border-server-console-accent/60 bg-server-console-accent/10 text-server-console-accent"
        : "border-server-console-border/60 text-server-console-paper/60";
}

function sslClasses(status) {
    if (status === "healthy") {
        return "border-server-console-accent/60 bg-server-console-accent/10 text-server-console-accent";
    }

    if (status === "expiring" || status === "expired") {
        return "border-server-console-border bg-server-console-border/15 text-server-console-paper";
    }

    return "border-server-console-border/40 text-server-console-paper/55";
}

onMounted(() => {
    window.addEventListener("beforeunload", handlePageExit);
    window.addEventListener("pagehide", handlePageExit);
    connect();
});

onUnmounted(() => {
    window.removeEventListener("beforeunload", handlePageExit);
    window.removeEventListener("pagehide", handlePageExit);
    closeStream();
});
</script>

<template>
    <section class="overflow-hidden rounded-[1.75rem] border border-server-console-border/70 bg-server-console-base text-server-console-paper shadow-2xl shadow-server-console-base/30">
        <header class="flex flex-col gap-4 border-b border-server-console-border/40 px-5 py-5 sm:flex-row sm:items-start sm:justify-between sm:px-6">
            <div>
                <div class="flex items-center gap-2 text-[11px] font-bold uppercase tracking-[0.2em] text-server-console-accent">
                    <span class="h-2 w-2 rounded-full bg-server-console-accent shadow-[0_0_12px_var(--color-server-console-accent)]" />
                    Live resource telemetry
                </div>
                <h2 class="mt-2 text-xl font-extrabold tracking-[-0.03em] sm:text-2xl">
                    Server Health & Resource Monitor
                </h2>
                <p class="mt-2 max-w-3xl text-xs leading-5 text-server-console-paper/60">
                    Stream SSE aktif hanya selama panel ini terbuka. Koneksi ditutup saat panel, navigasi, atau tab ditinggalkan.
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="inline-flex h-10 items-center gap-2 rounded-full px-3.5 text-xs font-bold"
                    :class="statusClasses"
                >
                    <span
                        class="h-2 w-2 rounded-full"
                        :class="streamState === 'connected' && !paused ? 'animate-pulse bg-server-console-base' : 'bg-current'"
                    />
                    {{ statusLabel }}
                </span>
                <button
                    type="button"
                    class="inline-flex h-10 items-center gap-2 rounded-full border border-server-console-border/80 px-4 text-xs font-bold text-server-console-paper transition hover:border-server-console-accent hover:text-server-console-accent focus:outline-none focus-visible:ring-2 focus-visible:ring-server-console-accent/70"
                    @click="toggleStream"
                >
                    <i :class="paused ? 'pi pi-play' : 'pi pi-pause'" />
                    {{ paused ? "Resume" : "Pause" }}
                </button>
            </div>
        </header>

        <div class="space-y-5 p-5 sm:p-6">
            <div
                v-if="errorMessage"
                class="rounded-2xl border border-server-console-border bg-server-console-border/15 px-4 py-3 text-xs leading-5 text-server-console-paper/80"
            >
                <i class="pi pi-info-circle mr-2 text-server-console-accent" />
                {{ errorMessage }}
            </div>

            <div v-if="!snapshot" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
                <div
                    v-for="index in 5"
                    :key="index"
                    class="h-36 animate-pulse rounded-2xl border border-server-console-border/30 bg-server-console-paper/5"
                />
            </div>

            <template v-else>
                <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
                    <article
                        v-for="metric in metricCards"
                        :key="metric.key"
                        class="rounded-2xl border border-server-console-border/50 bg-server-console-paper/5 p-4"
                    >
                        <div class="flex items-center justify-between gap-3">
                            <p class="text-[11px] font-bold uppercase tracking-[0.12em] text-server-console-paper/50">
                                {{ metric.label }}
                            </p>
                            <i :class="metric.icon" class="text-server-console-accent" />
                        </div>
                        <p class="mt-3 break-words font-mono text-lg font-bold tracking-[-0.03em] text-server-console-paper">
                            {{ metric.value }}
                        </p>
                        <p class="mt-1 truncate text-[11px] text-server-console-paper/45" :title="metric.detail">
                            {{ metric.detail }}
                        </p>
                        <div v-if="metric.progress !== null" class="mt-4 h-1.5 overflow-hidden rounded-full bg-server-console-border/45">
                            <div
                                class="h-full rounded-full bg-server-console-accent transition-[width] duration-500"
                                :style="{ width: progressWidth(metric.progress) }"
                            />
                        </div>
                    </article>
                </div>

                <div class="grid gap-4 xl:grid-cols-[minmax(0,1.4fr)_minmax(280px,0.6fr)]">
                    <article class="rounded-2xl border border-server-console-border/50 bg-server-console-paper/5 p-4 sm:p-5">
                        <div class="flex items-center justify-between gap-3">
                            <div>
                                <h3 class="text-sm font-bold">Service health</h3>
                                <p class="mt-1 text-[11px] text-server-console-paper/45">Deteksi proses aktif saat snapshot dibaca.</p>
                            </div>
                            <i class="pi pi-heart-fill text-server-console-accent" />
                        </div>
                        <div class="mt-4 grid gap-2 sm:grid-cols-2">
                            <div
                                v-for="service in snapshot.services"
                                :key="service.key"
                                class="flex items-center justify-between gap-3 rounded-xl border px-3.5 py-3"
                                :class="serviceClasses(service)"
                            >
                                <div class="min-w-0">
                                    <p class="truncate text-xs font-bold">{{ service.label }}</p>
                                    <p class="mt-0.5 truncate text-[10px] opacity-60">{{ service.detail }}</p>
                                </div>
                                <span class="inline-flex shrink-0 items-center gap-1.5 text-[10px] font-bold uppercase tracking-wide">
                                    <span class="h-1.5 w-1.5 rounded-full bg-current" />
                                    {{ service.present ? (service.active ? "Aktif" : "Mati") : "Tidak ada" }}
                                </span>
                            </div>
                        </div>
                    </article>

                    <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-1">
                        <article class="rounded-2xl border border-server-console-border/50 bg-server-console-paper/5 p-4">
                            <p class="text-[11px] font-bold uppercase tracking-[0.12em] text-server-console-paper/50">Failed jobs</p>
                            <p class="mt-2 font-mono text-2xl font-extrabold text-server-console-paper">
                                {{ snapshot.failed_jobs === null ? "N/A" : formatNumber(snapshot.failed_jobs) }}
                            </p>
                            <p class="mt-1 text-[11px] text-server-console-paper/45">Tabel failed_jobs Laravel</p>
                        </article>
                        <article class="rounded-2xl border border-server-console-border/50 bg-server-console-paper/5 p-4">
                            <p class="text-[11px] font-bold uppercase tracking-[0.12em] text-server-console-paper/50">Server uptime</p>
                            <p class="mt-2 text-sm font-bold leading-6 text-server-console-paper">
                                {{ formatUptime(snapshot.uptime_seconds) }}
                            </p>
                            <p class="mt-1 truncate text-[11px] text-server-console-paper/45">
                                {{ snapshot.hostname }} · {{ snapshot.platform }}
                            </p>
                        </article>
                    </div>
                </div>

                <div class="grid gap-4 xl:grid-cols-[minmax(0,1.4fr)_minmax(280px,0.6fr)]">
                    <article class="overflow-hidden rounded-2xl border border-server-console-border/50 bg-server-console-paper/5">
                        <div class="flex items-center justify-between gap-3 border-b border-server-console-border/40 px-4 py-4 sm:px-5">
                            <div>
                                <h3 class="text-sm font-bold">Top 5 proses RAM</h3>
                                <p class="mt-1 text-[11px] text-server-console-paper/45">Snapshot dari daftar proses server.</p>
                            </div>
                            <i class="pi pi-list text-server-console-accent" />
                        </div>
                        <div class="overflow-x-auto">
                            <table class="w-full min-w-[440px] text-left text-xs">
                                <thead class="text-[10px] uppercase tracking-[0.12em] text-server-console-border">
                                    <tr>
                                        <th class="px-4 py-3 font-bold sm:px-5">Proses</th>
                                        <th class="px-4 py-3 font-bold">PID</th>
                                        <th class="px-4 py-3 text-right font-bold sm:px-5">RAM</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-server-console-border/25">
                                    <tr v-for="process in snapshot.processes" :key="`${process.pid}-${process.name}`">
                                        <td class="max-w-64 truncate px-4 py-3 font-mono font-semibold text-server-console-paper sm:px-5">
                                            {{ process.name }}
                                        </td>
                                        <td class="px-4 py-3 font-mono text-server-console-paper/50">{{ process.pid ?? "-" }}</td>
                                        <td class="px-4 py-3 text-right font-mono font-bold text-server-console-accent sm:px-5">
                                            {{ formatMegabytes(process.memory_mb) }} MB
                                        </td>
                                    </tr>
                                    <tr v-if="snapshot.processes.length === 0">
                                        <td colspan="3" class="px-5 py-8 text-center text-server-console-paper/45">
                                            Data proses tidak tersedia pada platform ini.
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </article>

                    <article class="rounded-2xl border border-server-console-border/50 bg-server-console-paper/5 p-4 sm:p-5">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <h3 class="text-sm font-bold">SSL certificate</h3>
                                <p class="mt-1 break-all text-[11px] text-server-console-paper/45">{{ snapshot.ssl.domain || "Domain belum tersedia" }}</p>
                            </div>
                            <i class="pi pi-lock text-server-console-accent" />
                        </div>
                        <span
                            class="mt-4 inline-flex rounded-full border px-3 py-1.5 text-[10px] font-bold uppercase tracking-wide"
                            :class="sslClasses(snapshot.ssl.status)"
                        >
                            {{ snapshot.ssl.status }}
                        </span>
                        <p class="mt-4 font-mono text-2xl font-extrabold text-server-console-paper">
                            {{ snapshot.ssl.days_remaining === null ? "N/A" : `${formatNumber(snapshot.ssl.days_remaining)} hari` }}
                        </p>
                        <p class="mt-2 text-xs leading-5 text-server-console-paper/55">{{ snapshot.ssl.message }}</p>
                        <p class="mt-4 border-t border-server-console-border/30 pt-3 text-[10px] leading-5 text-server-console-paper/40">
                            Kedaluwarsa: {{ formatDateTime(snapshot.ssl.expires_at) }}
                        </p>
                    </article>
                </div>

                <article
                    v-if="awsSnapshot"
                    class="overflow-hidden rounded-2xl border border-server-console-border/50 bg-server-console-paper/5"
                >
                    <div class="flex flex-col gap-3 border-b border-server-console-border/40 px-4 py-4 sm:flex-row sm:items-start sm:justify-between sm:px-5">
                        <div>
                            <div class="flex items-center gap-2">
                                <i class="pi pi-cloud text-server-console-accent" />
                                <h3 class="text-sm font-bold">AWS S3 Monitoring</h3>
                            </div>
                            <p class="mt-1 text-[11px] text-server-console-paper/45">
                                Pemeriksaan read-only · data berat memakai cache TTL
                            </p>
                        </div>
                        <div class="flex flex-wrap items-center gap-2 text-[10px]">
                            <span class="rounded-full border px-3 py-1.5 font-bold uppercase tracking-wide" :class="statusTone(awsSnapshot.status)">
                                {{ monitorStatusLabel(awsSnapshot.status) }}
                            </span>
                            <span class="text-server-console-paper/45">
                                Dicek {{ formatDateTime(awsSnapshot.checked_at) }}
                            </span>
                        </div>
                    </div>

                    <div class="space-y-4 p-4 sm:p-5">
                        <div v-if="awsSnapshot.message" class="rounded-xl border border-server-console-border/50 bg-server-console-border/10 px-4 py-3 text-xs leading-5 text-server-console-paper/70">
                            {{ awsSnapshot.message }}
                        </div>

                        <div class="grid grid-cols-2 gap-2 lg:grid-cols-5">
                            <div class="rounded-xl border border-server-console-border/35 bg-server-console-paper/5 p-3">
                                <p class="text-[10px] font-bold uppercase tracking-wide text-server-console-paper/40">Bucket dipantau</p>
                                <p class="mt-2 font-mono text-lg font-bold">{{ formatNumber(awsSnapshot.summary.total_buckets) }}</p>
                            </div>
                            <div class="rounded-xl border border-server-console-border/35 bg-server-console-paper/5 p-3">
                                <p class="text-[10px] font-bold uppercase tracking-wide text-server-console-paper/40">Total objek</p>
                                <p class="mt-2 font-mono text-lg font-bold">
                                    {{ awsSnapshot.summary.total_objects === null ? "Not Available" : formatNumber(awsSnapshot.summary.total_objects) }}
                                </p>
                            </div>
                            <div class="rounded-xl border border-server-console-border/35 bg-server-console-paper/5 p-3">
                                <p class="text-[10px] font-bold uppercase tracking-wide text-server-console-paper/40">Total storage</p>
                                <p class="mt-2 font-mono text-lg font-bold">
                                    {{ awsSnapshot.summary.total_size_bytes === null ? "Not Available" : formatBytes(awsSnapshot.summary.total_size_bytes) }}
                                </p>
                            </div>
                            <div class="rounded-xl border border-server-console-border/35 bg-server-console-paper/5 p-3">
                                <p class="text-[10px] font-bold uppercase tracking-wide text-server-console-paper/40">Bucket bermasalah</p>
                                <p class="mt-2 font-mono text-lg font-bold">{{ formatNumber(awsSnapshot.summary.error_buckets) }}</p>
                            </div>
                            <div class="col-span-2 rounded-xl border border-server-console-border/35 bg-server-console-paper/5 p-3 lg:col-span-1">
                                <p class="text-[10px] font-bold uppercase tracking-wide text-server-console-paper/40">Metrik CloudWatch</p>
                                <p class="mt-2 text-xs font-semibold leading-5">
                                    {{ awsSnapshot.summary.metrics_updated_at ? formatDateTime(awsSnapshot.summary.metrics_updated_at) : "Not Available" }}
                                </p>
                                <p class="mt-1 text-[10px] text-server-console-paper/40">Statistik harian, bukan real-time</p>
                            </div>
                        </div>

                        <div v-if="awsSnapshot.buckets.length" class="grid gap-3 xl:grid-cols-2">
                            <article
                                v-for="bucket in awsSnapshot.buckets"
                                :key="bucket.key"
                                class="rounded-xl border border-server-console-border/40 bg-server-console-paper/5 p-4"
                            >
                                <div class="flex items-start justify-between gap-3">
                                    <div class="min-w-0">
                                        <p class="text-[10px] font-bold uppercase tracking-wide text-server-console-paper/40">{{ bucket.label }}</p>
                                        <h4 class="mt-1 break-all font-mono text-sm font-bold">{{ bucket.bucket }}</h4>
                                        <p class="mt-1 text-[10px] text-server-console-paper/45">
                                            {{ bucket.region }} · {{ bucket.provider === "aws_s3" ? "AWS S3" : "S3-compatible" }}
                                        </p>
                                    </div>
                                    <span class="shrink-0 rounded-full border px-2.5 py-1 text-[10px] font-bold uppercase" :class="statusTone(bucket.status)">
                                        {{ monitorStatusLabel(bucket.status) }}
                                    </span>
                                </div>

                                <dl class="mt-4 grid grid-cols-2 gap-2">
                                    <div class="rounded-lg bg-server-console-paper/5 p-2.5">
                                        <dt class="text-[10px] text-server-console-paper/40">Jumlah objek</dt>
                                        <dd class="mt-1 font-mono text-xs font-bold">
                                            {{ bucket.object_count === null ? "Not Available" : formatNumber(bucket.object_count) }}
                                        </dd>
                                    </div>
                                    <div class="rounded-lg bg-server-console-paper/5 p-2.5">
                                        <dt class="text-[10px] text-server-console-paper/40">Ukuran</dt>
                                        <dd class="mt-1 font-mono text-xs font-bold">
                                            {{ bucket.size_bytes === null ? "Not Available" : formatBytes(bucket.size_bytes) }}
                                        </dd>
                                    </div>
                                    <div class="rounded-lg bg-server-console-paper/5 p-2.5">
                                        <dt class="text-[10px] text-server-console-paper/40">Autentikasi</dt>
                                        <dd class="mt-1 text-xs font-semibold">{{ monitorStatusLabel(bucket.auth_status) }}</dd>
                                    </div>
                                    <div class="rounded-lg bg-server-console-paper/5 p-2.5">
                                        <dt class="text-[10px] text-server-console-paper/40">Dicek terakhir</dt>
                                        <dd class="mt-1 text-[11px] font-semibold">{{ formatDateTime(bucket.checked_at) }}</dd>
                                    </div>
                                </dl>

                                <div class="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-4">
                                    <span class="rounded-lg border px-2 py-1.5 text-center text-[10px] font-semibold" :class="statusTone(bucket.permissions.list_bucket)">
                                        List: {{ permissionLabel(bucket.permissions.list_bucket) }}
                                    </span>
                                    <span class="rounded-lg border px-2 py-1.5 text-center text-[10px] font-semibold" :class="statusTone(bucket.permissions.get_object)">
                                        Get: {{ permissionLabel(bucket.permissions.get_object) }}
                                    </span>
                                    <span class="rounded-lg border px-2 py-1.5 text-center text-[10px] font-semibold" :class="statusTone(bucket.permissions.put_object)">
                                        Put: {{ permissionLabel(bucket.permissions.put_object) }}
                                    </span>
                                    <span class="rounded-lg border px-2 py-1.5 text-center text-[10px] font-semibold" :class="statusTone(bucket.permissions.delete_object)">
                                        Delete: {{ permissionLabel(bucket.permissions.delete_object) }}
                                    </span>
                                </div>

                                <p v-if="bucket.message" class="mt-3 text-[11px] leading-5 text-server-console-paper/60">{{ bucket.message }}</p>
                            </article>
                        </div>

                        <p v-else class="py-4 text-center text-xs text-server-console-paper/45">
                            Tidak ada bucket yang dapat dimonitor dengan konfigurasi saat ini.
                        </p>
                    </div>
                </article>

                <article
                    v-if="backupSnapshot"
                    class="overflow-hidden rounded-2xl border border-server-console-border/50 bg-server-console-paper/5"
                >
                    <div class="flex flex-col gap-3 border-b border-server-console-border/40 px-4 py-4 sm:flex-row sm:items-start sm:justify-between sm:px-5">
                        <div>
                            <div class="flex items-center gap-2">
                                <i class="pi pi-database text-server-console-accent" />
                                <h3 class="text-sm font-bold">Database Backup & Cron Monitoring</h3>
                            </div>
                            <p class="mt-1 text-[11px] text-server-console-paper/45">
                                Status dibaca dari konfigurasi Cron dan seluruh Run ID pada log backup VPS.
                            </p>
                        </div>
                        <div class="flex flex-wrap items-center gap-2 text-[10px]">
                            <span class="rounded-full border px-3 py-1.5 font-bold uppercase tracking-wide" :class="statusTone(backupSnapshot.status)">
                                {{ monitorStatusLabel(backupSnapshot.status) }}
                            </span>
                            <span class="text-server-console-paper/45">
                                Dicek {{ formatDateTime(backupSnapshot.checked_at) }}
                            </span>
                        </div>
                    </div>

                    <div class="space-y-4 p-4 sm:p-5">
                        <div v-if="backupSnapshot.message" class="rounded-xl border border-server-console-border/50 bg-server-console-border/10 px-4 py-3 text-xs leading-5 text-server-console-paper/70">
                            {{ backupSnapshot.message }}
                        </div>

                        <div class="grid gap-3 lg:grid-cols-2">
                            <div class="rounded-xl border border-server-console-border/40 bg-server-console-paper/5 p-4">
                                <div class="flex items-start justify-between gap-3">
                                    <div>
                                        <p class="text-[10px] font-bold uppercase tracking-wide text-server-console-paper/40">Cron Job</p>
                                        <h4 class="mt-1 text-sm font-bold">mysql-s3-backup</h4>
                                    </div>
                                    <span class="rounded-full border px-2.5 py-1 text-[10px] font-bold uppercase" :class="statusTone(backupSnapshot.cron?.status)">
                                        {{ monitorStatusLabel(backupSnapshot.cron?.status) }}
                                    </span>
                                </div>
                                <dl class="mt-4 grid grid-cols-2 gap-3 text-xs">
                                    <div>
                                        <dt class="text-[10px] text-server-console-paper/40">Jadwal</dt>
                                        <dd class="mt-1 font-mono font-semibold">{{ backupSnapshot.cron?.schedule || "Not Available" }}</dd>
                                    </div>
                                    <div>
                                        <dt class="text-[10px] text-server-console-paper/40">User Cron</dt>
                                        <dd class="mt-1 font-mono font-semibold">{{ backupSnapshot.cron?.user || "-" }}</dd>
                                    </div>
                                    <div class="col-span-2">
                                        <dt class="text-[10px] text-server-console-paper/40">Script</dt>
                                        <dd class="mt-1 break-all font-mono text-[11px]">{{ backupSnapshot.cron?.script_path || "-" }}</dd>
                                    </div>
                                    <div class="col-span-2">
                                        <dt class="text-[10px] text-server-console-paper/40">Command aman</dt>
                                        <dd class="mt-1 break-all rounded-lg bg-server-console-base/50 p-2.5 font-mono text-[10px] leading-5 text-server-console-paper/65">
                                            {{ backupSnapshot.cron?.command || "Not Available" }}
                                        </dd>
                                    </div>
                                </dl>
                            </div>

                            <div class="rounded-xl border border-server-console-border/40 bg-server-console-paper/5 p-4">
                                <p class="text-[10px] font-bold uppercase tracking-wide text-server-console-paper/40">Jadwal berikutnya</p>
                                <template v-if="backupSnapshot.next_backup">
                                    <p class="mt-3 font-mono text-lg font-bold">{{ backupSnapshot.next_backup.frequency }}</p>
                                    <p class="mt-2 text-xs font-semibold">
                                        {{ formatDateTime(backupSnapshot.next_backup.display_time, backupSnapshot.next_backup.display_timezone) }}
                                        <span class="text-server-console-paper/45">WIB</span>
                                    </p>
                                    <p class="mt-1 text-[11px] text-server-console-paper/45">
                                        {{ formatDateTime(backupSnapshot.next_backup.server_time, backupSnapshot.next_backup.timezone) }} {{ backupSnapshot.next_backup.timezone }}
                                    </p>
                                </template>
                                <p v-else class="mt-3 text-xs leading-5 text-server-console-paper/50">
                                    Jadwal berikutnya belum dapat ditentukan dari konfigurasi Cron.
                                </p>
                                <p class="mt-4 border-t border-server-console-border/30 pt-3 text-[10px] text-server-console-paper/40">
                                    Data berhasil diambil terakhir:
                                    {{ backupSnapshot.last_success_at ? formatDateTime(backupSnapshot.last_success_at) : "Not Available" }}
                                </p>
                            </div>
                        </div>

                        <template v-if="backupSnapshot.latest">
                            <div class="rounded-xl border border-server-console-border/40 bg-server-console-paper/5 p-4">
                                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                    <div>
                                        <p class="text-[10px] font-bold uppercase tracking-wide text-server-console-paper/40">Run terakhir</p>
                                        <h4 class="mt-1 break-all font-mono text-sm font-bold">{{ backupSnapshot.latest.run_id }}</h4>
                                        <p class="mt-1 text-[11px] text-server-console-paper/50">
                                            {{ formatDateTime(backupSnapshot.latest.started_at) }}
                                            <template v-if="backupSnapshot.latest.completed_at">
                                                – {{ formatDateTime(backupSnapshot.latest.completed_at) }}
                                            </template>
                                        </p>
                                    </div>
                                    <span class="self-start rounded-full border px-3 py-1.5 text-[10px] font-bold uppercase" :class="statusTone(backupSnapshot.latest.status)">
                                        {{ monitorStatusLabel(backupSnapshot.latest.status) }}
                                    </span>
                                </div>

                                <div class="mt-4 grid grid-cols-2 gap-2 sm:grid-cols-3 xl:grid-cols-6">
                                    <div class="rounded-lg bg-server-console-paper/5 p-3">
                                        <p class="text-[10px] text-server-console-paper/40">Database</p>
                                        <p class="mt-1 font-mono text-lg font-bold">{{ formatNumber(backupSnapshot.latest.total_databases) }}</p>
                                    </div>
                                    <div class="rounded-lg bg-server-console-paper/5 p-3">
                                        <p class="text-[10px] text-server-console-paper/40">Backup dibuat</p>
                                        <p class="mt-1 font-mono text-lg font-bold">{{ formatNumber(backupSnapshot.latest.backup_created_count) }}</p>
                                    </div>
                                    <div class="rounded-lg bg-server-console-paper/5 p-3">
                                        <p class="text-[10px] text-server-console-paper/40">Uploaded</p>
                                        <p class="mt-1 font-mono text-lg font-bold">{{ formatNumber(backupSnapshot.latest.uploaded_count) }}</p>
                                    </div>
                                    <div class="rounded-lg bg-server-console-paper/5 p-3">
                                        <p class="text-[10px] text-server-console-paper/40">Verified</p>
                                        <p class="mt-1 font-mono text-lg font-bold">{{ formatNumber(backupSnapshot.latest.verified_count) }}</p>
                                    </div>
                                    <div class="rounded-lg bg-server-console-paper/5 p-3">
                                        <p class="text-[10px] text-server-console-paper/40">Failed</p>
                                        <p class="mt-1 font-mono text-lg font-bold">{{ formatNumber(backupSnapshot.latest.failed_count) }}</p>
                                    </div>
                                    <div class="rounded-lg bg-server-console-paper/5 p-3">
                                        <p class="text-[10px] text-server-console-paper/40">Durasi</p>
                                        <p class="mt-1 text-sm font-bold">{{ formatDuration(backupSnapshot.latest.duration_seconds) }}</p>
                                    </div>
                                </div>

                                <p v-if="backupSnapshot.latest.final_message" class="mt-3 break-words font-mono text-[11px] leading-5 text-server-console-paper/60">
                                    {{ backupSnapshot.latest.final_message }}
                                </p>

                                <div class="mt-4 overflow-x-auto">
                                    <table class="w-full min-w-[920px] text-left text-xs">
                                        <thead class="text-[10px] uppercase tracking-[0.1em] text-server-console-paper/40">
                                            <tr class="border-b border-server-console-border/30">
                                                <th class="px-3 py-2 font-bold">Database</th>
                                                <th class="px-3 py-2 font-bold">Backup</th>
                                                <th class="px-3 py-2 font-bold">Upload S3</th>
                                                <th class="px-3 py-2 font-bold">Verifikasi</th>
                                                <th class="px-3 py-2 font-bold">Ukuran</th>
                                                <th class="px-3 py-2 font-bold">Durasi estimasi</th>
                                                <th class="px-3 py-2 font-bold">Checksum</th>
                                                <th class="px-3 py-2 font-bold">Tujuan</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-server-console-border/20">
                                            <tr v-for="database in backupSnapshot.latest.databases" :key="database.database">
                                                <td class="px-3 py-3 align-top font-mono font-bold">{{ database.database }}</td>
                                                <td class="px-3 py-3 align-top">
                                                    <span class="rounded-full border px-2 py-1 text-[10px] font-semibold" :class="statusTone(database.backup_created ? 'success' : database.status === 'failed' ? 'failed' : 'pending')">
                                                        {{ database.backup_created ? "Created" : database.status === "failed" ? "Failed" : "Pending" }}
                                                    </span>
                                                </td>
                                                <td class="px-3 py-3 align-top">
                                                    <span class="rounded-full border px-2 py-1 text-[10px] font-semibold" :class="statusTone(database.upload_status === 'success' ? 'success' : database.upload_status)">
                                                        {{ monitorStatusLabel(database.upload_status) }}
                                                    </span>
                                                </td>
                                                <td class="px-3 py-3 align-top">
                                                    <span class="rounded-full border px-2 py-1 text-[10px] font-semibold" :class="statusTone(database.verification_status === 'success' ? 'success' : database.verification_status)">
                                                        {{ monitorStatusLabel(database.verification_status) }}
                                                    </span>
                                                </td>
                                                <td class="px-3 py-3 align-top font-mono">{{ formatBytes(database.file_size_bytes) }}</td>
                                                <td class="px-3 py-3 align-top">{{ formatDuration(database.duration_seconds_estimated) }}<span class="block text-[10px] text-server-console-paper/35">estimasi log</span></td>
                                                <td class="px-3 py-3 align-top">{{ monitorStatusLabel(database.checksum_status) }}</td>
                                                <td class="max-w-72 px-3 py-3 align-top">
                                                    <span class="block break-all font-mono text-[10px] text-server-console-paper/55">{{ database.storage_location || "Not Available" }}</span>
                                                    <span v-if="database.error" class="mt-1 block text-[10px] leading-4 text-rose-200">{{ database.error }}</span>
                                                </td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                            <div class="rounded-xl border border-server-console-border/40 bg-server-console-paper/5">
                                <div class="flex items-center justify-between gap-3 border-b border-server-console-border/30 px-4 py-3">
                                    <div>
                                        <p class="text-xs font-bold">Riwayat backup sebelumnya</p>
                                        <p class="mt-0.5 text-[10px] text-server-console-paper/40">Dari seluruh Run ID pada log bulanan, terbaru lebih dulu.</p>
                                    </div>
                                    <span class="text-[10px] text-server-console-paper/45">{{ previousBackupHistory.length }} run</span>
                                </div>

                                <div v-if="paginatedBackupHistory.length" class="divide-y divide-server-console-border/20">
                                    <div v-for="run in paginatedBackupHistory" :key="run.run_id">
                                        <button
                                            type="button"
                                            class="flex w-full items-center justify-between gap-3 px-4 py-3 text-left transition hover:bg-server-console-paper/5"
                                            @click="toggleHistoryRun(run.run_id)"
                                        >
                                            <span class="min-w-0">
                                                <span class="block break-all font-mono text-xs font-bold">{{ run.run_id }}</span>
                                                <span class="mt-1 block text-[10px] text-server-console-paper/45">
                                                    {{ formatDateTime(run.started_at) }} · {{ formatDuration(run.duration_seconds) }}
                                                </span>
                                            </span>
                                            <span class="flex shrink-0 items-center gap-2">
                                                <span class="rounded-full border px-2.5 py-1 text-[10px] font-bold" :class="statusTone(run.status)">{{ monitorStatusLabel(run.status) }}</span>
                                                <i :class="expandedHistoryRunId === run.run_id ? 'pi pi-chevron-up' : 'pi pi-chevron-down'" class="text-xs text-server-console-paper/50" />
                                            </span>
                                        </button>
                                        <div v-if="expandedHistoryRunId === run.run_id" class="border-t border-server-console-border/20 bg-server-console-base/30 px-4 py-3">
                                            <div class="grid gap-2 sm:grid-cols-2 xl:grid-cols-4">
                                                <div v-for="database in run.databases" :key="`${run.run_id}-${database.database}`" class="rounded-lg border border-server-console-border/30 p-3">
                                                    <div class="flex items-center justify-between gap-2">
                                                        <p class="font-mono text-xs font-bold">{{ database.database }}</p>
                                                        <span class="rounded-full border px-2 py-0.5 text-[9px] font-bold" :class="statusTone(database.status)">{{ monitorStatusLabel(database.status) }}</span>
                                                    </div>
                                                    <p class="mt-2 text-[10px] text-server-console-paper/50">
                                                        Backup: {{ database.backup_created ? "Created" : "Not Available" }} · Upload: {{ monitorStatusLabel(database.upload_status) }} · Verify: {{ monitorStatusLabel(database.verification_status) }}
                                                    </p>
                                                    <p class="mt-1 text-[10px] text-server-console-paper/40">{{ formatBytes(database.file_size_bytes) }} · {{ monitorStatusLabel(database.checksum_status) }}</p>
                                                    <p v-if="database.error" class="mt-1 text-[10px] leading-4 text-rose-200">{{ database.error }}</p>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <p v-else class="px-4 py-5 text-center text-xs text-server-console-paper/45">Belum ada riwayat Run ID sebelumnya.</p>

                                <div v-if="backupHistoryPageCount > 1" class="flex items-center justify-between gap-3 border-t border-server-console-border/30 px-4 py-3 text-xs">
                                    <button
                                        type="button"
                                        class="rounded-lg border border-server-console-border/60 px-3 py-2 disabled:cursor-not-allowed disabled:opacity-35"
                                        :disabled="backupHistoryPage <= 1"
                                        @click="backupHistoryPage--"
                                    >
                                        Sebelumnya
                                    </button>
                                    <span class="text-server-console-paper/50">{{ backupHistoryPage }} / {{ backupHistoryPageCount }}</span>
                                    <button
                                        type="button"
                                        class="rounded-lg border border-server-console-border/60 px-3 py-2 disabled:cursor-not-allowed disabled:opacity-35"
                                        :disabled="backupHistoryPage >= backupHistoryPageCount"
                                        @click="backupHistoryPage++"
                                    >
                                        Berikutnya
                                    </button>
                                </div>
                            </div>
                        </template>

                        <p v-else class="rounded-xl border border-dashed border-server-console-border/40 px-4 py-8 text-center text-xs text-server-console-paper/45">
                            Belum ada Run ID backup yang dapat ditampilkan.
                        </p>
                    </div>
                </article>

                <div class="flex flex-col gap-2 border-t border-server-console-border/30 pt-4 text-[10px] text-server-console-paper/40 sm:flex-row sm:items-center sm:justify-between">
                    <span>Update terakhir: {{ formatDateTime(snapshot.generated_at) }}</span>
                    <span>Interval 2,5 detik · PHP {{ snapshot.php_version }} · {{ snapshot.hostname }}</span>
                </div>
            </template>
        </div>
    </section>
</template>
