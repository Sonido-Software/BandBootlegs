<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import PlayIcon from '@/Components/PlayIcon.vue';
import WaveSeek from '@/Components/WaveSeek.vue';
import { setPlayer as player } from '@/lib/setPlayer';
import { formatDuration } from '@/lib/format';

// The bar for whatever set is playing. Mounted once in app.js, next to the page
// rather than inside it, so it outlives page visits.
const { state } = player;
const page = usePage();

// Signing out or changing band takes away the right to what's playing.
const who = computed(() => `${page.props.auth?.user?.id ?? ''}:${page.props.auth?.band?.id ?? ''}`);
watch(who, () => player.stop());

// Fans get the bar of the shared page; the band's own is slimmer on a phone,
// where it shares the bottom with the tab bar.
const member = computed(() => state.source?.startsWith('event-') ?? false);

// Pages leave room for the bar through --player-height.
const bar = ref(null);
const root = document.documentElement;
const setHeight = (px) => root.style.setProperty('--player-height', `${px}px`);
const observer = new ResizeObserver(([entry]) => setHeight(entry.target.offsetHeight));
watch(() => !!state.song, async (shown) => {
    observer.disconnect();
    if (!shown) return setHeight(0);
    await nextTick();
    observer.observe(bar.value);
}, { immediate: true });
onBeforeUnmount(() => { observer.disconnect(); setHeight(0); });
</script>

<template>
    <section v-if="state.song" ref="bar" class="player" :class="{ member }" aria-label="Player">
        <div class="controls">
            <button type="button" class="step" aria-label="Previous song" @click="player.previous">
                <i class="pi pi-step-backward" aria-hidden="true" />
            </button>
            <button type="button" class="play" :aria-label="state.playing ? 'Pause' : 'Play'" @click="player.toggle">
                <PlayIcon :playing="state.playing" />
            </button>
            <button type="button" class="step" aria-label="Next song" :disabled="!player.nextSong.value" @click="player.next">
                <i class="pi pi-step-forward" aria-hidden="true" />
            </button>
        </div>
        <div class="now">
            <div class="title">{{ state.song.name }}</div>
            <div v-if="state.failed" class="sub" role="alert">Couldn't play this song</div>
            <div v-else class="sub">
                <span class="place">Song {{ state.song.number }} of {{ state.song.total }}<span class="phone-only"> · {{ formatDuration(state.duration) }}</span></span>
                <span class="clock">{{ formatDuration(state.time) }} of {{ formatDuration(state.duration) }}</span>
            </div>
        </div>
        <WaveSeek class="seek" :peaks="state.song.peaks" :time="state.time" :duration="state.duration" :label="`Seek in ${state.song.name}`" @seek="player.seek" />
        <span class="length">{{ formatDuration(state.time) }} / {{ formatDuration(state.duration) }}</span>
        <Link :href="state.song.mixerUrl" class="mixer">Open mixer</Link>
    </section>
</template>

<style scoped>
.player {
    position: fixed; left: 0; right: 0; bottom: 0; z-index: 890;
    display: flex; align-items: center; gap: 20px; box-sizing: border-box;
    padding: 12px 32px calc(12px + env(safe-area-inset-bottom, 0px));
    background: var(--night); border-top: 1px solid #26342f; color: #fff;
}
.controls { display: flex; align-items: center; }
.controls button { display: grid; place-items: center; border: 0; padding: 0; cursor: pointer; }
.step { width: 44px; height: 44px; background: none; color: #fff; }
.step:disabled { opacity: 0.35; cursor: default; }
.play { width: 48px; height: 48px; border-radius: 50%; background: var(--bright); color: var(--on-bright); font-size: 18px; }
.now { width: 170px; flex: none; min-width: 0; }
.title { font-size: 15px; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.sub { font-size: 13px; color: #a9bab4; font-variant-numeric: tabular-nums; }
.clock, .phone-only { display: none; }
.seek { flex: 1; height: 40px; }
.length { font-size: 14px; color: #c4d2cd; font-variant-numeric: tabular-nums; }
.mixer { flex: none; display: inline-flex; align-items: center; height: 44px; padding: 0 16px; border: 1px solid #3b4a46; border-radius: 8px; color: #fff; font-size: 15px; font-weight: 600; }
.mixer:hover { background: #1b2824; }

@media (max-width: 640px) {
    .player {
        bottom: var(--tabbar-height, 0px);
        display: grid; grid-template: 'seek seek' 28px 'now controls' auto / minmax(0, 1fr) auto; gap: 6px 4px;
        padding: 10px 16px calc(14px + env(safe-area-inset-bottom, 0px));
    }
    .seek { grid-area: seek; height: 28px; }
    .now { grid-area: now; width: auto; }
    .controls { grid-area: controls; }
    .phone-only { display: inline; }
    .length, .mixer { display: none; }

    .member { grid-template: 'controls now mixer' auto / auto minmax(0, 1fr) auto; gap: 12px; padding: 8px 16px; }
    .member .seek, .member .step, .member .place { display: none; }
    .member .play { width: 44px; height: 44px; }
    .member .clock { display: inline; }
    .member .mixer { display: inline-flex; grid-area: mixer; border: 0; padding: 0; color: #6ee7b7; }
}
</style>
