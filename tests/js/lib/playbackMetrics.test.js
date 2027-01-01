import { beforeEach, describe, expect, it, vi } from 'vitest';
import { errorKind } from '@/lib/playbackMetrics.js';
import { createSetPlayer, playable } from '@/lib/setPlayer.js';

/** The slice of <audio> the player uses; the test says when sound comes. */
class FakeAudio extends EventTarget {
    paused = true;
    ended = false;
    seeking = false;
    error = null;
    position = 0;
    set src(_url) { this.position = 0; this.ended = false; this.paused = true; }
    get currentTime() { return this.position; }
    set currentTime(to) { this.position = to; this.fire('seeking'); }
    refuse = null;
    play() {
        if (this.refuse) return Promise.reject(this.refuse);
        this.paused = false;
        this.fire('play');
        return Promise.resolve();
    }
    pause() { if (!this.paused) { this.paused = true; this.fire('pause'); } }
    load() {}
    removeAttribute() {}
    fire(type) { this.dispatchEvent(new Event(type)); }
    listen(seconds) {
        for (let i = 0; i <= seconds; i++) { this.fire('timeupdate'); if (i < seconds) this.position++; }
    }
    end() { this.ended = true; this.paused = true; this.fire('pause'); this.fire('ended'); }
    fail(code) { this.error = { code, message: 'https://bandbootlegs.com/e/token' }; this.fire('error'); }
}

const tracks = [1, 2].map((id) => ({
    id, name: `Secret Song ${id}`, duration_seconds: 100, show_url: '/e/token', mix: { url: `/e/token/${id}` },
}));

let clock;
let visibility;
let audio;
let player;
let reports;
const wait = (ms) => { clock += ms; };
const ended = () => reports.filter((r) => r.event === 'playback_ended');
const started = () => reports.filter((r) => r.event === 'playback_started');
const hide = (state = 'hidden') => { visibility = state; document.dispatchEvent(new Event('visibilitychange')); };
const start = () => player.play({ source: 'shared-9', event: 9, artist: 'Secret Band', songs: playable(tracks) });
const sound = (after = 0) => { wait(after); audio.fire('playing'); };

beforeEach(() => {
    clock = 1000;
    visibility = 'visible';
    vi.spyOn(performance, 'now').mockImplementation(() => clock);
    vi.spyOn(document, 'visibilityState', 'get').mockImplementation(() => visibility);
    audio = new FakeAudio();
    reports = [];
    player = createSetPlayer({ createAudio: () => audio, mediaSession: null, send: (event, props) => reports.push({ event, ...props }) });
    return () => { player.stop(); vi.restoreAllMocks(); };
});

describe('playback metrics of the player bar', () => {
    it('reports a song played to its end, and the next one that starts by itself', () => {
        start();
        expect(started()[0]).toMatchObject({ player: 'bar', song_id: 1, show_id: 9, song_seconds: 100, trigger: 'tap', started_hidden: false });
        sound(1500);
        audio.listen(100);
        audio.end();
        expect(ended()[0]).toMatchObject({
            play_id: started()[0].play_id, ending: 'finished', heard_sound: true, wait_seconds: 1.5, seconds_heard: 100,
            stalls: 0, stalled_seconds: 0, retries: 0, outside_pauses: 0, error: null,
        });
        expect(started()[1]).toMatchObject({ song_id: 2, trigger: 'auto' });
        expect(started()[1].play_id).not.toBe(started()[0].play_id);
    });

    it('counts stalls and how long they lasted, but not the gap after a seek', () => {
        start();
        sound();
        audio.listen(5);
        audio.fire('waiting');
        audio.fire('waiting');
        sound(2000);
        player.seek(50);
        audio.seeking = true;
        audio.fire('waiting');
        audio.seeking = false;
        sound(700);
        audio.fire('waiting');
        wait(1000);
        player.next();
        expect(ended()[0]).toMatchObject({ ending: 'skipped', stalls: 2, stalled_seconds: 3, stalled_at_end: true, seconds_heard: 5 });
    });

    it('says whether the second try worked', () => {
        start();
        sound();
        audio.listen(3);
        audio.fail(2);
        sound(800);
        player.next();
        expect(started()).toHaveLength(2);
        expect(ended()[0]).toMatchObject({ ending: 'skipped', error: 'network', retries: 1, retry_worked: true, stalls: 1, stalled_seconds: 0.8 });
    });

    it('reports a song that failed for good', () => {
        start();
        audio.fail(2);
        wait(900);
        audio.fail(4);
        expect(ended()).toHaveLength(1);
        expect(ended()[0]).toMatchObject({
            ending: 'failed', error: 'load_failed', retries: 1, retry_worked: false, heard_sound: false, wait_seconds: null, gave_up_after_seconds: 0.9,
        });
        player.toggle(); // the listener tries again: a new play
        expect(started()[1]).toMatchObject({ song_id: 1, trigger: 'tap' });
    });

    it('reports a next song the browser refused to start', async () => {
        start();
        sound();
        audio.refuse = Object.assign(new Error('no'), { name: 'NotAllowedError' });
        hide();
        audio.end();
        await Promise.resolve().then(() => {}).then(() => {});
        expect(ended()[1]).toMatchObject({ song_id: 2, trigger: 'auto', ending: 'blocked', heard_sound: false, ended_hidden: true });
    });

    it('tells our pause from one by a call or another app', () => {
        start();
        sound();
        player.toggle();
        player.toggle();
        audio.fire('playing');
        audio.pause(); // not our button
        player.toggle();
        audio.fire('playing');
        player.next();
        expect(ended()[0]).toMatchObject({ ending: 'skipped', outside_pauses: 1 });
    });

    it('ends a paused song when the phone is put away, and starts a new play if it is resumed', () => {
        start();
        sound();
        audio.listen(10);
        player.toggle();
        expect(ended()).toHaveLength(0);
        hide();
        expect(ended()[0]).toMatchObject({ ending: 'paused', seconds_heard: 10, was_hidden: true });
        hide('visible');
        player.toggle();
        expect(started()[1]).toMatchObject({ song_id: 1, trigger: 'resume' });
    });

    it('keeps a song going on a locked phone as one play', () => {
        start();
        sound();
        hide();
        audio.listen(4);
        hide('visible');
        expect(ended()).toHaveLength(0);
        window.dispatchEvent(new Event('pagehide'));
        window.dispatchEvent(new Event('pagehide'));
        expect(ended()).toHaveLength(1);
        expect(ended()[0]).toMatchObject({ ending: 'left', was_hidden: true, ended_hidden: false });
    });

    it('does not count time spent paused as waiting for sound', () => {
        start();
        player.toggle();
        wait(60000);
        player.toggle();
        sound(400);
        player.stop();
        expect(ended()[0]).toMatchObject({ ending: 'left', wait_seconds: 0.4 });
    });

    it('never holds a title or an address', () => {
        start();
        audio.fail(2);
        audio.fail(2);
        expect(reports).toHaveLength(2);
        expect(JSON.stringify(reports)).not.toMatch(/Secret|token|http|shared/);
    });

    it('plays on when reporting breaks', () => {
        player = createSetPlayer({ createAudio: () => audio, mediaSession: null, send: () => { throw new Error('blocked'); } });
        start();
        sound();
        audio.end();
        expect(player.state.song.id).toBe(2);
        expect(player.state.playing).toBe(true);
        player.stop();
        expect(player.state.song).toBeNull();
    });
});

describe('errorKind', () => {
    it('turns errors into codes without their message', () => {
        expect(errorKind(new Error('Channel fetch failed (403)'))).toBe('http_403');
        expect(errorKind(new Error('Timed out loading the channels'))).toBe('timeout');
        expect(errorKind(new TypeError('Failed to fetch https://x/token'))).toBe('network');
        expect(errorKind(new Error('WebM has no Cues index'))).toBe('bad_file');
        expect(errorKind(new Error('https://x/token'))).toBe('other');
        expect(errorKind(undefined)).toBe('other');
    });
});
