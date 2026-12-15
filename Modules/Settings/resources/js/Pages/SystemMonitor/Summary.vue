<script setup>
import { computed } from 'vue';
import MonitorLayout from '../../Components/MonitorLayout.vue';
import { bytes, num, barClass } from '../../Components/monitorFormat.js';
import { useMonitorLive } from '../../Components/useMonitorLive.js';

const props = defineProps({
    monitor: Object, project: { type: Object, default: null }, // project: deferred, arrives after first paint
    autoRefresh: { type: Boolean, default: true },
    refreshSeconds: { type: Number, default: 10 },
});
const { liveData, poll } = useMonitorLive();

const overview = computed(() => [
    { label: 'CPU', icon: 'bi-cpu', value: liveData.value?.cpu?.percent, sub: liveData.value?.cpu?.cores ? liveData.value.cpu.cores + ' cores' : '' },
    { label: 'Memory', icon: 'bi-memory', value: liveData.value?.memory?.percent, sub: liveData.value?.memory ? bytes(liveData.value.memory.used) + ' of ' + bytes(liveData.value.memory.total) : '' },
    { label: 'Disk', icon: 'bi-hdd', value: props.monitor.disk?.project?.percent, sub: props.monitor.disk?.project ? bytes(props.monitor.disk.project.free) + ' free' : '' },
    { label: 'DB connections', icon: 'bi-database', value: props.monitor.mysql?.connections_percent, sub: props.monitor.mysql ? props.monitor.mysql.connections + ' of ' + props.monitor.mysql.max_connections : '' },
]);

const dbs = computed(() => props.monitor.databases ?? []);
const cron = computed(() => props.monitor.cron ?? []);
// Counts over every company's jobs, plus run time (the only per-job measure that is recorded).
const cronSummary = computed(() => {
    const all = cron.value;
    const ran = all.filter((j) => j.seconds != null && j.last_at);
    const total = ran.reduce((s, j) => s + j.seconds, 0);
    return {
        total: all.length,
        enabled: all.filter((j) => j.enabled).length,
        errors: all.filter((j) => j.errors > 0).length,
        overdue: all.filter((j) => j.overdue).length,
        ran: ran.length,
        avg: ran.length ? (total / ran.length).toFixed(1) : '0',
        totalSeconds: total.toFixed(1),
        slowest: [...ran].sort((a, b) => b.seconds - a.seconds).slice(0, 5),
    };
});
const projectOwn = computed(() => props.project?.own ?? null);
const projectDisk = computed(() => props.project?.disk ?? null);
</script>

<template>
    <MonitorLayout active="summary" subtitle="One glance at CPU, memory, disk, database and cron health." :monitor="monitor" :auto-refresh="autoRefresh" :refresh-seconds="refreshSeconds" @tick="poll">
        <div class="row g-3 mb-3">
            <div v-for="o in overview" :key="o.label" class="col-6 col-lg-3">
                <div class="card mon-card h-100"><div class="card-body">
                    <div class="mon-over">
                        <span class="mon-ico"><i class="bi" :class="o.icon"></i></span>
                        <div class="min-w-0">
                            <div class="mon-title">{{ o.label }}</div>
                            <div class="mon-over-val">{{ o.value != null ? o.value : '—' }}<small v-if="o.value != null">%</small></div>
                        </div>
                    </div>
                    <div class="progress mon-bar mt-3"><div class="progress-bar" :class="barClass(o.value ?? 0)" :style="{ width: (o.value ?? 0) + '%' }"></div></div>
                    <div class="mon-over-sub mt-2">{{ o.sub || ' ' }}</div>
                </div></div>
            </div>
        </div>

        <div class="row g-3">
            <div class="col-lg-6">
                <div class="card mon-card h-100"><div class="card-body">
                    <div class="mon-head"><span class="mon-ico"><i class="bi bi-database"></i></span><span class="mon-title">Database usage</span></div>
                    <div v-if="!monitor.mysql" class="text-muted">Unavailable (MySQL status could not be read)</div>
                    <template v-else>
                        <div class="d-flex justify-content-between small mb-1"><span>Connections</span><strong>{{ monitor.mysql.connections }} / {{ monitor.mysql.max_connections }}</strong></div>
                        <div class="progress mon-bar mb-3"><div class="progress-bar" :class="barClass(monitor.mysql.connections_percent ?? 0)" :style="{ width: (monitor.mysql.connections_percent ?? 0) + '%' }"></div></div>
                        <div class="d-flex justify-content-between small mb-1"><span>InnoDB buffer pool (memory)</span><strong>{{ bytes(monitor.mysql.buffer_pool_used) }} / {{ bytes(monitor.mysql.buffer_pool_size) }}</strong></div>
                        <div class="progress mon-bar mb-3"><div class="progress-bar" :class="barClass(monitor.mysql.buffer_pool_percent ?? 0)" :style="{ width: (monitor.mysql.buffer_pool_percent ?? 0) + '%' }"></div></div>
                        <div class="mon-row"><span>Queries running now</span><strong>{{ monitor.mysql.running }}</strong></div>
                        <div class="mon-row"><span>Queries per second (average)</span><strong>{{ monitor.mysql.qps ?? '—' }}</strong></div>
                        <div class="mon-row"><span>Total queries since start</span><strong>{{ num(monitor.mysql.queries) }}</strong></div>
                        <div class="mon-row"><span>Slow queries</span><strong :class="{ 'text-danger': monitor.mysql.slow_queries > 0 }">{{ num(monitor.mysql.slow_queries) }}</strong></div>
                        <div class="mon-row"><span>Failed connections</span><strong>{{ num(monitor.mysql.aborted) }}</strong></div>
                        <div class="mon-row"><span>MySQL uptime</span><strong>{{ monitor.mysql.uptime ?? '—' }}</strong></div>
                    </template>
                    <div class="mon-sub mt-3">Data size</div>
                    <div v-for="(d, i) in dbs" :key="i" class="mon-row"><span>{{ d.name }} <small class="text-muted">{{ (d.tables ?? []).length }} tables</small></span><strong>{{ bytes(d.total) }}</strong></div>
                    <div v-if="!dbs.length" class="text-muted small">No database sizes.</div>
                </div></div>
            </div>
            <div class="col-lg-6">
                <div class="card mon-card h-100"><div class="card-body">
                    <div class="mon-head"><span class="mon-ico"><i class="bi bi-clock-history"></i></span><span class="mon-title">Cron job usage</span></div>
                    <div class="row g-2 text-center mb-3">
                        <div class="col-4"><div class="mon-tile"><strong>{{ cronSummary.enabled }}</strong><span>enabled of {{ cronSummary.total }}</span></div></div>
                        <div class="col-4"><div class="mon-tile"><strong :class="{ 'text-danger': cronSummary.errors }">{{ cronSummary.errors }}</strong><span>with errors</span></div></div>
                        <div class="col-4"><div class="mon-tile"><strong :class="{ 'text-warning': cronSummary.overdue }">{{ cronSummary.overdue }}</strong><span>overdue</span></div></div>
                    </div>
                    <div class="mon-row"><span>Jobs that have run</span><strong>{{ cronSummary.ran }}</strong></div>
                    <div class="mon-row"><span>Average run time</span><strong>{{ cronSummary.avg }} s</strong></div>
                    <div class="mon-row"><span>Total of last runs</span><strong>{{ cronSummary.totalSeconds }} s</strong></div>
                    <div class="mon-sub mt-3">Slowest jobs (last run)</div>
                    <div v-for="j in cronSummary.slowest" :key="j.company + j.key" class="mon-row">
                        <span>{{ j.label }} <small class="text-muted">{{ j.company }}</small></span><strong>{{ j.seconds }} s</strong>
                    </div>
                    <div v-if="!cronSummary.slowest.length" class="text-muted small">No job has run yet.</div>
                    <p class="small text-muted mt-3 mb-0">Memory and CPU are not recorded per job (each job runs as its own process), so run time is the measure available.</p>
                </div></div>
            </div>
        </div>

        <!-- This project's own usage (not the whole server) -->
        <div v-if="projectOwn || projectDisk" class="row g-3 mt-0">
            <!-- Process usage needs Linux /proc: on Windows or a locked-down host the card is simply not shown -->
            <div v-if="projectOwn" class="col-lg-6">
                <div class="card mon-card h-100"><div class="card-body">
                    <div class="mon-head"><span class="mon-ico"><i class="bi bi-boxes"></i></span><span class="mon-title">This project's processes</span></div>
                    <div class="row g-2 text-center mb-3">
                        <div class="col-4"><div class="mon-tile"><strong>{{ projectOwn.total_count }}</strong><span>processes</span></div></div>
                        <div class="col-4"><div class="mon-tile"><strong>{{ bytes(projectOwn.total_rss) }}</strong><span>memory</span></div></div>
                        <div class="col-4"><div class="mon-tile"><strong>{{ projectOwn.total_cpu != null ? projectOwn.total_cpu + '%' : '…' }}</strong><span>CPU (of one core)</span></div></div>
                    </div>
                    <div v-for="p in projectOwn.processes" :key="p.name" class="mon-row">
                        <span>{{ p.name }} <small class="text-muted">× {{ p.count }}</small></span>
                        <strong>{{ bytes(p.rss) }} <small class="text-muted fw-normal">· {{ p.cpu != null ? p.cpu + '%' : '…' }}</small></strong>
                    </div>
                    <p class="small text-muted mt-3 mb-0">Only processes running under this site's server user (on shared hosting that is your account). CPU shows after the second refresh.</p>
                </div></div>
            </div>
            <div v-if="projectDisk" :class="projectOwn ? 'col-lg-6' : 'col-12'">
                <div class="card mon-card h-100"><div class="card-body">
                    <div class="mon-head"><span class="mon-ico"><i class="bi bi-folder2-open"></i></span><span class="mon-title">This project's disk</span></div>
                    <div class="mon-over-val mb-2">{{ bytes(projectDisk.total) }}</div>
                    <div v-for="d in projectDisk.parts" :key="d.name" class="mon-row">
                        <span>{{ d.name }}</span><strong>{{ bytes(d.bytes) }}</strong>
                    </div>
                    <p class="small text-muted mt-3 mb-0">Measured {{ projectDisk.measured }} (rebuilt hourly or with Refresh data). Database size is under Database.</p>
                </div></div>
            </div>
        </div>
    </MonitorLayout>
</template>

<style scoped>
.mon-over { display: flex; align-items: center; gap: 12px; }
.mon-over-val { font-size: 1.6rem; font-weight: 600; line-height: 1.1; }
.mon-over-val small { font-size: 0.8rem; font-weight: 500; color: var(--bs-secondary-color, #6c757d); }
.mon-over-sub { font-size: 0.74rem; color: var(--bs-secondary-color, #6c757d); }
</style>
