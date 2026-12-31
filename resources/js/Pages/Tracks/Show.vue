<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PublicLayout from '@/Layouts/PublicLayout.vue';
import Breadcrumbs from '@/Components/Breadcrumbs.vue';
import MixerPhone from '@/Components/MixerPhone.vue';
import MixerTable from '@/Components/MixerTable.vue';
import PlayIcon from '@/Components/PlayIcon.vue';
import RenameTrackDialog from '@/Components/RenameTrackDialog.vue';
import Button from 'primevue/button';
import Message from 'primevue/message';
import Dialog from 'primevue/dialog';
import InputText from 'primevue/inputtext';
import Menu from 'primevue/menu';
import Toast from 'primevue/toast';
import { apiFetch } from '@/composables/useS3Upload';
import { useMixer } from '@/composables/useMixer';
import { formatDuration, plural } from '@/lib/format';
import { setPlayer } from '@/lib/setPlayer';

const props = defineProps({
    track: { type: Object, required: true },
    // Its place in the event's set: { event, band, number, total, previous, next }.
    set: { type: Object, default: null },
    templates: { type: Array, default: () => [] },
    mixSources: { type: Array, default: () => [] },
    // { name, matching, skipped } when the track belongs to an event.
    eventSiblings: { type: Object, default: null },
    canEdit: { type: Boolean, default: true },
    breadcrumbs: { type: Array, default: () => [] },
});

// Members get the app chrome; public share links render under a guest layout.
const Layout = props.canEdit ? AuthenticatedLayout : PublicLayout;
const layoutProps = props.canEdit
    // A track in an event lives under Events; a loose one under Library.
    ? { breadcrumbs: props.breadcrumbs, immersive: true, section: props.breadcrumbs.length > 1 ? 'events' : 'library' }
    : { bare: true };
const up = computed(() => props.breadcrumbs.at(-1) ?? null);

// Phones get every channel as a tile, and the controls of the one tapped.
const narrowMq = window.matchMedia('(max-width: 640px)');
const isNarrow = ref(narrowMq.matches);
const onNarrowChange = (e) => { isNarrow.value = e.matches; };

const mixer = useMixer(() => props.track);
const {
    labels, audioReady, loadError, mixerUnavailable, isPlaying, currentTime, duration, togglePlay, seek,
    automixApplied, automixAvailable, runAutomix, resetAutomix, currentMix,
} = mixer;

// One thing plays at a time: this mixer or the set player's bar.
watch(isPlaying, (playing) => { if (playing) setPlayer.stop(); });
watch(() => setPlayer.state.playing, (playing) => { if (playing) mixer.yieldTo(); });

const place = computed(() => (props.set ? `song ${props.set.number} of ${props.set.total}` : ''));
const formatBytes = (n) => (n >= 1024 ** 3 ? `${(n / 1024 ** 3).toFixed(1)} GB` : `${Math.max(1, Math.round(n / 1024 ** 2))} MB`);
const facts = computed(() => [
    // The shared page has the song's place in its heading.
    props.set && props.canEdit && place.value.replace('song', 'Song'),
    props.track.channels_count && plural(props.track.channels_count, 'channel'),
    props.track.size && formatBytes(props.track.size),
].filter(Boolean).join(' · '));

// Local source of truth for the (editable) track name so the heading and the
// document title update immediately on rename, without a full Inertia reload.
const trackName = ref(props.track.name);

// Saved channel-name templates the user can apply to this (or any) track.
const templateList = ref([...props.templates]);
const showSaveDialog = ref(false);
const newTemplateName = ref('');

const labelsStatus = ref(''); // '' | 'saving' | 'saved'
let savedTimer = null;
const saveLabels = async () => {
    labelsStatus.value = 'saving';
    try {
        const res = await apiFetch(route('tracks.update', props.track.id), {
            method: 'PATCH',
            body: { channel_labels: labels.value.map((l) => l.trim() || null) },
        });
        if (!res.ok) throw new Error(`save failed (${res.status})`);

        labelsStatus.value = 'saved';
        clearTimeout(savedTimer);
        savedTimer = setTimeout(() => { labelsStatus.value = ''; }, 1500);
    } catch (e) {
        labelsStatus.value = '';
    }
};

// Default mix: owner-only Save/Clear that persists the current per-channel
// state. Loaded automatically by setupMixer on every visit (owner or shared).
const mixStatus = ref(''); // '' | 'saving' | 'saved'
let mixStatusTimer = null;
const hasDefaultMix = ref(!!props.track.default_mix);

const saveDefaultMix = async () => {
    mixStatus.value = 'saving';
    try {
        const payload = currentMix();
        const res = await apiFetch(route('tracks.update', props.track.id), {
            method: 'PATCH',
            body: { default_mix: payload },
        });
        if (!res.ok) throw new Error('save failed');
        hasDefaultMix.value = true;
        mixStatus.value = 'saved';
        clearTimeout(mixStatusTimer);
        mixStatusTimer = setTimeout(() => { mixStatus.value = ''; }, 1500);
    } catch (e) {
        mixStatus.value = '';
    }
};

// "Copy mix from…": load another of the user's tracks' saved default_mix into
// the live faders so they can audition (and tweak) before hitting Save default
// mix themselves. Mirrors how applyTemplate copies labels into the live row.
const mixSourceList = ref([...props.mixSources]);

const showCopyMixDialog = ref(false);
const selectedCopyMixId = ref(null);

const confirmCopyMix = () => {
    const source = mixSourceList.value.find((s) => s.id === selectedCopyMixId.value);
    if (source) applyMixSource(source);
    showCopyMixDialog.value = false;
    selectedCopyMixId.value = null;
};

const applyMixSource = (source) => {
    if (source?.default_mix) mixer.applyMix(source.default_mix);
};

// "Apply to event": copy the live faders (as the default mix) or the channel
// names onto every same-channel-count track in this track's event, after a
// confirm since it overwrites what's saved on those tracks.
const eventApplyKind = ref(null); // null | 'mix' | 'labels'
const eventApplyError = ref('');
const eventApplySaving = ref(false);
const showEventApplyDialog = computed({
    get: () => eventApplyKind.value !== null,
    set: (open) => { if (!open) eventApplyKind.value = null; },
});

const openEventApply = (kind) => {
    eventApplyError.value = '';
    eventApplyKind.value = kind;
};

const applyToEvent = async () => {
    const kind = eventApplyKind.value;
    const status = kind === 'mix' ? mixStatus : labelsStatus;
    eventApplySaving.value = true;
    eventApplyError.value = '';
    status.value = 'saving';
    try {
        const res = kind === 'mix'
            ? await apiFetch(route('tracks.default-mix.event', props.track.id), {
                method: 'POST',
                body: { default_mix: currentMix() },
            })
            : await apiFetch(route('tracks.channel-labels.event', props.track.id), {
                method: 'POST',
                body: { channel_labels: labels.value.map((l) => l.trim() || null) },
            });
        if (!res.ok) throw new Error(`apply failed (${res.status})`);
        if (kind === 'mix') hasDefaultMix.value = true;
        eventApplyKind.value = null;
        status.value = 'saved';
        setTimeout(() => { status.value = ''; }, 1500);
    } catch (e) {
        status.value = '';
        eventApplyError.value = 'Couldn\'t apply to the event. Please try again.';
    } finally {
        eventApplySaving.value = false;
    }
};

const clearDefaultMix = async () => {
    try {
        const res = await apiFetch(route('tracks.update', props.track.id), {
            method: 'PATCH',
            body: { default_mix: null },
        });
        if (!res.ok) throw new Error('clear failed');
        hasDefaultMix.value = false;
        mixStatus.value = 'saved';
        clearTimeout(mixStatusTimer);
        mixStatusTimer = setTimeout(() => { mixStatus.value = ''; }, 1500);
    } catch (e) {
        // ignore
    }
};

const saveName = async () => {
    const name = trackName.value.trim();
    // Ignore no-ops and empty names; snap the field back to the last good value.
    if (!name || name === props.track.name) {
        trackName.value = props.track.name;
        return;
    }
    try {
        const res = await apiFetch(route('tracks.update', props.track.id), {
            method: 'PATCH',
            body: { original_name: name },
        });
        if (!res.ok) throw new Error(`rename failed (${res.status})`);
        props.track.name = (await res.json()).name;
        trackName.value = props.track.name;
    } catch (e) {
        trackName.value = props.track.name;
    }
};

// Phones have no room for an editable heading, so they rename in a dialog.
const renameTarget = ref(null);
const onRenamed = (name) => {
    props.track.name = name;
    trackName.value = name;
};

// Apply a template's ordered labels onto this track's channels by index
// (extra template entries are ignored, missing ones clear the channel).
const applyTemplate = (template) => {
    if (!template) return;
    labels.value = labels.value.map((_, i) => template.labels?.[i] ?? '');
    saveLabels();
};

const templatesMenu = ref(null);
const defaultMixMenu = ref(null);

const templatesMenuItems = computed(() => {
    const items = templateList.value.map((t) => ({
        label: t.name,
        template: t,
        command: () => applyTemplate(t),
    }));
    if (items.length) items.push({ separator: true });
    items.push({
        label: 'Save current as template…',
        icon: 'pi pi-bookmark',
        command: openSaveTemplate,
    });
    if (props.eventSiblings) {
        items.push({
            label: 'Apply to all songs in event…',
            icon: 'pi pi-clone',
            disabled: !props.eventSiblings.matching,
            command: () => openEventApply('labels'),
        });
    }
    return items;
});

const defaultMixMenuItems = computed(() => {
    const items = [{
        label: hasDefaultMix.value ? 'Update default mix' : 'Save default mix',
        icon: 'pi pi-save',
        command: saveDefaultMix,
    }];
    if (hasDefaultMix.value) {
        items.push({
            label: 'Clear default mix',
            icon: 'pi pi-times',
            command: clearDefaultMix,
        });
    }
    if (props.eventSiblings) {
        items.push({
            label: 'Apply to all songs in event…',
            icon: 'pi pi-clone',
            disabled: !props.eventSiblings.matching,
            command: () => openEventApply('mix'),
        });
    }
    if (mixSourceList.value.length) {
        items.push({ separator: true });
        items.push({
            label: 'Copy mix from another song…',
            icon: 'pi pi-copy',
            command: () => {
                selectedCopyMixId.value = mixSourceList.value[0]?.id ?? null;
                showCopyMixDialog.value = true;
            },
        });
    }
    return items;
});

const openSaveTemplate = () => {
    newTemplateName.value = (props.track.name || '').replace(/\.[^.]+$/, '');
    showSaveDialog.value = true;
};

const saveTemplate = async () => {
    const name = newTemplateName.value.trim();
    if (!name) return;
    try {
        const res = await apiFetch(route('channel-templates.store'), {
            method: 'POST',
            body: { name, labels: labels.value.map((l) => l.trim() || null) },
        });
        if (!res.ok) throw new Error(`save failed (${res.status})`);
        templateList.value.unshift(await res.json());
        showSaveDialog.value = false;
    } catch (e) {
        // leave the dialog open so the user can retry
    }
};

const deleteTemplate = async (template) => {
    try {
        const res = await apiFetch(route('channel-templates.destroy', template.id), { method: 'DELETE' });
        if (!res.ok) throw new Error('delete failed');
        templateList.value = templateList.value.filter((t) => t.id !== template.id);
    } catch (e) {
        // ignore
    }
};

// Public sharing (owner only).
const shareUrl = ref(props.track.share_url ?? null);
const showShareDialog = ref(false);
const shareBusy = ref(false);
const copied = ref(false);

const openShare = () => { showShareDialog.value = true; };

const enableShare = async () => {
    shareBusy.value = true;
    try {
        const res = await apiFetch(route('tracks.share', props.track.id), { method: 'POST', body: {} });
        if (!res.ok) throw new Error('share failed');
        shareUrl.value = (await res.json()).share_url;
    } catch (e) {
        // ignore
    } finally {
        shareBusy.value = false;
    }
};

const disableShare = async () => {
    shareBusy.value = true;
    try {
        const res = await apiFetch(route('tracks.unshare', props.track.id), { method: 'DELETE' });
        if (!res.ok) throw new Error('unshare failed');
        shareUrl.value = null;
    } catch (e) {
        // ignore
    } finally {
        shareBusy.value = false;
    }
};

const copyShareUrl = async () => {
    try {
        await navigator.clipboard.writeText(shareUrl.value);
        copied.value = true;
        setTimeout(() => { copied.value = false; }, 1500);
    } catch (e) {
        // clipboard blocked; the field is selectable as a fallback
    }
};

// Everything beside the channels goes in one menu on a phone.
const phoneMenu = ref(null);
const phoneMenuItems = computed(() => [
    { label: shareUrl.value ? 'Sharing' : 'Share', icon: 'pi pi-share-alt', command: openShare },
    { label: 'Rename song', icon: 'pi pi-pencil', command: () => { renameTarget.value = { id: props.track.id, name: trackName.value }; } },
    {
        label: automixApplied.value ? 'Undo automix' : 'Automix',
        icon: 'pi pi-bolt',
        disabled: !automixAvailable.value,
        command: toggleAutomix,
    },
    { label: 'Saved mix', items: defaultMixMenuItems.value },
    { label: 'Channel names', items: templatesMenuItems.value },
]);
const toggleAutomix = () => (automixApplied.value ? resetAutomix() : runAutomix());

// Three popups that draw their rows the same way.
const menus = {
    names: { ref: templatesMenu, items: templatesMenuItems },
    mix: { ref: defaultMixMenu, items: defaultMixMenuItems },
    phone: { ref: phoneMenu, items: phoneMenuItems },
};

const status = computed(() => {
    const now = [labelsStatus.value, mixStatus.value];
    return now.includes('saving') ? 'Saving…' : now.includes('saved') ? 'Saved' : '';
});

// "Previous" restarts the song once it's a little way in, like the set player.
const previous = () => {
    if (currentTime.value > 3 || !props.set?.previous) return seek(0);
    router.visit(props.set.previous.url);
};
const next = () => props.set?.next && router.visit(props.set.next.url);

const seekBy = (delta) => seek(currentTime.value + delta);

// Space/J/K/L/←/→/Home for transport; ignored while typing in inputs so the
// name fields keep their normal keys, and in the set player's bar.
const onKeyDown = (e) => {
    if (!document.hasFocus()) return;
    const target = e.target;
    if (target?.closest?.('.player')) return;
    if (target?.type === 'range') {
        // A slider keeps the arrows for its own value; the waveform is for seeking anyway.
        if (target.dataset.seek === undefined && e.key.startsWith('Arrow')) return;
    } else if (target && (target.tagName === 'INPUT' || target.tagName === 'TEXTAREA' || target.isContentEditable)) {
        return;
    }
    if (e.metaKey || e.ctrlKey || e.altKey) return;

    const actions = {
        ' ': togglePlay,
        k: togglePlay,
        ArrowLeft: () => seekBy(e.shiftKey ? -30 : -5),
        ArrowRight: () => seekBy(e.shiftKey ? 30 : 5),
        j: () => seekBy(-10),
        l: () => seekBy(10),
        Home: () => seek(0),
    };
    const action = actions[e.key.length === 1 ? e.key.toLowerCase() : e.key];
    if (!action) return;
    e.preventDefault();
    action();
};

let pollTimer = null;
onMounted(() => {
    window.addEventListener('keydown', onKeyDown);
    narrowMq.addEventListener('change', onNarrowChange);
    if (props.track.ready) {
        mixer.start();
    } else {
        // The channels are still being uploaded; look again until they land.
        pollTimer = setInterval(() => {
            router.reload({ only: ['track'], preserveScroll: true });
        }, 4000);
    }
});

watch(() => props.track.ready, (ready) => {
    if (!ready) return;
    clearInterval(pollTimer);
    mixer.start();
});

onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKeyDown);
    narrowMq.removeEventListener('change', onNarrowChange);
    clearInterval(pollTimer);
    clearTimeout(savedTimer);
    clearTimeout(mixStatusTimer);
});
</script>

<template>
    <Head :title="trackName" />
    <Toast />

    <component :is="Layout" v-bind="layoutProps">
        <!-- A shared song opens with its whole title, however long, like the shared show page. -->
        <header v-if="!canEdit" class="lead">
            <div class="wrap">
                <Link v-if="up" :href="up.href" class="up"><i class="pi pi-arrow-left" aria-hidden="true" />{{ up.label }}</Link>
                <p v-if="set?.band" class="band">{{ set.band }}</p>
                <h1>{{ trackName }}</h1>
                <p v-if="set" class="where">{{ set.event }}, {{ place }}</p>
            </div>
        </header>

        <MixerPhone v-if="isNarrow" :mixer="mixer" :set="set" :ready="track.ready" :can-edit="canEdit" @previous="previous" @next="next" @save-labels="saveLabels">
            <template v-if="canEdit" #header>
                <Link :href="up.href" class="icon" :aria-label="`Back to ${up.label}`"><i class="pi pi-arrow-left" aria-hidden="true" /></Link>
                <div class="phone-title">
                    <h1>{{ trackName }}</h1>
                    <p role="status">{{ status || (set ? `${set.event}, ${place}` : facts) }}</p>
                </div>
                <button type="button" class="icon" aria-label="Share, channel names and saved mixes" aria-haspopup="true" @click="phoneMenu.toggle($event)"><i class="pi pi-ellipsis-v" aria-hidden="true" /></button>
            </template>
        </MixerPhone>

        <div v-else class="wide" :class="{ wrap: !canEdit }">
            <div v-if="canEdit" class="head">
                <div class="title">
                    <Breadcrumbs :items="breadcrumbs" />
                    <h1><input v-model="trackName" maxlength="255" aria-label="Song name" @blur="saveName" @keyup.enter="$event.target.blur()" /></h1>
                    <p>{{ facts }}</p>
                </div>
                <div class="buttons">
                    <span class="status" role="status">{{ status }}</span>
                    <button
                        type="button"
                        class="btn btn-outline"
                        :disabled="!automixAvailable || !audioReady"
                        :title="automixApplied ? 'Bring back the levels from before' : 'Lift quieter channels up to the loudest'"
                        @click="toggleAutomix"
                    >{{ automixApplied ? 'Undo automix' : 'Automix' }}</button>
                    <button type="button" class="btn btn-outline" aria-haspopup="true" :disabled="!labels.length" @click="templatesMenu.toggle($event)">Channel names</button>
                    <button type="button" class="btn btn-outline" aria-haspopup="true" :disabled="!labels.length" @click="defaultMixMenu.toggle($event)">
                        <i v-if="hasDefaultMix" class="pi pi-check" aria-label="Saved" />Default mix
                    </button>
                    <button type="button" class="btn btn-outline" @click="openShare"><i :class="shareUrl ? 'pi pi-check' : 'pi pi-share-alt'" aria-hidden="true" />{{ shareUrl ? 'Shared' : 'Share' }}</button>
                </div>
            </div>
            <p v-else class="facts">{{ facts }}</p>

            <Message v-if="loadError" severity="error" :closable="false">Couldn't load the audio: {{ loadError }}</Message>
            <Message v-if="mixerUnavailable" severity="warn" :closable="false">This browser can play the song but can't mix its channels.</Message>
            <div v-if="!track.ready" class="waiting">
                <i class="pi pi-spin pi-spinner" aria-hidden="true" />
                <p><strong>Still processing</strong><br />This page updates by itself when the song is ready.</p>
            </div>
            <MixerTable v-else :mixer="mixer" :channels="track.channels_count" :can-edit="canEdit" @save-labels="saveLabels" />
        </div>

        <section v-if="!isNarrow && track.ready" class="transport" aria-label="Mixer player">
            <div class="wrap">
                <div class="steps">
                    <button type="button" class="step" aria-label="Previous song" :disabled="!audioReady" @click="previous"><i class="pi pi-step-backward" aria-hidden="true" /></button>
                    <button type="button" class="play" :aria-label="isPlaying ? 'Pause' : 'Play'" :disabled="!audioReady" @click="togglePlay">
                        <PlayIcon v-if="audioReady || loadError" :playing="isPlaying" /><i v-else class="pi pi-spin pi-spinner" aria-hidden="true" />
                    </button>
                    <button type="button" class="step" aria-label="Next song" :disabled="!set?.next" @click="next"><i class="pi pi-step-forward" aria-hidden="true" /></button>
                </div>
                <span class="clock">{{ formatDuration(currentTime) }} of {{ formatDuration(duration) }}</span>
                <span class="next">{{ set?.next ? `Next: ${set.next.name}` : '' }}</span>
                <span class="keys">Space plays, arrow keys seek</span>
            </div>
        </section>

        <template v-if="canEdit">
            <Menu v-for="(menu, key) in menus" :key="key" :ref="(el) => { menu.ref.value = el; }" :model="menu.items.value" popup class="mixer-menu">
                <template #item="{ item, props: itemProps }">
                    <a v-if="item.template" v-bind="itemProps.action">
                        <span class="template-name">{{ item.label }}</span>
                        <i class="pi pi-trash template-del" role="button" :aria-label="`Delete template ${item.label}`" @click.stop.prevent="deleteTemplate(item.template)" />
                    </a>
                    <a v-else v-bind="itemProps.action">
                        <span v-if="item.icon" :class="item.icon" v-bind="itemProps.icon" />
                        <span v-bind="itemProps.label">{{ item.label }}</span>
                    </a>
                </template>
            </Menu>
            <RenameTrackDialog v-model:target="renameTarget" @renamed="onRenamed" />
        </template>

        <Dialog v-if="canEdit" v-model:visible="showSaveDialog" modal header="Save channel template" :style="{ width: '24rem', maxWidth: '92vw' }">
            <div class="save-dialog">
                <label for="tpl-name">Template name</label>
                <InputText id="tpl-name" v-model="newTemplateName" autofocus @keyup.enter="saveTemplate" />
                <p class="save-dialog-hint">Saves the current channel names as a reusable, ordered template you can apply to other songs.</p>
            </div>
            <template #footer>
                <Button label="Cancel" text @click="showSaveDialog = false" />
                <Button label="Save" icon="pi pi-bookmark" :disabled="!newTemplateName.trim()" @click="saveTemplate" />
            </template>
        </Dialog>

        <Dialog v-if="canEdit" v-model:visible="showCopyMixDialog" modal header="Copy mix from another song" :style="{ width: '26rem', maxWidth: '92vw' }">
            <div class="copy-mix-dialog">
                <p class="copy-mix-hint">Choose a song whose saved default mix you'd like to load onto these faders.</p>
                <div class="copy-mix-list">
                    <label v-for="src in mixSourceList" :key="src.id" class="copy-mix-row">
                        <input type="radio" :value="src.id" v-model="selectedCopyMixId" />
                        <span>{{ src.name }}</span>
                    </label>
                </div>
            </div>
            <template #footer>
                <Button label="Cancel" text @click="showCopyMixDialog = false" />
                <Button label="Apply" icon="pi pi-copy" :disabled="!selectedCopyMixId" @click="confirmCopyMix" />
            </template>
        </Dialog>

        <Dialog
            v-if="canEdit && eventSiblings"
            v-model:visible="showEventApplyDialog"
            modal
            :header="eventApplyKind === 'labels' ? 'Apply channel names to event' : 'Apply mix to event'"
            :style="{ width: '26rem', maxWidth: '92vw' }"
        >
            <div class="copy-mix-dialog">
                <p class="copy-mix-hint">
                    {{ eventApplyKind === 'labels' ? 'Copy these channel names' : 'Save the current faders as the default mix' }}
                    to {{ eventSiblings.matching }} other {{ eventSiblings.matching === 1 ? 'song' : 'songs' }}
                    in <strong>{{ eventSiblings.name }}</strong>.
                    {{ eventApplyKind === 'labels' ? 'Their current channel names' : 'Any default mix already saved on them' }}
                    will be replaced.
                </p>
                <p v-if="eventSiblings.skipped" class="copy-mix-hint">
                    {{ eventSiblings.skipped }} {{ eventSiblings.skipped === 1 ? 'song has' : 'songs have' }}
                    a different number of channels and will be left alone.
                </p>
                <Message v-if="eventApplyError" severity="error" :closable="false">{{ eventApplyError }}</Message>
            </div>
            <template #footer>
                <Button label="Cancel" text @click="showEventApplyDialog = false" />
                <Button label="Apply" icon="pi pi-clone" :loading="eventApplySaving" @click="applyToEvent" />
            </template>
        </Dialog>

        <Dialog v-if="canEdit" v-model:visible="showShareDialog" modal header="Share this song" :style="{ width: '26rem', maxWidth: '92vw' }">
            <div class="share-dialog">
                <template v-if="shareUrl">
                    <p class="share-dialog-hint">Anyone with this link can play the song. No account needed.</p>
                    <div class="share-link-row">
                        <InputText :model-value="shareUrl" readonly class="share-link" @focus="$event.target.select()" />
                        <Button :icon="copied ? 'pi pi-check' : 'pi pi-copy'" :label="copied ? 'Copied' : 'Copy'" @click="copyShareUrl" />
                    </div>
                    <a :href="shareUrl" target="_blank" rel="noopener" class="share-open-link">
                        <i class="pi pi-external-link" /> Open public page
                    </a>
                </template>
                <p v-else class="share-dialog-hint">Create a public link to let anyone play this song without signing in.</p>
            </div>
            <template #footer>
                <Button v-if="shareUrl" label="Stop sharing" severity="danger" text :loading="shareBusy" @click="disableShare" />
                <Button v-else label="Create public link" icon="pi pi-share-alt" :loading="shareBusy" @click="enableShare" />
            </template>
        </Dialog>
    </component>
</template>

<style scoped>
.wrap { box-sizing: border-box; width: 100%; max-width: 80rem; margin: 0 auto; padding: 0 32px; }
h1 { margin: 0; }

/* Shared songs: the same dark heading as the shared show page. */
.lead { background: var(--night); color: #fff; padding: 26px 0; }
.lead .wrap { display: flex; flex-direction: column; align-items: flex-start; gap: 6px; }
.lead p { margin: 0; }
.up { display: inline-flex; align-items: center; gap: 8px; min-height: 44px; margin: -12px 0 0; color: #c4d2cd; font-size: 15px; }
.up:hover { color: #fff; }
.band { font-size: 16px; font-weight: 600; color: #34d399; }
.lead h1 { font-size: 44px; line-height: 1.05; letter-spacing: -0.02em; overflow-wrap: anywhere; }
.where { color: #c4d2cd; }

.wide { display: flex; flex-direction: column; gap: 16px; padding-bottom: 72px; }
.wide.wrap { padding-top: 24px; padding-bottom: 96px; }
.head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 12px; }
.title { flex: 1 1 320px; min-width: 0; }
.title h1 { font-size: 30px; line-height: 1.15; letter-spacing: -0.02em; }
/* Looks like a heading until you point at it. */
.title input {
    box-sizing: border-box; width: 100%; margin: 0 -9px; padding: 2px 8px;
    border: 1px solid transparent; border-radius: 6px; background: transparent;
    color: inherit; font: inherit; letter-spacing: inherit; text-overflow: ellipsis;
}
.title input:hover { border-color: #cbd5e1; }
.title input:focus { background: #fff; border-color: var(--p-primary-color); }
.title p, .facts { margin: 2px 0 0; font-size: 14px; color: #526077; }
.buttons { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.status { min-width: 52px; font-size: 14px; color: #526077; }
.waiting { display: flex; align-items: center; gap: 16px; padding: 32px 24px; background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; }
.waiting p { margin: 0; line-height: 1.5; color: #526077; }
.waiting strong { color: #1e293b; }

.transport { position: fixed; left: 0; right: 0; bottom: var(--player-height, 0px); z-index: 880; background: var(--night); color: #fff; }
.transport .wrap { display: flex; align-items: center; gap: 18px; padding: 10px 24px; }
.steps { display: flex; align-items: center; }
.steps button { width: 44px; height: 44px; display: grid; place-items: center; padding: 0; border: 0; background: none; color: #fff; cursor: pointer; }
.steps button:disabled { opacity: 0.4; cursor: default; }
.steps .play { border-radius: 50%; background: var(--bright); color: var(--on-bright); font-size: 17px; }
.clock { font-size: 15px; font-variant-numeric: tabular-nums; }
.next { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.next, .keys { font-size: 14px; color: #a9bab4; }

.icon { flex: none; width: 44px; height: 44px; display: grid; place-items: center; padding: 0; border: 0; background: none; color: #fff; cursor: pointer; }
.phone-title { flex: 1; min-width: 0; text-align: center; }
.phone-title h1 { font-family: inherit; font-size: 17px; font-weight: 600; letter-spacing: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.phone-title p { margin: 0; font-size: 13px; color: #a9bab4; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

@media (max-width: 640px) {
    .lead { padding: 18px 0 8px; }
    .lead .wrap { padding: 0 16px; }
    .band, .where { font-size: 15px; }
    .lead h1 { font-size: 30px; }
}

/* Popup menus are teleported to <body>; a phone's holds a lot. */
:global(.mixer-menu) { max-height: 80dvh; overflow-y: auto; max-width: calc(100vw - 16px); }
.template-name { flex: 1; }
.template-del { padding: 6px; color: var(--p-text-muted-color); }
.template-del:hover { color: var(--p-red-600); }

.save-dialog { display: flex; flex-direction: column; gap: 0.5rem; }
.save-dialog label { font-size: 0.875rem; font-weight: 500; }
.save-dialog .p-inputtext { width: 100%; }
.save-dialog-hint { margin: 0.25rem 0 0; font-size: 0.8125rem; color: var(--p-text-muted-color); }
.share-dialog { display: flex; flex-direction: column; gap: 0.75rem; }
.share-dialog-hint { margin: 0; font-size: 0.875rem; color: var(--p-text-muted-color); }
.share-link-row { display: flex; gap: 0.5rem; }
.share-link { flex: 1; font-family: var(--p-font-family-mono, monospace); font-size: 0.8125rem; }
.share-open-link {
    display: inline-flex; align-items: center; gap: 0.375rem;
    font-size: 0.8125rem; color: var(--p-primary-color); text-decoration: none;
}
.share-open-link:hover { text-decoration: underline; }
.copy-mix-dialog { display: flex; flex-direction: column; gap: 0.75rem; }
.copy-mix-hint { margin: 0; font-size: 0.875rem; color: var(--p-text-muted-color); }
.copy-mix-list { display: flex; flex-direction: column; gap: 0.25rem; max-height: 18rem; overflow: auto; }
.copy-mix-row {
    display: flex; align-items: center; gap: 0.5rem; padding: 0.5rem 0.625rem;
    border-radius: 6px; cursor: pointer;
}
.copy-mix-row:hover { background: var(--p-content-hover-background, rgba(0,0,0,0.04)); }
</style>
