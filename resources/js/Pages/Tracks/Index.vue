<script setup>
import { computed, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Menu from 'primevue/menu';
import { useToast } from 'primevue/usetoast';
import Toast from 'primevue/toast';
import ConfirmDialog from 'primevue/confirmdialog';
import { useConfirm } from 'primevue/useconfirm';
import AddToCollectionDialog from '@/Components/AddToCollectionDialog.vue';
import LibraryTabs from '@/Components/LibraryTabs.vue';
import PutInEventDialog from '@/Components/PutInEventDialog.vue';
import RenameTrackDialog from '@/Components/RenameTrackDialog.vue';
import SplitBeforeUploadDialog from '@/Components/SplitBeforeUploadDialog.vue';
import StitchedSplitDialog from '@/Components/StitchedSplitDialog.vue';
import TransferToBandDialog from '@/Components/TransferToBandDialog.vue';
import UploadList from '@/Components/UploadList.vue';
import { useBandTransfer } from '@/composables/useBandTransfer';
import { useNewActions } from '@/lib/newActions';
import { useSplitBeforeUpload } from '@/composables/useSplitBeforeUpload.js';
import { useStitchedSplit } from '@/composables/useStitchedSplit.js';
import { useChannelUpload } from '@/composables/useChannelUpload.js';
import { formatDuration, plural } from '@/lib/format';
import { findSongs } from '@/lib/library';
import { isOpusEncodeSupported } from '@/lib/opusEncode.js';

const props = defineProps({
    tracks: { type: Array, required: true },
    events: { type: Array, default: () => [] },
    unfiled: { type: Boolean, default: false },
    unfiledCount: { type: Number, default: 0 },
});

const toast = useToast();
const confirm = useConfirm();
const { canTransfer, transferTarget, openTransfer } = useBandTransfer();
const refresh = () => router.reload({ only: ['tracks', 'unfiledCount'], preserveScroll: true });

// --- Finding songs -----------------------------------------------------------
const search = ref('');
const sort = ref({ by: null, up: true }); // newest first until a column is picked
const columns = [
    { key: 'name', label: 'Song' },
    { key: 'event', label: 'Event' },
    { key: 'length', label: 'Length' },
];
const sortBy = (key) => {
    const { by, up } = sort.value;
    // A third click goes back to newest first.
    sort.value = by !== key ? { by: key, up: true } : up ? { by, up: false } : { by: null, up: true };
};
const rows = computed(() => findSongs(props.tracks, search.value, sort.value));

// --- Ticked songs ------------------------------------------------------------
const picked = ref(new Set());
const pickedRows = computed(() => props.tracks.filter((t) => picked.value.has(t.id)));
const pickedIds = computed(() => pickedRows.value.map((t) => t.id));
const hiddenCount = computed(() => pickedRows.value.length - rows.value.filter((t) => picked.value.has(t.id)).length);
const pick = (id) => {
    const next = new Set(picked.value);
    if (!next.delete(id)) next.add(id);
    picked.value = next;
};
const clearPicked = () => { picked.value = new Set(); };
// Songs that left the list (deleted, moved, filtered out) aren't ticked anymore.
watch(() => props.tracks, (tracks) => { picked.value = new Set(tracks.map((t) => t.id).filter((id) => picked.value.has(id))); });

const allPicked = computed(() => rows.value.length > 0 && rows.value.every((t) => picked.value.has(t.id)));
const pickAll = () => { picked.value = allPicked.value ? new Set() : new Set(rows.value.map((t) => t.id)); };

// --- Actions, on one song or the ticked ones ---------------------------------
const eventTarget = ref(null);
const collectionTarget = ref(null);
const renameTarget = ref(null);

const target = (songs) => ({ ids: songs.map((t) => t.id), name: songs.length === 1 ? songs[0].name : undefined });

const confirmDelete = (songs) => {
    const named = songs.slice(0, 3).map((t) => `"${t.name}"`).join(', ');
    const rest = songs.length > 3 ? ` and ${songs.length - 3} more` : '';
    confirm.require({
        message: `Delete ${songs.length === 1 ? named : `${plural(songs.length, 'song')} (${named}${rest})`}? This cannot be undone.`,
        header: songs.length === 1 ? 'Delete song' : `Delete ${plural(songs.length, 'song')}`,
        icon: 'pi pi-exclamation-triangle',
        acceptLabel: 'Delete',
        rejectLabel: 'Cancel',
        rejectClass: 'p-button-text',
        acceptClass: 'p-button-danger',
        accept: () => router.delete(route('tracks.destroy-many'), {
            data: { track_ids: songs.map((t) => t.id) },
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => toast.add({ severity: 'success', summary: `${plural(songs.length, 'song')} deleted`, life: 3000 }),
            onError: (errors) => toast.add({ severity: 'error', summary: 'Nothing was deleted', detail: Object.values(errors)[0], life: 6000 }),
        }),
    });
};
const transferPicked = () => { transferTarget.value = { type: 'tracks', ids: pickedIds.value, name: plural(pickedIds.value.length, 'song') }; };

const songMenu = ref(null);
const menuSong = ref(null);
const songMenuItems = computed(() => {
    const song = menuSong.value;
    if (!song) return [];
    return [
        { label: 'Open mixer', icon: 'pi pi-sliders-h', command: () => router.visit(route('tracks.show', song.id)) },
        { label: 'Rename', icon: 'pi pi-pencil', command: () => { renameTarget.value = song; } },
        { label: song.event ? 'Put in another event' : 'Put in event', icon: 'pi pi-calendar', command: () => { eventTarget.value = target([song]); } },
        ...(song.event
            ? [{ label: 'Take out of event', icon: 'pi pi-times', command: () => router.delete(route('events.tracks.detach', [song.event.id, song.id]), { preserveScroll: true, preserveState: true }) }]
            : []),
        { label: 'Add to collection', icon: 'pi pi-folder-plus', command: () => { collectionTarget.value = { type: 'track', ...target([song]) }; } },
        ...(canTransfer.value
            ? [{ label: 'Move to another band', icon: 'pi pi-arrow-right-arrow-left', command: () => openTransfer('track', song) }]
            : []),
        { label: 'Delete', icon: 'pi pi-trash', class: 'menu-danger', command: () => confirmDelete([song]) },
    ];
});
const openSongMenu = (e, song) => {
    menuSong.value = song;
    songMenu.value.toggle(e);
};

// The two that don't fit a phone's selection bar.
const pickedMenu = ref(null);
const pickedMenuItems = computed(() => [
    ...(canTransfer.value ? [{ label: 'Move to another band', icon: 'pi pi-arrow-right-arrow-left', command: transferPicked }] : []),
    { label: 'Delete', icon: 'pi pi-trash', class: 'menu-danger', command: () => confirmDelete(pickedRows.value) },
]);

// --- Uploads -----------------------------------------------------------------
const uploads = ref([]);
const formatGb = (n) => `${(n / 1024 ** 3).toFixed(1)} GB`;

// Hard ceiling on the source WAV we'll read in the browser. 50 GB.
const MAX_UPLOAD_BYTES = 50 * 1024 * 1024 * 1024;

const { uploadWavFile } = useChannelUpload();

const onFileSelected = (event) => {
    const files = Array.from(event.target.files || []);
    event.target.value = '';
    for (const file of files) addUpload(file);
};

const addUpload = (file) => {
    if (!/\.wav$/i.test(file.name)) {
        toast.add({ severity: 'error', summary: 'Invalid file', detail: `${file.name}: only .wav files are allowed`, life: 4000 });
        return;
    }
    if (file.size > MAX_UPLOAD_BYTES) {
        toast.add({ severity: 'error', summary: 'File too large', detail: `${file.name}: ${formatGb(file.size)} exceeds the ${formatGb(MAX_UPLOAD_BYTES)} limit`, life: 5000 });
        return;
    }
    if (!isOpusEncodeSupported()) {
        toast.add({ severity: 'error', summary: 'Unsupported browser', detail: 'Audio upload needs a desktop browser with WebCodecs (recent Chrome, Edge, Firefox, or Safari).', life: 6000 });
        return;
    }

    // Long-WAV interception lives in the composable: it reads the header and
    // either opens the split dialog or falls through to `queueForUpload`.
    enqueueWithSplit(file);
};

// Encode a (multi-channel) WAV blob's channels to Opus in the browser, then
// upload them as one track. Both the direct picker and the split/stitch dialog
// outputs funnel through here — the dialog blobs are zero-copy in-browser WAVs
// that get encoded, never uploaded as WAV.
const queueForUpload = async (file) => {
    // Starts 'queued'; the first encode progress event flips it to 'encoding'
    // (uploads are serialised, so a batch waits its turn here).
    const entry = ref({ name: file.name.replace(/\.[^.]+$/, ''), progress: 0, status: 'queued' });
    uploads.value.push(entry.value);

    try {
        await uploadWavFile(file, {
            name: file.name,
            eventId: null,
            onProgress: (p) => {
                entry.value.progress = Math.round(p * 100);
                entry.value.status = p < 0.7 ? 'encoding' : 'uploading';
            },
        });
        entry.value.status = 'done';
        uploads.value = uploads.value.filter((u) => u !== entry.value);
        toast.add({ severity: 'success', summary: 'Uploaded', detail: entry.value.name, life: 3000 });
        refresh();
    } catch (err) {
        entry.value.status = 'error';
        toast.add({ severity: 'error', summary: 'Upload failed', detail: `${entry.value.name}: ${err?.message || 'error'}`, life: 5000 });
    }
};

const {
    splitDialogVisible,
    pendingSplitFile,
    enqueueWithSplit,
    onSplitCommit,
    onSplitUploadWhole,
    onSplitCancel,
} = useSplitBeforeUpload(queueForUpload);

const {
    stitchedDialogVisible,
    pendingStitchedFiles,
    openStitchedSplit,
    onStitchedCommit,
    onStitchedCancel,
} = useStitchedSplit(queueForUpload);

// Separate picker for multi-file recordings (mixer chunks that should be
// stitched and re-split). Validates WAV extension and size before opening the
// dialog so a stray pick fails fast.
const stitchedInput = ref(null);
const onStitchedSelected = (event) => {
    const files = Array.from(event.target.files || []);
    event.target.value = '';
    stitchFiles(files);
};
const stitchFiles = (files) => {
    if (files.length < 2) {
        toast.add({ severity: 'warn', summary: 'Pick multiple files', detail: 'Select two or more WAV files to stitch and split.', life: 4000 });
        return;
    }
    for (const f of files) {
        if (!/\.wav$/i.test(f.name)) {
            toast.add({ severity: 'error', summary: 'Invalid file', detail: `${f.name}: only .wav files are allowed`, life: 4000 });
            return;
        }
        if (f.size > MAX_UPLOAD_BYTES) {
            toast.add({ severity: 'error', summary: 'File too large', detail: `${f.name}: ${formatGb(f.size)} exceeds the ${formatGb(MAX_UPLOAD_BYTES)} limit`, life: 5000 });
            return;
        }
    }
    openStitchedSplit(files);
};

// "+ New" song picks made here (or stashed on the way here) land unfiled.
useNewActions({
    tracks: (files) => files.forEach(addUpload),
    stitch: stitchFiles,
});
</script>

<template>
    <Head title="Library · Songs" />
    <Toast />
    <ConfirmDialog />
    <TransferToBandDialog v-model:target="transferTarget" @moved="clearPicked" />
    <PutInEventDialog v-model:target="eventTarget" :events="events" @done="clearPicked" />
    <AddToCollectionDialog v-model:target="collectionTarget" @added="clearPicked" />
    <RenameTrackDialog v-model:target="renameTarget" @renamed="refresh" />
    <SplitBeforeUploadDialog
        v-model:visible="splitDialogVisible"
        :file="pendingSplitFile"
        @commit="onSplitCommit"
        @upload-whole="onSplitUploadWhole"
        @cancel="onSplitCancel"
    />
    <StitchedSplitDialog
        v-model:visible="stitchedDialogVisible"
        :files="pendingStitchedFiles"
        @commit="onStitchedCommit"
        @cancel="onStitchedCancel"
    />
    <Menu ref="songMenu" :model="songMenuItems" popup />
    <Menu ref="pickedMenu" :model="pickedMenuItems" popup />

    <AuthenticatedLayout>
        <LibraryTabs current="tracks" :unfiled="unfiled" :unfiled-count="unfiledCount">
            <template #actions>
                <button type="button" class="btn btn-outline" @click="stitchedInput.click()">Split a long recording</button>
                <label class="btn btn-primary"><i class="pi pi-upload" aria-hidden="true" />Upload songs<input type="file" accept=".wav,audio/wav" multiple aria-label="Upload songs" @change="onFileSelected" /></label>
            </template>
            <template #search>
                <div class="search">
                    <i class="pi pi-search" aria-hidden="true" />
                    <input v-model="search" type="search" placeholder="Search songs and events" aria-label="Search songs and events" />
                </div>
            </template>
        </LibraryTabs>
        <input ref="stitchedInput" type="file" accept=".wav,audio/wav" multiple hidden @change="onStitchedSelected" />

        <div v-if="uploads.length" class="uploads"><UploadList :uploads="uploads" /></div>

        <div v-if="tracks.length" class="selection" :class="{ idle: !pickedIds.length }">
            <section v-if="pickedIds.length" class="picked" aria-label="Selected songs">
                <span class="count" role="status">{{ pickedIds.length }} selected<template v-if="hiddenCount">, {{ hiddenCount }} not in this search</template></span>
                <button type="button" class="btn btn-bright" @click="eventTarget = target(pickedRows)">Put in event</button>
                <button type="button" class="btn btn-night" @click="collectionTarget = { type: 'track', ...target(pickedRows) }"><span class="wide-only">Add to collection</span><span class="phone-only">Collect</span></button>
                <button v-if="canTransfer" type="button" class="btn btn-night wide-only" @click="transferPicked">Move to another band</button>
                <button type="button" class="btn btn-night delete wide-only" @click="confirmDelete(pickedRows)">Delete</button>
                <button type="button" class="btn btn-night phone-only square" aria-label="More for the selected songs" aria-haspopup="true" @click="pickedMenu.toggle($event)"><i class="pi pi-ellipsis-h" aria-hidden="true" /></button>
                <button type="button" class="clear" aria-label="Clear selection" @click="clearPicked"><i class="pi pi-times" aria-hidden="true" /></button>
            </section>
            <p v-else>Tick songs to file, collect or delete several at once.</p>
        </div>

        <section class="songs" aria-label="Songs">
            <div v-if="rows.length" class="row head">
                <label class="tick"><input type="checkbox" :checked="allPicked" :indeterminate="!allPicked && pickedIds.length > 0" aria-label="Select every song shown" @change="pickAll" /></label>
                <button v-for="c in columns" :key="c.key" type="button" :class="c.key" :aria-label="`Sort by ${c.label.toLowerCase()}`" :aria-pressed="sort.by === c.key" @click="sortBy(c.key)">
                    {{ c.label }}<i v-if="sort.by === c.key" :class="sort.up ? 'pi pi-arrow-up' : 'pi pi-arrow-down'" aria-hidden="true" />
                </button>
            </div>
            <ul v-if="rows.length">
                <li v-for="song in rows" :key="song.id" class="row" :class="{ on: picked.has(song.id) }">
                    <label class="tick"><input type="checkbox" :checked="picked.has(song.id)" :aria-label="`Select ${song.name}`" @change="pick(song.id)" /></label>
                    <Link :href="route('tracks.show', song.id)" class="name">
                        <span>{{ song.name }}</span>
                        <span v-if="!song.ready" class="busy">Still processing</span>
                    </Link>
                    <Link v-if="song.event" :href="route('events.show', song.event.id)" class="event">{{ song.event.name }}</Link>
                    <span v-else class="event loose">Not in an event</span>
                    <span class="length">{{ formatDuration(song.duration_seconds) }}</span>
                    <button type="button" class="more" :aria-label="`More for ${song.name}`" aria-haspopup="true" @click="openSongMenu($event, song)"><i class="pi pi-ellipsis-v" aria-hidden="true" /></button>
                </li>
            </ul>
            <p v-else class="none">
                <template v-if="search.trim()">No songs match. Try part of a song or event name.</template>
                <template v-else-if="unfiled">Every song is in an event.</template>
                <template v-else>No songs yet. Upload the .wav files from your mixer to add one.</template>
            </p>
        </section>
    </AuthenticatedLayout>
</template>

<style scoped>
/* Popup menus are teleported to <body>, outside this scope. */
:global(.menu-danger .p-menu-item-label), :global(.menu-danger .p-menu-item-icon) { color: var(--p-red-600); }
.phone-only { display: none; }
.search { position: relative; }
.search i { position: absolute; left: 13px; top: 14px; color: #526077; }
.search input { box-sizing: border-box; width: 100%; height: 44px; padding: 0 12px 0 40px; border: 1px solid #94a3b8; border-radius: 8px; background: #fff; color: inherit; font: inherit; }
.uploads { margin-bottom: 14px; padding: 16px 20px; background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; }

/* Same height with and without a selection, so the list doesn't jump. Stays in
   view down a long list. */
.selection { position: sticky; top: 0; z-index: 5; margin-bottom: 14px; }
.selection.idle { position: static; }
.selection p { box-sizing: border-box; min-height: 60px; margin: 0; padding: 20px; font-size: 15px; line-height: 20px; color: #526077; }
.picked { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; padding: 8px 8px 8px 20px; border-radius: 10px; background: var(--night); color: #fff; }
.count { flex: 1; font-size: 15px; font-weight: 600; }
.delete { color: #fca5a5; }
.clear, .more { flex: none; width: 44px; height: 44px; display: grid; place-items: center; padding: 0; border: 0; border-radius: 8px; background: none; color: inherit; cursor: pointer; }
.more { color: #526077; }

.songs { background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; }
ul { list-style: none; margin: 0; padding: 0; }
.row { display: grid; grid-template-columns: 56px minmax(0, 42fr) minmax(0, 30fr) 100px 60px; align-items: center; min-height: 52px; border-bottom: 1px solid #e8edf3; font-size: 15px; }
.row:last-child { border-bottom: 0; }
.row.on { background: #e8f7f1; }
.head { min-height: 44px; border-bottom: 1px solid #cbd5e1 !important; }
.head button { display: flex; align-items: center; gap: 6px; height: 44px; padding: 0; border: 0; background: none; color: #526077; font: inherit; font-size: 13px; font-weight: 600; cursor: pointer; }
.head button:hover { color: #1e293b; }
.head i { font-size: 11px; }
.tick { align-self: stretch; min-height: 44px; display: grid; place-items: center; cursor: pointer; }
.tick input { width: 18px; height: 18px; margin: 0; accent-color: var(--p-primary-color); cursor: pointer; }
.name { min-width: 0; padding: 12px 16px 12px 0; font-weight: 600; color: #1e293b; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.busy { margin-left: 10px; font-size: 13px; font-weight: 500; color: #9a3412; }
.event { min-width: 0; padding-right: 16px; color: #1e293b; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.loose { color: #9a3412; }
.length { justify-self: end; color: #526077; font-variant-numeric: tabular-nums; }
.more { justify-self: center; }
.none { margin: 0; padding: 32px 16px; text-align: center; color: #526077; }
@media (hover: hover) {
    a.name:hover, a.event:hover { color: var(--p-primary-color); }
    .more:hover { background: #e2e8f0; }
}

@media (max-width: 640px) {
    .wide-only { display: none; }
    .phone-only { display: inline-flex; }
    .songs { margin: 0 -1rem; border: 0; border-radius: 0; }
    .head { display: none; }
    .row { grid-template: 'tick name length more' auto 'tick event length more' auto / 52px minmax(0, 1fr) auto 44px; align-content: center; min-height: 60px; }
    .tick { grid-area: tick; }
    .tick input { width: 20px; height: 20px; }
    .name { grid-area: name; padding: 8px 12px 0 0; font-size: 16px; }
    .event { grid-area: event; padding: 0 12px 8px 0; font-size: 13px; color: #526077; }
    .event.loose { color: #9a3412; }
    .length { grid-area: length; font-size: 14px; }
    .more { grid-area: more; }
    /* The bar sits at the thumb, above the player and the tab bar. */
    .selection { position: fixed; left: 0; right: 0; top: auto; bottom: calc(var(--tabbar-height, 0px) + var(--player-height, 0px)); margin: 0; }
    .selection.idle { display: none; }
    .picked { padding: 6px 8px 12px 16px; border-radius: 0; gap: 4px 8px; }
    .picked .count { order: -2; flex: 1 0 60%; }
    .picked .clear { order: -1; }
    .picked .btn { flex: 1; }
    .picked .square { flex: 0 0 52px; padding: 0; }
    .songs:has(li.on) { padding-bottom: 116px; }
}
</style>
