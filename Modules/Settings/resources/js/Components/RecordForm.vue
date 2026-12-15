<script setup>
import { computed } from 'vue';
import DynamicField from './DynamicField.vue';
import { formFields, passes } from './crudRules.js';

// The fields of the Add / Edit form, in the order of the columns (Data Studio -> Columns, drag to reorder).
// A required field is marked with *.
// Used by the modal on the data screen and by the separate Add / Edit page.
const props = defineProps({
    def: { type: Object, required: true },
    form: { type: Object, required: true }, // { column: value }, edited in place
    errors: { type: Object, default: () => ({}) },
    message: { type: String, default: '' },
    mode: { type: String, default: 'add' }, // 'add' | 'edit': a column can be in one form only
});

// Fields hidden by a "field visible" rule are not shown (the server ignores them too).
const visible = computed(() => formFields(props.def, props.mode).filter((c) => passes(props.def.conditions, 'field_visible', c.name, props.form)));
// A field is also required while a "make required when" rule matches the current form.
const isRequired = (c) => c.required || (props.def.conditions ?? []).some((x) => x.scope === 'validation' && x.target === c.name && passes([x], 'validation', c.name, props.form));
const wide = computed(() => visible.value.length > 4);
const anyRequired = computed(() => visible.value.some(isRequired));
</script>

<template>
    <div class="rf">
        <div v-if="message" class="rf-alert"><i class="bi bi-exclamation-triangle"></i> {{ message }}</div>

        <div v-if="anyRequired" class="rf-note"><span class="rf-star">*</span> must be filled in</div>
        <div :class="['rf-grid', { one: !wide }]">
            <DynamicField v-for="c in visible" :key="c.name" v-model="form[c.name]" :col="{ ...c, required: isRequired(c) }" :slug="def.slug" :error="errors[c.name]" />
        </div>
        <div v-if="!visible.length" class="text-muted small">This screen has no editable fields.</div>
    </div>
</template>

<style scoped>
.rf-alert { display: flex; align-items: center; gap: 8px; padding: 9px 12px; margin-bottom: 14px; border-radius: 10px; font-size: .82rem; color: #b91c1c; background: rgba(239, 68, 68, .09); border: 1px solid rgba(239, 68, 68, .3); }
.rf-note { margin-bottom: 14px; font-size: .84rem; color: var(--text-main); }
.rf-star { font-size: 1.05rem; font-weight: 800; color: #dc2626; }
.rf-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0 24px; }
.rf-grid.one { grid-template-columns: minmax(0, 1fr); }
@media (max-width: 640px) { .rf-grid { grid-template-columns: minmax(0, 1fr); } }
</style>
