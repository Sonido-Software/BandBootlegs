/**
 * Sample-locked multitrack playback for a track's per-channel WebM/Opus
 * streams. One <audio> per channel can't hold channels tighter than a few tens
 * of milliseconds: each element has its own decoder and output buffer, and
 * `currentTime` doesn't see the buffer, so two channels can agree on paper and
 * still flam. Here we fetch and decode every channel ourselves (WebCodecs
 * AudioDecoder) and schedule each block of all N channels at the same instant
 * on one AudioContext clock, so the channels are aligned to the sample by
 * construction and there is nothing to drift.
 *
 * Streaming, not whole-file: each channel's WebM carries a Cues index (the
 * encoder writes one, see opusEncode.js), so we range-fetch cluster windows
 * (~1 s of Opus per cluster) just ahead of the playhead and seek by jumping to
 * a cluster. Buffering stalls every channel together, so a slow channel delays
 * playback instead of falling out of time.
 *
 * The object mimics the slice of HTMLMediaElement that wavesurfer uses (like
 * wavesurfer's own WebAudioPlayer), so it can be handed over as `media` and
 * the waveform, cursor, and click-to-seek keep working unchanged. Each
 * channel's audio comes out of `outputs[i]`, a GainNode the mixer connects to
 * its per-channel strip.
 */

// Opus needs ~80 ms of decoding before a seek target to converge; we start that
// far back and throw the warm-up away.
const PREROLL_SEC = 0.08;
// Decoded on every channel before playback (re)starts after a load or seek.
const START_SEC = 0.25;
// One AudioBuffer per channel per block. Small blocks are cheap here; they
// just bound how fresh the "is every channel ready" check is.
const BLOCK_SEC = 0.5;
const MIN_BLOCK_SEC = 0.1;
// How far ahead of the playhead blocks are committed to the audio clock. More
// when the tab is hidden, where timers can be throttled to once a second.
const SCHEDULE_AHEAD_SEC = 2;
const SCHEDULE_AHEAD_HIDDEN_SEC = 6;
const DECODE_AHEAD_SEC = 8;
const FETCH_AHEAD_SEC = 20;
// Clusters per range request: a small first window so playback starts fast,
// then bigger ones to keep the request count down (16 channels share the
// browser's per-host connection limit).
const FIRST_WINDOW_CLUSTERS = 2;
const WINDOW_CLUSTERS = 10;
// The first block of a (re)start goes this far in the future so every
// channel's source node can be given the same, not-yet-passed start time.
const LEAD_SEC = 0.08;
// A block whose start is closer than this gets moved later rather than
// risking the start time passing while its channels are being started.
const SAFETY_SEC = 0.03;
// Below this much scheduled audio, schedule partial blocks rather than wait.
const LOW_WATER_SEC = 0.6;
const PUMP_MS = 50;
const HEAD_BYTES = 64 * 1024;
const MAX_FETCH_FAILURES = 4;

const ID = {
    EBML: 0x1A45DFA3,
    Segment: 0x18538067,
    SeekHead: 0x114D9B74,
    Seek: 0x4DBB,
    SeekID: 0x53AB,
    SeekPosition: 0x53AC,
    Info: 0x1549A966,
    TimecodeScale: 0x2AD7B1,
    Duration: 0x4489,
    Tracks: 0x1654AE6B,
    TrackEntry: 0xAE,
    CodecID: 0x86,
    CodecPrivate: 0x63A2,
    Audio: 0xE1,
    SamplingFrequency: 0xB5,
    Channels: 0x9F,
    Cues: 0x1C53BB6B,
    CuePoint: 0xBB,
    CueTime: 0xB3,
    CueTrackPositions: 0xB7,
    CueClusterPosition: 0xF1,
    Cluster: 0x1F43B675,
    Timecode: 0xE7,
    SimpleBlock: 0xA3,
    BlockGroup: 0xA0,
    Block: 0xA1,
};

/** True if this browser can decode Opus through WebCodecs. */
export async function isMultitrackDecodeSupported(sampleRate = 48000) {
    if (typeof window === 'undefined'
        || typeof window.AudioDecoder !== 'function'
        || typeof window.EncodedAudioChunk !== 'function') {
        return false;
    }
    try {
        const { supported } = await AudioDecoder.isConfigSupported({
            codec: 'opus', sampleRate, numberOfChannels: 1,
        });
        return !!supported;
    } catch {
        return false;
    }
}

// ---------------------------------------------------------------------------
// Minimal EBML/WebM reading — enough for the files our own encoder writes.

function readId(b, p) {
    if (p >= b.length) return null;
    const first = b[p];
    let len = 1;
    while (len <= 4 && !(first & (0x80 >> (len - 1)))) len++;
    if (len > 4 || p + len > b.length) return null;
    let id = 0;
    for (let i = 0; i < len; i++) id = id * 256 + b[p + i];
    return { id, len };
}

function readSize(b, p) {
    if (p >= b.length) return null;
    const first = b[p];
    let len = 1;
    while (len <= 8 && !(first & (0x80 >> (len - 1)))) len++;
    if (len > 8 || p + len > b.length) return null;
    let value = first & (0xFF >> len);
    let allOnes = value === (0xFF >> len);
    for (let i = 1; i < len; i++) {
        value = value * 256 + b[p + i];
        if (b[p + i] !== 0xFF) allOnes = false;
    }
    return { value: allOnes ? Infinity : value, len };
}

/** Iterate the elements laid out between [start, end) of `b`. */
function* elements(b, start, end) {
    let p = start;
    while (p < end) {
        const id = readId(b, p);
        if (!id) return;
        const size = readSize(b, p + id.len);
        if (!size) return;
        const dataStart = p + id.len + size.len;
        const dataEnd = size.value === Infinity ? end : dataStart + size.value;
        yield { id: id.id, start: p, dataStart, dataEnd, complete: dataEnd <= b.length };
        if (dataEnd > end) return;
        p = dataEnd;
    }
}

function readUint(b, start, end) {
    let v = 0;
    for (let i = start; i < end; i++) v = v * 256 + b[i];
    return v;
}

function readFloat(b, start, end) {
    const view = new DataView(b.buffer, b.byteOffset + start, end - start);
    return end - start === 4 ? view.getFloat32(0) : view.getFloat64(0);
}

function child(b, el, id) {
    for (const c of elements(b, el.dataStart, el.dataEnd)) if (c.id === id) return c;
    return null;
}

/** Header fields from the first bytes of a file: where the clusters and Cues are, and the decoder config. */
export function parseHead(b) {
    const ebml = readId(b, 0);
    if (!ebml || ebml.id !== ID.EBML) throw new Error('Not a WebM file');
    const top = [...elements(b, 0, b.length)];
    const segment = top.find((e) => e.id === ID.Segment);
    if (!segment) throw new Error('No WebM segment');

    const head = { segmentStart: segment.dataStart, timescale: 1_000_000, cuesPos: null };
    for (const el of elements(b, segment.dataStart, Math.min(segment.dataEnd, b.length))) {
        if (el.id === ID.Cluster) {
            head.firstClusterPos = el.start;
            break;
        }
        if (!el.complete) break;
        if (el.id === ID.SeekHead) {
            for (const seek of elements(b, el.dataStart, el.dataEnd)) {
                if (seek.id !== ID.Seek) continue;
                const sid = child(b, seek, ID.SeekID);
                const spos = child(b, seek, ID.SeekPosition);
                if (sid && spos && readUint(b, sid.dataStart, sid.dataEnd) === ID.Cues) {
                    head.cuesPos = segment.dataStart + readUint(b, spos.dataStart, spos.dataEnd);
                }
            }
        } else if (el.id === ID.Info) {
            const ts = child(b, el, ID.TimecodeScale);
            if (ts) head.timescale = readUint(b, ts.dataStart, ts.dataEnd);
            const dur = child(b, el, ID.Duration);
            if (dur) head.durationTicks = readFloat(b, dur.dataStart, dur.dataEnd);
        } else if (el.id === ID.Tracks) {
            const entry = child(b, el, ID.TrackEntry);
            if (!entry) continue;
            const codec = child(b, entry, ID.CodecID);
            const codecId = codec ? new TextDecoder().decode(b.subarray(codec.dataStart, codec.dataEnd)) : '';
            if (codecId !== 'A_OPUS') throw new Error(`Unsupported codec ${codecId}`);
            const priv = child(b, entry, ID.CodecPrivate);
            head.description = priv ? b.slice(priv.dataStart, priv.dataEnd) : undefined;
            const audio = child(b, entry, ID.Audio);
            const rate = audio && child(b, audio, ID.SamplingFrequency);
            const chans = audio && child(b, audio, ID.Channels);
            head.sampleRate = rate ? readFloat(b, rate.dataStart, rate.dataEnd) : 48000;
            head.channels = chans ? readUint(b, chans.dataStart, chans.dataEnd) : 1;
        }
    }
    if (head.cuesPos == null) throw new Error('WebM has no Cues index');
    if (!head.sampleRate) throw new Error('WebM has no audio track');
    return head;
}

/** Cluster start times and byte positions from a Cues element. */
export function parseCues(b, segmentStart, timescale) {
    const cues = readId(b, 0);
    if (!cues || cues.id !== ID.Cues) throw new Error('Cues not found');
    const [el] = elements(b, 0, b.length);
    const byPos = new Map();
    for (const point of elements(b, el.dataStart, Math.min(el.dataEnd, b.length))) {
        if (point.id !== ID.CuePoint || !point.complete) continue;
        const time = child(b, point, ID.CueTime);
        const tp = child(b, point, ID.CueTrackPositions);
        const pos = tp && child(b, tp, ID.CueClusterPosition);
        if (!time || !pos) continue;
        const abs = segmentStart + readUint(b, pos.dataStart, pos.dataEnd);
        const sec = (readUint(b, time.dataStart, time.dataEnd) * timescale) / 1e9;
        if (!byPos.has(abs)) byPos.set(abs, sec);
    }
    const clusters = [...byPos].map(([pos, time]) => ({ pos, time })).sort((a, b2) => a.pos - b2.pos);
    if (!clusters.length) throw new Error('Empty Cues index');
    return clusters;
}

/** The Opus packets in one cluster's bytes, as [timestampMicros, data] pairs. */
export function parseClusterPackets(b, timescale) {
    const out = [];
    for (const cluster of elements(b, 0, b.length)) {
        if (cluster.id !== ID.Cluster) continue;
        let base = 0;
        for (const el of elements(b, cluster.dataStart, cluster.dataEnd)) {
            let block = null;
            if (el.id === ID.Timecode) {
                base = readUint(b, el.dataStart, el.dataEnd);
            } else if (el.id === ID.SimpleBlock) {
                block = el;
            } else if (el.id === ID.BlockGroup) {
                block = child(b, el, ID.Block);
            }
            if (!block) continue;
            const track = readSize(b, block.dataStart);
            const p = block.dataStart + track.len;
            let rel = (b[p] << 8) | b[p + 1];
            if (rel & 0x8000) rel -= 0x10000;
            const flags = b[p + 2];
            if (flags & 0x06) throw new Error('Laced WebM blocks are not supported');
            const micros = ((base + rel) * timescale) / 1000;
            out.push([micros, b.subarray(p + 3, block.dataEnd)]);
        }
    }
    return out;
}

// ---------------------------------------------------------------------------

/** One channel's file: its index, fetched cluster bytes, and the decode session. */
class ChannelStream {
    constructor(url, credentials) {
        this.url = url;
        this.resolvedUrl = null; // where the app route redirected to (presigned)
        this.credentials = credentials;
        this.whole = null; // set if the server ignored Range and sent the whole file
        this.cache = new Map(); // cluster index → that cluster's bytes
        this.fetching = false;
        this.failures = 0;
        this.retryAt = 0;
        this.session = null;
    }

    async range(start, end) {
        if (this.whole) return this.whole.subarray(start, end ?? this.whole.length);
        const header = `bytes=${start}-${end != null ? end - 1 : ''}`;
        const attempt = async (url) => {
            const res = await fetch(url, { credentials: this.credentials, headers: { Range: header } });
            if (res.status === 206) {
                if (res.url && res.url !== this.url) this.resolvedUrl = res.url;
                return new Uint8Array(await res.arrayBuffer());
            }
            if (res.ok) {
                // No range support: keep the whole file and serve ranges locally.
                this.whole = new Uint8Array(await res.arrayBuffer());
                return this.whole.subarray(start, end ?? this.whole.length);
            }
            throw new Error(`Channel fetch failed (${res.status})`);
        };
        if (this.resolvedUrl) {
            try {
                return await attempt(this.resolvedUrl);
            } catch {
                // The presigned URL may have expired; the app route signs a fresh one.
                this.resolvedUrl = null;
            }
        }
        return attempt(this.url);
    }

    async load() {
        const headBytes = await this.range(0, HEAD_BYTES);
        this.head = parseHead(headBytes);
        const cuesBytes = await this.range(this.head.cuesPos, null);
        this.clusters = parseCues(cuesBytes, this.head.segmentStart, this.head.timescale);
        // Clusters end where the next begins; the last one ends at the Cues
        // (our muxer writes the index after the media).
        const last = this.clusters[this.clusters.length - 1];
        this.mediaEnd = this.head.cuesPos > last.pos ? this.head.cuesPos : null;
    }

    clusterEnd(i) {
        return i + 1 < this.clusters.length ? this.clusters[i + 1].pos : this.mediaEnd;
    }

    /** Index of the cluster to start decoding from to reach `sec`. */
    clusterFor(sec) {
        let lo = 0;
        let hi = this.clusters.length - 1;
        while (lo < hi) {
            const mid = (lo + hi + 1) >> 1;
            if (this.clusters[mid].time <= sec) lo = mid;
            else hi = mid - 1;
        }
        return lo;
    }

    async fetchWindow(from, count) {
        let to = from;
        while (to < this.clusters.length && to - from < count && !this.cache.has(to)) to++;
        const start = this.clusters[from].pos;
        const end = this.clusterEnd(to - 1);
        const bytes = await this.range(start, end);
        for (let i = from; i < to; i++) {
            const a = this.clusters[i].pos - start;
            const e = this.clusterEnd(i);
            this.cache.set(i, bytes.subarray(a, e != null ? e - start : bytes.length));
        }
    }
}

export class MultitrackPlayer {
    /**
     * @param {{ ctx: AudioContext, urls: string[], credentials?: RequestCredentials, duration?: number }} opts
     */
    constructor({ ctx, urls, credentials = 'same-origin', duration }) {
        this.ctx = ctx;
        this.channels = urls.map((u) => new ChannelStream(u, credentials));
        this.outputs = urls.map(() => ctx.createGain());
        this.listeners = new Map();

        // HTMLMediaElement surface for wavesurfer.
        this.src = '';
        this.currentSrc = '';
        this.paused = true;
        this.ended = false;
        this.seeking = false;
        this.error = null;
        this.volume = 1;
        this.muted = false;
        this.autoplay = false;
        this.controls = false;
        this.crossOrigin = null;
        this._playbackRate = 1;
        this._duration = duration || 0;

        this.sampleRate = 48000;
        this.gen = 0;
        this.started = false; // a (re)start has an anchor on the audio clock
        this.waiting = false;
        this.everReady = false;
        this.targetSample = 0;
        this.scheduledUntil = 0;
        this.anchorSample = 0;
        this.anchorCtx = 0;
        this.endSample = Infinity;
        this.active = new Set();
        this.pumpTimer = null;
        this.lastTimeupdate = 0;
        this.destroyed = false;
        this.ready = new Promise((resolve, reject) => {
            this.resolveReady = resolve;
            this.rejectReady = reject;
        });
        this.ready.catch(() => {});
    }

    // --- event target (wavesurfer subscribes with add/removeEventListener) ---
    addEventListener(type, fn, opts) {
        if (!this.listeners.has(type)) this.listeners.set(type, new Set());
        const once = typeof opts === 'object' && opts?.once;
        const wrapped = once ? (...a) => { this.removeEventListener(type, wrapped); fn(...a); } : fn;
        if (once) wrapped.original = fn;
        this.listeners.get(type).add(wrapped);
    }

    removeEventListener(type, fn) {
        const set = this.listeners.get(type);
        if (!set) return;
        for (const f of set) if (f === fn || f.original === fn) set.delete(f);
    }

    emit(type) {
        const ev = new Event(type);
        for (const fn of [...(this.listeners.get(type) ?? [])]) {
            try { fn(ev); } catch (e) { console.error(e); }
        }
    }

    // --- media element surface ---
    get duration() {
        if (this._duration) return this._duration;
        return Number.isFinite(this.endSample) ? this.endSample / this.sampleRate : 0;
    }

    get playbackRate() { return this._playbackRate; }

    // Fixed at 1: speed changes would need resampling every channel in step.
    set playbackRate(_rate) { this._playbackRate = 1; }

    get currentTime() {
        return this.positionSamples() / this.sampleRate;
    }

    set currentTime(sec) {
        this.seek(sec);
    }

    canPlayType() { return 'maybe'; }

    removeAttribute() {}

    load() {}

    play() {
        if (this.destroyed) return Promise.resolve();
        if (this.ended || (Number.isFinite(this.endSample) && this.positionSamples() >= this.endSample)) {
            this.seek(0);
        }
        this.ended = false;
        if (this.paused) {
            this.paused = false;
            this.emit('play');
        }
        this.pump();
        return this.ctx.resume();
    }

    pause() {
        if (this.paused) return;
        this.paused = true;
        // Freezing the clock freezes every scheduled block with it, so resume
        // continues exactly where it stopped, still sample-aligned.
        this.ctx.suspend().catch(() => {});
        this.emit('pause');
    }

    // --- engine ---

    /**
     * Fetch every channel's header and Cues, then decode the opening on every
     * channel. Resolves once playback can start; rejects (so the caller can
     * fall back to plain <audio> elements) if any of that fails.
     */
    async load(timeoutMs = 20000) {
        // The deadline covers everything, not just decoding: a stalled fetch
        // or audio-clock call must still let the caller fall back.
        let timer;
        try {
            await Promise.race([
                this.loadOpening(),
                new Promise((_, reject) => { timer = setTimeout(() => reject(new Error('Timed out loading the channels')), timeoutMs); }),
            ]);
        } finally {
            clearTimeout(timer);
        }
    }

    async loadOpening() {
        // Nothing plays until play(): a context created after any click on the
        // page starts out running, and the opening is scheduled during load.
        // Only suspend a running one: iOS Safari starts the context suspended
        // until a tap, and suspend() on it there never resolves.
        if (this.ctx.state === 'running') await this.ctx.suspend().catch(() => {});
        await Promise.all(this.channels.map((c) => c.load()));
        if (this.destroyed) throw new Error('Player destroyed while loading'); // timed out meanwhile
        const first = this.channels[0].head;
        this.sampleRate = first.sampleRate;
        for (const c of this.channels) {
            if (c.head.sampleRate !== this.sampleRate) throw new Error('Channels have different sample rates');
        }
        if (!this._duration && first.durationTicks) {
            this._duration = (first.durationTicks * first.timescale) / 1e9;
        }
        this.startSession(0);
        this.pumpTimer = setInterval(() => this.pump(), PUMP_MS);
        this.emit('loadedmetadata');
        this.emit('durationchange');
        await this.ready;
    }

    seek(sec) {
        if (this.destroyed) return;
        const dur = this.duration || Infinity;
        const target = Math.max(0, Math.min(sec, dur));
        this.ended = false;
        this.startSession(target);
        this.seeking = true;
        this.emit('seeking');
        this.emit('timeupdate');
        this.pump();
    }

    positionSamples() {
        if (!this.started) return this.targetSample;
        const pos = this.anchorSample + (this.ctx.currentTime - this.anchorCtx) * this.sampleRate;
        return Math.max(this.anchorSample, Math.min(pos, this.scheduledUntil));
    }

    startSession(sec) {
        this.gen++;
        for (const node of this.active) {
            try { node.onended = null; node.stop(); node.disconnect(); } catch {}
        }
        this.active.clear();
        this.targetSample = Math.round(sec * this.sampleRate);
        this.scheduledUntil = this.targetSample;
        this.started = false;
        this.waiting = false;

        for (const c of this.channels) {
            try { c.session?.decoder.close(); } catch {}
            const sess = {
                next: c.clusterFor(Math.max(0, sec - PREROLL_SEC)),
                segments: [], // [{ start, data }] decoded, not yet scheduled
                cursor: null, // sample just past the decoded audio
                eof: false,
                flushing: false,
            };
            sess.decoder = new AudioDecoder({
                output: (data) => this.onDecoded(c, sess, data),
                error: (e) => this.fail(e),
            });
            sess.decoder.configure({
                codec: 'opus',
                sampleRate: c.head.sampleRate,
                numberOfChannels: c.head.channels,
                description: c.head.description,
            });
            c.session = sess;
        }
    }

    onDecoded(channel, sess, data) {
        if (sess !== channel.session) { data.close(); return; }
        if (data.sampleRate !== this.sampleRate && !this.everReady) {
            // Opus always decodes at 48 kHz whatever rate the header claims;
            // redo the (not yet started) session on the decoder's clock.
            const sec = this.targetSample / this.sampleRate;
            this.sampleRate = data.sampleRate;
            data.close();
            this.startSession(sec);
            this.kick();
            return;
        }
        const frames = data.numberOfFrames;
        const pcm = new Float32Array(frames);
        data.copyTo(pcm, { planeIndex: 0, format: 'f32-planar' });
        // Place the first output by its timestamp (every channel carries the
        // same packet timeline), then lay the rest end to end so there are
        // never gaps or overlaps from millisecond-rounded block times.
        const start = sess.cursor ?? Math.round((data.timestamp * this.sampleRate) / 1e6);
        data.close();
        sess.cursor = start + frames;
        const skip = Math.max(0, this.targetSample - start); // pre-roll before the seek target
        if (skip < frames) {
            sess.segments.push({ start: start + skip, data: skip ? pcm.subarray(skip) : pcm });
        }
        this.kick();
    }

    kick() {
        if (this.kickPending || this.destroyed) return;
        this.kickPending = true;
        setTimeout(() => { this.kickPending = false; this.pump(); }, 0);
    }

    fail(e) {
        if (this.error) return;
        this.error = e instanceof Error ? e : new Error(String(e));
        console.error('Multitrack playback error:', this.error);
        this.rejectReady(this.error);
        this.emit('error');
    }

    /** Sample up to which channel `c` has decoded audio from the session target. */
    frontier(c) {
        const s = c.session;
        return s.cursor == null ? this.targetSample : Math.max(this.targetSample, s.cursor);
    }

    pump() {
        if (this.destroyed || this.error) return;
        const gen = this.gen;
        const sr = this.sampleRate;
        const posSec = this.positionSamples() / sr;

        for (const c of this.channels) {
            const s = c.session;
            // Fetch ahead from where decoding will next need bytes.
            if (!c.fetching && performance.now() >= c.retryAt) {
                let i = s.next;
                while (i < c.clusters.length && c.cache.has(i)) i++;
                if (i < c.clusters.length && c.clusters[i].time < posSec + FETCH_AHEAD_SEC) {
                    c.fetching = true;
                    const count = s.cursor == null ? FIRST_WINDOW_CLUSTERS : WINDOW_CLUSTERS;
                    c.fetchWindow(i, count)
                        .then(() => { c.failures = 0; })
                        .catch((e) => {
                            c.failures++;
                            c.retryAt = performance.now() + 500 * c.failures;
                            if (c.failures >= MAX_FETCH_FAILURES) this.fail(e);
                        })
                        .finally(() => { c.fetching = false; this.kick(); });
                }
            }
            // Feed cached clusters to the decoder, a bounded distance ahead.
            try {
                while (s.next < c.clusters.length
                    && c.cache.has(s.next)
                    && c.clusters[s.next].time < posSec + DECODE_AHEAD_SEC
                    && s.decoder.decodeQueueSize < 64) {
                    for (const [micros, bytes] of parseClusterPackets(c.cache.get(s.next), c.head.timescale)) {
                        s.decoder.decode(new EncodedAudioChunk({ type: 'key', timestamp: micros, data: bytes }));
                    }
                    s.next++;
                }
                if (s.next >= c.clusters.length && !s.flushing) {
                    s.flushing = true;
                    s.decoder.flush()
                        .then(() => { if (c.session === s) { s.eof = true; this.kick(); } })
                        .catch(() => {});
                }
            } catch (e) {
                this.fail(e);
                return;
            }
        }
        if (gen !== this.gen) return;

        // Every channel has to cover a sample before any channel plays it.
        const allEof = this.channels.every((c) => c.session.eof);
        let avail = Infinity;
        for (const c of this.channels) avail = Math.min(avail, this.frontier(c));
        if (allEof) this.endSample = avail;

        if (!this.started) {
            if (avail - this.targetSample >= START_SEC * sr || allEof) {
                this.anchorAt(this.targetSample);
                this.started = true;
                if (this.seeking) {
                    this.seeking = false;
                    this.emit('seeked');
                }
                if (!this.everReady) {
                    this.everReady = true;
                    this.resolveReady();
                    this.emit('canplay');
                }
                this.emit('timeupdate');
            } else {
                return;
            }
        }

        const ahead = (document.hidden ? SCHEDULE_AHEAD_HIDDEN_SEC : SCHEDULE_AHEAD_SEC) * sr;
        while (this.scheduledUntil < avail && this.scheduledUntil - this.positionSamples() < ahead) {
            const len = Math.min(avail - this.scheduledUntil, Math.round(BLOCK_SEC * sr));
            const last = allEof && this.scheduledUntil + len >= avail;
            if (len < MIN_BLOCK_SEC * sr && !last) break;
            // Wait for a full block unless the scheduled audio is running low.
            if (len < BLOCK_SEC * sr && !last && this.scheduledUntil - this.positionSamples() > LOW_WATER_SEC * sr) break;
            const buffers = this.takeBlock(this.scheduledUntil, len);
            let when = this.anchorCtx + (this.scheduledUntil - this.anchorSample) / sr;
            if (when < this.ctx.currentTime + SAFETY_SEC) {
                // Too close to call (or already past, after a slow fetch): a
                // start time that passes mid-loop would start the remaining
                // channels late, out of step. Move the timeline on a moment
                // instead, every channel together.
                this.anchorAt(this.scheduledUntil);
                when = this.anchorCtx;
                if (this.waiting) { this.waiting = false; this.emit('playing'); }
            }
            this.startBlock(buffers, when);
            this.scheduledUntil += len;
        }

        const pos = this.positionSamples();
        if (!this.paused) {
            if (allEof && pos >= this.endSample) {
                this.finish();
                return;
            }
            if (!this.waiting && pos >= this.scheduledUntil && !allEof) {
                this.waiting = true;
                this.emit('waiting');
            }
            // Pumps run on every decoded packet; a media element reports time
            // a few times a second, and wavesurfer animates the cursor itself.
            const now = performance.now();
            if (now - this.lastTimeupdate >= 250) {
                this.lastTimeupdate = now;
                this.emit('timeupdate');
            }
        }
    }

    /** Put timeline sample `sample` at a sample-aligned instant just ahead on the clock. */
    anchorAt(sample) {
        const rate = this.ctx.sampleRate;
        this.anchorSample = sample;
        this.anchorCtx = Math.ceil((this.ctx.currentTime + LEAD_SEC) * rate) / rate;
    }

    /** Cut [from, from+len) out of every channel's decoded audio into AudioBuffers. */
    takeBlock(from, len) {
        const sr = this.sampleRate;
        return this.channels.map((c) => {
            const buf = this.ctx.createBuffer(1, len, sr);
            const out = buf.getChannelData(0);
            const segs = c.session.segments;
            const to = from + len;
            for (const seg of segs) {
                const segEnd = seg.start + seg.data.length;
                if (segEnd <= from || seg.start >= to) continue;
                const a = Math.max(from, seg.start);
                const e = Math.min(to, segEnd);
                out.set(seg.data.subarray(a - seg.start, e - seg.start), a - from);
            }
            while (segs.length && segs[0].start + segs[0].data.length <= to) segs.shift();
            return buf;
        });
    }

    /** Start one block on every channel at the same instant. Kept to a tight loop: all the copying happened in takeBlock. */
    startBlock(buffers, when) {
        buffers.forEach((buf, i) => {
            const node = this.ctx.createBufferSource();
            node.buffer = buf;
            node.connect(this.outputs[i]);
            node.onended = () => { this.active.delete(node); node.disconnect(); };
            node.start(when);
            this.active.add(node);
        });
    }

    finish() {
        this.paused = true;
        this.ended = true;
        this.ctx.suspend().catch(() => {});
        this.emit('timeupdate');
        this.emit('pause');
        this.emit('ended');
    }

    destroy() {
        this.destroyed = true;
        clearInterval(this.pumpTimer);
        for (const node of this.active) {
            try { node.stop(); node.disconnect(); } catch {}
        }
        this.active.clear();
        for (const c of this.channels) {
            try { c.session?.decoder.close(); } catch {}
            c.cache.clear();
        }
        for (const o of this.outputs) {
            try { o.disconnect(); } catch {}
        }
        this.listeners.clear();
    }
}
