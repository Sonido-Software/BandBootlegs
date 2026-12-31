<script setup>
import { Link, router } from '@inertiajs/vue3';

// Songs, Videos and Photos are separate pages under one "Library" section.
// This is the top they share: the title, the tabs, and the "Not in an event"
// filter. A page adds its upload buttons in `actions` and its search in `search`.
const props = defineProps({
    current: { type: String, required: true }, // tracks | videos | photos
    unfiled: { type: Boolean, default: false },
    unfiledCount: { type: Number, required: true },
});

const tabs = [
    { key: 'tracks', label: 'Songs', route: 'tracks.index' },
    { key: 'videos', label: 'Videos', route: 'media.index' },
    { key: 'photos', label: 'Photos', route: 'media.photos' },
];

const href = (tab) => route(tab.route, props.unfiled ? { unfiled: 1 } : {});

const toggleUnfiled = () => {
    const tab = tabs.find((t) => t.key === props.current);
    // Keeps the page's state, so a search survives the filter.
    router.get(route(tab.route), props.unfiled ? {} : { unfiled: 1 }, { preserveState: true, preserveScroll: true });
};
</script>

<template>
    <div class="library-top">
        <h1>Library</h1>
        <div class="actions"><slot name="actions" /></div>
        <span class="break" />
        <nav class="tabs" aria-label="Library">
            <Link
                v-for="tab in tabs"
                :key="tab.key"
                :href="href(tab)"
                :class="{ on: tab.key === current }"
                :aria-current="tab.key === current ? 'page' : undefined"
            >{{ tab.label }}</Link>
        </nav>
        <div class="search"><slot name="search" /></div>
        <button type="button" class="unfiled" :class="{ on: unfiled }" :aria-pressed="unfiled" @click="toggleUnfiled">Not in an event ({{ unfiledCount }})</button>
    </div>
</template>

<style scoped>
.library-top { display: flex; flex-wrap: wrap; align-items: center; gap: 14px 12px; margin-bottom: 14px; }
h1 { flex: 1; margin: 0; font-size: 32px; letter-spacing: -0.02em; }
.actions { display: flex; flex-wrap: wrap; gap: 10px; }
.break { flex-basis: 100%; height: 0; margin-top: -14px; }
.tabs { display: flex; }
.tabs a { padding: 12px 14px; font-size: 15px; font-weight: 600; text-align: center; color: #526077; }
.tabs a:hover { color: #1e293b; }
.tabs a.on { color: var(--p-primary-color); box-shadow: inset 0 -2px 0 var(--p-primary-color); }
.search { flex: 1 1 260px; min-width: 0; }
.unfiled { height: 44px; padding: 0 14px; border: 1px solid #94a3b8; border-radius: 8px; background: #fff; color: #1e293b; font: inherit; font-size: 15px; font-weight: 500; white-space: nowrap; cursor: pointer; }
.unfiled.on { background: #e8f7f1; border-color: var(--p-primary-color); color: #065f46; }

@media (max-width: 640px) {
    .library-top { gap: 12px; margin: 0 0 -1px; }
    h1 { font-size: 28px; }
    /* "+ New" in the tab bar uploads. */
    .actions, .break { display: none; }
    .unfiled { order: 1; }
    .search { order: 2; flex-basis: 100%; }
    .search:empty { display: none; }
    .tabs { order: 3; flex: 1 0 calc(100% + 2rem); margin: 0 -1rem; border-bottom: 1px solid #cbd5e1; }
    .tabs a { flex: 1; }
}
</style>
