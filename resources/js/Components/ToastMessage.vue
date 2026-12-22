<script setup>
// Client-side toast (same look as FlashMessage, which shows server flashes): for pages that report results of
// fetch() calls themselves. Shows `message` top-right, auto-closes after 6 s (paused while hovered) and emits `close`.
// Give it a :key that changes per message so the same text shown twice restarts the timer.
import { computed, onBeforeUnmount, onMounted } from 'vue';

const props = defineProps({
    message: { type: String, default: '' },
    type: { type: String, default: 'success' }, // success | danger | warning | info
});
const emit = defineEmits(['close']);

const DURATION = 6000;
const kind = computed(() => (['success', 'danger', 'warning', 'info'].includes(props.type) ? props.type : 'info'));
const icon = computed(() => ({ success: 'bi-check-circle-fill', danger: 'bi-x-circle-fill', warning: 'bi-exclamation-triangle-fill', info: 'bi-info-circle-fill' })[kind.value]);

let timer = null;
const start = (ms) => { clearTimeout(timer); timer = setTimeout(() => emit('close'), ms); };
onMounted(() => start(DURATION));
onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <Teleport to="body">
        <Transition name="toast" appear>
            <div v-if="message" :class="['toast-msg', 'toast-' + kind]" role="status" @mouseenter="clearTimeout(timer)" @mouseleave="start(2000)">
                <i :class="['bi', icon, 'toast-icon']"></i>
                <div class="toast-text">{{ message }}</div>
                <button type="button" class="toast-close" aria-label="Close" @click="emit('close')"><i class="bi bi-x-lg"></i></button>
                <span class="toast-progress" :style="{ animationDuration: DURATION + 'ms' }"></span>
            </div>
        </Transition>
    </Teleport>
</template>
