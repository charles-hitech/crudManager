<script setup>
import PushDevicesPanel from './PushDevicesPanel.vue';

// Avatar menu > Notifications: the same "My devices" panel as My Profile > Notifications, in a dialog.
const emit = defineEmits(['close']);
</script>

<template>
    <div class="pd-back" @mousedown.self="emit('close')">
        <div class="pd-box" role="dialog" aria-modal="true" aria-label="Notifications">
            <div class="d-flex align-items-start gap-2 mb-3">
                <span class="pd-ic"><i class="bi bi-bell"></i></span>
                <div class="flex-grow-1">
                    <h6 class="mb-0 fw-bold">Notifications on my devices</h6>
                    <div class="small text-muted">Get alerts on this browser or phone, even when the app is closed.</div>
                </div>
                <button type="button" class="btn-close" aria-label="Close" @click="emit('close')"></button>
            </div>
            <PushDevicesPanel />
        </div>
    </div>
</template>

<style scoped>
.pd-back { position: fixed; inset: 0; z-index: 2100; background: rgba(15, 23, 42, .45); display: grid; place-items: center; padding: 16px; }
.pd-box { width: min(480px, 100%); max-height: 90vh; overflow: auto; background: var(--bs-body-bg, #fff); color: var(--bs-body-color); border-radius: 14px; padding: 20px; box-shadow: 0 20px 50px rgba(0, 0, 0, .3); }
.pd-ic { flex: none; width: 38px; height: 38px; border-radius: 10px; display: grid; place-items: center; font-size: 1.1rem; background: rgba(var(--accent-rgb, 5, 150, 105), .12); color: rgb(var(--accent-rgb, 5, 150, 105)); }
</style>
