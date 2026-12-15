<script setup>
import { computed, onMounted, ref } from 'vue';
import { push, loadPush, enableHere, disableHere, removeDevice, renameDevice, sendTest, pushSupported, isThisDevice } from '@/composables/usePush.js';

// "My devices": switch push notifications on / off for this browser or phone, rename or remove devices, send a test.
// Used inside the avatar-menu dialog (PushDevicesModal) and the Notifications tab of My Profile.
const editing = ref(null);
const label = ref('');
const supported = pushSupported();
const here = computed(() => push.devices.some(isThisDevice));
onMounted(loadPush);

function startRename(d) { editing.value = d.id; label.value = d.label; }
async function saveRename(d) {
    if (label.value.trim()) await renameDevice(d.id, label.value.trim());
    editing.value = null;
}
const when = (v) => (v ? new Date(v).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }) : 'never');
</script>

<template>
    <div>
        <div v-if="!push.loaded" class="text-muted small">Loading…</div>
        <div v-else-if="!push.allowed" class="alert alert-secondary small py-2 mb-0"><i class="bi bi-info-circle me-1"></i>Push notifications are not available for your account. An administrator can allow them in Settings &rsaquo; Notifications.</div>
        <template v-else>
            <div v-if="!supported" class="alert alert-warning small py-2"><i class="bi bi-exclamation-triangle me-1"></i>This browser cannot receive push notifications. It needs https; on an iPhone add the app to the Home Screen first (iOS 16.4 or newer).</div>
            <div v-else-if="push.permission === 'denied'" class="alert alert-warning small py-2"><i class="bi bi-exclamation-triangle me-1"></i>Notifications are blocked for this site. Allow them in the browser's site settings, then try again.</div>

            <div class="pd-here">
                <div>
                    <div class="fw-semibold"><i :class="['bi me-1', here ? 'bi-check-circle-fill text-success' : 'bi-circle text-muted']"></i>This device</div>
                    <div class="small text-muted">{{ here ? 'Notifications are on.' : 'Notifications are off.' }}</div>
                </div>
                <button v-if="!here" type="button" class="btn btn-sm btn-primary" :disabled="push.busy || !supported" @click="enableHere()"><i class="bi bi-bell me-1"></i>{{ push.busy ? 'Working…' : 'Enable on this device' }}</button>
                <button v-else type="button" class="btn btn-sm btn-outline-secondary" :disabled="push.busy" @click="disableHere"><i class="bi bi-bell-slash me-1"></i>Turn off here</button>
            </div>

            <div v-if="push.error" class="text-danger small mt-2">{{ push.error }}</div>
            <div v-else-if="push.message" class="text-success small mt-2">{{ push.message }}</div>

            <div class="small text-uppercase fw-semibold text-muted mt-3 mb-1">My devices ({{ push.devices.length }})</div>
            <div v-if="!push.devices.length" class="small text-muted">No device yet.</div>
            <ul v-else class="pd-list">
                <li v-for="d in push.devices" :key="d.id">
                    <i :class="['bi', isThisDevice(d) ? 'bi-phone-fill text-success' : 'bi-phone']"></i>
                    <div class="flex-grow-1 min-w-0">
                        <template v-if="editing === d.id">
                            <input v-model="label" class="form-control form-control-sm" maxlength="120" @keyup.enter="saveRename(d)" @keyup.esc="editing = null" />
                        </template>
                        <template v-else>
                            <div class="fw-semibold text-truncate">{{ d.label }} <span v-if="isThisDevice(d)" class="badge text-bg-success ms-1">this device</span><span v-if="d.signed_out" class="badge text-bg-secondary ms-1" title="Signed out here; alerts arrive without details until you sign in again">signed out</span></div>
                            <div class="small text-muted">Last notification: {{ when(d.last_used_at) }}</div>
                        </template>
                    </div>
                    <template v-if="editing === d.id">
                        <button type="button" class="btn btn-sm btn-primary" @click="saveRename(d)"><i class="bi bi-check2"></i></button>
                    </template>
                    <template v-else>
                        <button type="button" class="btn btn-sm btn-link py-0" title="Rename" @click="startRename(d)"><i class="bi bi-pencil"></i></button>
                        <button type="button" class="btn btn-sm btn-link text-danger py-0" title="Remove this device" @click="removeDevice(d.id)"><i class="bi bi-trash3"></i></button>
                    </template>
                </li>
            </ul>

            <div class="d-flex justify-content-end mt-3">
                <button type="button" class="btn btn-sm btn-outline-primary" :disabled="!push.devices.length" @click="sendTest"><i class="bi bi-send me-1"></i>Send me a test</button>
            </div>
        </template>
    </div>
</template>

<style scoped>
.pd-here { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 12px; border: 1px solid var(--bs-border-color, #dee2e6); border-radius: 12px; }
.pd-list { list-style: none; margin: 0; padding: 0; }
.pd-list li { display: flex; align-items: center; gap: 10px; padding: 8px 0; border-top: 1px solid var(--bs-border-color, #eee); }
.pd-list li > i { font-size: 1.2rem; }
</style>
