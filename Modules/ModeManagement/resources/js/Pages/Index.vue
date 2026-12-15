<script setup>
import PageTitle from '@/Components/PageTitle.vue';
import { computed, ref, watch } from 'vue';
import { router, Head } from '@inertiajs/vue3';
import ModeManagementModal from '../Components/ModeManagementModal.vue';
import PinField from '@/Components/PinField.vue';
import { usePinRequest } from '@/composables/useConfirm.js';

const props = defineProps({ pageTitle: String, modes: Array, activeMode: String, canReset: Boolean });

const ucfirst = (s) => (s ? s.charAt(0).toUpperCase() + s.slice(1) : '');
const demoMode = computed(() => props.modes.find((m) => m.name === 'demo'));

const switchTarget = ref(null);
const resetTarget = ref(null);
const resetConfirm = ref('');
const cronTarget = ref(null); // cron on/off: the switch only opens the modal below
const plainBusy = ref(false); // switching to Demo needs no master password

// The master password is asked INSIDE each modal (PinField), never in a second dialog on top. A wrong PIN shows its
// message under the box (attempts left, lock countdown) and the modal stays open until the request succeeds.
const pinReq = usePinRequest();
const pin = pinReq.state;
const pinOk = ref(false); // PinField has checked the typed master password and it is correct
const busy = computed(() => pin.busy || plainBusy.value);
const pinReady = computed(() => pinOk.value && !pin.busy);
watch([cronTarget, switchTarget, resetTarget], () => pinReq.reset()); // a freshly opened modal starts with an empty box
watch(resetTarget, () => { resetConfirm.value = ''; });

function doToggleCron() {
    pinReq.send('/mode/toggle-cron', { mode_name: cronTarget.value.name }, { onSuccess: () => (cronTarget.value = null) });
}
// Only switching to Live needs the PIN; Demo does not.
function doSwitch() {
    const target = switchTarget.value;
    if (target === 'live') {
        pinReq.send('/mode/switch', { mode_name: target }, { onSuccess: () => (switchTarget.value = null) });
        return;
    }
    plainBusy.value = true;
    router.post('/mode/switch', { mode_name: target }, { onFinish: () => (plainBusy.value = false), onSuccess: () => (switchTarget.value = null) });
}
function doReset() {
    pinReq.send('/mode/reset', { mode_name: resetTarget.value, confirm: resetConfirm.value.trim() === 'RESET' ? 'RESET' : '' }, { onSuccess: () => (resetTarget.value = null) });
}
</script>

<template>

    <div class="row mb-4">
        <div class="col-12 d-flex align-items-center gap-3">
            <PageTitle class="mb-0" />
            <span v-if="activeMode === 'live'" class="badge bg-success fs-6 px-3 py-2">LIVE MODE</span>
            <span v-else class="badge bg-warning text-dark fs-6 px-3 py-2">DEMO MODE</span>
        </div>
        <div class="col-12 mt-1">
            <p class="text-muted mb-0">Demo and Live modes are fully isolated — separate credentials, mappings, and transaction data. Switching modes is instant and non-destructive.</p>
        </div>
    </div>

    <div class="row">
        <div class="col-lg-8">
            <div class="card shadow-sm">
                <div class="card-header"><strong><i class="bi bi-list-check"></i> Available Modes</strong></div>
                <div class="card-body p-0 table-responsive">
                    <table class="table table-hover mb-0 align-middle">
                        <thead class="table-light">
                            <tr>
                                <th>Mode</th>
                                <th>UI Active</th>
                                <th>Cron Enabled</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="mode in modes" :key="mode.name">
                                <td>
                                    <strong>{{ ucfirst(mode.name) }}</strong>
                                    <span v-if="mode.name === activeMode" :class="['badge', activeMode === 'live' ? 'bg-danger' : 'bg-warning text-dark', 'ms-2']">Active</span>
                                    <small v-if="mode.label" class="text-muted d-block">{{ mode.label }}</small>
                                </td>
                                <td>
                                    <span v-if="mode.is_active" class="badge bg-success"><i class="bi bi-check-circle"></i> Yes</span>
                                    <span v-else class="badge bg-secondary">No</span>
                                </td>
                                <td>
                                    <div class="form-check form-switch mb-0">
                                        <input class="form-check-input cron-toggle" type="checkbox" role="switch" :checked="mode.cron_enabled"
                                               :title="mode.cron_enabled ? 'Disable cron for this mode' : 'Enable cron for this mode'"
                                               @click.prevent="cronTarget = mode" />
                                    </div>
                                </td>
                                <td class="text-end">
                                    <button v-if="!mode.is_active" type="button" class="btn btn-sm btn-outline-primary" @click="switchTarget = mode.name">
                                        <i class="bi bi-arrow-repeat"></i> Switch to {{ ucfirst(mode.name) }}
                                    </button>
                                    <span v-else class="text-muted small">Currently active</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-lg-4 mt-3 mt-lg-0">
            <div class="card shadow-sm border-info">
                <div class="card-header bg-info bg-opacity-10 text-info"><strong><i class="bi bi-info-circle"></i> About Modes</strong></div>
                <div class="card-body small">
                    <p><strong>Demo mode</strong> is for testing your integration without affecting your live data. All synced data stays isolated in the demo environment.</p>
                    <p><strong>Live mode</strong> uses your real live data.</p>
                    <hr />
                    <p><strong>UI Active</strong> — which mode the browser interface is currently showing and operating in.</p>
                    <p class="mb-0"><strong>Cron Enabled</strong> — whether the scheduled cron job will sync this mode automatically. You can enable cron on multiple modes simultaneously.</p>
                </div>
            </div>
        </div>
    </div>

    <div v-if="demoMode && canReset" class="row mt-4">
        <div class="col-12">
            <div class="card shadow-sm border-danger">
                <div class="card-header bg-danger bg-opacity-10 text-danger"><strong><i class="bi bi-exclamation-triangle-fill"></i> Danger Zone</strong></div>
                <div class="card-body">
                    <div class="row align-items-center">
                        <div class="col-md-8">
                            <h6 class="mb-1">Reset Demo Mode Data</h6>
                            <p class="text-muted small mb-0">
                                Permanently deletes all locally stored data for <strong>Demo mode</strong>:
                                invoices, payments, credit notes, purchase orders, inventory adjustments,
                                product/supplier/customer mappings, sync logs, sync state, and API payloads.
                            </p>
                            <p class="text-muted small mt-1 mb-0">
                                <i class="bi bi-shield-check text-success"></i>
                                <strong>Kept intact:</strong> ERPLY credentials, account mappings, and all settings.
                            </p>
                        </div>
                        <div class="col-md-4 text-md-end mt-3 mt-md-0">
                            <button type="button" class="btn btn-outline-danger" @click="resetTarget = 'demo'">
                                <i class="bi bi-trash3"></i> Reset Demo Data
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <ModeManagementModal :show="!!resetTarget" content-class="border-danger" @close="resetTarget = null">
        <div class="modal-header bg-danger text-white">
            <h5 class="modal-title"><i class="bi bi-trash3-fill"></i> Reset <span>{{ ucfirst(resetTarget) }}</span> Mode Data</h5>
            <button type="button" class="btn-close btn-close-white" @click="resetTarget = null"></button>
        </div>
        <div class="modal-body">
            <div class="alert alert-danger">
                <i class="bi bi-exclamation-triangle-fill"></i>
                <strong>This action is irreversible.</strong> All locally stored data for <strong><span>{{ ucfirst(resetTarget) }}</span> mode</strong> will be permanently deleted.
            </div>
            <p class="mb-2"><strong>What will be deleted:</strong></p>
            <ul class="small text-muted mb-3">
                <li>ERPLY invoices, payments, credit notes, purchase orders, inventory adjustments</li>
                <li>Product, supplier &amp; customer mappings</li>
                <li>Sync logs, sync state &amp; API payloads</li>
            </ul>
            <p class="mb-2"><strong>What is kept:</strong></p>
            <ul class="small text-success mb-3">
                <li>ERPLY credentials (settings)</li>
                <li>Account mappings (chart of accounts)</li>
            </ul>
            <label class="form-label fw-semibold">Type <code>RESET</code> to confirm:</label>
            <input type="text" class="form-control" v-model="resetConfirm" placeholder="RESET" autocomplete="off" @keyup.enter="resetConfirm.trim() === 'RESET' && !busy && doReset()" />
            <PinField v-model="pin.pin" class="mt-3" :error="pin.error" @enter="resetConfirm.trim() === 'RESET' && doReset()" @valid="pinOk = $event" />
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" @click="resetTarget = null">Cancel</button>
            <button type="button" class="btn btn-danger" :disabled="resetConfirm.trim() !== 'RESET' || !pinReady" @click="doReset">
                <i class="bi bi-trash3-fill"></i> Yes, Reset All Data
            </button>
        </div>
    </ModeManagementModal>

    <!-- Cron on / off: confirm with password -->
    <ModeManagementModal :show="!!cronTarget" @close="cronTarget = null">
        <template v-if="cronTarget">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-alarm"></i> {{ cronTarget.cron_enabled ? 'Disable' : 'Enable' }} cron for {{ ucfirst(cronTarget.name) }} mode</h5>
                <button type="button" class="btn-close" @click="cronTarget = null"></button>
            </div>
            <div class="modal-body">
                <div v-if="cronTarget.cron_enabled" class="alert alert-warning mb-3">
                    <i class="bi bi-exclamation-triangle-fill"></i>
                    <strong>Scheduled syncs will stop</strong> for <strong>{{ ucfirst(cronTarget.name) }} mode</strong>. Cron jobs will run but skip this mode until you turn it on again.
                </div>
                <div v-else class="alert alert-info mb-3">
                    <i class="bi bi-info-circle-fill"></i>
                    Scheduled cron jobs will start syncing <strong>{{ ucfirst(cronTarget.name) }} mode</strong> automatically{{ cronTarget.name === 'live' ? ', using your real live data' : '' }}.
                </div>
                <PinField v-model="pin.pin" :error="pin.error" autofocus @enter="doToggleCron" @valid="pinOk = $event" />
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" @click="cronTarget = null">Cancel</button>
                <button type="button" :class="['btn', cronTarget.cron_enabled ? 'btn-warning' : 'btn-primary']" :disabled="!pinReady" @click="doToggleCron">
                    <i class="bi bi-alarm"></i> {{ cronTarget.cron_enabled ? 'Disable cron' : 'Enable cron' }}
                </button>
            </div>
        </template>
    </ModeManagementModal>

    <ModeManagementModal :show="!!switchTarget" @close="switchTarget = null">
        <div class="modal-header">
            <h5 class="modal-title"><i class="bi bi-arrow-repeat"></i> Switch Mode</h5>
            <button type="button" class="btn-close" @click="switchTarget = null"></button>
        </div>
        <div class="modal-body">
            <p>You are about to switch the active UI mode to <strong>{{ ucfirst(switchTarget) }} mode</strong>.</p>
            <div v-if="switchTarget === 'live'" class="alert alert-warning mb-2">
                <i class="bi bi-exclamation-triangle-fill"></i>
                <strong>Switching to Live mode.</strong> Any syncs you run will process real live data. Make sure your Live credentials and account mappings are configured before syncing.
            </div>
            <p class="text-muted small mb-0">No data is deleted when switching modes. You can switch back at any time.</p>
            <PinField v-if="switchTarget === 'live'" v-model="pin.pin" class="mt-3" :error="pin.error" autofocus @enter="doSwitch" @valid="pinOk = $event" />
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" @click="switchTarget = null">Cancel</button>
            <button type="button" class="btn btn-primary" :disabled="switchTarget === 'live' ? !pinReady : busy" @click="doSwitch">
                <i class="bi bi-arrow-repeat"></i> Switch Mode
            </button>
        </div>
    </ModeManagementModal>
</template>
