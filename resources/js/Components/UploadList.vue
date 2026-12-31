<script setup>
import ProgressBar from 'primevue/progressbar';

// Uploads under way: [{ name, status, progress, error? }].
defineProps({ uploads: { type: Array, required: true } });
</script>

<template>
    <ul v-if="uploads.length" class="uploads" aria-label="Uploads">
        <li v-for="u in uploads" :key="u.name">
            <div class="head"><span class="name">{{ u.name }}</span><span class="status">{{ u.status }}</span></div>
            <ProgressBar :value="u.progress" />
            <small v-if="u.error" class="error">Upload failed: {{ u.error }}</small>
        </li>
    </ul>
</template>

<style scoped>
.uploads { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 12px; }
.head { display: flex; justify-content: space-between; gap: 12px; margin-bottom: 6px; font-size: 14px; }
.name { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.status { flex: none; opacity: 0.8; }
.error { color: var(--p-red-500); }
</style>
