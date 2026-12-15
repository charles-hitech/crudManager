<script setup>
// The "per run" box of one sync, shown inline on the row of its switch (What to Sync / Pull options / Push options).
// Blank = the group default (pulls: no limit; pushes: "Records per run"). `progress` = where that sync has got to.
defineProps({
    model: { type: Object, required: true },
    field: { type: String, required: true },
    max: { type: Number, default: 500 },
    placeholder: { type: String, default: 'No limit' },
    canWrite: { type: Boolean, default: true },
    error: { type: String, default: '' },
    label: { type: String, default: 'Records' },
});
</script>

<template>
    <div class="batch-box">
        <input
            :id="field" v-model="model[field]" type="number" min="1" :max="max" class="form-control batch-input"
            :class="{ 'is-invalid': error, 'is-set': String(model[field] ?? '') !== '' }" :placeholder="placeholder" :disabled="!canWrite" :aria-label="label + ' per run'"
        />
        <span class="batch-unit">per run</span>
        <button v-if="canWrite && String(model[field] ?? '') !== ''" type="button" class="batch-clear" title="Clear (use the default)" @click="model[field] = ''"><i class="bi bi-x-lg"></i></button>
        <span v-else class="batch-clear-gap"></span>
    </div>
</template>
