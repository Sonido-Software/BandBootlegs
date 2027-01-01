import { computed, onBeforeUnmount, ref } from 'vue';
import { MultitrackPlayer, isMultitrackDecodeSupported } from '@/lib/multitrackPlayer.js';
import { createPlaybackMetrics, errorKind } from '@/lib/playbackMetrics.js';
import { sendReport } from '@/lib/playbackReport.js';

export const BOOST_MAX = 20; // dB

/** What a channel is called until the band names it. */
export const channelLabel = (i, total) => {
    if (total <= 1) return 'Mono';
    if (total === 2) return i === 0 ? 'L' : 'R';
    return `Ch ${i + 1}`;
};

/**
 * The mixer behind a song's page: loads every channel, plays them in step, and
 * runs each through its own gain, pan and meter. The page only draws it.
 *
 * @param {() => object} track  the page's track prop
 */
export function useMixer(track, { send = sendReport } = {}) {
    const isPlaying = ref(false);
    const audioReady = ref(false); // enough is buffered to play
    const currentTime = ref(0);
    const loadError = ref(null);
    const duration = computed(() => track().duration_seconds ?? (audioReady.value ? media.duration : 0) ?? 0);

    // Peak meter levels per channel (0–1, smoothed for fall-off).
    const meterLevels = ref([]);
    let analysers = [];
    let frameId = null;

    // Per-channel mixer state. `levels` is 0–100 (%), `pans` is -100 (L) to 100 (R),
    // `muted` toggles each channel, `soloed` solos channels (when any channel is
    // soloed, non-soloed channels are silenced), `labels` are user-supplied names.
    const levels = ref([]);
    const pans = ref([]);
    const muted = ref([]);
    const soloed = ref([]);
    // Per-channel preamp trim in dB (0, 5, 10, 15, 20). Click cycles in 5 dB steps;
    // applied before the fader so a quiet recording can be lifted into a range
    // where 0–100% of the fader actually does something useful.
    const boosts = ref([]);
    const labels = ref([]);
    const mixerUnavailable = ref(false);

    // Convert dB to a linear gain multiplier: 0 dB -> 1, +6 dB -> ~2, +20 dB -> 10.
    const dbToLinear = (db) => Math.pow(10, (db || 0) / 20);

    let media = null; // what plays: the decoded player, or the first <audio>
    let audioCtx = null;
    // Normal path: MultitrackPlayer decodes every channel itself and schedules
    // them on one audio clock, so channels are sample-aligned (see
    // lib/multitrackPlayer.js). It has the parts of a media element used here.
    let player = null;
    // Fallback where WebCodecs can't decode Opus: one <audio> per channel, each
    // feeding its own Web Audio lane. Element 0 is the playhead: its
    // play/pause/seek events broadcast to the other N-1 elements, with a drift watchdog nudging stragglers back. Only holds the
    // channels to ~15 ms, since each element buffers its output separately.
    let audioEls = [];
    let gainNodes = [];
    let panners = [];
    let syncWatchdog = null;
    // Hysteresis: start correcting a follower past 15 ms (mics on one source
    // audibly flam well before 50 ms), then keep slewing until it's within 3 ms,
    // so a correction never parks a channel just under the trigger.
    const SYNC_START_SECONDS = 0.015;
    const SYNC_DONE_SECONDS = 0.003;
    const SYNC_INTERVAL_MS = 200;
    // Right after a play or seek the followers re-buffer and start late. The user
    // just caused a gap anyway, so snap them during this window instead of
    // slewing for seconds.
    const SETTLE_MS = 1500;
    let settleUntil = 0;
    const slewing = new Set();
    // Beyond this a follower has stalled or jumped, not merely drifted — slewing
    // would take too long, so we snap once. Below it we correct with a gentle,
    // pitch-preserved playbackRate nudge instead of a seek (a seek re-buffers and
    // clicks on mobile, which is what made playback there sound like it couldn't
    // keep up).
    const HARD_RESYNC_SECONDS = 0.35;
    const MAX_RATE_NUDGE = 0.06; // cap the slew at ±6% so the time-stretch stays subtle

    const channelCount = () => track().channels_count ?? 0;

    let engine = null; // 'decoded' (the normal path) or 'elements' (the fallback)
    let fallbackReason = null;
    let pausedByUs = false; // so a call or another app taking over stands out
    const metrics = createPlaybackMetrics({
        player: 'mixer',
        send,
        about: () => ({
            song_id: track().id,
            show_id: track().event_id,
            song_seconds: track().duration_seconds,
            channels: channelCount(),
            engine,
            fallback_reason: fallbackReason,
        }),
    });

    // Peaks envelope per channel, fetched from object storage.
    const peaksChannels = ref(null);

    // Build one Web Audio lane per channel: source → gain → panner →
    // destination, plus an analyser tap on the gain output for the peak meter.
    // Every channel is already mono (it has its own Opus file), so no
    // ChannelSplitter is needed — N independent sources sum at the destination.
    // The source is the decoded player's per-channel output, or (fallback) a
    // MediaElementSource for that channel's <audio>.
    //
    // Routing CORS-tainted media elements through Web Audio would silently mute
    // them, so we skip the graph entirely if the source can't be read off-origin
    // and let each element play "raw" without per-channel control.
    const setupMixer = (makeSource, channels, corsOk) => {
        const Ctx = window.AudioContext || window.webkitAudioContext;

        if (!Ctx || channels < 1 || !corsOk) {
            mixerUnavailable.value = true;
            return;
        }

        try {
            audioCtx ??= new Ctx();

            for (let i = 0; i < channels; i++) {
                const source = makeSource(i);

                const gain = audioCtx.createGain();
                gain.gain.value = 1;

                const panner = audioCtx.createStereoPanner();
                panner.pan.value = 0;

                // Post-fader peak meter tap. Small FFT — we only need time-domain
                // peak, not a spectrum, so 256 samples is plenty and cheap.
                const analyser = audioCtx.createAnalyser();
                analyser.fftSize = 256;
                analyser.smoothingTimeConstant = 0;

                source.connect(gain);
                gain.connect(panner);
                gain.connect(analyser);
                panner.connect(audioCtx.destination);

                gainNodes.push(gain);
                panners.push(panner);
                analysers.push(analyser);
            }

            meterLevels.value = Array.from({ length: channels }, () => 0);

            // Seed from a saved default mix when present (the owner's saved
            // levels/pans/mutes are persisted on the track and apply to shared
            // viewers too). Anything past the saved length falls back to the
            // unity defaults so a re-encoded source with extra channels still loads.
            const saved = track().default_mix ?? null;
            levels.value = Array.from({ length: channels }, (_, i) => saved?.[i]?.level ?? 100);
            pans.value = Array.from({ length: channels }, (_, i) => saved?.[i]?.pan ?? 0);
            muted.value = Array.from({ length: channels }, (_, i) => !!saved?.[i]?.muted);
            soloed.value = Array.from({ length: channels }, (_, i) => !!saved?.[i]?.solo);
            boosts.value = Array.from({ length: channels }, (_, i) => Number(saved?.[i]?.boost ?? 0));
            labels.value = Array.from({ length: channels }, (_, i) => track().channel_labels?.[i] ?? '');

            // Push the seeded state into the audio graph directly (instantaneous,
            // pre-playback) so the first playback already reflects the saved mix.
            const anySolo = soloed.value.some(Boolean);
            for (let i = 0; i < channels; i++) {
                const audible = (!anySolo || soloed.value[i]) && !muted.value[i];
                const trim = dbToLinear(boosts.value[i]);
                gainNodes[i].gain.value = audible ? (levels.value[i] / 100) * trim : 0;
                panners[i].pan.value = pans.value[i] / 100;
            }
        } catch (e) {
            // A tainted (cross-origin) media source throws here; fall back to plain
            // playback without per-channel control.
            mixerUnavailable.value = true;
        }
    };

    // A channel plays when (no channel is soloed OR this channel is soloed) AND it
    // isn't muted. Solo overrides other channels' levels, not this channel's mute.
    const channelAudible = (i) => {
        const anySolo = soloed.value.some(Boolean);
        return (!anySolo || soloed.value[i]) && !muted.value[i];
    };

    // The server's stereo version repeats this math: app/Support/StereoMix.php.
    const applyGain = (i) => {
        const node = gainNodes[i];
        if (!node || !audioCtx) return;
        const trim = dbToLinear(boosts.value[i]);
        const value = channelAudible(i) ? (levels.value[i] / 100) * trim : 0;
        node.gain.setTargetAtTime(value, audioCtx.currentTime, 0.015);
    };

    const adjustBoost = (i, delta) => {
        const next = Math.max(0, Math.min(BOOST_MAX, (boosts.value[i] || 0) + delta));
        if (next === boosts.value[i]) return;
        boosts.value[i] = next;
        applyGain(i);
    };

    // Auto-level the channels. Reads the cached peaks envelope (one [max, min,
    // max, min, …] list per channel) to estimate each channel's loudness, then
    // brings the quieter ones up to match the loudest by splitting the needed gain
    // between the 5 dB-stepped trim and the 0–100 % fader. Mute/solo/pan are left
    // alone — this only equalises levels.
    const automixApplied = ref(false);
    let beforeAutomix = [];
    const automixAvailable = computed(() => {
        return !!peaksChannels.value
            && peaksChannels.value.length === channelCount()
            && channelCount() >= 2;
    });

    const channelLoudness = (envelope) => {
        if (!envelope?.length) return 0;
        let sum = 0;
        for (let i = 0; i < envelope.length; i++) sum += Math.abs(envelope[i]);
        return sum / envelope.length;
    };

    const runAutomix = () => {
        if (!automixAvailable.value || !gainNodes.length) return;

        const loudness = peaksChannels.value.map(channelLoudness);
        const target = Math.max(...loudness);
        if (target <= 0) return; // every channel is silent — nothing to do
        beforeAutomix = currentMix();

        const channels = channelCount();
        for (let i = 0; i < channels; i++) {
            const L = loudness[i];
            if (L <= 0) {
                // Silent stays silent — bumping the fader would just amplify hiss.
                levels.value[i] = 0;
                boosts.value[i] = 0;
                continue;
            }
            const ratio = target / L; // ≥ 1; how much lift this channel needs
            const gainDb = 20 * Math.log10(ratio);
            // Snap to the nearest 5 dB trim step that doesn't overshoot, then fill
            // the remainder with the fader (which can't go above unity gain).
            const trim = Math.max(0, Math.min(BOOST_MAX, Math.floor(gainDb / 5) * 5));
            const remaining = ratio / dbToLinear(trim); // typically ≤ ~1.78
            const fader = Math.max(0, Math.min(100, Math.round(remaining * 100)));
            boosts.value[i] = trim;
            levels.value[i] = fader;
        }

        applyAllGains();
        automixApplied.value = true;
    };

    const resetAutomix = () => {
        beforeAutomix.forEach(({ level, boost }, i) => {
            levels.value[i] = level;
            boosts.value[i] = boost;
        });
        applyAllGains();
        automixApplied.value = false;
    };

    // Flipping any channel's solo changes which other channels are audible, so
    // re-apply gain on the whole strip.
    const applyAllGains = () => {
        for (let i = 0; i < gainNodes.length; i++) applyGain(i);
    };

    const toggleMute = (i) => {
        muted.value[i] = !muted.value[i];
        applyGain(i);
    };

    const toggleSolo = (i) => {
        soloed.value[i] = !soloed.value[i];
        applyAllGains();
    };

    const meterBuffers = [];
    const readMeters = () => {
        while (meterBuffers.length < analysers.length) {
            meterBuffers.push(new Float32Array(analysers[meterBuffers.length].fftSize));
        }
        meterLevels.value = analysers.map((analyser, i) => {
            const buf = meterBuffers[i];
            analyser.getFloatTimeDomainData(buf);
            let peak = 0;
            for (let j = 0; j < buf.length; j++) peak = Math.max(peak, Math.abs(buf[j]));
            // Fast attack, slow release for VU-meter feel.
            const level = Math.max(peak, (meterLevels.value[i] ?? 0) * 0.88);
            return level < 0.0005 ? 0 : level;
        });
    };

    // The playhead and the meters move every frame, and only while playing.
    const tick = () => {
        currentTime.value = media.currentTime;
        metrics.time(media.currentTime);
        readMeters();
        frameId = requestAnimationFrame(tick);
    };
    const stopTicking = () => {
        cancelAnimationFrame(frameId);
        frameId = null;
        // Let the bars fall to zero so they don't freeze at their last value.
        meterLevels.value = meterLevels.value.map(() => 0);
    };

    const applyPan = (i) => {
        const node = panners[i];
        if (!node || !audioCtx) return;
        node.pan.setTargetAtTime(pans.value[i] / 100, audioCtx.currentTime, 0.01);
    };

    const resetPan = (i) => {
        pans.value[i] = 0;
        applyPan(i);
    };

    // Whether the per-channel streams are readable from this origin. Same-origin
    // routes always are; an off-origin presigned URL (R2/S3) depends on the
    // bucket's CORS. Probing channel 0 is enough — every channel rides the same
    // bucket policy.
    const streamReachable = async () => {
        if (track().stream_cross_origin !== 'anonymous') return true;
        const url = track().channels?.[0]?.stream_url;
        if (!url) return false;
        try {
            const res = await fetch(url, { headers: { Range: 'bytes=0-0' } });
            return res.ok || res.status === 206;
        } catch {
            return false; // CORS-blocked or unreachable
        }
    };

    /**
     * Fetch one peaks JSON per channel in parallel and return
     * them in channel-index order, as flat [max, min, …] arrays. Any channel that fails
     * loads as an empty array so the waveform draws a flat line rather than
     * blowing up the whole page (regenerate path: `tracks:reprocess`).
     *
     * @returns {Promise<number[][]>}  one envelope per channel, possibly empty
     */
    const loadPeaks = async () => {
        const list = track().channels ?? [];
        if (list.length === 0) return [];

        const credentials = track().stream_cross_origin === 'anonymous' ? 'omit' : 'include';

        const fetchOne = async (channel) => {
            if (!channel?.peaks_url) return [];
            try {
                const res = await fetch(channel.peaks_url, { credentials });
                if (!res.ok) return [];
                const body = await res.json();
                return Array.isArray(body?.peaks) ? body.peaks : [];
            } catch {
                return [];
            }
        };

        return Promise.all(list.map(fetchOne));
    };

    let started = false;
    let unmounted = false;

    const start = async () => {
        if (started) return;
        started = true; // guard the await window against a second trigger
        metrics.loading();

        const channels = channelCount();
        const channelMeta = track().channels ?? [];
        if (channels === 0 || channelMeta.length !== channels) {
            loadError.value = 'No channel streams available for this song.';
            metrics.fail();
            return;
        }

        // Pull peaks for every channel in parallel with the CORS probe and the
        // decoded player's first fetch. The probe gates whether the fallback can
        // route audio through Web Audio at all (a tainted MediaElementSource
        // silently mutes).
        loadPeaks().then((envelopes) => { peaksChannels.value = envelopes; });
        const [corsOk, decoded] = await Promise.all([streamReachable(), loadDecodedPlayer(channelMeta)]);

        if (unmounted) {
            decoded?.destroy();
            decoded?.ctx.close();
            return;
        }
        player = decoded;
        if (!player) createFallbackElements(channelMeta, corsOk);
        media = player ?? audioEls[0];
        engine = player ? 'decoded' : 'elements';

        media.addEventListener('play', () => {
            isPlaying.value = true;
            audioCtx?.resume();
            if (!frameId) tick();
        });
        for (const event of ['pause', 'ended']) {
            media.addEventListener(event, () => { isPlaying.value = false; stopTicking(); });
        }
        media.addEventListener('timeupdate', () => { currentTime.value = media.currentTime; metrics.time(media.currentTime); });
        media.addEventListener('error', () => {
            loadError.value = media.error?.message || 'The audio could not be read.';
            metrics.fail(media.error);
        });
        media.addEventListener('playing', metrics.playing);
        media.addEventListener('waiting', () => metrics.waiting(media.seeking));
        media.addEventListener('seeking', metrics.seeking);
        media.addEventListener('pause', () => {
            if (media.paused && !media.ended) metrics.paused(pausedByUs); // both players also pause at the end
            pausedByUs = false;
        });
        media.addEventListener('ended', () => metrics.end('finished'));

        if (player) {
            setupMixer((i) => player.outputs[i], channels, true);
            audioReady.value = true; // load() resolved: the opening is decoded
            metrics.ready();
            // A phone call stops the audio clock without a word to the player.
            audioCtx.addEventListener('statechange', () => {
                if (media.paused) return;
                if (audioCtx.state === 'running') metrics.playing();
                if (audioCtx.state === 'interrupted') metrics.paused(false);
            });
        } else {
            media.addEventListener('canplay', () => { audioReady.value = true; metrics.ready(); });
            setupMixer((i) => audioCtx.createMediaElementSource(audioEls[i]), channels, corsOk);
            bindChannelSync();
        }
    };

    // Build the sample-locked player, or null when this browser can't decode Opus
    // or the streams can't be range-fetched and parsed, in which case the caller
    // falls back to <audio> elements. Owns creating the AudioContext, at Opus's
    // native 48 kHz so decoded blocks play without per-block resampling.
    const loadDecodedPlayer = async (channelMeta) => {
        const Ctx = window.AudioContext || window.webkitAudioContext;
        if (!Ctx || !(await isMultitrackDecodeSupported())) {
            fallbackReason = Ctx ? 'unsupported' : 'no_web_audio';
            return null;
        }

        // iOS treats Web Audio as "ambient" and the ringer switch silences it;
        // claim a playback session like a music app.
        if (navigator.audioSession) navigator.audioSession.type = 'playback';

        let ctx;
        try {
            ctx = new Ctx({ sampleRate: 48000 });
        } catch {
            ctx = new Ctx();
        }
        const candidate = new MultitrackPlayer({
            ctx,
            urls: channelMeta.map((c) => c.stream_url),
            credentials: track().stream_cross_origin === 'anonymous' ? 'omit' : 'include',
            duration: track().duration_seconds ?? undefined,
        });
        try {
            await candidate.load();
        } catch (e) {
            console.warn('Falling back to <audio> playback:', e);
            fallbackReason = errorKind(e);
            candidate.destroy();
            ctx.close();
            return null;
        }
        if (unmounted) {
            candidate.destroy();
            ctx.close();
            return null;
        }
        audioCtx = ctx;
        return candidate;
    };

    const createFallbackElements = (channelMeta, corsOk) => {
        // One <audio> per channel. Element 0 is the playhead, and its play/pause/seeking events
        // are mirrored onto the rest in the watchdog setup below. All elements
        // share an AudioContext built once by setupMixer().
        audioEls = channelMeta.map((channel) => {
            const audio = new Audio();
            // Buffer ahead instead of waiting for the play tap: on mobile, N streams
            // racing to download the instant you hit play is what starves the
            // followers and makes them stutter. 'auto' lets each lane fill early.
            audio.preload = 'auto';
            // Keep pitch constant when the drift watchdog (or the user's speed
            // control) nudges playbackRate, so a slewing channel time-stretches
            // rather than detuning against the others.
            audio.preservesPitch = true;
            if ('webkitPreservesPitch' in audio) audio.webkitPreservesPitch = true;
            if ('mozPreservesPitch' in audio) audio.mozPreservesPitch = true;
            if (corsOk) audio.crossOrigin = track().stream_cross_origin;
            audio.src = channel.stream_url;
            return audio;
        });
    };

    /**
     * Mirror the playhead element's transport onto the rest, and start a soft
     * watchdog that snaps any straggler back to the playhead if drift exceeds the
     * threshold. The sync-test page measured drift well below this threshold on
     * Chrome, so the watchdog is mostly insurance — but the per-event sync is the
     * actual mechanism that keeps the channels lined up across user actions.
     */
    const bindChannelSync = () => {
        if (audioEls.length <= 1) return;
        const [primary, ...followers] = audioEls;

        primary.addEventListener('play', () => {
            settleUntil = performance.now() + SETTLE_MS;
            for (const el of followers) {
                try {
                    // Only seek when actually apart: assigning currentTime always
                    // re-buffers, which made every follower start behind the primary.
                    if (Math.abs(el.currentTime - primary.currentTime) > SYNC_DONE_SECONDS) {
                        el.currentTime = primary.currentTime;
                    }
                    el.play().catch(() => {});
                } catch {}
            }
            if (!syncWatchdog) syncWatchdog = setInterval(driftCheck, SYNC_INTERVAL_MS);
        });
        primary.addEventListener('pause', () => {
            for (const el of followers) { try { el.pause(); } catch {} }
            clearInterval(syncWatchdog);
            syncWatchdog = null;
            // Paused followers can stop a few ms apart; line them up for the next play.
            for (const el of followers) { try { el.currentTime = primary.currentTime; } catch {} }
        });
        primary.addEventListener('seeking', () => {
            settleUntil = performance.now() + SETTLE_MS;
            for (const el of followers) { try { el.currentTime = primary.currentTime; } catch {} }
        });
        primary.addEventListener('ratechange', () => {
            for (const el of followers) { try { el.playbackRate = primary.playbackRate; } catch {} }
        });
        primary.addEventListener('ended', () => {
            clearInterval(syncWatchdog);
            syncWatchdog = null;
        });
    };

    const driftCheck = () => {
        if (audioEls.length <= 1) return;
        const primary = audioEls[0];
        const ref = primary.currentTime;
        const base = primary.playbackRate || 1;
        // While the primary itself is seeking or buffering its clock isn't a
        // trustworthy reference; wait for it.
        if (primary.seeking || primary.paused) return;
        const settling = performance.now() < settleUntil;
        for (let i = 1; i < audioEls.length; i++) {
            const el = audioEls[i];
            if (el.paused || el.ended || el.seeking) continue; // the event handlers own these
            const drift = el.currentTime - ref; // + = running ahead, − = lagging
            const ad = Math.abs(drift);
            if (ad > HARD_RESYNC_SECONDS || (settling && ad > SYNC_START_SECONDS)) {
                // A stall or jump slipped through (or we're just after a play/seek):
                // a nudge can't close this in time.
                try { el.currentTime = ref; } catch {}
                if (el.playbackRate !== base) el.playbackRate = base;
                if (!settling) metrics.count('snaps'); // right after a play or seek it's expected
                slewing.delete(i);
            } else if (ad > SYNC_START_SECONDS || (slewing.has(i) && ad > SYNC_DONE_SECONDS)) {
                // Slew back gently: ahead → slow down, behind → speed up. With
                // preservesPitch on (set at creation) this time-stretches rather
                // than detuning, so it's inaudible — and unlike a seek it never
                // re-buffers. Proportional to the gap (closing ~40% of it per tick,
                // so it can't overshoot), clamped to MAX_RATE_NUDGE.
                const k = Math.min(MAX_RATE_NUDGE, ad * 2);
                const rate = drift > 0 ? base * (1 - k) : base * (1 + k);
                if (Math.abs(el.playbackRate - rate) > 0.0005) el.playbackRate = rate;
                if (!slewing.has(i)) metrics.count('nudges');
                slewing.add(i);
            } else {
                slewing.delete(i);
                if (Math.abs(el.playbackRate - base) > 0.0005) {
                    el.playbackRate = base; // back in sync — restore the user's chosen speed
                }
            }
        }
    };

    const pause = () => {
        if (!media || media.paused) return;
        pausedByUs = true;
        media.pause();
    };
    /** The set player's bar starts: this play is over, not paused. */
    const yieldTo = () => {
        metrics.stop();
        pause();
    };
    const togglePlay = () => {
        if (!audioReady.value) return;
        if (isPlaying.value) return pause();
        // Both inside the tap: phones refuse sound started any later.
        audioCtx?.resume();
        metrics.resume(media.ended || media.currentTime === 0);
        media.play()?.catch?.((e) => { if (e?.name === 'NotAllowedError') metrics.end('blocked'); });
    };

    const seek = (seconds) => {
        if (!audioReady.value) return;
        const to = Math.max(0, Math.min(duration.value, seconds));
        media.currentTime = to;
        currentTime.value = to;
    };

    /** Load a saved mix ([{ level, pan, muted, solo, boost }]) onto the live channels. */
    const applyMix = (mix) => {
        for (let i = 0; i < channelCount(); i++) {
            const entry = mix[i];
            if (!entry) continue;
            levels.value[i] = entry.level ?? 100;
            pans.value[i] = entry.pan ?? 0;
            muted.value[i] = !!entry.muted;
            soloed.value[i] = !!entry.solo;
            boosts.value[i] = Number(entry.boost ?? 0);
            applyPan(i);
        }
        applyAllGains();
    };

    const currentMix = () => levels.value.map((lvl, i) => ({
        level: lvl,
        pan: pans.value[i] ?? 0,
        muted: !!muted.value[i],
        solo: !!soloed.value[i],
        boost: boosts.value[i] ?? 0,
    }));

    onBeforeUnmount(() => {
        unmounted = true;
        metrics.dispose();
        cancelAnimationFrame(frameId);
        clearInterval(syncWatchdog);
        player?.destroy();
        // Clear src so the browser releases the decoders.
        for (const el of audioEls) {
            try { el.pause(); el.removeAttribute('src'); el.load(); } catch {}
        }
        audioCtx?.close();
    });

    return {
        // Per channel
        levels, pans, muted, soloed, boosts, labels, meterLevels, peaksChannels,
        channelAudible, applyGain, applyPan, resetPan, adjustBoost, toggleMute, toggleSolo,
        // Whole mix
        currentMix, applyMix, automixAvailable, automixApplied, runAutomix, resetAutomix, mixerUnavailable,
        // Playing
        start, audioReady, loadError, isPlaying, currentTime, duration, togglePlay, yieldTo, seek,
    };
}
