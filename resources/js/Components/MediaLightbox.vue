<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import Dialog from 'primevue/dialog';
import { setPlayer } from '@/lib/setPlayer';

// One photo or video at a time, with previous and next. Everyone gets download;
// the `actions` slot adds the band's own buttons, with room to tap on a phone.
const props = defineProps({
    items: { type: Array, required: true },
});
const item = defineModel('item', { type: Object, default: null });

const index = computed(() => (item.value ? props.items.findIndex((m) => m.id === item.value.id) : -1));
const previous = computed(() => props.items[index.value - 1] ?? null);
const next = computed(() => (index.value > -1 ? props.items[index.value + 1] ?? null : null));

// Rotating saves in the background; until then the old file is shown turned.
const rotation = ref(0);
watch(() => item.value?.id, () => {
    rotation.value = 0;
    if (item.value?.kind === 'video') setPlayer.pause();
});
const mediaStyle = computed(() => {
    const deg = ((rotation.value % 360) + 360) % 360;
    // On its side, the height limit applies to the width and the other way round.
    return deg ? { transform: `rotate(${deg}deg)`, ...(deg % 180 ? { maxWidth: '70dvh', maxHeight: '90vw' } : {}) } : {};
});

// Keys belong to the top dialog: Escape in "Add to collection" must not close
// the photo behind it, as PrimeVue's own closeOnEscape would.
const onTop = () => document.querySelectorAll('.p-dialog-mask').length === 1;

const onKey = (e) => {
    if (!item.value || !onTop()) return;
    if (e.key === 'Escape') { item.value = null; return; }
    if (e.target.closest?.('input, textarea, video')) return;
    if (e.key === 'ArrowLeft' && previous.value) { e.preventDefault(); item.value = previous.value; }
    if (e.key === 'ArrowRight' && next.value) { e.preventDefault(); item.value = next.value; }
};
onMounted(() => window.addEventListener('keydown', onKey));
onUnmounted(() => window.removeEventListener('keydown', onKey));
</script>

<template>
    <Dialog :visible="!!item" modal dismissableMask :closeOnEscape="false" :showHeader="false" class="media-lightbox" @update:visible="item = null">
        <template v-if="item">
            <header class="bar">
                <div class="what">
                    <span class="count">{{ index + 1 }} of {{ items.length }}</span>
                    <span v-if="item.contributor_name" class="by">From {{ item.contributor_name }}</span>
                </div>
                <button type="button" class="icon" aria-label="Close" autofocus @click="item = null"><i class="pi pi-times" aria-hidden="true" /></button>
            </header>
            <div class="stage">
                <video v-if="item.kind === 'video'" :key="item.id" :src="item.url" :style="mediaStyle" controls autoplay playsinline />
                <img v-else :key="item.id" :src="item.url" :alt="item.name" />
                <button v-if="previous" type="button" class="icon step previous" aria-label="Previous" @click="item = previous"><i class="pi pi-chevron-left" aria-hidden="true" /></button>
                <button v-if="next" type="button" class="icon step next" aria-label="Next" @click="item = next"><i class="pi pi-chevron-right" aria-hidden="true" /></button>
            </div>
            <footer class="actions">
                <a :href="item.download_url" :download="item.name" class="action"><i class="pi pi-download" aria-hidden="true" />Download</a>
                <slot name="actions" :item="item" :rotate="(deg) => { rotation += deg; }" />
            </footer>
        </template>
    </Dialog>
</template>

<style scoped>
.bar { display: flex; align-items: center; justify-content: space-between; min-height: 52px; padding: 0 4px 0 16px; }
.what { display: flex; gap: 12px; font-size: 14px; color: #c4d2cd; }
.by { color: #fff; font-weight: 600; }
.icon { width: 44px; height: 44px; display: grid; place-items: center; border: 0; padding: 0; background: none; color: #fff; font-size: 1.1rem; cursor: pointer; }
.stage { flex: 1; min-height: 0; position: relative; display: grid; place-items: center; overflow: hidden; }
.stage img, .stage video { max-width: 100%; max-height: 100%; display: block; object-fit: contain; }
.stage video { transition: transform 0.2s ease; }
.step { position: absolute; top: calc(50% - 22px); border-radius: 50%; background: rgba(11, 18, 16, 0.7); }
.previous { left: 12px; }
.next { right: 12px; }
.actions { display: flex; flex-wrap: wrap; justify-content: center; gap: 0 4px; padding: 6px 8px calc(6px + env(safe-area-inset-bottom, 0px)); }
.actions :deep(.action), .action {
    display: inline-flex; align-items: center; gap: 8px; min-height: 44px; padding: 0 12px;
    border: 0; border-radius: 8px; background: none; color: #fff; font: inherit; font-size: 15px; font-weight: 600; cursor: pointer;
}
.actions :deep(.action:hover), .action:hover { background: #1b2824; }
.actions :deep(.action.danger) { color: #fca5a5; }
</style>

<!-- The dialog is teleported to <body>, outside the scope above. -->
<style>
.media-lightbox.p-dialog { width: 100vw; height: 100dvh; max-height: none; margin: 0; border: 0; border-radius: 0; background: #0b1210; color: #fff; }
.media-lightbox .p-dialog-content { flex: 1; display: flex; flex-direction: column; min-height: 0; padding: 0; overflow: hidden; }
</style>
