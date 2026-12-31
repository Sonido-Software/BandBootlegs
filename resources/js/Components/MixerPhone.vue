<script setup>
import { computed, ref } from 'vue';
import PlayIcon from '@/Components/PlayIcon.vue';
import WaveSeek from '@/Components/WaveSeek.vue';
import { BOOST_MAX, channelLabel } from '@/composables/useMixer';
import { formatDuration } from '@/lib/format';
import { songBars } from '@/lib/waveform';

// The mixer on a phone: every channel is a tile on one screen, and the one you
// tap gets its controls at the bottom, where a thumb reaches.
const props = defineProps({
    mixer: { type: Object, required: true }, // from useMixer
    set: { type: Object, default: null },
    ready: { type: Boolean, required: true },
    canEdit: { type: Boolean, default: false },
});
defineEmits(['previous', 'next', 'save-labels']);

const {
    levels, pans, muted, soloed, boosts, labels, peaksChannels, channelAudible,
    applyGain, applyPan, resetPan, adjustBoost, toggleMute, toggleSolo, mixerUnavailable,
    audioReady, loadError, isPlaying, currentTime, duration, togglePlay, seek,
} = props.mixer;

const selected = ref(0);
const name = (i) => labels.value[i] || channelLabel(i, levels.value.length);
const stateOf = (i) => (muted.value[i] ? 'Muted' : soloed.value[i] ? 'Solo' : `${levels.value[i]}%`);
const panText = (v) => (v === 0 ? 'Center' : v < 0 ? `Left ${-v}` : `Right ${v}`);
const bars = computed(() => songBars(peaksChannels.value ?? [], 240));

const message = computed(() => {
    if (!props.ready) return 'Still processing. This page updates by itself when the song is ready.';
    if (loadError.value) return `Couldn't load the audio: ${loadError.value}`;
    if (mixerUnavailable.value) return "This browser can play the song but can't mix its channels.";
    return levels.value.length ? '' : 'Loading the channels…';
});
</script>

<template>
    <div class="phone">
        <header v-if="$slots.header" class="top"><slot name="header" /></header>

        <section v-if="ready" class="song" aria-label="Mixer player">
            <div class="wave"><WaveSeek :peaks="bars" :time="currentTime" :duration="duration" label="Seek in this song" @seek="seek" /></div>
            <div class="transport">
                <span class="time">{{ formatDuration(currentTime) }}</span>
                <button type="button" class="step" aria-label="Previous song" :disabled="!audioReady" @click="$emit('previous')"><i class="pi pi-step-backward" aria-hidden="true" /></button>
                <button type="button" class="play" :aria-label="isPlaying ? 'Pause' : 'Play'" :disabled="!audioReady" @click="togglePlay">
                    <PlayIcon v-if="audioReady || loadError" :playing="isPlaying" /><i v-else class="pi pi-spin pi-spinner" aria-hidden="true" />
                </button>
                <button type="button" class="step" aria-label="Next song" :disabled="!set?.next" @click="$emit('next')"><i class="pi pi-step-forward" aria-hidden="true" /></button>
                <span class="time end">{{ formatDuration(duration) }}</span>
            </div>
        </section>

        <p v-if="message" class="message" role="status">{{ message }}</p>
        <template v-if="levels.length">
            <section class="tiles" aria-label="Channels" :style="{ '--rows': Math.ceil(levels.length / 4) }">
                <button
                    v-for="(level, i) in levels"
                    :key="i"
                    type="button"
                    class="tile"
                    :class="{ on: i === selected, silent: !channelAudible(i) }"
                    :aria-pressed="i === selected"
                    @click="selected = i"
                >
                    <span class="bar" :style="{ height: `${level}%` }" />
                    <span class="name">{{ name(i) }}</span>
                    <span class="state">{{ stateOf(i) }}</span>
                </button>
            </section>

            <section class="panel" aria-label="Selected channel">
                <div class="panel-head">
                    <h2>
                        <input
                            v-if="canEdit"
                            v-model="labels[selected]"
                            maxlength="60"
                            :placeholder="channelLabel(selected, levels.length)"
                            :aria-label="`Name of ${channelLabel(selected, levels.length)}`"
                            @blur="$emit('save-labels')"
                            @keyup.enter="$event.target.blur()"
                        />
                        <template v-else>{{ name(selected) }}</template>
                    </h2>
                    <button type="button" class="toggle mute" :class="{ on: muted[selected] }" :aria-pressed="muted[selected]" @click="toggleMute(selected)">Mute</button>
                    <button type="button" class="toggle solo" :class="{ on: soloed[selected] }" :aria-pressed="soloed[selected]" @click="toggleSolo(selected)">Solo</button>
                </div>
                <div class="controls">
                    <label for="mixer-level">Level</label>
                    <input id="mixer-level" v-model.number="levels[selected]" type="range" min="0" max="100" @input="applyGain(selected)" />
                    <span class="value">{{ levels[selected] }}%</span>
                    <label for="mixer-pan">Pan</label>
                    <input id="mixer-pan" v-model.number="pans[selected]" type="range" min="-100" max="100" @input="applyPan(selected)" @dblclick="resetPan(selected)" />
                    <span class="value">{{ panText(pans[selected]) }}</span>
                    <span>Trim</span>
                    <div class="trim">
                        <button type="button" aria-label="Less trim" :disabled="boosts[selected] <= 0" @click="adjustBoost(selected, -5)">−</button>
                        <button type="button" aria-label="More trim" :disabled="boosts[selected] >= BOOST_MAX" @click="adjustBoost(selected, 5)">+</button>
                    </div>
                    <span class="value">+{{ boosts[selected] }} dB</span>
                </div>
            </section>
        </template>
    </div>
</template>

<style scoped>
.phone { flex: 1; display: flex; flex-direction: column; background: var(--night); color: #fff; }
button { font: inherit; cursor: pointer; }
button:disabled { opacity: 0.4; cursor: default; }
.top { display: flex; align-items: center; padding: 4px; }
.song { display: flex; flex-direction: column; gap: 8px; padding: 8px 16px 12px; }
.wave { height: 56px; }
.transport { display: flex; align-items: center; justify-content: center; gap: 12px; }
.time { flex: 1; font-size: 14px; color: #c4d2cd; font-variant-numeric: tabular-nums; }
.end { text-align: right; }
.step { width: 44px; height: 44px; display: grid; place-items: center; padding: 0; border: 0; background: none; color: #fff; }
.play { width: 52px; height: 52px; display: grid; place-items: center; padding: 0; border: 0; border-radius: 50%; background: var(--bright); color: var(--on-bright); font-size: 20px; }
.message { margin: 0; padding: 12px 16px; line-height: 1.5; color: #c4d2cd; }

/* Rows share the height that's left, so sixteen channels still fit one screen. */
.tiles {
    flex: 1 1 0; min-height: calc(var(--rows) * 60px + 12px);
    display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); grid-auto-rows: minmax(52px, 120px); gap: 8px;
    padding: 2px 12px 12px; box-sizing: border-box;
}
.tile {
    position: relative; overflow: hidden; display: flex; flex-direction: column; justify-content: space-between; align-items: flex-start;
    padding: 8px 4px 8px 12px; border: 0; border-radius: 8px; background: #1b2824; color: #fff; text-align: left; font-size: 13px;
}
.tile.on { box-shadow: 0 0 0 2px #34d399; }
.bar { position: absolute; left: 0; bottom: 0; width: 6px; background: #2b7a61; }
.tile.on .bar { background: var(--bright); }
.tile.silent .bar { background: #33423d; }
.name { max-width: 100%; font-weight: 600; letter-spacing: -0.01em; line-height: 1.2; overflow: hidden; overflow-wrap: anywhere; display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 2; }
.state { color: #b4c4be; }

.panel { padding: 14px 16px calc(18px + env(safe-area-inset-bottom, 0px)); background: #17211e; display: flex; flex-direction: column; gap: 8px; }
.panel-head { display: flex; align-items: center; gap: 8px; }
h2 { flex: 1; min-width: 0; margin: 0; font-family: inherit; font-size: 18px; font-weight: 600; letter-spacing: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
h2 input { box-sizing: border-box; width: 100%; height: 44px; margin-left: -9px; padding: 0 8px; border: 1px solid transparent; border-radius: 6px; background: none; color: inherit; font: inherit; }
h2 input::placeholder { color: #fff; opacity: 1; }
h2 input:focus { border-color: #3b4a46; background: var(--night); }
h2 input:focus::placeholder { color: #a9bab4; }
.toggle { width: 76px; height: 44px; padding: 0; border: 1px solid #3b4a46; border-radius: 6px; background: none; color: #fff; font-size: 15px; font-weight: 700; }
.mute.on { background: #b91c1c; border-color: #b91c1c; }
.solo.on { background: #facc15; border-color: #facc15; color: #1e293b; }
.controls { display: grid; grid-template-columns: 48px minmax(0, 1fr) 72px; align-items: center; gap: 4px 12px; font-size: 14px; color: #c4d2cd; }
.controls input { width: 100%; height: 44px; margin: 0; accent-color: var(--bright); }
.value { text-align: right; color: #fff; font-variant-numeric: tabular-nums; }
.trim { display: flex; gap: 8px; }
.trim button { flex: 1; height: 44px; border: 1px solid #3b4a46; border-radius: 8px; background: none; color: #fff; font-size: 20px; }
</style>
