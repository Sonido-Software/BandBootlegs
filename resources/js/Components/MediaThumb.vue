<script setup>
// A square photo or video tile that opens it.
defineProps({ item: { type: Object, required: true } });
</script>

<template>
    <button type="button" class="thumb" :aria-label="`Open ${item.name}`">
        <img v-if="item.thumb_url || item.kind === 'image'" :src="item.thumb_url || item.url" alt="" loading="lazy" />
        <i v-else class="pi pi-video" aria-hidden="true" />
        <i v-if="item.kind === 'video'" class="pi pi-play-circle badge" aria-hidden="true" />
    </button>
</template>

<style scoped>
.thumb { position: relative; display: grid; place-items: center; aspect-ratio: 1; min-width: 0; padding: 0; border: 0; border-radius: 4px; overflow: hidden; background: #1b2824; color: #a9bab4; font-size: 1.5rem; cursor: pointer; }
img { width: 100%; height: 100%; object-fit: cover; display: block; }
.badge { position: absolute; color: #fff; font-size: 1.75rem; text-shadow: 0 1px 6px rgba(0, 0, 0, 0.6); }
</style>
