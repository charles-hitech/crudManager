import { reactive } from 'vue';

// Shared state between <MobileToolbar> (chip bar) and <MobilePanel> (collapsible blocks).
// `open` resets whenever a bar mounts, so panels are hidden by default on every page load.
export const mobilePanels = reactive({
    open: { stats: false, actions: false, filters: false },
    registered: { stats: 0, actions: 0, filters: 0 },
});

export function resetMobilePanels() {
    mobilePanels.open.stats = mobilePanels.open.actions = mobilePanels.open.filters = false;
}
