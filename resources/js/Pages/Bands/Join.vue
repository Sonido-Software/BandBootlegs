<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import Button from 'primevue/button';

const props = defineProps({
    // Null when the link was turned off or replaced.
    band: { type: Object, default: null },
    token: { type: String, required: true },
});

const user = usePage().props.auth.user;
const form = useForm({});
const join = () => form.post(route('bands.join.store', props.token));
</script>

<template>
    <GuestLayout>
        <Head :title="band ? `Join ${band.name}` : 'Invite link'" />

        <template v-if="band">
            <h1 class="title">Join {{ band.name }}</h1>
            <p class="lede">
                You've been invited to {{ band.name }} on Band Bootlegs
                ({{ band.members }} {{ band.members === 1 ? 'member' : 'members' }}). Members see, upload,
                and share the band's events, recordings, photos, and videos.
            </p>

            <div v-if="user" class="actions">
                <span class="muted">Joining as {{ user.name }}</span>
                <Button label="Join band" :loading="form.processing" @click="join" />
            </div>
            <div v-else class="actions">
                <Button label="Log in" severity="secondary" @click="router.visit(route('login'))" />
                <Button label="Sign up" @click="router.visit(route('register'))" />
            </div>
        </template>

        <template v-else>
            <h1 class="title">This invite link doesn't work</h1>
            <p class="lede">It may have been turned off or replaced with a new one. Ask whoever sent it for a fresh link.</p>
            <div class="actions">
                <Button
                    :label="user ? 'Go to your events' : 'Log in'"
                    severity="secondary"
                    @click="router.visit(user ? route('events.index') : route('login'))"
                />
            </div>
        </template>
    </GuestLayout>
</template>

<style scoped>
.title { margin: 0 0 0.5rem; font-size: 1.5rem; font-weight: 600; }
.lede { margin: 0 0 1.5rem; color: var(--p-text-muted-color); font-size: 0.9375rem; line-height: 1.5; }
.actions { display: flex; align-items: center; justify-content: flex-end; gap: 0.75rem; flex-wrap: wrap; }
.muted { margin-right: auto; color: var(--p-text-muted-color); font-size: 0.875rem; }
</style>
