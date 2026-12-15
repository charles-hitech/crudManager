<script setup>
import SmartLink from '@/Components/SmartLink.vue';
import { onBeforeUnmount, onMounted, reactive } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import RecordForm from '../../Components/RecordForm.vue';
import { blankForm } from '../../Components/crudRules.js';
import { useRecordSave } from '../../Components/useRecordSave.js';

// Add / Edit as its own page (a screen set to "Separate page" in Data Studio -> Settings).
const props = defineProps({ def: { type: Object, required: true }, recordId: { type: [String, Number], default: null }, row: { type: Object, default: null } });

const back = `/settings/data/${props.def.slug}`;
const editing = props.recordId !== null;
const form = reactive(props.row ? { ...props.row } : blankForm(props.def));
const rec = useRecordSave(props.def.slug);

async function submit() {
    if (!(await rec.save(props.recordId, form))) return;
    // The list page shows this message when it opens.
    sessionStorage.setItem('ds:flash', JSON.stringify({ type: 'success', text: editing ? 'Record saved.' : 'Record added.' }));
    router.visit(back);
}
const onKey = (e) => { if (e.key === 'Enter' && (e.ctrlKey || e.metaKey) && !rec.saving) submit(); };
onMounted(() => window.addEventListener('keydown', onKey));
onBeforeUnmount(() => window.removeEventListener('keydown', onKey));
</script>

<template>
    <div class="dsf container-fluid">
        <Head :title="(editing ? 'Edit record' : 'Add record') + ' · ' + def.title" />

        <nav class="dsf-crumb">
            <SmartLink href="/settings/data-studio">Data Studio</SmartLink><i class="bi bi-chevron-right"></i>
            <SmartLink :href="back">{{ def.title }}</SmartLink><i class="bi bi-chevron-right"></i>
            <span>{{ editing ? 'Edit record #' + recordId : 'Add record' }}</span>
        </nav>

        <header class="dsf-head">
            <span class="dsf-chip"><i :class="['bi', editing ? 'bi-pencil-square' : 'bi-plus-lg']"></i></span>
            <div>
                <h2 class="dsf-title">{{ editing ? 'Edit record' : 'Add record' }}<span v-if="editing" class="dsf-id">#{{ recordId }}</span></h2>
                <div class="dsf-sub">{{ def.title }}</div>
            </div>
        </header>

        <section class="dsf-card">
            <RecordForm :def="def" :form="form" :errors="rec.errors" :message="rec.message" :mode="editing ? 'edit' : 'add'" />
        </section>

        <div class="dsf-bar">
            <span class="dsf-hint"><kbd>Ctrl</kbd>+<kbd>Enter</kbd> save</span>
            <SmartLink :href="back" class="dsf-btn">Cancel</SmartLink>
            <button type="button" class="dsf-btn primary" :disabled="rec.saving" @click="submit"><i class="bi bi-check-lg"></i> {{ rec.saving ? 'Saving…' : 'Save' }}</button>
        </div>
    </div>
</template>

<style scoped>
.dsf { max-width: 980px; }
.dsf-crumb { display: flex; align-items: center; gap: 8px; margin-bottom: 14px; font-size: .84rem; color: var(--text-muted); }
.dsf-crumb a { color: var(--accent); text-decoration: none; }
.dsf-crumb a:hover { text-decoration: underline; }
.dsf-crumb i { font-size: .65rem; }
.dsf-crumb span { color: var(--text-main); font-weight: 600; }
.dsf-head { display: flex; align-items: center; gap: 14px; margin-bottom: 18px; }
.dsf-chip { display: inline-flex; align-items: center; justify-content: center; width: 44px; height: 44px; border-radius: 10px; font-size: 1.25rem; color: #fff; background: var(--accent); }
.dsf-title { margin: 0; font-size: 1.35rem; font-weight: 700; color: var(--text-main); }
.dsf-id { margin-left: 8px; font-size: .95rem; font-weight: 600; color: var(--text-muted); }
.dsf-sub { font-size: .85rem; color: var(--text-muted); }
.dsf-card { padding: 24px 26px 8px; border: 1px solid var(--card-border); border-radius: 12px; background: var(--card-bg); }
.dsf-bar { position: sticky; bottom: 0; z-index: 5; display: flex; align-items: center; justify-content: flex-end; gap: 10px; margin-top: 16px; padding: 12px 16px; border: 1px solid var(--card-border); border-radius: 12px; background: var(--card-bg); box-shadow: 0 -4px 16px rgba(15, 23, 42, .08); }
.dsf-hint { margin-right: auto; font-size: .78rem; color: var(--text-muted); }
.dsf-hint kbd { padding: 1px 6px; border-radius: 5px; font-size: .72rem; color: var(--text-main); background: var(--card-bg); border: 1px solid var(--card-border); box-shadow: none; }
.dsf-btn { display: inline-flex; align-items: center; gap: 6px; height: 40px; padding: 0 24px; border: 1px solid rgba(100, 116, 139, .55); border-radius: 999px; background: var(--card-bg); color: var(--text-main); font-size: .9rem; font-weight: 600; text-decoration: none; }
.dsf-btn:hover:not(:disabled) { border-color: var(--accent); color: var(--accent); }
.dsf-btn.primary { color: #fff; border-color: var(--accent); background: var(--accent); }
.dsf-btn.primary:hover:not(:disabled) { color: #fff; filter: brightness(1.08); }
.dsf-btn:disabled { opacity: .6; }
@media (max-width: 640px) {
    .dsf-hint { display: none; }
    .dsf-card { padding: 18px 14px 4px; }
    .dsf-bar { margin-left: -4px; margin-right: -4px; }
    .dsf-bar .dsf-btn { flex: 1 1 0; justify-content: center; }
}
</style>
