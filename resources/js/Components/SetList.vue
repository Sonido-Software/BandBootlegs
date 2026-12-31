<script setup>
import PlayIcon from '@/Components/PlayIcon.vue';
import { setPlayer } from '@/lib/setPlayer';
import { formatDuration } from '@/lib/format';

// The numbered songs of a show. The `actions` slot adds the band's own buttons
// to each row; without it a row is one big play button.
defineProps({
    tracks: { type: Array, required: true },
    playingId: { type: Number, default: null },
});
const emit = defineEmits(['tap']);
const { state } = setPlayer;
</script>

<template>
    <ol class="set">
        <li v-for="(track, i) in tracks" :key="track.id" :class="{ on: track.id === playingId }">
            <button
                type="button"
                class="song"
                :aria-current="track.id === playingId ? 'true' : undefined"
                :aria-label="`${track.mix ? (track.id === playingId && state.playing ? 'Pause' : 'Play') : 'Open'} ${track.name}`"
                @click="emit('tap', track)"
            >
                <span class="num">
                    <PlayIcon v-if="track.id === playingId" :playing="state.playing" />
                    <template v-else>{{ i + 1 }}</template>
                </span>
                <span class="name">
                    <span class="title">{{ track.name }}</span>
                    <span v-if="!track.ready" class="state">Still processing</span>
                </span>
                <span class="dur">{{ formatDuration(track.duration_seconds) }}</span>
            </button>
            <slot name="actions" :track="track" :index="i" />
        </li>
    </ol>
</template>

<style scoped>
.set { list-style: none; margin: 0; padding: 0; }
li { display: flex; align-items: center; border-bottom: 1px solid #e8edf3; }
li.on { background: #e8f7f1; }
.song {
    flex: 1; min-width: 0; min-height: var(--row-height, 46px); box-sizing: border-box;
    display: grid; grid-template-columns: 26px minmax(0, 1fr) auto; align-items: center; gap: 12px;
    padding: 6px var(--row-padding, 12px); border: 0; background: none; color: inherit;
    font: inherit; font-size: 16px; font-weight: 500; text-align: left; cursor: pointer;
}
.on .song { color: #065f46; font-weight: 600; background: none; }
.num { display: grid; place-items: center; font-size: 14px; font-weight: 500; color: #526077; font-variant-numeric: tabular-nums; }
.on .num { color: #047857; }
.name { display: flex; flex-direction: column; min-width: 0; }
.title { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.state { font-size: 13px; font-weight: 400; color: #9a3412; }
.dur { font-size: 14px; font-weight: 400; color: #526077; font-variant-numeric: tabular-nums; }
@media (hover: hover) {
    li:not(.on) .song:hover { background: #f1f5f9; }
}
@media (max-width: 640px) {
    /* Full titles matter more than even rows on a phone. */
    .title { white-space: normal; overflow-wrap: anywhere; }
}
</style>
