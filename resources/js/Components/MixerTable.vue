<script setup>
import { computed, ref } from 'vue';
import { BOOST_MAX, channelLabel } from '@/composables/useMixer';
import { formatDuration } from '@/lib/format';
import { barsPath, envelopeBars, rulerTimes } from '@/lib/waveform';

// The mixer on a wide screen: one row per channel, its controls beside its waveform.
const props = defineProps({
    mixer: { type: Object, required: true }, // from useMixer
    channels: { type: Number, required: true },
    canEdit: { type: Boolean, default: false },
});
defineEmits(['save-labels']);

const {
    levels, pans, muted, soloed, boosts, labels, meterLevels, peaksChannels, channelAudible,
    applyGain, applyPan, resetPan, adjustBoost, toggleMute, toggleSolo,
    audioReady, currentTime, duration, seek,
} = props.mixer;

const name = (i) => labels.value[i] || channelLabel(i, props.channels);
const panText = (v) => (v === 0 ? 'C' : v < 0 ? `L${-v}` : `R${v}`);
const paths = computed(() => (peaksChannels.value ?? []).map((envelope) => barsPath(envelopeBars(envelope, 170))));
const percent = (seconds) => `${duration.value ? Math.min(100, (seconds / duration.value) * 100) : 0}%`;

// The playhead follows a drag; the song jumps when it ends.
const dragged = ref(null);
const shown = computed(() => dragged.value ?? currentTime.value);
const commit = (event) => {
    seek(Number(event.target.value));
    dragged.value = null;
};

// Tab goes from name to name, past the controls in between.
const focusAdjacentName = (event, i) => {
    const next = event.currentTarget.closest('.table').querySelector(`[data-name="${i + (event.shiftKey ? -1 : 1)}"]`);
    if (!next) return;
    event.preventDefault();
    next.focus();
    next.select();
};
</script>

<template>
    <section class="table" aria-label="Channels">
        <div class="inner">
            <div class="row head">
                <span class="name">Channel</span>
                <span class="switches">Mute, solo</span>
                <span class="level">Level</span>
                <span class="pan">Pan</span>
                <span class="trim">Trim</span>
                <span class="wave ruler">
                    <span v-for="t in rulerTimes(duration)" :key="t" :style="{ left: percent(t) }">{{ formatDuration(t) }}</span>
                    <span class="last">{{ formatDuration(duration) }}</span>
                </span>
            </div>
            <div class="rows">
                <div v-for="(_, i) in channels" :key="i" class="row" :class="{ silent: levels.length && !channelAudible(i) }" role="group" :aria-label="name(i)">
                    <span class="name">
                        <input
                            v-if="canEdit && labels.length"
                            v-model="labels[i]"
                            :data-name="i"
                            maxlength="60"
                            :placeholder="channelLabel(i, channels)"
                            :aria-label="`Name of ${channelLabel(i, channels)}`"
                            @blur="$emit('save-labels')"
                            @keyup.enter="$event.target.blur()"
                            @keydown.tab="focusAdjacentName($event, i)"
                        />
                        <template v-else>{{ name(i) }}</template>
                    </span>
                    <template v-if="levels.length">
                        <span class="switches">
                            <button type="button" class="mute" :class="{ on: muted[i] }" :aria-label="`Mute ${name(i)}`" :aria-pressed="muted[i]" @click="toggleMute(i)">M</button>
                            <button type="button" class="solo" :class="{ on: soloed[i] }" :aria-label="`Solo ${name(i)}`" :aria-pressed="soloed[i]" @click="toggleSolo(i)">S</button>
                        </span>
                        <span class="level">
                            <span class="fader">
                                <input v-model.number="levels[i]" type="range" min="0" max="100" :aria-label="`Level of ${name(i)}`" @input="applyGain(i)" />
                                <span class="meter" aria-hidden="true"><span :style="{ transform: `scaleX(${Math.min(1, meterLevels[i] || 0)})` }" :class="{ hot: meterLevels[i] >= 0.9 }" /></span>
                            </span>
                            {{ levels[i] }}%
                        </span>
                        <span class="pan">
                            <input v-model.number="pans[i]" type="range" min="-100" max="100" :aria-label="`Pan of ${name(i)}`" title="Double-click to center" @input="applyPan(i)" @dblclick="resetPan(i)" />{{ panText(pans[i]) }}
                        </span>
                        <span class="trim">
                            <button type="button" :aria-label="`Less trim on ${name(i)}`" :disabled="boosts[i] <= 0" @click="adjustBoost(i, -5)">−</button>
                            <span class="db">+{{ boosts[i] }} dB</span>
                            <button type="button" :aria-label="`More trim on ${name(i)}`" :disabled="boosts[i] >= BOOST_MAX" @click="adjustBoost(i, 5)">+</button>
                        </span>
                    </template>
                    <span v-else class="loading">{{ i === 0 && !audioReady ? 'Loading…' : '' }}</span>
                    <span class="wave"><svg viewBox="0 0 1000 100" preserveAspectRatio="none" aria-hidden="true"><path :d="paths[i]" /></svg></span>
                </div>
                <!-- One playhead and one slider across every row's waveform. -->
                <div class="seek">
                    <span class="playhead" :style="{ left: percent(shown) }" />
                    <input type="range" data-seek min="0" :max="duration || 1" step="0.1" :value="shown" :disabled="!audioReady" aria-label="Seek in this song" @input="dragged = Number($event.target.value)" @change="commit" />
                </div>
            </div>
        </div>
    </section>
</template>

<style scoped>
.table { background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; overflow-x: auto; }
.inner { min-width: 1000px; }
.rows { position: relative; }
.row { display: flex; align-items: center; height: 44px; border-bottom: 1px solid #eef2f6; font-size: 13px; color: #526077; font-variant-numeric: tabular-nums; }
.rows .row:nth-last-child(2) { border-bottom: 0; }
.head { height: 34px; border-color: #e2e8f0; }
.name { flex: none; width: 156px; box-sizing: border-box; padding: 0 12px 0 16px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.rows .name { font-size: 15px; font-weight: 600; color: #1e293b; }
.silent .name, .silent .name input { color: #64748b; }
.name input { box-sizing: border-box; width: 100%; height: 32px; margin: 0 0 0 -9px; padding: 0 8px; border: 1px solid transparent; border-radius: 6px; background: none; color: #1e293b; font: inherit; text-overflow: ellipsis; }
.name input::placeholder { color: inherit; opacity: 1; }
.name input:hover { border-color: #cbd5e1; }
.name input:focus { background: #fff; border-color: var(--p-primary-color); }
.switches { flex: none; width: 76px; display: flex; gap: 6px; }
button { padding: 0; border: 1px solid #cbd5e1; border-radius: 6px; background: #fff; color: #334155; font: inherit; cursor: pointer; }
button:hover:not(:disabled) { border-color: #64748b; }
button:disabled { opacity: 0.4; cursor: default; }
.switches button { width: 30px; height: 30px; font-weight: 700; }
.mute.on { background: #b91c1c; border-color: #b91c1c; color: #fff; }
.solo.on { background: #facc15; border-color: #ca8a04; color: #1e293b; }
.level { flex: none; width: 172px; display: flex; align-items: center; gap: 8px; }
.fader { position: relative; width: 112px; display: flex; }
.fader input { width: 100%; margin: 0; accent-color: var(--p-primary-color); }
.meter { position: absolute; left: 0; right: 0; bottom: -5px; height: 3px; border-radius: 2px; overflow: hidden; background: #eef2f6; }
.meter span { display: block; height: 100%; background: var(--bright); transform-origin: left; }
.meter .hot { background: #dc2626; }
.pan { flex: none; width: 136px; display: flex; align-items: center; gap: 8px; }
.pan input { width: 72px; margin: 0; accent-color: #526077; }
.trim { flex: none; width: 128px; display: flex; align-items: center; gap: 4px; }
.trim button { width: 28px; height: 28px; }
.db { width: 50px; text-align: center; white-space: nowrap; }
.loading { flex: none; width: 512px; }
.wave { flex: 1; min-width: 0; height: 100%; margin-right: 16px; }
.wave svg { display: block; width: 100%; height: 32px; margin: 6px 0; }
.wave path { fill: none; stroke: var(--p-primary-color); stroke-width: 2; vector-effect: non-scaling-stroke; }
.silent .wave path { stroke: #b6c2cf; }
.ruler { position: relative; display: flex; align-items: center; }
.ruler span { position: absolute; }
.ruler span:not(:first-child):not(.last) { transform: translateX(-50%); }
.ruler .last { right: 0; }
.seek { position: absolute; top: 0; bottom: 0; left: 668px; right: 16px; }
.seek:focus-within { outline: 2px solid var(--bright); outline-offset: 2px; border-radius: 2px; }
.playhead { position: absolute; top: 0; bottom: 0; width: 2px; margin-left: -1px; background: var(--night); }
.seek input { position: absolute; inset: 0; width: 100%; height: 100%; margin: 0; opacity: 0; cursor: pointer; appearance: none; }
.seek input::-webkit-slider-thumb { appearance: none; width: 2px; height: 100%; }
.seek input::-moz-range-thumb { width: 2px; height: 100%; border: 0; }
</style>
