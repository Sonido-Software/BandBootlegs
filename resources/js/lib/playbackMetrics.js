// Follows one player and reports how each play went: `playback_started` when a
// song is asked for, `playback_ended` when it's over, and for the mixer
// `mixer_loaded`. Start and end go separately, because a phone can close a page
// in the background without a word: that play is a start without an ending.
// The players only say what happens; everything is worked out here.

// A bigger step between two time updates is a jump, not listening.
const MAX_STEP_SEC = 5;

const MEDIA_ERRORS = { 1: 'aborted', 2: 'network', 3: 'decode', 4: 'load_failed' };

/** A short code for an error. Never its message: that can hold a song's address. */
export const errorKind = (e) => {
    if (!e) return 'other';
    if (!e.name) return MEDIA_ERRORS[e.code] ?? 'other'; // a media element's error
    const message = String(e.message);
    const status = /fetch failed \((\d{3})\)/.exec(message);
    if (status) return `http_${status[1]}`;
    if (/^Timed out/.test(message)) return 'timeout';
    if (e.name === 'TypeError' || e.name === 'NetworkError' || e.name === 'AbortError') return 'network';
    if (/WebM|Cues|codec|sample rates/.test(message)) return 'bad_file';
    if (e.name === 'EncodingError' || e.name === 'NotSupportedError' || e.name === 'DataError') return 'decode';
    return 'other';
};

const seconds = (ms) => Math.round(ms / 10) / 100;

/**
 * @param {object} options
 * @param {'bar'|'mixer'} options.player
 * @param {(event: string, properties: object) => void} options.send
 * @param {() => object} options.about  the song now, by number: { song_id, show_id, song_seconds, … }
 */
export function createPlaybackMetrics({ player, send, about, now = () => performance.now(), page = document, view = window }) {
    let play = null;
    let loadingSince = null;

    const hidden = () => page.visibilityState === 'hidden';

    // --- one play ---
    const begin = (trigger) => {
        end('skipped');
        play = {
            about: { ...about(), player, trigger, play_id: `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}` },
            askedAt: now(), wait: null, sounded: false,
            position: null, heard: 0,
            stalls: 0, stalledAt: null, stalledMs: 0,
            error: null, retries: 0, retryWorked: false,
            paused: false, outsidePauses: 0, wasHidden: hidden(),
            nudges: 0, snaps: 0,
        };
        send('playback_started', { ...play.about, started_hidden: hidden() });
    };

    const end = (ending) => {
        if (!play) return;
        const p = play;
        play = null;
        const stalledAtEnd = p.stalledAt != null;
        if (stalledAtEnd) p.stalledMs += now() - p.stalledAt;
        send('playback_ended', {
            ...p.about,
            ending,
            heard_sound: p.sounded,
            wait_seconds: p.wait == null ? null : seconds(p.wait),
            gave_up_after_seconds: p.sounded ? null : seconds(now() - p.askedAt),
            seconds_heard: Math.round(p.heard),
            stalls: p.stalls,
            stalled_seconds: seconds(p.stalledMs),
            stalled_at_end: stalledAtEnd,
            error: p.error,
            retries: p.retries,
            retry_worked: p.retries ? p.retryWorked : null,
            outside_pauses: p.outsidePauses,
            was_hidden: p.wasHidden || hidden(),
            ended_hidden: hidden(),
            ...(player === 'mixer' ? { nudges: p.nudges, snaps: p.snaps } : {}),
        });
    };

    const sound = () => {
        if (play.sounded) return;
        play.sounded = true;
        play.wait = now() - play.askedAt;
    };

    const stall = () => {
        if (!play.sounded || play.paused || play.stalledAt != null) return;
        play.stalls++;
        play.stalledAt = now();
    };

    const flowing = () => {
        if (play.stalledAt == null) return;
        play.stalledMs += now() - play.stalledAt;
        play.stalledAt = null;
    };

    // --- opening the mixer ---
    const loaded = (result, error = null) => {
        if (loadingSince == null) return;
        const took = seconds(now() - loadingSince);
        loadingSince = null;
        send('mixer_loaded', {
            ...about(), player, result, error, was_hidden: hidden(),
            ...(result === 'ready' ? { ready_seconds: took } : { gave_up_after_seconds: took }),
        });
    };

    // --- the page ---
    const stop = () => { if (play) end(play.paused ? 'paused' : 'left'); };

    const leave = () => {
        loaded('left');
        stop();
    };

    const onVisibility = () => {
        if (!play || !hidden()) return;
        play.wasHidden = true;
        // This may be the last the page hears. If the song is resumed after all,
        // that's a new play.
        if (play.paused) end('paused');
    };

    // Metrics must never get in the way of the music.
    const safe = (fn) => (...args) => { try { fn(...args); } catch { /* lose the report */ } };
    const onLeave = safe(leave);
    const onVisible = safe(onVisibility);
    view.addEventListener('pagehide', onLeave);
    page.addEventListener('visibilitychange', onVisible);

    return {
        /** A song was picked ('tap'), or follows the one before by itself ('auto'). */
        begin: safe(begin),
        /** Play was pressed on a song that may already be under way. */
        resume: safe((fromStart) => {
            if (!play) return begin(fromStart ? 'tap' : 'resume');
            // The time it sat paused isn't time spent waiting for sound.
            if (!play.sounded) play.askedAt = now();
            play.paused = false;
        }),
        /** Sound comes out: the first time, after a stall, or because the phone resumed it. */
        playing: safe(() => {
            if (!play) {
                begin('resume');
                play.sounded = true; // nobody asked, so there was no wait
            }
            play.paused = false;
            sound();
            flowing();
            if (play.retries) play.retryWorked = true;
        }),
        waiting: safe((seeking = false) => { if (play && !seeking) stall(); }),
        seeking: safe(() => {
            if (!play) return;
            play.position = null;
            // Another try at a failed song goes back to its place, still without sound.
            if (!play.retries || play.retryWorked) flowing();
        }),
        time: safe((position) => {
            if (!play) return;
            const step = play.position == null ? 0 : position - play.position;
            play.position = position;
            if (step <= 0 || step > MAX_STEP_SEC) return;
            play.heard += step;
            sound(); // the mixer's own player doesn't announce its first sound
        }),
        /** `ours`: one of our buttons did it, rather than a call or another app. */
        paused: safe((ours) => {
            if (!play) return;
            flowing();
            play.paused = true;
            if (!ours) play.outsidePauses++;
            if (hidden()) end('paused');
        }),
        /** The song failed and is being asked for again. The music stops meanwhile. */
        retry: safe((error) => {
            if (!play) return;
            play.error = errorKind(error);
            play.retries++;
            play.retryWorked = false;
            stall();
        }),
        fail: safe((error) => {
            const kind = errorKind(error);
            loaded('failed', kind);
            if (!play) return;
            play.error = kind;
            end('failed');
        }),
        end: safe(end),
        leave: onLeave,
        /** The other player took over. The page stays, so a mixer may still be loading. */
        stop: safe(stop),
        /** A channel was pulled back in time: 'nudges' or 'snaps'. */
        count: safe((what) => { if (play) play[what]++; }),
        loading: safe(() => { loadingSince = now(); }),
        ready: safe(() => loaded('ready')),
        dispose: safe(() => {
            leave();
            view.removeEventListener('pagehide', onLeave);
            page.removeEventListener('visibilitychange', onVisible);
        }),
    };
}
