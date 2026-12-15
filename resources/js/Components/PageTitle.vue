<script setup>
import { useMenuTitle } from '@/composables/useMenuTitle.js';

// Heading that follows the menu label from Menu Manager.
// `title` / `icon` override it for pages that are not menu items.
const props = defineProps({
    title: { type: String, default: null },
    icon: { type: String, default: null },
    useMenu: { type: Boolean, default: true },
});
const menu = useMenuTitle();
const text = () => (props.useMenu ? (menu.title.value || props.title) : (props.title ?? menu.title.value));
const iconName = () => props.icon ?? (props.useMenu ? menu.icon.value : null);
</script>

<template>
    <h2>
        <i v-if="iconName()" :class="'bi bi-' + iconName()"></i>
        {{ text() }}
    </h2>
</template>
