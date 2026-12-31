import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { useMixer } from '@/composables/useMixer.js';

const multitrack = vi.hoisted(() => ({ supported: true, load: null, last: null }));
vi.mock('@/lib/multitrackPlayer.js', () => ({
    isMultitrackDecodeSupported: async () => multitrack.supported,
    MultitrackPlayer: class extends EventTarget {
        paused = true;
        ended = false;
        currentTime = 0;
        outputs = [node(), node()];
        constructor() { super(); multitrack.last = this; }
        load() { return multitrack.load(); }
        play() { this.paused = false; this.dispatchEvent(new Event('play')); return Promise.resolve(); }
        pause() { this.paused = true; this.dispatchEvent(new Event('pause')); }
        destroy() {}
    },
}));

function node() {
    return { connect() {}, gain: {}, pan: {}, getFloatTimeDomainData() {}, fftSize: 256 };
}
class FakeContext extends EventTarget {
    state = 'running';
    createGain() { return node(); }
    createStereoPanner() { return node(); }
    createAnalyser() { return node(); }
    createMediaElementSource() { return node(); }
    resume() { return Promise.resolve(); }
    close() { return Promise.resolve(); }
}
class FakeAudio extends EventTarget {
    static made = [];
    paused = true;
    ended = false;
    seeking = false;
    currentTime = 0;
    playbackRate = 1;
    constructor() { super(); FakeAudio.made.push(this); }
    play() { this.paused = false; this.fire('play'); return Promise.resolve(); }
    pause() { if (!this.paused) { this.paused = true; this.fire('pause'); } }
    load() {}
    removeAttribute() {}
    fire(type) { this.dispatchEvent(new Event(type)); }
}

let reports;
let wrapper;
let mixer;
const last = (event) => reports.filter((r) => r.event === event).at(-1);
const open = async () => {
    const track = {
        id: 5, event_id: 9, name: 'Secret Song', duration_seconds: 60, channels_count: 2,
        channels: [{ stream_url: '/e/token/0' }, { stream_url: '/e/token/1' }],
    };
    wrapper = mount({
        setup() { mixer = useMixer(() => track, { send: (event, props) => reports.push({ event, ...props }) }); return () => null; },
    });
    mixer.start();
    await vi.advanceTimersByTimeAsync(0);
};

beforeEach(() => {
    vi.useFakeTimers();
    vi.stubGlobal('AudioContext', FakeContext);
    vi.stubGlobal('Audio', FakeAudio);
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    FakeAudio.made = [];
    reports = [];
    Object.assign(multitrack, { supported: true, load: async () => {} });
});
afterEach(() => {
    wrapper.unmount();
    vi.useRealTimers();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('playback metrics of the mixer', () => {
    it('reports how long it took to get ready, and a play', async () => {
        multitrack.load = () => new Promise((resolve) => { setTimeout(resolve, 1200); });
        await open();
        expect(reports).toEqual([]);
        await vi.advanceTimersByTimeAsync(1200);
        expect(last('mixer_loaded')).toMatchObject({
            player: 'mixer', song_id: 5, show_id: 9, channels: 2, result: 'ready', engine: 'decoded', fallback_reason: null, ready_seconds: 1.2,
        });
        mixer.togglePlay();
        expect(last('playback_started')).toMatchObject({ player: 'mixer', trigger: 'tap', engine: 'decoded', channels: 2 });
        const media = multitrack.last;
        for (let i = 0; i <= 3; i++) { media.currentTime = i; media.dispatchEvent(new Event('timeupdate')); }
        media.paused = media.ended = true;
        media.dispatchEvent(new Event('pause'));
        media.dispatchEvent(new Event('ended'));
        expect(last('playback_ended')).toMatchObject({ ending: 'finished', heard_sound: true, seconds_heard: 3, outside_pauses: 0, nudges: 0, snaps: 0 });
    });

    it('says why it fell back, and counts channels pulled back in time', async () => {
        multitrack.load = async () => { throw new Error('Channel fetch failed (503)'); };
        await open();
        const [primary, follower] = FakeAudio.made;
        primary.fire('canplay');
        expect(last('mixer_loaded')).toMatchObject({ result: 'ready', engine: 'elements', fallback_reason: 'http_503' });
        mixer.togglePlay();
        primary.fire('playing');
        await vi.advanceTimersByTimeAsync(2000); // past the moment after play, where apart is expected
        follower.currentTime = 0.05;
        await vi.advanceTimersByTimeAsync(600);
        follower.currentTime = 2;
        await vi.advanceTimersByTimeAsync(200);
        wrapper.unmount();
        expect(last('playback_ended')).toMatchObject({ ending: 'left', engine: 'elements', nudges: 1, snaps: 1 });
    });

    it('tells a browser that cannot decode from a slow load', async () => {
        multitrack.supported = false;
        await open();
        FakeAudio.made[0].fire('canplay');
        expect(last('mixer_loaded').fallback_reason).toBe('unsupported');
        wrapper.unmount();

        multitrack.supported = true;
        multitrack.load = async () => { throw new Error('Timed out loading the channels'); };
        await open();
        FakeAudio.made.at(-2).fire('canplay');
        expect(last('mixer_loaded').fallback_reason).toBe('timeout');
    });

    it('tells the bar taking over from a pause', async () => {
        await open();
        mixer.togglePlay();
        mixer.yieldTo();
        expect(last('playback_ended').ending).toBe('left');
        expect(multitrack.last.paused).toBe(true);

        mixer.togglePlay();
        mixer.togglePlay();
        mixer.yieldTo();
        expect(last('playback_ended').ending).toBe('paused');
        expect(reports.filter((r) => r.event === 'playback_ended')).toHaveLength(2);
    });

    it('goes on timing a mixer that loads while the bar starts', async () => {
        multitrack.load = () => new Promise((resolve) => { setTimeout(resolve, 1200); });
        await open();
        mixer.yieldTo();
        expect(reports).toEqual([]);
        await vi.advanceTimersByTimeAsync(1200);
        expect(last('mixer_loaded')).toMatchObject({ result: 'ready', ready_seconds: 1.2 });
    });

    it('reports people who leave before it is ready', async () => {
        multitrack.load = () => new Promise(() => {});
        await open();
        await vi.advanceTimersByTimeAsync(3000);
        wrapper.unmount();
        expect(reports).toHaveLength(1);
        expect(reports[0]).toMatchObject({ event: 'mixer_loaded', result: 'left', gave_up_after_seconds: 3 });
    });

    it('never holds a title or an address', async () => {
        multitrack.load = async () => { throw new TypeError('Failed to fetch /e/token/0'); };
        await open();
        FakeAudio.made[0].error = { code: 2, message: '/e/token/0' };
        FakeAudio.made[0].fire('error');
        expect(reports[0]).toMatchObject({ result: 'failed', error: 'network', fallback_reason: 'network' });
        expect(JSON.stringify(reports)).not.toMatch(/Secret|token/);
    });
});
