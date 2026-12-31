<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

// A drawn waveform you can seek in. A native slider lies over it, invisible, so
// touch, mouse and keyboard all work and screen readers get a real control.
const props = defineProps({
    peaks: { type: Array, default: () => [] }, // 0–100
    time: { type: Number, default: 0 },
    duration: { type: Number, default: 0 },
    label: { type: String, default: 'Seek' },
});
const emit = defineEmits(['seek']);

// One line every 4px at most, or a narrow waveform fills in to a solid block.
const root = ref(null);
const width = ref(0);
const observer = new ResizeObserver(([entry]) => { width.value = entry.contentRect.width; });
onMounted(() => observer.observe(root.value));
onBeforeUnmount(() => observer.disconnect());

const path = computed(() => {
    const source = props.peaks.length ? props.peaks : Array(120).fill(6);
    const per = Math.max(1, Math.ceil(source.length / Math.max(1, width.value / 4)));
    const peaks = Array.from({ length: Math.ceil(source.length / per) }, (_, i) => Math.max(...source.slice(i * per, (i + 1) * per)));
    const step = 1000 / peaks.length;
    return peaks.map((p, i) => {
        const half = Math.max(3, p / 2);
        return `M${((i + 0.5) * step).toFixed(1)} ${50 - half}V${50 + half}`;
    }).join('');
});

// While dragging, the played part follows the finger; the song jumps on release.
const dragged = ref(null);
const shown = computed(() => dragged.value ?? props.time);
const played = computed(() => (props.duration ? Math.min(100, (shown.value / props.duration) * 100) : 0));

const commit = (event) => {
    emit('seek', Number(event.target.value));
    dragged.value = null;
};
</script>

<template>
    <div ref="root" class="wave">
        <svg viewBox="0 0 1000 100" preserveAspectRatio="none" aria-hidden="true">
            <path :d="path" class="ahead" />
        </svg>
        <svg viewBox="0 0 1000 100" preserveAspectRatio="none" aria-hidden="true" :style="{ clipPath: `inset(0 ${100 - played}% 0 0)` }">
            <path :d="path" class="played" />
        </svg>
        <input
            type="range"
            min="0"
            :max="duration || 1"
            step="1"
            :value="shown"
            :aria-label="label"
            @input="dragged = Number($event.target.value)"
            @change="commit"
        />
    </div>
</template>

<style scoped>
.wave { position: relative; min-width: 0; height: 100%; border-radius: 2px; }
.wave:focus-within { outline: 2px solid var(--bright); outline-offset: 2px; }
svg { position: absolute; inset: 0; width: 100%; height: 100%; display: block; }
path { fill: none; stroke-width: 2; vector-effect: non-scaling-stroke; }
.ahead { stroke: #5d716b; }
.played { stroke: var(--bright); }
input { position: absolute; inset: 0; width: 100%; height: 100%; margin: 0; opacity: 0; cursor: pointer; appearance: none; }
/* A wide thumb would shift where a tap near either end lands. */
input::-webkit-slider-thumb { appearance: none; width: 2px; height: 40px; }
input::-moz-range-thumb { width: 2px; height: 40px; border: 0; }
</style>
