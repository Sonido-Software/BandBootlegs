<script setup>
import { computed, ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import Button from 'primevue/button';
import Dialog from 'primevue/dialog';
import Select from 'primevue/select';
import { useToast } from 'primevue/usetoast';

// Moves a song, several songs, a photo/video, or whole event to another of the user's bands.
// Open while `target` is set; see useBandTransfer.
const target = defineModel('target', { type: Object, default: null });

const page = usePage();
const toast = useToast();
const bandId = ref(null);
const busy = ref(false);

const otherBands = computed(() => (page.props.auth?.bands ?? []).filter((b) => b.id !== page.props.auth.band?.id));

watch(target, (t) => {
    if (t) bandId.value = otherBands.value.length === 1 ? otherBands.value[0].id : null;
});

const emit = defineEmits(['moved']);

const submit = () => {
    const { type, id, ids } = target.value;
    const band = otherBands.value.find((b) => b.id === bandId.value);
    busy.value = true;
    const url = {
        event: () => route('events.transfer', id),
        track: () => route('tracks.transfer', id),
        tracks: () => route('tracks.transfer-many'),
        media: () => route('media.transfer', id),
    }[type]();
    router.post(url, { band_id: band.id, ...(ids ? { track_ids: ids } : {}) }, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            target.value = null;
            toast.add({ severity: 'success', summary: `Moved to ${band.name}`, life: 3000 });
            emit('moved');
        },
        onError: (errors) => toast.add({ severity: 'error', summary: 'Could not move', detail: Object.values(errors)[0], life: 4000 }),
        onFinish: () => { busy.value = false; },
    });
};
</script>

<template>
    <Dialog :visible="!!target" modal header="Move to another band" :style="{ width: '26rem', maxWidth: '92vw' }" @update:visible="target = null">
        <div v-if="target" class="transfer">
            <p class="name">{{ target.name }}</p>
            <label for="transfer-band">Band</label>
            <Select v-model="bandId" labelId="transfer-band" :options="otherBands" optionLabel="name" optionValue="id" placeholder="Choose a band" />
            <p class="hint">
                <template v-if="target.type === 'event'">
                    All of its songs, photos and videos move too, and leave this band's collections.
                </template>
                <template v-else-if="target.type === 'tracks'">They leave this band's library, and any events or collections they're in.</template>
                <template v-else>It leaves this band's library, and any event or collections it's in.</template>
                Members of this band lose access unless they're in the other band too. A share link of its own keeps working.
            </p>
        </div>
        <template #footer>
            <Button label="Cancel" text @click="target = null" />
            <Button label="Move" icon="pi pi-arrow-right-arrow-left" :loading="busy" :disabled="!bandId" @click="submit" />
        </template>
    </Dialog>
</template>

<style scoped>
.transfer { display: flex; flex-direction: column; gap: 0.5rem; }
.transfer label { font-size: 0.875rem; font-weight: 500; }
.name { margin: 0 0 0.5rem; font-weight: 600; overflow-wrap: anywhere; }
.hint { margin: 0.25rem 0 0; font-size: 0.875rem; color: var(--p-text-muted-color); }
</style>
