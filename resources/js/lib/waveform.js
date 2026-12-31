/** A channel's envelope (flat [max, min, …], -1 to 1) as `count` bar heights, 0–100. */
export const envelopeBars = (envelope, count) => {
    const points = Math.floor(envelope.length / 2);
    if (!points) return [];
    const n = Math.min(count, points);
    return Array.from({ length: n }, (_, i) => {
        const from = Math.floor((i * points) / n);
        const to = Math.max(from + 1, Math.floor(((i + 1) * points) / n));
        let peak = 0;
        for (let p = from * 2; p < to * 2; p++) peak = Math.max(peak, Math.abs(envelope[p]));
        return Math.min(100, peak * 100);
    });
};

/** The loudest channel at each point: one waveform for the whole song. */
export const songBars = (envelopes, count) => {
    const channels = envelopes.map((e) => envelopeBars(e, count)).filter((bars) => bars.length);
    const length = Math.max(0, ...channels.map((bars) => bars.length));
    return Array.from({ length }, (_, i) => Math.max(...channels.map((bars) => bars[i] ?? 0)));
};

/** Bars as one SVG path of vertical lines in a 1000 by 100 box. */
export const barsPath = (bars) => {
    const step = 1000 / bars.length;
    return bars.map((bar, i) => {
        const half = Math.max(3, bar / 2);
        return `M${((i + 0.5) * step).toFixed(1)} ${(50 - half).toFixed(1)}V${(50 + half).toFixed(1)}`;
    }).join('');
};

/** Round times to label on a ruler: at most seven, clear of the end's own label. */
export const rulerTimes = (duration) => {
    const step = [5, 10, 15, 30, 60, 120, 300, 600, 1200].find((s) => duration / s <= 7) ?? 3600;
    const times = [];
    for (let t = 0; t < duration * 0.92; t += step) times.push(t);
    return times;
};
