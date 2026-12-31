<script setup>
import { router, useForm } from '@inertiajs/vue3';
import Button from 'primevue/button';
import DatePicker from 'primevue/datepicker';
import InputText from 'primevue/inputtext';
import { useConfirm } from 'primevue/useconfirm';
import { formatDay, plural } from '@/lib/format';
import { toDateString } from '@/lib/dates';

// All of an event's upload links: make one, copy it, show its QR, revoke it.
const props = defineProps({
    eventId: { type: Number, required: true },
    invites: { type: Array, required: true },
});
const emit = defineEmits(['copy', 'qr']);

const confirm = useConfirm();
const form = useForm({ label: '', expires_at: null });

const submit = () => form
    // Expire at the end of the chosen day so "today" isn't already past.
    .transform((data) => ({ ...data, expires_at: data.expires_at ? `${toDateString(data.expires_at)} 23:59:59` : null }))
    .post(route('events.invites.store', props.eventId), { preserveScroll: true, onSuccess: () => form.reset() });

const revoke = (invite) => confirm.require({
    message: `Revoke this upload link${invite.label ? ` ("${invite.label}")` : ''}? Anyone holding it can no longer upload. Photos and videos already collected stay.`,
    header: 'Revoke upload link',
    icon: 'pi pi-exclamation-triangle',
    acceptClass: 'p-button-danger',
    accept: () => router.delete(route('events.invites.destroy', [props.eventId, invite.id]), { preserveScroll: true }),
});
</script>

<template>
    <div class="manager">
        <ul v-if="invites.length">
            <li v-for="invite in invites" :key="invite.id">
                <div class="what">
                    <span class="label">{{ invite.label || 'Upload link' }}</span>
                    <span class="sub">
                        {{ plural(invite.uploads_count, 'upload') }}<template v-if="!invite.active"> · <span class="expired">Expired</span></template>
                        <template v-else-if="invite.expires_at"> · open until {{ formatDay(invite.expires_at.slice(0, 10)) }}</template>
                    </span>
                    <span class="url">{{ invite.url }}</span>
                </div>
                <div class="actions">
                    <Button label="QR" icon="pi pi-qrcode" severity="secondary" outlined @click="emit('qr', invite)" />
                    <Button label="Copy" icon="pi pi-copy" severity="secondary" outlined @click="emit('copy', invite)" />
                    <Button icon="pi pi-times" severity="danger" text aria-label="Revoke link" @click="revoke(invite)" />
                </div>
            </li>
        </ul>
        <form @submit.prevent="submit">
            <h3>New upload link</h3>
            <div class="fields">
                <div class="field">
                    <label for="i-label">Label <span class="optional">(optional)</span></label>
                    <InputText id="i-label" v-model="form.label" placeholder="Band, Audience…" :invalid="!!form.errors.label" fluid />
                </div>
                <div class="field">
                    <label for="i-exp">Open until <span class="optional">(optional)</span></label>
                    <DatePicker v-model="form.expires_at" inputId="i-exp" dateFormat="yy-mm-dd" :minDate="new Date()" showIcon iconDisplay="input" placeholder="No end date" fluid />
                </div>
            </div>
            <Button type="submit" label="Create link" :loading="form.processing" />
        </form>
    </div>
</template>

<style scoped>
.manager { display: flex; flex-direction: column; gap: 24px; }
ul { list-style: none; margin: 0; padding: 0; }
li { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px 16px; padding: 12px 0; border-bottom: 1px solid #e8edf3; }
.what { display: flex; flex-direction: column; gap: 2px; min-width: 0; flex: 1 1 220px; }
.label { font-weight: 600; }
.sub { font-size: 14px; color: #526077; }
.expired { color: #9a3412; }
.url { font-size: 13px; color: #526077; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.actions { display: flex; gap: 6px; }
form { display: flex; flex-direction: column; align-items: flex-start; gap: 14px; }
h3 { margin: 0; font-family: inherit; font-size: 16px; font-weight: 600; }
.fields { width: 100%; display: flex; flex-wrap: wrap; gap: 14px; }
.field { flex: 1 1 200px; display: flex; flex-direction: column; gap: 6px; }
.field label { font-size: 14px; font-weight: 500; }
.optional { font-weight: 400; color: #526077; }
</style>
