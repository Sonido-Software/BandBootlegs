import { beforeEach, describe, expect, it } from 'vitest';
import { createSetPlayer, playable } from '@/lib/setPlayer.js';

/** The slice of <audio> the player uses. */
class FakeAudio extends EventTarget {
    paused = true;
    currentTime = 0;
    duration = NaN;
    loads = [];
    set src(url) { this.loads.push(url); this.currentTime = 0; }
    get src() { return this.loads.at(-1); }
    play() { this.paused = false; this.fire('play'); this.fire('playing'); return Promise.resolve(); }
    pause() { if (!this.paused) { this.paused = true; this.fire('pause'); } }
    load() {}
    removeAttribute() { this.loads.push(null); }
    fire(type) { this.dispatchEvent(new Event(type)); }
    at(seconds) { this.currentTime = seconds; this.fire('timeupdate'); }
    /** Browsers pause at the end, without a pause event the page can rely on. */
    end() { this.paused = true; this.fire('ended'); }
}

const track = (id, extra = {}) => ({
    id, name: `Song ${id}`, duration_seconds: 100, show_url: `/tracks/${id}`, mix: { url: `/mix/${id}`, peaks: [1, 2] }, ...extra,
});
const tracks = [track(1), track(2, { mix: null }), track(3), track(4)];

describe('playable', () => {
    it('leaves out songs that are not ready, and keeps the numbers of the set', () => {
        expect(playable(tracks).map((s) => [s.id, s.number, s.total])).toEqual([[1, 1, 4], [3, 3, 4], [4, 4, 4]]);
    });
});

describe('set player', () => {
    let audio;
    let player;
    const set = () => ({ source: 'event-1', artist: 'The Band', songs: playable(tracks) });

    beforeEach(() => {
        audio = new FakeAudio();
        player = createSetPlayer({ createAudio: () => audio, mediaSession: null });
    });

    it('plays the set from its first song', () => {
        player.play(set());
        expect(player.state.song.id).toBe(1);
        expect(player.state.playing).toBe(true);
        expect(audio.src).toBe('/mix/1');
    });

    it('starts at the song that was tapped', () => {
        player.play(set(), 3);
        expect(player.state.song.id).toBe(3);
    });

    it('does nothing for a set without a song that can play', () => {
        player.play({ ...set(), songs: [] });
        expect(player.state.song).toBeNull();
        expect(audio.loads).toEqual([]);
    });

    it('carries on to the next ready song by itself', () => {
        player.play(set());
        audio.end();
        expect(player.state.song.id).toBe(3);
        expect(player.state.playing).toBe(true);
    });

    it('stops at the end of the set, ready to play the last song again', () => {
        player.play(set(), 4);
        audio.at(100);
        audio.end();
        expect(player.state.playing).toBe(false);
        expect(player.state.song.id).toBe(4);
        expect(player.state.time).toBe(0);
        expect(player.nextSong.value).toBeNull();
        player.next();
        expect(player.state.song.id).toBe(4);
    });

    it('goes back a song, or to the start of one that is under way', () => {
        player.play(set(), 3);
        audio.at(30);
        player.previous();
        expect([player.state.song.id, audio.currentTime]).toEqual([3, 0]);
        player.previous();
        expect(player.state.song.id).toBe(1);
        player.previous();
        expect(player.state.song.id).toBe(1);
    });

    it('seeks within the song only', () => {
        player.play(set());
        player.seek(40);
        expect(audio.currentTime).toBe(40);
        player.seek(500);
        expect(player.state.time).toBe(100);
        player.seek(-5);
        expect(player.state.time).toBe(0);
    });

    it('pauses and resumes in the same place', () => {
        player.play(set());
        audio.at(12);
        player.toggle();
        expect(player.state.playing).toBe(false);
        player.toggle();
        expect(player.state.playing).toBe(true);
        expect(audio.loads).toEqual(['/mix/1']);
        expect(audio.currentTime).toBe(12);
    });

    it('asks for the song again once when its address stops working, then gives up', () => {
        player.play(set());
        audio.at(50);
        audio.play = () => Promise.resolve(); // the new address doesn't work either
        audio.fire('error');
        expect(audio.loads).toEqual(['/mix/1', '/mix/1']);
        expect(audio.currentTime).toBe(50);
        audio.fire('error');
        expect(audio.loads).toHaveLength(2);
        expect(player.state.failed).toBe(true);
        expect(player.state.playing).toBe(false);
    });

    it('follows a new order without interrupting the song', () => {
        player.play(set(), 3);
        player.sync('event-1', playable([track(4), track(3), track(1)]));
        expect(audio.loads).toEqual(['/mix/3']);
        expect(player.nextSong.value.id).toBe(1);
        expect(player.state.song.number).toBe(2);
    });

    it('ignores changes to a set that is not playing', () => {
        player.play(set());
        player.sync('event-2', []);
        expect(player.state.queue).toHaveLength(3);
    });

    it('stops for good', () => {
        player.play(set());
        player.stop();
        audio.fire('error'); // what an emptied element reports
        expect(player.state.song).toBeNull();
        expect(player.state.playing).toBe(false);
        expect(audio.paused).toBe(true);
        expect(audio.loads).toEqual(['/mix/1', null]);
    });
});
