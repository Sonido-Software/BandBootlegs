<script setup>
import { ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import Dialog from 'primevue/dialog';
import { useToast } from 'primevue/usetoast';
import { apiFetch } from '@/composables/useS3Upload';
import { plural } from '@/lib/format';

// Puts songs or photos in one of the band's collections. Open while `target` is
// set: { type: 'track' | 'media', ids, name }.
const target = defineModel('target', { type: Object, default: null });
const emit = defineEmits(['added']);

const toast = useToast();
const collections = ref(null); // null while loading
const busy = ref(false);

watch(target, async (t) => {
    if (!t) return;
    collections.value = null;
    const res = await apiFetch(route('collections.list')).catch(() => null);
    collections.value = res?.ok ? (await res.json()).collections : [];
});

const add = (collection) => {
    const { type, ids } = target.value;
    busy.value = true;
    router.post(route('collections.items.attach', collection.id), { type, ids }, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            target.value = null;
            toast.add({ severity: 'success', summary: `Added to ${collection.name}`, life: 2500 });
            emit('added');
        },
        onError: () => toast.add({ severity: 'error', summary: 'Could not add', life: 3000 }),
        onFinish: () => { busy.value = false; },
    });
};
</script>

<template>
    <Dialog :visible="!!target" modal header="Add to collection" :style="{ width: '24rem', maxWidth: '92vw' }" @update:visible="target = null">
        <template v-if="target">
            <p class="what">{{ target.name ?? plural(target.ids.length, 'song') }}</p>
            <p v-if="collections === null" class="note">Loading…</p>
            <p v-else-if="!collections.length" class="note">No collections yet. <Link :href="route('collections.index')">Make one</Link></p>
            <ul v-else>
                <li v-for="c in collections" :key="c.id">
                    <button type="button" :disabled="busy" @click="add(c)"><i class="pi pi-folder" aria-hidden="true" />{{ c.name }}</button>
                </li>
            </ul>
        </template>
    </Dialog>
</template>

<style scoped>
.what { margin: 0 0 0.75rem; font-weight: 600; overflow-wrap: anywhere; }
.note { margin: 0; color: var(--p-text-muted-color); }
ul { list-style: none; margin: 0 -0.5rem; padding: 0; }
button { width: 100%; min-height: 44px; display: flex; align-items: center; gap: 0.75rem; padding: 0 0.5rem; border: 0; border-radius: 6px; background: none; color: inherit; font: inherit; text-align: left; cursor: pointer; }
button:hover { background: var(--p-content-hover-background); }
</style>
