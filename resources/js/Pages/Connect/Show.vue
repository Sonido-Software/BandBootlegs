<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { ref } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import Button from 'primevue/button';
import Select from 'primevue/select';

const props = defineProps({
    // Null when the link isn't a valid one from an app we know.
    trip: { type: Object, default: null },
    cancelUrl: { type: String, default: null },
    // Only bands this person owns.
    bands: { type: Array, default: () => [] },
    currentBandId: { type: Number, default: null },
});

const user = usePage().props.auth.user;
const bandId = ref((props.bands.find((b) => b.id === props.currentBandId) ?? props.bands[0])?.id ?? null);
const busy = ref(false);

const approve = () => {
    const { app, state, challenge, external_id, external_name } = props.trip;
    router.post(route('connect.approve'), {
        app, state, challenge, external_id, external_name, return: props.trip.return, band_id: bandId.value,
    }, { onStart: () => { busy.value = true; }, onError: () => { busy.value = false; } });
};
</script>

<template>
    <GuestLayout>
        <Head title="Connect an app" />

        <template v-if="trip && bands.length">
            <h1 class="title">Connect {{ trip.name }}</h1>
            <p class="lede">
                {{ trip.name }} wants to create events for {{ trip.external_name }} and make
                links people can upload photos and videos with. It can't see or change
                anything else in your band.
            </p>
            <label for="band" class="label">Band on Band Bootlegs</label>
            <Select v-model="bandId" input-id="band" :options="bands" option-label="name" option-value="id" fluid />
            <div class="actions">
                <span class="muted">Signed in as {{ user.name }}</span>
                <a :href="cancelUrl" class="cancel">Cancel</a>
                <Button label="Connect" :loading="busy" :disabled="!bandId" @click="approve" />
            </div>
        </template>

        <template v-else-if="trip">
            <h1 class="title">You don't own a band here</h1>
            <p class="lede">Only a band's owner can connect {{ trip.name }}. You're signed in as {{ user.name }}.</p>
            <div class="actions"><a :href="cancelUrl" class="cancel">Back to {{ trip.name }}</a></div>
        </template>

        <template v-else>
            <h1 class="title">This link didn't work</h1>
            <p class="lede">Go back to the app you came from and try connecting again.</p>
        </template>
    </GuestLayout>
</template>

<style scoped>
.title { margin: 0 0 0.5rem; font-size: 1.5rem; font-weight: 600; }
.lede { margin: 0 0 1.5rem; color: var(--p-text-muted-color); font-size: 0.9375rem; line-height: 1.5; }
.label { display: block; margin-bottom: 0.375rem; font-size: 0.875rem; font-weight: 500; }
.actions { display: flex; align-items: center; justify-content: flex-end; gap: 0.75rem; flex-wrap: wrap; margin-top: 1.5rem; }
.muted { margin-right: auto; color: var(--p-text-muted-color); font-size: 0.875rem; }
.cancel { color: var(--p-text-muted-color); font-size: 0.875rem; }
</style>
