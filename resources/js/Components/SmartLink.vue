<script setup>
import { computed, useAttrs } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { internalPath, isInertiaRoute } from '@/inertiaRoutes.js';

defineOptions({ inheritAttrs: false });
const props = defineProps({ href: { type: String, required: true } });
const attrs = useAttrs();

// Menu routes come from the database (editable in Menu Manager), so any route
// in the current nav is an Inertia page even if it is not in the static list.
const page = usePage();
const spa = computed(() => {
    // New tab / download / external links are never single-page navigations.
    if (attrs.target === '_blank' || 'download' in attrs) return false;
    const path = internalPath(props.href);
    if (path === null) return false;
    if (isInertiaRoute(props.href)) return true;
    return (page.props.nav?.sections ?? []).some((s) => s.items.some((i) => i.route.split('?')[0] === path));
});
</script>

<template>
    <!-- Hovering (or, on phones, touching) a link fetches the page in the background (kept 15 s), so the click feels instant. -->
    <Link v-if="spa" v-bind="attrs" :href="href" :prefetch="['hover', 'click']" cache-for="15s"><slot /></Link>
    <a v-else v-bind="attrs" :href="href"><slot /></a>
</template>
