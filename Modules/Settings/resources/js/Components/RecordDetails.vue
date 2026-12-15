<script setup>
import { formatCell } from './crudFormat.js';
import StatusBadge from './StatusBadge.vue';

// Every column of one record as label / value, in column order. JSON and long text get a full-width scrollable block.
// fields: [{ name, label, field_type, options, value }]; status: the screen's status config (badge for that column).
defineProps({ fields: { type: Array, required: true }, status: { type: Object, default: null } });

const isLong = (f) => (f.field_type === 'json' || f.field_type === 'textarea') && f.value !== null && f.value !== '';
function pretty(v) {
    try {
        return JSON.stringify(JSON.parse(v), null, 2);
    } catch {
        return String(v);
    }
}
</script>

<template>
    <dl class="rd">
        <div v-for="f in fields" :key="f.name" :class="['rd-item', { 'rd-wide': isLong(f) }]">
            <dt>{{ f.label }}</dt>
            <dd>
                <StatusBadge v-if="status && status.column === f.name" :value="f.value" :values="status.values" />
                <pre v-else-if="isLong(f)" class="rd-pre">{{ f.field_type === 'json' ? pretty(f.value) : f.value }}</pre>
                <template v-else>
                    <template v-for="c in [formatCell(f, f.value, f.label_text)]" :key="f.name">
                        <span v-if="c.kind === 'bool'" :class="['rd-yn', c.yes ? 'yes' : 'no']">{{ c.text }}</span>
                        <span v-else-if="c.kind === 'empty'" class="rd-null">{{ c.text }}</span>
                        <span v-else class="rd-val">{{ f.field_type === 'datetime' || f.field_type === 'date' ? c.title || c.text : c.text }}</span>
                    </template>
                </template>
            </dd>
        </div>
    </dl>
</template>

<style scoped>
.rd { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0 28px; margin: 0; }
.rd-item { min-width: 0; padding: 10px 0; border-bottom: 1px solid var(--card-border); }
.rd-wide { grid-column: 1 / -1; }
dt { margin-bottom: 3px; font-size: .78rem; font-weight: 600; color: var(--text-muted); }
dd { margin: 0; font-size: .92rem; color: var(--text-main); overflow-wrap: anywhere; }
.rd-null { color: var(--text-muted); }
.rd-yn { padding: 2px 10px; border-radius: 999px; font-size: .76rem; font-weight: 700; }
.rd-yn.yes { color: #047857; background: rgba(16, 185, 129, .14); }
.rd-yn.no { color: var(--text-muted); background: rgba(100, 116, 139, .14); }
.rd-pre { max-height: 240px; margin: 4px 0 0; padding: 10px 12px; overflow: auto; border-radius: 8px; font-size: .8rem; white-space: pre-wrap; word-break: break-word; color: var(--text-main); background: rgba(100, 116, 139, .1); }
@media (max-width: 640px) { .rd { grid-template-columns: minmax(0, 1fr); } }
</style>
