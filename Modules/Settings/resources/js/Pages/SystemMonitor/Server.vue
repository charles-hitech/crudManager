<script setup>
import { computed } from 'vue';
import MonitorLayout from '../../Components/MonitorLayout.vue';
import { bytes, barClass } from '../../Components/monitorFormat.js';
import { useMonitorLive } from '../../Components/useMonitorLive.js';

const props = defineProps({
    monitor: Object,
    autoRefresh: { type: Boolean, default: true },
    refreshSeconds: { type: Number, default: 10 },
});
const { liveData, liveLoaded, liveError, poll, spark, sparkArea, sparkLastTop, beatSpeed } = useMonitorLive(props.live);
const sched = computed(() => props.monitor.scheduler);
</script>

<template>
    <MonitorLayout active="server" subtitle="CPU, memory, disk and environment of the machine running this site." :monitor="monitor" :auto-refresh="autoRefresh" :refresh-seconds="refreshSeconds" @tick="poll">
        <div class="row g-3 mb-3">
            <div class="col-md-4">
                <div class="card mon-card h-100"><div class="card-body">
                    <div class="mon-head"><span class="mon-ico mon-beat" :style="{ '--beat': beatSpeed }"><i class="bi bi-heart-pulse"></i></span><span class="mon-title">CPU</span>
                        <span v-if="liveError" class="badge text-bg-warning ms-auto">update failed</span><span v-else class="ms-auto small text-muted">{{ liveData.time }}</span></div>
                    <template v-if="liveData.cpu">
                        <div class="mon-value">{{ liveData.cpu.percent }}<small>%</small></div>
                        <div class="progress mon-bar"><div class="progress-bar" :class="barClass(liveData.cpu.percent)" :style="{ width: liveData.cpu.percent + '%' }"></div></div>
                        <div v-if="spark" class="mon-pulse" :style="{ '--beat': beatSpeed }">
                            <svg viewBox="0 0 100 30" preserveAspectRatio="none" class="mon-spark">
                                <defs><linearGradient id="monFill" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="currentColor" stop-opacity="0.28" /><stop offset="100%" stop-color="currentColor" stop-opacity="0" /></linearGradient></defs>
                                <polygon :points="sparkArea" fill="url(#monFill)" />
                                <polyline :points="spark" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" vector-effect="non-scaling-stroke" />
                            </svg>
                            <span class="mon-dot" :style="{ top: sparkLastTop + '%' }"></span>
                        </div>
                        <div v-else class="small text-muted mt-3">Collecting readings for the graph…</div>
                        <div class="mon-meta"><span>{{ liveData.cpu.cores ? liveData.cpu.cores + ' cores' : '' }}</span><span v-if="liveData.load">Load {{ liveData.load.join(' / ') }}</span></div>
                    </template>
                    <div v-else class="text-muted">{{ liveLoaded || liveError ? 'Unavailable on this host' : 'Loading…' }}</div>
                </div></div>
            </div>
            <div class="col-md-4">
                <div class="card mon-card h-100"><div class="card-body">
                    <div class="mon-head"><span class="mon-ico"><i class="bi bi-memory"></i></span><span class="mon-title">Memory</span></div>
                    <template v-if="liveData.memory">
                        <div class="mon-value">{{ liveData.memory.percent }}<small>%</small></div>
                        <div class="progress mon-bar"><div class="progress-bar" :class="barClass(liveData.memory.percent)" :style="{ width: liveData.memory.percent + '%' }"></div></div>
                        <div class="mon-meta"><span>{{ bytes(liveData.memory.used) }} used</span><span>{{ bytes(liveData.memory.total) }} total</span></div>
                        <div v-if="liveData.memory.swap_total" class="mon-meta"><span>Swap {{ bytes(liveData.memory.swap_used) }} / {{ bytes(liveData.memory.swap_total) }}</span></div>
                    </template>
                    <div v-else class="text-muted">{{ liveLoaded || liveError ? 'Unavailable on this host' : 'Loading…' }}</div>
                </div></div>
            </div>
            <div class="col-md-4">
                <div class="card mon-card h-100"><div class="card-body">
                    <div class="mon-head"><span class="mon-ico"><i class="bi bi-clock-history"></i></span><span class="mon-title">Server cron</span></div>
                    <div class="mon-value" :class="{ 'text-success': sched?.status === 'running', 'text-danger': sched?.status === 'stopped', 'text-muted': !sched || sched.status === 'unknown' }" style="font-size: 1.6rem">
                        {{ sched?.status === 'running' ? 'Running' : sched?.status === 'stopped' ? 'Not running' : 'Unknown' }}
                    </div>
                    <div class="small text-muted mt-2">
                        <template v-if="sched?.last">Last tick {{ sched.last }}<br />({{ sched.ago }})</template>
                        <template v-else>No heartbeat yet. It appears after <code>schedule:run</code> runs once.</template>
                    </div>
                </div></div>
            </div>
        </div>

        <div class="row g-3">
            <div class="col-lg-7">
                <div class="card mon-card h-100"><div class="card-body">
                    <div class="mon-head"><span class="mon-ico"><i class="bi bi-hdd"></i></span><span class="mon-title">Disk storage</span></div>
                    <div v-if="!monitor.disk" class="text-muted">Unavailable on this host</div>
                    <template v-else>
                        <div v-for="(v, label) in { 'Project disk': monitor.disk.project, 'Storage disk': monitor.disk.storage }" :key="label" class="mb-3">
                            <template v-if="v">
                                <div class="d-flex justify-content-between gap-2 small mb-1"><strong>{{ label }}</strong><span>{{ bytes(v.used) }} / {{ bytes(v.total) }} · {{ v.percent }}%</span></div>
                                <div class="progress mon-bar"><div class="progress-bar" :class="barClass(v.percent)" :style="{ width: v.percent + '%' }"></div></div>
                                <div class="mon-meta"><span class="text-break d-none d-sm-inline">{{ v.path }}</span><span>{{ bytes(v.free) }} free</span></div>
                            </template>
                        </div>
                        <div class="mon-sub">Folders</div>
                        <div v-for="f in monitor.disk.folders" :key="f.label" class="mon-row"><span>{{ f.label }}</span><strong>{{ bytes(f.bytes) }}</strong></div>
                    </template>
                </div></div>
            </div>
            <div class="col-lg-5">
                <div class="card mon-card h-100"><div class="card-body">
                    <div class="mon-head"><span class="mon-ico"><i class="bi bi-server"></i></span><span class="mon-title">Environment</span></div>
                    <template v-if="monitor.server">
                        <div class="mon-row"><span>OS</span><strong>{{ monitor.server.os }}</strong></div>
                        <div class="mon-row"><span>PHP</span><strong>{{ monitor.server.php }} <small class="text-muted fw-normal">limit {{ monitor.server.php_memory_limit }}</small></strong></div>
                        <div class="mon-row"><span>Laravel</span><strong>{{ monitor.server.laravel }}</strong></div>
                        <div class="mon-row"><span>MySQL</span><strong>{{ monitor.server.mysql ?? '—' }}</strong></div>
                        <div class="mon-row"><span>Environment</span><strong>{{ monitor.server.environment }}</strong></div>
                        <div class="mon-row"><span>Timezone</span><strong>{{ monitor.server.timezone }}</strong></div>
                        <div v-if="monitor.server.uptime" class="mon-row"><span>Uptime</span><strong>{{ monitor.server.uptime }}</strong></div>
                    </template>
                    <div v-else class="text-muted">Unavailable</div>
                </div></div>
            </div>
        </div>
    </MonitorLayout>
</template>

<style scoped>
.mon-spark { width: 100%; height: 56px; display: block; color: #0d946c; overflow: visible; }
.mon-pulse { position: relative; margin-top: 12px; }
/* Dot on the newest reading, with an expanding ring like a heartbeat monitor */
.mon-dot { position: absolute; right: -4px; width: 9px; height: 9px; margin-top: -4px; border-radius: 50%; background: #0d946c; transition: top 0.4s ease; }
.mon-dot::after { content: ''; position: absolute; inset: 0; border-radius: 50%; background: #0d946c; animation: mon-ring var(--beat, 1s) ease-out infinite; }
.mon-beat { animation: mon-beat var(--beat, 1s) ease-in-out infinite; }
@keyframes mon-ring { 0% { transform: scale(1); opacity: 0.6; } 100% { transform: scale(3.2); opacity: 0; } }
@keyframes mon-beat { 0%, 100% { transform: scale(1); } 12% { transform: scale(1.18); } 24% { transform: scale(1); } 36% { transform: scale(1.12); } 48% { transform: scale(1); } }
@media (prefers-reduced-motion: reduce) { .mon-beat, .mon-dot::after { animation: none; } }
</style>
