<script setup>
import { computed, ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import Toast from 'primevue/toast';
import { useToast } from 'primevue/usetoast';
import PublicLayout from '@/Layouts/PublicLayout.vue';
import MediaLightbox from '@/Components/MediaLightbox.vue';
import MediaThumb from '@/Components/MediaThumb.vue';
import PlayIcon from '@/Components/PlayIcon.vue';
import SetList from '@/Components/SetList.vue';
import UploadList from '@/Components/UploadList.vue';
import { useEventMediaUpload } from '@/composables/useEventMediaUpload';
import { useSetPlayback } from '@/composables/useSetPlayback';
import { formatDay, setSummary } from '@/lib/format';

// What fans see: an event's own share link, and an event opened from the band's
// public page. The band's page for the same event is Events/Show.
const props = defineProps({
    event: { type: Object, required: true },
    breadcrumbs: { type: Array, default: () => [] },
});

const toast = useToast();
const tracks = computed(() => props.event.tracks);
const media = computed(() => props.event.media);
const canUpload = computed(() => !!props.event.media_upload_routes);

const { songs, playingId, playAll, tap } = useSetPlayback(
    `shared-${props.event.id}`,
    () => ({ event: props.event.id, artist: props.event.band, tracks: props.event.tracks }),
);

const { uploads, onPicked } = useEventMediaUpload(props.event.media_upload_routes);

const where = computed(() => [formatDay(props.event.event_date, { month: 'long' }), props.event.location].filter(Boolean).join(' · '));

// Eight photos and a "See all" tile fill the grid; the phone's strip scrolls.
const PREVIEW = 8;
const showAll = ref(false);
const shownMedia = computed(() => (showAll.value || media.value.length <= PREVIEW + 1 ? media.value : media.value.slice(0, PREVIEW)));
const open = ref(null);

const share = async () => {
    const url = window.location.href;
    if (navigator.share) {
        // Rejects when the visitor closes the sheet: nothing to do then.
        await navigator.share({ title: `${props.event.band}: ${props.event.name}`, url }).catch(() => {});
        return;
    }
    try {
        await navigator.clipboard.writeText(url);
        toast.add({ severity: 'success', summary: 'Link copied', life: 2500 });
    } catch {
        toast.add({ severity: 'info', summary: 'Copy this link', detail: url, life: 8000 });
    }
};
</script>

<template>
    <Head :title="event.name" />
    <Toast />
    <MediaLightbox v-model:item="open" :items="media" />

    <PublicLayout bare>
        <template #actions>
            <button type="button" class="btn btn-outline share" aria-label="Share this show" @click="share">
                <i class="pi pi-upload" aria-hidden="true" /><span>Share this show</span>
            </button>
        </template>

        <main class="show" :class="{ songless: !tracks.length }">
            <section class="lead">
                <Link v-for="crumb in breadcrumbs" :key="crumb.href" :href="crumb.href" class="up">
                    <i class="pi pi-arrow-left" aria-hidden="true" /> {{ crumb.label }}
                </Link>
                <div class="heading">
                    <p class="band">{{ event.band }}</p>
                    <h1>{{ event.name }}</h1>
                    <p v-if="where" class="where">{{ where }}</p>
                    <p v-if="event.description" class="notes">{{ event.description }}</p>
                </div>
                <div v-if="tracks.length || canUpload" class="buttons">
                    <button v-if="tracks.length" type="button" class="btn btn-bright" :disabled="!songs.length" @click="playAll">
                        <PlayIcon />Play the set
                    </button>
                    <label v-if="canUpload" class="btn btn-night">
                        <i class="pi pi-camera" aria-hidden="true" />Add photos
                        <input type="file" accept="image/*,video/*" multiple aria-label="Add photos and videos" @change="onPicked" />
                    </label>
                </div>
                <p v-if="tracks.length && !songs.length" class="notes">The songs are still being prepared. Tap one to open it in the mixer.</p>
                <UploadList :uploads="uploads" />
            </section>

            <section v-if="media.length" class="photos" aria-label="Photos and videos">
                <div class="photos-head">
                    <h2>Photos and videos</h2>
                    <span class="photos-links">
                        <a :href="event.media_download_all_url" download>Download all</a>
                        <button v-if="media.length > shownMedia.length || showAll" type="button" class="see" :class="{ 'narrow-only': !showAll }" @click="showAll = !showAll">
                            {{ showAll ? 'Show fewer' : `See all ${media.length}` }}
                        </button>
                    </span>
                </div>
                <div class="grid" :class="{ all: showAll }">
                    <MediaThumb v-for="item in shownMedia" :key="item.id" :item="item" @click="open = item" />
                    <button v-if="media.length > shownMedia.length" type="button" class="more" @click="showAll = true">See all {{ media.length }}</button>
                </div>
            </section>

            <section v-if="tracks.length" class="songs" aria-label="Set list">
                <div class="songs-head">
                    <h2>Set list</h2>
                    <span>{{ setSummary(tracks) }}</span>
                </div>
                <SetList :tracks="tracks" :playing-id="playingId" @tap="tap" />
            </section>
        </main>
    </PublicLayout>
</template>

<style scoped>
/* The dark column holds the heading and the photos; the set list runs beside both. */
.show { flex: 1; display: grid; grid-template: 'lead songs' auto 'photos songs' 1fr / minmax(400px, 2fr) minmax(0, 3fr); background: #fff; }
.show.songless { grid-template: 'lead' auto 'photos' 1fr / minmax(0, 1fr); }
.lead, .photos { background: var(--night); color: #fff; padding: 36px 32px 26px; }
.lead { grid-area: lead; display: flex; flex-direction: column; gap: 26px; }
.photos { grid-area: photos; padding-top: 0; }
.show:not(:has(.photos)) .lead { grid-row: 1 / -1; }
.up { display: inline-flex; align-items: center; gap: 8px; min-height: 44px; margin: -12px 0; color: #c4d2cd; font-size: 15px; }
.up:hover { color: #fff; }
.heading { display: flex; flex-direction: column; gap: 8px; }
.heading p { margin: 0; }
.band { font-size: 17px; font-weight: 600; color: #34d399; }
h1 { margin: 0; font-size: 60px; line-height: 1; letter-spacing: -0.03em; overflow-wrap: anywhere; }
.where { font-size: 16px; color: #c4d2cd; }
.notes { margin: 0; font-size: 15px; line-height: 1.5; color: #c4d2cd; white-space: pre-wrap; }
.buttons { display: flex; flex-wrap: wrap; gap: 10px; }
h2 { margin: 0; font-family: inherit; font-size: 18px; font-weight: 600; letter-spacing: 0; }
.photos-head { display: flex; justify-content: space-between; align-items: center; gap: 12px; margin-bottom: 10px; }
.photos-head h2 { font-size: 16px; }
.photos-links { display: flex; gap: 16px; }
.photos-links a, .see { padding: 6px 0; border: 0; background: none; font: inherit; font-size: 15px; font-weight: 600; color: #6ee7b7; cursor: pointer; white-space: nowrap; }
.photos-links a:hover, .see:hover { color: #fff; }
/* Wide screens have the tile at the end of the grid. */
.narrow-only { display: none; }
.grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 6px; }
.songless .grid { grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); }
.more { aspect-ratio: 1; border: 0; border-radius: 4px; background: #1b2824; color: #fff; font: inherit; font-size: 15px; font-weight: 600; cursor: pointer; }
.songs { grid-area: songs; min-width: 0; padding: 24px 32px; }
.songs-head { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; padding: 0 12px 10px; border-bottom: 1px solid #cbd5e1; }
.songs-head span { font-size: 14px; color: #526077; }

@media (max-width: 900px) {
    .show, .show.songless { display: block; }
    .lead { padding: 22px 16px 20px; gap: 18px; }
    .heading { gap: 6px; }
    .band, .where { font-size: 15px; }
    h1 { font-size: 40px; line-height: 1.05; letter-spacing: -0.02em; }
    .buttons .btn { flex: 1; }
    .photos { background: none; color: inherit; padding: 14px 0 14px 16px; }
    .photos-head { padding-right: 16px; }
    .narrow-only { display: inline; }
    .photos-links a, .see { color: #047857; }
    .photos-links a:hover, .see:hover { color: #065f46; }
    .grid:not(.all) { display: flex; overflow-x: auto; scrollbar-width: none; }
    .grid:not(.all) > * { flex: none; width: 112px; height: 112px; }
    .grid.all { padding-right: 16px; }
    .songs { padding: 0; --row-height: 48px; --row-padding: 16px; }
    .songs h2 { font-size: 16px; }
    .songs-head { padding: 8px 16px 10px; }
}
@media (max-width: 640px) {
    .share { width: 44px; padding: 0; border: 0; }
    .share span { display: none; }
}
</style>
