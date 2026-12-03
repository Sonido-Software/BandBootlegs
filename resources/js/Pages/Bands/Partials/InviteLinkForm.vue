<script setup>
import { ref } from 'vue';
import Button from 'primevue/button';
import InputText from 'primevue/inputtext';
import { useToast } from 'primevue/usetoast';
import { apiFetch } from '@/composables/useS3Upload';

const props = defineProps({
    bandId: { type: Number, required: true },
    inviteUrl: { type: String, default: null },
});

const toast = useToast();
const inviteUrl = ref(props.inviteUrl);
const busy = ref(false);

// Also used to rotate: a new link retires the old one.
const create = async () => {
    busy.value = true;
    const res = await apiFetch(route('bands.invite.store', props.bandId), { method: 'POST' });
    busy.value = false;
    if (!res.ok) return toast.add({ severity: 'error', summary: 'Could not create link', life: 4000 });
    inviteUrl.value = (await res.json()).invite_url;
    copy();
};

const copy = () => {
    navigator.clipboard?.writeText(inviteUrl.value);
    toast.add({ severity: 'success', summary: 'Invite link copied', detail: inviteUrl.value, life: 3000 });
};

const disable = async () => {
    busy.value = true;
    const res = await apiFetch(route('bands.invite.destroy', props.bandId), { method: 'DELETE' });
    busy.value = false;
    if (res.ok) { inviteUrl.value = null; toast.add({ severity: 'info', summary: 'Invite link turned off', life: 2500 }); }
};
</script>

<template>
    <div class="invite">
        <div v-if="inviteUrl" class="link-row">
            <InputText :modelValue="inviteUrl" readonly fluid aria-label="Invite link" @focus="(e) => e.target.select()" />
            <Button icon="pi pi-copy" label="Copy" severity="secondary" @click="copy" />
        </div>
        <div class="actions">
            <Button v-if="!inviteUrl" icon="pi pi-user-plus" label="Create invite link" :loading="busy" @click="create" />
            <template v-else>
                <Button icon="pi pi-refresh" label="New link" severity="secondary" text :loading="busy" @click="create" />
                <Button icon="pi pi-times" label="Turn off" severity="secondary" text :loading="busy" @click="disable" />
            </template>
        </div>
        <p class="muted">
            Anyone with this link can join the band once they log in or sign up. Send it
            to bandmates directly; make a new link if it ends up somewhere it shouldn't.
        </p>
    </div>
</template>

<style scoped>
.invite { display: flex; flex-direction: column; gap: 0.75rem; margin-bottom: 1.25rem; }
.link-row { display: flex; align-items: center; gap: 0.75rem; flex-wrap: wrap; }
.link-row :deep(.p-inputtext) { flex: 1 1 18rem; min-width: 0; }
.actions { display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap; }
.muted { margin: 0; color: var(--p-text-muted-color); font-size: 0.8125rem; }
</style>
