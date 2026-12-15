<script setup>
// "Was this you?" for a sign-in from a new device or network. Shown on the user's other devices (see LoginDevices::pendingFor).
import { computed } from 'vue';
import { router, usePage } from '@inertiajs/vue3';

const page = usePage();
const alert = computed(() => page.props.loginAlert);
const yes = () => router.post('/login-alert/confirm', { id: alert.value.id }, { preserveScroll: true });
const no = () => router.post('/login-alert/deny', { id: alert.value.id });
</script>

<template>
    <div v-if="alert" class="la-banner" role="alert">
        <i class="bi bi-shield-exclamation la-icon"></i>
        <div class="la-text">
            <strong>New sign-in to your account</strong>
            <span>{{ alert.label || 'A new device' }}<template v-if="alert.ip"> (IP {{ alert.ip }})</template> at {{ alert.at }}. Was this you?</span>
        </div>
        <div class="la-actions">
            <button type="button" class="btn btn-sm btn-light" @click="yes">Yes, it was me</button>
            <button type="button" class="btn btn-sm btn-danger" @click="no">No, secure my account</button>
        </div>
    </div>
</template>

<style scoped>
.la-banner { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; padding: 10px 16px; background: #fff3cd; color: #664d03; border-bottom: 1px solid #ffe69c; }
.la-icon { font-size: 1.3rem; }
.la-text { display: flex; flex-direction: column; flex: 1 1 260px; font-size: .9rem; }
.la-actions { display: flex; gap: 8px; }
</style>
