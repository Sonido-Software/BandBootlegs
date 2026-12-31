import { reactive, computed } from 'vue';
import { createPlaybackMetrics } from '@/lib/playbackMetrics';
import { sendReport } from '@/lib/playbackReport';

// Plays songs' stereo versions, one after the other. It lives outside any page
// (app.js mounts its bar next to the Inertia page), so music carries on as the
// listener moves around. One <audio> element is reused for every song: phones
// only let the next song start by itself on an element a tap has unlocked.

// "Previous" restarts the song once it's this far in.
const RESTART_AFTER_SEC = 3;

/**
 * @typedef {{ id: number, name: string, number: number, total: number, duration: number|null,
 *             url: string, peaks: number[], mixerUrl: string }} QueuedSong
 */

/**
 * The songs of a set that can play in place. The others have no stereo version
 * yet; they keep their number, so "Song 5 of 14" is the set's count.
 *
 * @returns {QueuedSong[]}
 */
export const playable = (tracks) => tracks
    .map((t, i) => ({
        id: t.id,
        name: t.name,
        number: i + 1,
        total: tracks.length,
        duration: t.duration_seconds,
        url: t.mix?.url,
        peaks: t.mix?.peaks ?? [],
        mixerUrl: t.show_url,
    }))
    .filter((song) => song.url);

export function createSetPlayer({ createAudio = () => new Audio(), mediaSession = globalThis.navigator?.mediaSession, send = sendReport } = {}) {
    const state = reactive({
        source: null, // which set is playing, e.g. "event-12"
        artist: '',
        queue: [],
        song: null,
        playing: false,
        time: 0,
        duration: 0,
        failed: false,
    });

    let audio = null;
    let retried = false;
    let showId = null;
    let pausedByUs = false; // so a call or another app taking over stands out

    const metrics = createPlaybackMetrics({
        player: 'bar',
        send,
        about: () => ({ song_id: state.song.id, show_id: showId, song_seconds: state.duration }),
    });

    const index = () => state.queue.findIndex((s) => s.id === state.song?.id);
    const nextSong = computed(() => (state.song ? state.queue[index() + 1] ?? null : null));
    const previousSong = computed(() => (state.song && index() > 0 ? state.queue[index() - 1] : null));

    const element = () => {
        if (audio) return audio;
        audio = createAudio();
        audio.preload = 'auto';
        audio.addEventListener('timeupdate', () => {
            if (!state.song) return;
            state.time = audio.currentTime;
            metrics.time(audio.currentTime);
        });
        audio.addEventListener('durationchange', () => {
            if (Number.isFinite(audio.duration) && audio.duration > 0) state.duration = audio.duration;
        });
        audio.addEventListener('play', () => { state.playing = true; });
        audio.addEventListener('pause', () => {
            state.playing = false;
            // Browsers also pause at the end, and a new song may have started since.
            if (audio.paused && !audio.ended) metrics.paused(pausedByUs);
            pausedByUs = false;
        });
        audio.addEventListener('playing', () => { retried = false; state.failed = false; metrics.playing(); });
        audio.addEventListener('waiting', () => metrics.waiting(audio.seeking));
        audio.addEventListener('seeking', metrics.seeking);
        audio.addEventListener('ended', onEnded);
        audio.addEventListener('error', onError);
        return audio;
    };

    const start = () => {
        // Rejected when the browser wants a tap first, or a newer load replaced this one.
        element().play()?.catch?.((e) => {
            if (element().paused) state.playing = false;
            if (e?.name === 'NotAllowedError') metrics.end('blocked');
        });
    };

    // Pressing play on the song that's already there.
    const resume = () => {
        metrics.resume(state.time === 0);
        start();
    };

    /** `trigger` says why a new play begins; none for another try at the same one. */
    const load = (song, { at = 0, play = true, trigger = 'tap' } = {}) => {
        const el = element();
        state.song = song;
        state.time = at;
        state.duration = song.duration ?? 0;
        state.failed = false;
        if (trigger) metrics.begin(trigger);
        el.src = song.url;
        if (at) el.currentTime = at;
        if (play) start();
        describe();
    };

    const onEnded = () => {
        metrics.end('finished');
        if (nextSong.value) return load(nextSong.value, { trigger: 'auto' });
        // End of the set: stay on the last song, ready to go again.
        state.playing = false;
        seek(0);
    };

    const onError = () => {
        // Unloading the element in stop() reports an error too.
        if (!state.song) return;
        // A signed address runs out, and a new mix replaces the file: asking the
        // app for the song again fixes both. Once; then it really is gone.
        const wasPlaying = state.playing;
        if (!retried) {
            retried = true;
            metrics.retry(audio.error);
            const current = state.queue.find((s) => s.id === state.song.id) ?? state.song;
            return load(current, { at: state.time, play: wasPlaying, trigger: null });
        }
        metrics.fail(audio.error);
        state.playing = false;
        state.failed = true;
    };

    const describe = () => {
        if (!mediaSession || typeof MediaMetadata === 'undefined') return;
        mediaSession.metadata = new MediaMetadata({ title: state.song.name, artist: state.artist });
        const on = (action, fn) => { try { mediaSession.setActionHandler(action, fn); } catch { /* not every browser has every action */ } };
        on('play', resume);
        on('pause', pause);
        on('previoustrack', previous);
        on('nexttrack', nextSong.value ? next : null);
        on('seekto', (e) => seek(e.seekTime));
    };

    /** Play a set from the given song, or from its first one. */
    const play = ({ source, artist = '', songs, event = null }, id = null) => {
        const song = id == null ? songs[0] : songs.find((s) => s.id === id);
        if (!song) return;
        retried = false;
        showId = event;
        Object.assign(state, { source, artist, queue: songs });
        load(song);
    };

    /** The set changed on its page (a new order, a song ready): follow it without a break in the music. */
    const sync = (source, songs) => {
        if (state.source !== source) return;
        state.queue = songs;
        state.song = songs.find((s) => s.id === state.song.id) ?? state.song;
    };

    const pause = () => {
        if (!audio || audio.paused) return;
        pausedByUs = true;
        audio.pause();
    };

    const toggle = () => {
        if (!state.song) return;
        if (state.playing) return pause();
        if (state.failed) {
            retried = false;
            return load(state.song, { at: state.time });
        }
        resume();
    };

    const next = () => { if (nextSong.value) { retried = false; load(nextSong.value); } };

    const previous = () => {
        if (state.time > RESTART_AFTER_SEC || !previousSong.value) return seek(0);
        retried = false;
        load(previousSong.value);
    };

    const seek = (seconds) => {
        if (!state.song) return;
        const to = Math.min(Math.max(0, seconds), state.duration || 0);
        element().currentTime = to;
        state.time = to;
    };

    const stop = () => {
        if (!state.song) return;
        metrics.leave();
        Object.assign(state, { source: null, artist: '', queue: [], song: null, playing: false, time: 0, duration: 0, failed: false });
        audio?.pause();
        audio?.removeAttribute('src');
        audio?.load();
        if (mediaSession) mediaSession.metadata = null;
    };

    return { state, nextSong, previousSong, play, sync, pause, toggle, next, previous, seek, stop };
}

export const setPlayer = createSetPlayer();
