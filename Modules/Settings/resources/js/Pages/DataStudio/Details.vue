<script setup>
import SmartLink from '@/Components/SmartLink.vue';
import { Head } from '@inertiajs/vue3';
import RecordDetails from '../../Components/RecordDetails.vue';

// One record on its own page (a screen with "Row details" set to Separate page in Data Studio -> Settings).
const props = defineProps({ def: { type: Object, required: true }, details: { type: Object, required: true } });
const back = `/settings/data/${props.def.slug}`;
const canEdit = !!(props.def.actions.edit && props.details.can.edit);
</script>

<template>
    <div class="dsf container-fluid">
        <Head :title="'Record #' + details.id + ' · ' + def.title" />

        <nav class="dsf-crumb">
            <SmartLink href="/settings/data-studio">Data Studio</SmartLink><i class="bi bi-chevron-right"></i>
            <SmartLink :href="back">{{ def.title }}</SmartLink><i class="bi bi-chevron-right"></i>
            <span>Record #{{ details.id }}</span>
        </nav>

        <header class="dsf-head">
            <span class="dsf-chip"><i class="bi bi-eye"></i></span>
            <div>
                <h2 class="dsf-title">Record details<span class="dsf-id">#{{ details.id }}</span></h2>
                <div class="dsf-sub">{{ def.title }}</div>
            </div>
        </header>

        <section class="dsf-card"><RecordDetails :fields="details.fields" :status="def.status" /></section>

        <div class="dsf-bar">
            <SmartLink :href="back" class="dsf-btn"><i class="bi bi-arrow-left"></i> Back to list</SmartLink>
            <SmartLink v-if="canEdit" :href="`${back}/edit/${details.id}`" class="dsf-btn primary"><i class="bi bi-pencil"></i> Edit</SmartLink>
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
.dsf-card { padding: 8px 26px 12px; border: 1px solid var(--card-border); border-radius: 12px; background: var(--card-bg); }
.dsf-bar { display: flex; align-items: center; justify-content: flex-end; gap: 10px; margin-top: 16px; }
.dsf-btn { display: inline-flex; align-items: center; gap: 6px; height: 40px; padding: 0 24px; border: 1px solid rgba(100, 116, 139, .55); border-radius: 999px; background: var(--card-bg); color: var(--text-main); font-size: .9rem; font-weight: 600; text-decoration: none; }
.dsf-btn:hover { border-color: var(--accent); color: var(--accent); }
.dsf-btn.primary { color: #fff; border-color: var(--accent); background: var(--accent); }
.dsf-btn.primary:hover { color: #fff; filter: brightness(1.08); }
@media (max-width: 640px) { .dsf-card { padding: 4px 14px 8px; } .dsf-bar .dsf-btn { flex: 1 1 0; justify-content: center; } }
</style>
