import { computed, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { playable, setPlayer as player } from '@/lib/setPlayer';

/**
 * Connects a show page's set to the player bar.
 *
 * @param {string} source  names this set to the player; "event-…" is the band's own page
 * @param {() => { event: number, artist: string, tracks: Array<object> }} read
 */
export function useSetPlayback(source, read) {
    const songs = computed(() => playable(read().tracks));
    const playingId = computed(() => (player.state.source === source ? player.state.song?.id : null));

    // A new order, or a song that got its stereo version, reaches the bar too.
    watch(songs, (list) => player.sync(source, list));

    const set = () => ({ source, event: read().event, artist: read().artist, songs: songs.value });
    const playAll = () => player.play(set());

    /** Plays a song in place; one without a stereo version yet opens in the mixer. */
    const tap = (track) => {
        if (track.id === playingId.value) return player.toggle();
        if (!songs.value.some((s) => s.id === track.id)) return router.visit(track.show_url);
        player.play(set(), track.id);
    };

    return { songs, playingId, playAll, tap };
}
