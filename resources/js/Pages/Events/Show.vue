<script setup>
import { computed, nextTick, onBeforeUnmount, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Breadcrumbs from '@/Components/Breadcrumbs.vue';
import Button from 'primevue/button';
import Dialog from 'primevue/dialog';
import InputText from 'primevue/inputtext';
import Textarea from 'primevue/textarea';
import Select from 'primevue/select';
import DatePicker from 'primevue/datepicker';
import MultiSelect from 'primevue/multiselect';
import Menu from 'primevue/menu';
import Toast from 'primevue/toast';
import { useToast } from 'primevue/usetoast';
import ConfirmDialog from 'primevue/confirmdialog';
import { useConfirm } from 'primevue/useconfirm';
import AddToCollectionDialog from '@/Components/AddToCollectionDialog.vue';
import CollectCard from '@/Components/CollectCard.vue';
import InviteManager from '@/Components/InviteManager.vue';
import MediaLightbox from '@/Components/MediaLightbox.vue';
import MediaThumb from '@/Components/MediaThumb.vue';
import PlayIcon from '@/Components/PlayIcon.vue';
import QrPosterDialog from '@/Components/QrPosterDialog.vue';
import RenameTrackDialog from '@/Components/RenameTrackDialog.vue';
import SetList from '@/Components/SetList.vue';
import SplitBeforeUploadDialog from '@/Components/SplitBeforeUploadDialog.vue';
import StitchedSplitDialog from '@/Components/StitchedSplitDialog.vue';
import TransferToBandDialog from '@/Components/TransferToBandDialog.vue';
import UploadList from '@/Components/UploadList.vue';
import { apiFetch } from '@/composables/useS3Upload';
import { useBandTransfer } from '@/composables/useBandTransfer';
import { useChannelUpload } from '@/composables/useChannelUpload.js';
import { useEventMediaUpload } from '@/composables/useEventMediaUpload';
import { useSetOrder } from '@/composables/useSetOrder';
import { useSetPlayback } from '@/composables/useSetPlayback';
import { useSplitBeforeUpload } from '@/composables/useSplitBeforeUpload.js';
import { useStitchedSplit } from '@/composables/useStitchedSplit.js';
import { toDateString } from '@/lib/dates';
import { typeLabel, typeOptions } from '@/lib/eventTypes';
import { formatDay, formatTotal, setSummary } from '@/lib/format';
import { useNewActions } from '@/lib/newActions';
import { isOpusEncodeSupported } from '@/lib/opusEncode.js';

// The band's own page for an event. What fans see is Events/Shared.
const props = defineProps({
    event: { type: Object, required: true },
    types: { type: Array, default: () => [] },
    assignableTracks: { type: Array, default: () => [] },
    breadcrumbs: { type: Array, default: () => [] },
});

const toast = useToast();
const confirm = useConfirm();
const { canTransfer, transferTarget, openTransfer } = useBandTransfer();

const refresh = () => router.reload({ only: ['event', 'assignableTracks'], preserveScroll: true });

// "Live show · Sat, Dec 19, 2026 · Portland"
const meta = computed(() => [typeLabel(props.event.type), formatDay(props.event.event_date), props.event.location].filter(Boolean).join(' · '));

// --- The set -----------------------------------------------------------------
const { tracks, move } = useSetOrder({
    read: () => props.event.tracks,
    save: async (ids) => (await apiFetch(route('events.tracks.order', props.event.id), { method: 'PATCH', body: { track_ids: ids } })).ok,
    reload: (done) => router.reload({ only: ['event'], preserveScroll: true, onSuccess: done }),
    onError: () => {
        toast.add({ severity: 'error', summary: 'Could not save the order', life: 4000 });
        refresh();
    },
});

const { songs, playingId, playAll, tap } = useSetPlayback(
    `event-${props.event.id}`,
    () => ({ event: props.event.id, artist: props.event.band, tracks: tracks.value }),
);

const editingOrder = ref(false);
const moveNote = ref(''); // read out by screen readers
const moveSong = async (track, index, by) => {
    move(index, by);
    moveNote.value = `${track.name} is now song ${index + by + 1} of ${tracks.value.length}`;
    // Moving the row takes focus off its button; at either end that button is off, so use the other.
    await nextTick();
    const row = document.querySelector(`[data-move="${track.id}"]`);
    (row?.querySelector(`button[data-by="${by}"]:not(:disabled)`) ?? row?.querySelector('button:not(:disabled)'))?.focus();
};

const songMenu = ref(null);
const menuSong = ref(null);
const renameTarget = ref(null);
const collectionTarget = ref(null);
const songMenuItems = computed(() => {
    const track = menuSong.value;
    if (!track) return [];
    return [
        { label: 'Open mixer', icon: 'pi pi-sliders-h', command: () => router.visit(track.show_url) },
        { label: 'Rename', icon: 'pi pi-pencil', command: () => { renameTarget.value = track; } },
        { label: 'Add to collection', icon: 'pi pi-folder-plus', command: () => { collectionTarget.value = { type: 'track', ids: [track.id], name: track.name }; } },
        { label: 'Take out of event', icon: 'pi pi-times', command: () => router.delete(route('events.tracks.detach', [props.event.id, track.id]), { preserveScroll: true }) },
        ...(canTransfer.value
            ? [{ label: 'Move to another band', icon: 'pi pi-arrow-right-arrow-left', command: () => openTransfer('track', track) }]
            : []),
    ];
});
const openSongMenu = (e, track) => {
    menuSong.value = track;
    songMenu.value.toggle(e);
};

// A new song can play once its stereo version is made, a moment after the
// upload. Look again for a while, not forever: old songs may have none.
let mixTimer = null;
const watchForMixes = () => {
    clearInterval(mixTimer);
    let looks = 0;
    mixTimer = setInterval(() => {
        if (++looks > 24 || songs.value.length === tracks.value.length) return clearInterval(mixTimer);
        refresh();
    }, 5000);
};
onBeforeUnmount(() => clearInterval(mixTimer));

// --- Editing the event details -----------------------------------------------
const showEdit = ref(false);
const editForm = useForm({
    name: props.event.name,
    type: props.event.type,
    event_date: props.event.event_date ? new Date(props.event.event_date + 'T00:00:00') : null,
    location: props.event.location ?? '',
    description: props.event.description ?? '',
});
const options = computed(() => typeOptions(props.types));

const submitEdit = () => {
    editForm
        .transform((data) => ({ ...data, event_date: toDateString(data.event_date) }))
        .patch(route('events.update', props.event.id), {
            preserveScroll: true,
            onSuccess: () => { showEdit.value = false; },
        });
};

const confirmDeleteEvent = () => confirm.require({
    message: `Delete "${props.event.name}"? Its songs, photos and videos stay in your library; only the event is removed.`,
    header: 'Delete event',
    icon: 'pi pi-exclamation-triangle',
    acceptClass: 'p-button-danger',
    accept: () => router.delete(route('events.destroy', props.event.id)),
});

// --- Sharing -----------------------------------------------------------------
const shareUrl = ref(props.event.share_url);

const share = async () => {
    if (shareUrl.value) return copyShare();
    const res = await apiFetch(route('events.share', props.event.id), { method: 'POST' });
    if (!res.ok) return toast.add({ severity: 'error', summary: 'Share failed', life: 4000 });
    shareUrl.value = (await res.json()).share_url;
    copyShare();
};

const copyShare = () => {
    navigator.clipboard?.writeText(shareUrl.value);
    toast.add({ severity: 'success', summary: 'Link copied', detail: shareUrl.value, life: 3000 });
};

const unshare = async () => {
    const res = await apiFetch(route('events.unshare', props.event.id), { method: 'DELETE' });
    if (res.ok) { shareUrl.value = null; toast.add({ severity: 'info', summary: 'Sharing disabled', life: 2500 }); }
};

const shareMenu = ref(null);
const shareMenuItems = [
    { label: 'Copy link', icon: 'pi pi-copy', command: copyShare },
    { label: 'See what fans see', icon: 'pi pi-external-link', command: () => window.open(shareUrl.value, '_blank', 'noopener') },
    { separator: true },
    { label: 'Stop sharing', icon: 'pi pi-times', command: unshare },
];
const moreMenu = ref(null);
const moreMenuItems = computed(() => [
    { label: 'Edit event', icon: 'pi pi-pencil', command: () => { showEdit.value = true; } },
    ...(props.event.app_link
        ? [{ label: `View in ${props.event.app_link.name}`, icon: 'pi pi-external-link', url: props.event.app_link.url, target: '_blank' }]
        : []),
    ...(canTransfer.value
        ? [{ label: 'Move to another band', icon: 'pi pi-arrow-right-arrow-left', command: () => openTransfer('event', props.event) }]
        : []),
    { label: 'Delete event', icon: 'pi pi-trash', class: 'menu-danger', command: () => confirmDeleteEvent() },
]);

// --- Adding songs ------------------------------------------------------------
const addMenu = ref(null);
const addMenuItems = computed(() => [
    { label: 'Upload songs', icon: 'pi pi-upload', command: () => trackInput.value.click() },
    { label: 'Split a long recording', icon: 'pi pi-objects-column', command: () => stitchedTrackInput.value.click() },
    ...(props.assignableTracks.length
        ? [{ label: 'Add from the library', icon: 'pi pi-list', command: () => { showAddTracks.value = true; } }]
        : []),
]);

const showAddTracks = ref(false);
const selectedTrackIds = ref([]);

const submitAddTracks = () => {
    if (!selectedTrackIds.value.length) return;
    router.post(route('events.tracks.attach', props.event.id), { track_ids: selectedTrackIds.value }, {
        preserveScroll: true,
        onSuccess: () => { showAddTracks.value = false; selectedTrackIds.value = []; },
    });
};

// --- Media uploads -----------------------------------------------------------
const { uploads, addFiles, onPicked: onMediaPicked } = useEventMediaUpload(props.event.media_upload_routes, { event_id: props.event.id });
const uploadMediaFiles = (files) => {
    section.value = 'media';
    addFiles(files);
};

// --- Track uploads (audio, straight into this event) -------------------------
// Browser-side ingestion: a (multi-channel) WAV blob is encoded to per-channel
// Opus locally, then only the compressed channels are uploaded. The dialog
// outputs and the direct picker both funnel through uploadTrackBlob.
const trackUploads = ref([]);
const { uploadWavFile: uploadTrackWav } = useChannelUpload();

const uploadTrackBlob = async (file) => {
    if (!isOpusEncodeSupported()) {
        toast?.add({ severity: 'error', summary: 'Unsupported browser', detail: 'Audio upload needs a desktop browser with WebCodecs.', life: 6000 });
        return;
    }
    // Starts 'queued'; the first encode progress event flips it to 'encoding'
    // (uploads are serialised, so a batch waits its turn here).
    const entry = ref({ name: file.name.replace(/\.[^.]+$/, ''), progress: 0, status: 'queued' });
    trackUploads.value.push(entry.value);

    try {
        await uploadTrackWav(file, {
            name: file.name,
            eventId: props.event.id,
            onProgress: (p) => {
                entry.value.progress = Math.round(p * 100);
                entry.value.status = p < 0.7 ? 'encoding' : 'uploading';
            },
        });
        entry.value.status = 'done';
        trackUploads.value = trackUploads.value.filter((u) => u !== entry.value);
        toast?.add({ severity: 'success', summary: 'Uploaded', detail: entry.value.name, life: 3000 });
        refresh();
        watchForMixes();
    } catch (err) {
        entry.value.status = 'error';
        toast?.add({ severity: 'error', summary: 'Upload failed', detail: `${entry.value.name}: ${err?.message || 'error'}`, life: 5000 });
    }
};

// Long WAVs get cut up in the browser before upload (see useSplitBeforeUpload).
// The composable hands committed segments back to uploadTrackBlob so the
// encode/upload plumbing is shared.
const {
    splitDialogVisible: trackSplitDialogVisible,
    pendingSplitFile: pendingTrackSplitFile,
    enqueueWithSplit: enqueueTrackWithSplit,
    onSplitCommit: onTrackSplitCommit,
    onSplitUploadWhole: onTrackSplitUploadWhole,
    onSplitCancel: onTrackSplitCancel,
} = useSplitBeforeUpload((file) => uploadTrackBlob(file));

const trackInput = ref(null);
const onTrackSelected = (event) => {
    const files = Array.from(event.target.files || []);
    event.target.value = '';
    uploadTrackFiles(files);
};
const uploadTrackFiles = (files) => {
    section.value = 'tracks';
    for (const file of files) enqueueTrackWithSplit(file);
};

// Multi-file recording flow: stitch the mixer's 4 GB chunks into one virtual
// timeline, then split into per-song segments before upload.
const {
    stitchedDialogVisible: trackStitchedDialogVisible,
    pendingStitchedFiles: pendingTrackStitchedFiles,
    openStitchedSplit: openTrackStitchedSplit,
    onStitchedCommit: onTrackStitchedCommit,
    onStitchedCancel: onTrackStitchedCancel,
} = useStitchedSplit((file) => uploadTrackBlob(file));

const stitchedTrackInput = ref(null);
const onStitchedTracksSelected = (event) => {
    const files = Array.from(event.target.files || []);
    event.target.value = '';
    stitchTrackFiles(files);
};
const stitchTrackFiles = (files) => {
    section.value = 'tracks';
    if (files.length < 2) {
        toast?.add({ severity: 'warn', summary: 'Pick multiple files', detail: 'Select two or more WAV files to stitch and split.', life: 4000 });
        return;
    }
    for (const f of files) {
        if (!/\.wav$/i.test(f.name)) {
            toast?.add({ severity: 'error', summary: 'Invalid file', detail: `${f.name}: only .wav files are allowed`, life: 4000 });
            return;
        }
    }
    openTrackStitchedSplit(files);
};

// "+ New" picks made on this page land in this event.
useNewActions(
    { tracks: uploadTrackFiles, stitch: stitchTrackFiles, media: uploadMediaFiles },
    { target: props.event.name },
);

// --- Phone tabs --------------------------------------------------------------
// Phones show one section at a time; wider screens show them all.
const section = ref('tracks');
const tabs = computed(() => [
    { key: 'tracks', label: 'Songs', count: tracks.value.length },
    { key: 'media', label: 'Photos', count: media.value.length },
    { key: 'collect', label: 'Collect' },
]);

// --- Photos and videos -------------------------------------------------------
const media = computed(() => props.event.media);
const PREVIEW = 6;
const showAllMedia = ref(false);
const openItem = ref(null);

const shareMedia = async (item) => {
    const res = await apiFetch(route('media.share', item.id), { method: 'POST' });
    if (!res.ok) return toast.add({ severity: 'error', summary: 'Share failed', life: 4000 });
    const url = (await res.json()).share_url;
    navigator.clipboard?.writeText(url);
    toast.add({ severity: 'success', summary: 'Link copied', detail: url, life: 3000 });
};

const confirmDeleteMedia = (item) => confirm.require({
    message: `Delete "${item.name}"? This cannot be undone.`,
    header: item.kind === 'video' ? 'Delete video' : 'Delete photo',
    icon: 'pi pi-exclamation-triangle',
    acceptClass: 'p-button-danger',
    accept: () => {
        openItem.value = null;
        router.delete(route('media.destroy', item.id), { preserveScroll: true });
    },
});

const transferMedia = (item) => {
    openItem.value = null;
    openTransfer('media', item);
};

const rotateVideo = (item, direction, turn) => {
    turn(direction === 'cw' ? 90 : -90);
    router.post(route('media.rotate', item.id), { direction }, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => toast.add({
            severity: 'info',
            summary: 'Rotating video',
            detail: 'The saved video will finish updating a moment after processing.',
            life: 4000,
        }),
    });
};

// --- Collecting uploads (anonymous contribution links) -----------------------
const showInvites = ref(false);
const copyInvite = (invite) => {
    navigator.clipboard?.writeText(invite.url);
    toast.add({ severity: 'success', summary: 'Upload link copied', detail: invite.url, life: 3000 });
};

// Printable QR poster for an upload link, to show or print at the event.
const qrInvite = ref(null);
const qrVisible = ref(false);
const openQr = (invite) => { qrInvite.value = invite; qrVisible.value = true; };
</script>

<template>
    <Head :title="event.name" />
    <Toast />
    <ConfirmDialog />
    <TransferToBandDialog v-model:target="transferTarget" />
    <AddToCollectionDialog v-model:target="collectionTarget" />
    <RenameTrackDialog v-model:target="renameTarget" @renamed="refresh" />
    <SplitBeforeUploadDialog
        v-model:visible="trackSplitDialogVisible"
        :file="pendingTrackSplitFile"
        @commit="onTrackSplitCommit"
        @upload-whole="onTrackSplitUploadWhole"
        @cancel="onTrackSplitCancel"
    />
    <StitchedSplitDialog
        v-model:visible="trackStitchedDialogVisible"
        :files="pendingTrackStitchedFiles"
        @commit="onTrackStitchedCommit"
        @cancel="onTrackStitchedCancel"
    />
    <QrPosterDialog v-model:visible="qrVisible" :url="qrInvite?.url" :event-name="event.name" :label="qrInvite?.label" />
    <Menu ref="shareMenu" :model="shareMenuItems" :popup="true" />
    <Menu ref="moreMenu" :model="moreMenuItems" :popup="true" />
    <Menu ref="addMenu" :model="addMenuItems" :popup="true" />
    <Menu ref="songMenu" :model="songMenuItems" :popup="true" />

    <MediaLightbox v-model:item="openItem" :items="media">
        <template #actions="{ item, rotate }">
            <button type="button" class="action" @click="shareMedia(item)"><i class="pi pi-share-alt" aria-hidden="true" />Share</button>
            <button type="button" class="action" @click="collectionTarget = { type: 'media', ids: [item.id], name: item.name }"><i class="pi pi-folder-plus" aria-hidden="true" />Collect</button>
            <template v-if="item.kind === 'video'">
                <button type="button" class="action" aria-label="Rotate left" @click="rotateVideo(item, 'ccw', rotate)"><i class="pi pi-replay" aria-hidden="true" /></button>
                <button type="button" class="action" aria-label="Rotate right" @click="rotateVideo(item, 'cw', rotate)"><i class="pi pi-refresh" aria-hidden="true" /></button>
            </template>
            <button v-if="canTransfer" type="button" class="action" @click="transferMedia(item)"><i class="pi pi-arrow-right-arrow-left" aria-hidden="true" />Move</button>
            <button type="button" class="action danger" @click="confirmDeleteMedia(item)"><i class="pi pi-trash" aria-hidden="true" />Delete</button>
        </template>
    </MediaLightbox>

    <AuthenticatedLayout :breadcrumbs="breadcrumbs">
        <template #phone-actions>
            <button type="button" class="more" aria-label="More for this event" aria-haspopup="true" @click="(e) => moreMenu.toggle(e)"><i class="pi pi-ellipsis-h" aria-hidden="true" /></button>
        </template>

        <input ref="trackInput" type="file" accept=".wav,audio/wav" multiple hidden @change="onTrackSelected" />
        <input ref="stitchedTrackInput" type="file" accept=".wav,audio/wav" multiple hidden @change="onStitchedTracksSelected" />

        <header class="head">
            <div class="title">
                <Breadcrumbs :items="breadcrumbs" class="wide-only" />
                <h1>{{ event.name }}</h1>
                <p>
                    {{ meta }}
                    <span v-if="event.app_link" class="wide-only"> · <a :href="event.app_link.url" target="_blank" rel="noopener">View in {{ event.app_link.name }}</a></span>
                </p>
            </div>
            <div class="buttons">
                <button v-if="tracks.length" type="button" class="btn btn-primary" :disabled="!songs.length" @click="playAll"><PlayIcon />Play the set</button>
                <button v-if="shareUrl" type="button" class="btn btn-outline" aria-haspopup="true" @click="(e) => shareMenu.toggle(e)"><i class="pi pi-check" aria-hidden="true" />Shared</button>
                <button v-else type="button" class="btn btn-outline" @click="share"><i class="pi pi-share-alt" aria-hidden="true" />Share</button>
                <button type="button" class="btn btn-outline wide-only" aria-haspopup="true" @click="(e) => moreMenu.toggle(e)"><i class="pi pi-ellipsis-h" aria-hidden="true" />More</button>
            </div>
        </header>
        <p v-if="event.description" class="description">{{ event.description }}</p>

        <nav class="tabs" aria-label="Event sections">
            <button v-for="t in tabs" :key="t.key" type="button" :class="{ on: section === t.key }" :aria-current="section === t.key ? 'true' : undefined" @click="section = t.key">
                {{ t.label }} <template v-if="t.count != null">{{ t.count }}</template>
            </button>
        </nav>

        <div class="columns">
            <section class="card songs" :class="{ off: section !== 'tracks' }" aria-label="Songs">
                <div class="card-head">
                    <h2 class="wide-only">Set list <span>{{ setSummary(tracks) }}</span></h2>
                    <span class="phone-only summary">{{ ['In set order', formatTotal(tracks.reduce((sum, t) => sum + (t.duration_seconds ?? 0), 0))].filter(Boolean).join(', ') }}</span>
                    <div class="links">
                        <button v-if="tracks.length > 1" type="button" class="link" :aria-pressed="editingOrder" @click="editingOrder = !editingOrder">{{ editingOrder ? 'Done' : 'Edit order' }}</button>
                        <button type="button" class="link" aria-haspopup="true" @click="(e) => addMenu.toggle(e)">Add songs</button>
                    </div>
                </div>
                <div v-if="trackUploads.length" class="uploads"><UploadList :uploads="trackUploads" /></div>
                <p class="visually-hidden" aria-live="polite">{{ moveNote }}</p>
                <SetList v-if="tracks.length" :tracks="tracks" :playing-id="playingId" @tap="tap">
                    <template #actions="{ track, index }">
                        <span v-if="editingOrder" class="move" :data-move="track.id">
                            <button type="button" data-by="-1" :disabled="index === 0" :aria-label="`Move ${track.name} up`" @click="moveSong(track, index, -1)"><i class="pi pi-arrow-up" aria-hidden="true" /></button>
                            <button type="button" data-by="1" :disabled="index === tracks.length - 1" :aria-label="`Move ${track.name} down`" @click="moveSong(track, index, 1)"><i class="pi pi-arrow-down" aria-hidden="true" /></button>
                        </span>
                        <button v-else type="button" class="more" :aria-label="`More for ${track.name}`" aria-haspopup="true" @click="(e) => openSongMenu(e, track)"><i class="pi pi-ellipsis-v" aria-hidden="true" /></button>
                    </template>
                </SetList>
                <div v-else class="empty">
                    <p>No songs in this event yet. Upload the .wav files from your mixer, or split one long recording into songs.</p>
                    <button type="button" class="btn btn-primary" @click="trackInput.click()">Upload songs</button>
                </div>
            </section>

            <div class="side">
                <section class="card pad" :class="{ off: section !== 'collect' }">
                    <CollectCard :event-id="event.id" :invites="event.invites" @copy="copyInvite" @qr="openQr" @manage="showInvites = true" />
                </section>

                <section class="card pad photos" :class="{ off: section !== 'media' }" aria-label="Photos and videos">
                    <div class="photos-head">
                        <h2>Photos and videos</h2>
                        <button v-if="media.length > PREVIEW" type="button" class="link wide-only" @click="showAllMedia = !showAllMedia">{{ showAllMedia ? 'Show fewer' : `See all ${media.length}` }}</button>
                    </div>
                    <UploadList :uploads="uploads" />
                    <div v-if="media.length" class="grid" :class="{ all: showAllMedia }">
                        <MediaThumb v-for="item in media" :key="item.id" :item="item" @click="openItem = item" />
                    </div>
                    <p v-else class="none">No photos or videos yet.</p>
                    <div class="buttons">
                        <label class="btn btn-outline">Upload<input type="file" accept="image/*,video/*" multiple aria-label="Upload photos and videos" @change="onMediaPicked" /></label>
                        <a v-if="media.length" :href="event.media_download_all_url" download class="btn btn-outline">Download all</a>
                    </div>
                </section>
            </div>
        </div>

        <Dialog v-model:visible="showInvites" modal header="Upload links" :style="{ width: '38rem', maxWidth: '92vw' }">
            <InviteManager :event-id="event.id" :invites="event.invites" @copy="copyInvite" @qr="openQr" />
        </Dialog>

        <!-- Edit event -->
        <Dialog v-model:visible="showEdit" modal header="Edit event" :style="{ width: '32rem', maxWidth: '92vw' }">
            <div class="form">
                <div class="field">
                    <label for="e-name">Name</label>
                    <InputText id="e-name" v-model="editForm.name" :invalid="!!editForm.errors.name" />
                </div>
                <div class="field-row">
                    <div class="field">
                        <label for="e-type">Type</label>
                        <Select id="e-type" v-model="editForm.type" :options="options" optionLabel="label" optionValue="value" />
                    </div>
                    <div class="field">
                        <label for="e-date">Date</label>
                        <DatePicker id="e-date" v-model="editForm.event_date" dateFormat="yy-mm-dd" showIcon iconDisplay="input" />
                    </div>
                </div>
                <div class="field">
                    <label for="e-loc">Location</label>
                    <InputText id="e-loc" v-model="editForm.location" />
                </div>
                <div class="field">
                    <label for="e-desc">Notes</label>
                    <Textarea id="e-desc" v-model="editForm.description" rows="3" autoResize />
                </div>
            </div>
            <template #footer>
                <Button label="Cancel" text @click="showEdit = false" />
                <Button label="Save" icon="pi pi-check" :loading="editForm.processing" :disabled="!editForm.name.trim()" @click="submitEdit" />
            </template>
        </Dialog>

        <!-- Add tracks -->
        <Dialog v-model:visible="showAddTracks" modal header="Add songs from the library" :style="{ width: '30rem', maxWidth: '92vw' }">
            <MultiSelect v-model="selectedTrackIds" :options="assignableTracks" optionLabel="name" optionValue="id" filter display="chip" placeholder="Pick songs" class="full" />
            <template #footer>
                <Button label="Cancel" text @click="showAddTracks = false" />
                <Button label="Add" icon="pi pi-check" :disabled="!selectedTrackIds.length" @click="submitAddTracks" />
            </template>
        </Dialog>
    </AuthenticatedLayout>
</template>

<style scoped>
/* Popup menus are teleported to <body>, outside this scope. */
:global(.menu-danger .p-menu-item-label), :global(.menu-danger .p-menu-item-icon) { color: var(--p-red-600); }
.head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 16px; margin-bottom: 22px; }
.title { min-width: 0; }
h1 { margin: 4px 0 0; font-size: 36px; line-height: 1.1; letter-spacing: -0.02em; overflow-wrap: anywhere; }
.title p { margin: 6px 0 0; font-size: 15px; color: #526077; }
.buttons { display: flex; flex-wrap: wrap; gap: 10px; }
.description { margin: 0 0 22px; max-width: 46rem; white-space: pre-wrap; line-height: 1.5; }
.tabs, .phone-only { display: none; }
.columns { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 24px; }
.card { background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; }
.pad { padding: 20px; }
.songs { flex: 999 1 560px; min-width: 0; overflow: hidden; --row-height: 54px; }
.songs :deep(li) { padding: 0 8px; }
.songs :deep(li:last-child) { border-bottom: 0; }
.songs :deep(.song) { font-weight: 600; }
.side { flex: 1 1 340px; min-width: 0; display: flex; flex-direction: column; gap: 24px; }
.card-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0 8px; padding: 6px 8px 6px 20px; border-bottom: 1px solid #e2e8f0; }
h2 { margin: 0; font-family: inherit; font-size: 17px; font-weight: 600; letter-spacing: 0; }
h2 span, .summary { font-size: 14px; font-weight: 400; color: #526077; }
.links { display: flex; gap: 4px; }
.link { height: 44px; padding: 0 12px; border: 0; background: none; color: var(--p-primary-color); font: inherit; font-size: 15px; font-weight: 600; white-space: nowrap; cursor: pointer; }
.link:hover { color: var(--p-primary-hover-color); }
.uploads { padding: 14px 20px; border-bottom: 1px solid #e8edf3; }
.more, .move button { width: 44px; height: 44px; flex: none; display: grid; place-items: center; padding: 0; border: 0; border-radius: 8px; background: none; color: #526077; cursor: pointer; }
@media (hover: hover) {
    .more:hover, .move button:hover:not(:disabled) { background: #e2e8f0; }
}
.move { flex: none; display: flex; }
.move button { color: var(--p-primary-color); }
.move button:disabled { color: #cbd5e1; cursor: default; }
.empty { display: flex; flex-direction: column; align-items: center; gap: 16px; padding: 40px 24px; text-align: center; }
.empty p, .none { margin: 0; max-width: 28rem; line-height: 1.5; color: #526077; }
.photos { padding-top: 12px; display: flex; flex-direction: column; gap: 10px; }
.photos-head { display: flex; align-items: center; justify-content: space-between; min-height: 44px; }
.photos-head .link { padding: 0; }
.photos .buttons { margin-top: 4px; }
.photos .buttons .btn { flex: 1; }
.grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 6px; }
.visually-hidden { position: absolute; width: 1px; height: 1px; margin: 0; overflow: hidden; clip-path: inset(50%); }
.form { display: flex; flex-direction: column; gap: 1rem; }
.field { display: flex; flex-direction: column; gap: 0.4rem; flex: 1; min-width: 0; }
.field label { font-size: 0.875rem; font-weight: 500; }
.field :deep(.p-inputtext), .field :deep(.p-select), .field :deep(.p-datepicker) { width: 100%; }
.field-row { display: flex; gap: 1rem; }
.full { width: 100%; }

@media (min-width: 641px) {
    .grid:not(.all) > :nth-child(n + 7) { display: none; }
}
@media (max-width: 640px) {
    .wide-only { display: none !important; }
    .phone-only { display: inline; }
    .head { display: block; margin-bottom: 0; }
    h1 { font-size: 30px; margin: 0; }
    .head .buttons { margin-top: 14px; }
    .head .btn { flex: 1; }
    .description { margin: 14px 0 0; }
    .tabs { display: flex; margin: 16px -1rem 0; border-bottom: 1px solid #cbd5e1; }
    .tabs button { flex: 1; height: 46px; border: 0; background: none; color: #526077; font: inherit; font-size: 15px; font-weight: 600; cursor: pointer; }
    .tabs button.on { color: var(--p-primary-color); box-shadow: inset 0 -2px 0 var(--p-primary-color); }
    .off { display: none !important; }
    /* Full width, edge to edge. */
    .columns { display: block; margin: 0 -1rem; }
    .card { border: 0; border-radius: 0; background: none; }
    .card-head { padding: 4px 4px 4px 16px; border-bottom-color: #e8edf3; }
    .links { gap: 0; }
    .songs { overflow: visible; --row-height: 58px; }
    .songs :deep(li) { padding: 0 4px; }
    .side { display: block; }
    .pad { padding: 16px; }
    .field-row { flex-direction: column; }
}
</style>
