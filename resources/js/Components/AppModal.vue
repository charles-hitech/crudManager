<script setup>
// Minimal Bootstrap modal driven by Vue state (Bootstrap JS is not bundled).
defineProps({ show: Boolean, dialogClass: { type: String, default: '' }, contentClass: { type: String, default: '' } });
defineEmits(['close']);
</script>

<template>
    <Teleport to="body">
        <div v-if="show" class="modal-backdrop fade show"></div>
        <div v-if="show" class="modal fade show d-block" tabindex="-1">
            <div :class="['modal-dialog', dialogClass]">
                <div :class="['modal-content', contentClass]">
                    <slot />
                </div>
            </div>
        </div>
    </Teleport>
</template>
