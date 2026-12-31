import { computed, ref } from 'vue';

/**
 * Reordering a set. Moves show at once and are saved one request at a time,
 * the latest order last, so quick taps can't arrive out of turn.
 *
 * @param {{ read: () => Array<{ id: number }>, save: (ids: number[]) => Promise<boolean>,
 *           reload: (done: () => void) => void, onError: () => void }} options
 */
export function useSetOrder({ read, save, reload, onError }) {
    const moved = ref(null); // ids in their new order, until the server's copy catches up
    let saving = false;
    let again = false;

    const tracks = computed(() => {
        if (!moved.value) return read();
        const place = new Map(moved.value.map((id, i) => [id, i]));
        // A song that arrived in the meantime goes last, where the server puts it too.
        return [...read()].sort((a, b) => (place.get(a.id) ?? Infinity) - (place.get(b.id) ?? Infinity) || 0);
    });

    const flush = async () => {
        if (saving) { again = true; return; }
        saving = true;
        let ok;
        do {
            again = false;
            ok = await save([...moved.value]).catch(() => false);
        } while (again && ok);
        saving = false;
        if (!ok) {
            moved.value = null;
            onError();
            return;
        }
        reload(() => { if (!saving) moved.value = null; });
    };

    /** Move the song at `index` up (-1) or down (1). */
    const move = (index, by) => {
        const ids = tracks.value.map((t) => t.id);
        const to = index + by;
        if (to < 0 || to >= ids.length) return;
        [ids[index], ids[to]] = [ids[to], ids[index]];
        moved.value = ids;
        flush();
    };

    return { tracks, move };
}
