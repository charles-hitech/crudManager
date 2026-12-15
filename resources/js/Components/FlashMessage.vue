<script setup>
import { computed, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';

const DURATION = 6000;

const page = usePage();
const visible = ref(true);
const run = ref(0); // bumps to restart the progress animation
let timer = null;

const message = computed(() => page.props.flash?.message);
const type = computed(() => {
    const t = page.props.flash?.type || 'info';
    return ['success', 'danger', 'warning', 'info'].includes(t) ? t : 'info';
});
const icon = computed(() => ({ success: 'bi-check-circle-fill', danger: 'bi-x-circle-fill', warning: 'bi-exclamation-triangle-fill', info: 'bi-info-circle-fill' })[type.value]);

// Re-show (and auto-dismiss after 6s) whenever a new flash arrives.
watch(
    () => [message.value, page.url],
    () => {
        visible.value = true;
        run.value++;
        clearTimeout(timer);
        if (message.value) timer = setTimeout(() => (visible.value = false), DURATION);
    },
    { immediate: true },
);

const pause = () => clearTimeout(timer);
const resume = () => {
    clearTimeout(timer);
    timer = setTimeout(() => (visible.value = false), 2000);
};
</script>

<template>
    <Teleport to="body">
        <Transition name="toast">
            <div v-if="message && visible" :key="run" :class="['toast-msg', 'toast-' + type]" role="status" @mouseenter="pause" @mouseleave="resume">
                <i :class="['bi', icon, 'toast-icon']"></i>
                <div class="toast-text">{{ message }}</div>
                <button type="button" class="toast-close" aria-label="Close" @click="visible = false"><i class="bi bi-x-lg"></i></button>
                <span class="toast-progress" :style="{ animationDuration: DURATION + 'ms' }"></span>
            </div>
        </Transition>
    </Teleport>
</template>

<style>
.toast-msg {
    position: fixed; top: 70px; right: 20px; z-index: 2000;
    display: flex; align-items: flex-start; gap: 12px;
    width: 360px; max-width: calc(100vw - 32px); padding: 14px 16px 16px; overflow: hidden;
    background: var(--card-bg, #fff); color: var(--text-main);
    border: 1px solid var(--card-border-strong, #cbd5e1); border-left: 4px solid var(--tc);
    border-radius: 12px; box-shadow: 0 12px 32px rgba(15, 23, 42, .18);
    font-size: .88rem; line-height: 1.4;
}
.toast-success { --tc: #10b981; }
.toast-danger { --tc: #ef4444; }
.toast-warning { --tc: #f59e0b; }
.toast-info { --tc: #3b82f6; }
.toast-icon { color: var(--tc); font-size: 1.15rem; line-height: 1.2; flex-shrink: 0; }
.toast-text { flex: 1; font-weight: 500; word-break: break-word; }
.toast-close { background: none; border: 0; padding: 2px 4px; color: var(--text-muted); cursor: pointer; border-radius: 6px; line-height: 1; font-size: .8rem; }
.toast-close:hover { background: var(--main-bg); color: var(--text-main); }
.toast-progress { position: absolute; left: 0; bottom: 0; height: 3px; width: 100%; background: var(--tc); transform-origin: left; animation: toast-bar linear forwards; }
.toast-msg:hover .toast-progress { animation-play-state: paused; }
@keyframes toast-bar { from { transform: scaleX(1); } to { transform: scaleX(0); } }
.toast-enter-active, .toast-leave-active { transition: opacity .25s ease, transform .25s ease; }
.toast-enter-from, .toast-leave-to { opacity: 0; transform: translateX(24px); }
@media (max-width: 575.98px) { .toast-msg { top: 64px; right: 16px; left: 16px; width: auto; } }
</style>
