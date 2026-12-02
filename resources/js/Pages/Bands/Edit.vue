<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import ShareEventsForm from './Partials/ShareEventsForm.vue';
import { Head, useForm } from '@inertiajs/vue3';
import Card from 'primevue/card';
import InputText from 'primevue/inputtext';
import Button from 'primevue/button';
import Tag from 'primevue/tag';

const props = defineProps({
    band: { type: Object, required: true },
    canManage: { type: Boolean, default: false },
    members: { type: Array, default: () => [] },
});

const form = useForm({ name: props.band.name });
const save = () => form.patch(route('bands.update', props.band.id), { preserveScroll: true });
</script>

<template>
    <Head title="Band settings" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="page-title">{{ band.name }}</h2>
        </template>

        <div class="stack">
            <Card>
                <template #content>
                    <section>
                        <header class="header">
                            <h2>Band name</h2>
                            <p>Shown in the band switcher and as the title of the band's public page.</p>
                        </header>
                        <form class="form" @submit.prevent="save">
                            <InputText v-model="form.name" :invalid="!!form.errors.name" :disabled="!canManage" required fluid aria-label="Band name" />
                            <small v-if="form.errors.name" class="error">{{ form.errors.name }}</small>
                            <div v-if="canManage" class="actions">
                                <Button type="submit" label="Save" :loading="form.processing" />
                                <Transition name="fade">
                                    <span v-if="form.recentlySuccessful" class="muted">Saved.</span>
                                </Transition>
                            </div>
                        </form>
                    </section>
                </template>
            </Card>

            <Card id="public-page">
                <template #content>
                    <ShareEventsForm :band-id="band.id" :share-url="band.share_url" :can-manage="canManage" />
                </template>
            </Card>

            <Card>
                <template #content>
                    <section>
                        <header class="header">
                            <h2>Members</h2>
                            <p>Everyone here can see, upload, edit, and share the band's events, tracks, photos, and videos.</p>
                        </header>
                        <ul class="members">
                            <li v-for="m in members" :key="m.id">
                                <div>
                                    <div class="member-name">{{ m.name }}</div>
                                    <div class="muted">{{ m.email }}</div>
                                </div>
                                <Tag v-if="m.role === 'owner'" value="Owner" severity="secondary" />
                            </li>
                        </ul>
                    </section>
                </template>
            </Card>
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
.page-title { font-size: 1.25rem; font-weight: 600; margin: 0; }
.stack { display: flex; flex-direction: column; gap: 1.5rem; max-width: 42rem; }
.header h2 { margin: 0 0 0.25rem; font-size: 1.0625rem; font-weight: 600; }
.header p { margin: 0 0 1.25rem; color: var(--p-text-muted-color); font-size: 0.875rem; max-width: 40rem; }
.form { display: flex; flex-direction: column; gap: 0.75rem; }
.actions { display: flex; align-items: center; gap: 1rem; }
.error { color: var(--p-red-500); }
.muted { color: var(--p-text-muted-color); font-size: 0.875rem; }
.members { list-style: none; margin: 0; padding: 0; }
.members li {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    padding: 0.6rem 0;
    border-top: 1px solid var(--p-content-border-color);
}
.members li:first-child { border-top: 0; }
.member-name { font-weight: 500; }
.fade-enter-active, .fade-leave-active { transition: opacity 0.2s; }
.fade-enter-from, .fade-leave-to { opacity: 0; }
</style>
