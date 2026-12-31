<script setup>
import { computed, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import QRCode from 'qrcode';
import { plural } from '@/lib/format';

// The crowd's upload link for an event, ready to show, copy or print. Several
// links are possible; this shows the newest that still works.
const props = defineProps({
    eventId: { type: Number, required: true },
    invites: { type: Array, required: true },
});
const emit = defineEmits(['copy', 'qr', 'manage']);

const invite = computed(() => props.invites.find((i) => i.active) ?? null);

const qr = ref('');
watch(() => invite.value?.url, async (url) => {
    qr.value = url ? await QRCode.toDataURL(url, { width: 276, margin: 1 }) : '';
}, { immediate: true });

const status = computed(() => {
    const i = invite.value;
    const until = i.expires_at
        ? `open until ${new Date(i.expires_at).toLocaleDateString(undefined, { month: 'short', day: 'numeric' })}`
        : 'open with no end date';
    return `${i.label ? `${i.label} link` : 'Upload link'}: ${plural(i.uploads_count, 'upload')}, ${until}.`;
});

const busy = ref(false);
const create = () => router.post(route('events.invites.store', props.eventId), { label: 'Audience', expires_at: null }, {
    preserveScroll: true,
    onStart: () => { busy.value = true; },
    onFinish: () => { busy.value = false; },
});
</script>

<template>
    <section class="collect" aria-labelledby="collect-title">
        <div class="top">
            <img v-if="qr" :src="qr" alt="QR code for the upload link" width="92" height="92" />
            <div>
                <h2 id="collect-title">Collect from the crowd</h2>
                <p>People scan this and add photos and videos. They don't need an account.</p>
            </div>
        </div>
        <template v-if="invite">
            <div class="buttons">
                <button type="button" class="btn btn-primary" @click="emit('copy', invite)"><i class="pi pi-copy" aria-hidden="true" />Copy link</button>
                <button type="button" class="btn btn-outline" @click="emit('qr', invite)">Print poster</button>
            </div>
            <p class="status">{{ status }} <button type="button" class="manage" @click="emit('manage')">Manage {{ plural(invites.length, 'link') }}</button></p>
        </template>
        <template v-else>
            <div class="buttons"><button type="button" class="btn btn-primary" :disabled="busy" @click="create">Make an upload link</button></div>
            <p v-if="invites.length" class="status">The last link has expired. <button type="button" class="manage" @click="emit('manage')">Manage {{ plural(invites.length, 'link') }}</button></p>
        </template>
    </section>
</template>

<style scoped>
.collect { display: flex; flex-direction: column; gap: 14px; }
.top { display: flex; gap: 16px; align-items: center; }
.top img { flex: none; display: block; image-rendering: pixelated; }
h2 { margin: 0 0 4px; font-family: inherit; font-size: 17px; font-weight: 600; letter-spacing: 0; }
p { margin: 0; font-size: 15px; line-height: 1.45; color: #526077; }
.buttons { display: flex; gap: 10px; }
.buttons .btn { flex: 1; }
.status { font-size: 14px; }
.manage { border: 0; padding: 0; background: none; color: var(--p-primary-color); font: inherit; cursor: pointer; }
.manage:hover { text-decoration: underline; }
</style>
