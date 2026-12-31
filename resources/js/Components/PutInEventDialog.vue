<script setup>
import { ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import Button from 'primevue/button';
import Dialog from 'primevue/dialog';
import Listbox from 'primevue/listbox';
import { useToast } from 'primevue/usetoast';
import { plural } from '@/lib/format';

// Files songs in an event, at the end of its set. Open while `target`
// ({ ids, name? }) is set.
const target = defineModel('target', { type: Object, default: null });
defineProps({
    events: { type: Array, required: true }, // [{ id, name }]
});
const emit = defineEmits(['done']);

const toast = useToast();
const event = ref(null);
const busy = ref(false);

watch(target, () => { event.value = null; });

const submit = () => {
    const { ids } = target.value;
    const { id, name } = event.value;
    router.post(route('events.tracks.attach', id), { track_ids: ids }, {
        preserveScroll: true,
        preserveState: true,
        onStart: () => { busy.value = true; },
        onSuccess: () => {
            target.value = null;
            toast.add({ severity: 'success', summary: `${plural(ids.length, 'song')} put in ${name}`, life: 3000 });
            emit('done');
        },
        onError: () => toast.add({ severity: 'error', summary: 'Could not put them in the event', life: 4000 }),
        onFinish: () => { busy.value = false; },
    });
};
</script>

<template>
    <Dialog :visible="!!target" modal header="Put in event" :style="{ width: '26rem', maxWidth: '92vw' }" @update:visible="target = null">
        <template v-if="target">
            <p class="what">{{ target.name ?? plural(target.ids.length, 'song') }}</p>
            <p v-if="!events.length" class="note">No events yet. <Link :href="route('events.index')">Make one</Link></p>
            <Listbox v-else v-model="event" :options="events" optionLabel="name" :filter="events.length > 8" filterPlaceholder="Search events" listStyle="max-height: 40vh" aria-label="Event" />
            <p v-if="events.length" class="note">A song is in one event at a time, so it leaves the one it's in now.</p>
        </template>
        <template #footer>
            <Button label="Cancel" text @click="target = null" />
            <Button label="Put in event" :loading="busy" :disabled="!event" @click="submit" />
        </template>
    </Dialog>
</template>

<style scoped>
.what { margin: 0 0 0.75rem; font-weight: 600; overflow-wrap: anywhere; }
.note { margin: 0.75rem 0 0; font-size: 0.875rem; color: var(--p-text-muted-color); }
</style>
