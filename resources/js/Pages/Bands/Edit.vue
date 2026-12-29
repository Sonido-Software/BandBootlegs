<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import ShareEventsForm from './Partials/ShareEventsForm.vue';
import InviteLinkForm from './Partials/InviteLinkForm.vue';
import { computed, ref } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import Card from 'primevue/card';
import InputText from 'primevue/inputtext';
import Button from 'primevue/button';
import Tag from 'primevue/tag';
import Menu from 'primevue/menu';
import Message from 'primevue/message';
import ConfirmDialog from 'primevue/confirmdialog';
import { useConfirm } from 'primevue/useconfirm';

const props = defineProps({
    band: { type: Object, required: true },
    canManage: { type: Boolean, default: false },
    members: { type: Array, default: () => [] },
    inviteUrl: { type: String, default: null },
    apps: { type: Array, default: () => [] },
});

const page = usePage();
const confirm = useConfirm();
const me = computed(() => page.props.auth.user.id);
const memberError = computed(() => page.props.errors.members);

const form = useForm({ name: props.band.name });
const save = () => form.patch(route('bands.update', props.band.id), { preserveScroll: true });

// --- Members -----------------------------------------------------------------
const setRole = (m, role) => router.patch(route('bands.members.update', [props.band.id, m.id]), { role }, { preserveScroll: true });

const remove = (m) => {
    const leaving = m.id === me.value;
    confirm.require({
        header: leaving ? `Leave ${props.band.name}?` : `Remove ${m.name}?`,
        message: leaving
            ? "You'll lose access to the band's events and library. Everything you uploaded stays with the band."
            : `${m.name} will lose access to the band. Everything they uploaded stays with the band.`,
        acceptProps: { label: leaving ? 'Leave band' : 'Remove', severity: 'danger' },
        rejectProps: { label: 'Cancel', severity: 'secondary', text: true },
        accept: () => router.delete(route('bands.members.destroy', [props.band.id, m.id]), { preserveScroll: true }),
    });
};

const disconnect = (app) => confirm.require({
    header: `Disconnect ${app.name}?`,
    message: `${app.name} will stop creating events here. Events and upload links it already made stay.`,
    acceptProps: { label: 'Disconnect', severity: 'danger' },
    rejectProps: { label: 'Cancel', severity: 'secondary', text: true },
    accept: () => router.delete(route('bands.apps.destroy', [props.band.id, app.id]), { preserveScroll: true }),
});

const memberMenu = ref(null);
const menuItems = ref([]);
const openMemberMenu = (e, m) => {
    const isOwner = m.role === 'owner';
    const self = m.id === me.value;
    menuItems.value = [
        ...(props.canManage ? [isOwner
            ? { label: 'Make member', icon: 'pi pi-user', command: () => setRole(m, 'member') }
            : { label: 'Make owner', icon: 'pi pi-crown', command: () => setRole(m, 'owner') }] : []),
        self
            ? { label: 'Leave band', icon: 'pi pi-sign-out', command: () => remove(m) }
            : { label: 'Remove from band', icon: 'pi pi-user-minus', command: () => remove(m) },
    ];
    memberMenu.value.toggle(e);
};
// Members manage only themselves; owners everyone.
const hasMenu = (m) => props.canManage || m.id === me.value;
</script>

<template>
    <Head title="Band settings" />

    <AuthenticatedLayout>
        <ConfirmDialog />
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

            <Card id="members">
                <template #content>
                    <section>
                        <header class="header">
                            <h2>Members</h2>
                            <p>Everyone here can see, upload, edit, and share the band's events, tracks, photos, and videos. Owners also manage the band's name, public page, and members.</p>
                        </header>
                        <InviteLinkForm v-if="canManage" :band-id="band.id" :invite-url="inviteUrl" />
                        <Message v-if="memberError" severity="warn" :closable="false" class="member-error">{{ memberError }}</Message>
                        <ul class="members">
                            <li v-for="m in members" :key="m.id">
                                <div class="member-info">
                                    <div class="member-name">{{ m.name }}<span v-if="m.id === me" class="muted"> (you)</span></div>
                                    <div class="muted">{{ m.email }}</div>
                                </div>
                                <div class="member-actions">
                                    <Tag v-if="m.role === 'owner'" value="Owner" severity="secondary" />
                                    <Button
                                        v-if="hasMenu(m)"
                                        icon="pi pi-ellipsis-v"
                                        text
                                        rounded
                                        severity="secondary"
                                        :aria-label="`Options for ${m.name}`"
                                        aria-haspopup="true"
                                        @click="(e) => openMemberMenu(e, m)"
                                    />
                                </div>
                            </li>
                        </ul>
                        <Menu ref="memberMenu" :model="menuItems" :popup="true" />
                    </section>
                </template>
            </Card>

            <Card v-if="apps.length" id="apps">
                <template #content>
                    <section>
                        <header class="header">
                            <h2>Connected apps</h2>
                            <p>These can create events in this band and make upload links for them.</p>
                        </header>
                        <ul class="members">
                            <li v-for="app in apps" :key="app.id">
                                <div class="member-info">
                                    <div class="member-name">{{ app.name }}</div>
                                    <div class="muted">{{ app.external_name }}</div>
                                </div>
                                <Button label="Disconnect" severity="secondary" text @click="disconnect(app)" />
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
.member-info { min-width: 0; overflow-wrap: anywhere; }
.member-actions { display: flex; align-items: center; gap: 0.25rem; flex-shrink: 0; }
.member-error { margin-bottom: 1rem; }
.fade-enter-active, .fade-leave-active { transition: opacity 0.2s; }
.fade-enter-from, .fade-leave-to { opacity: 0; }
</style>
