import { ref } from 'vue';
import { describe, expect, it, vi } from 'vitest';
import { useSetOrder } from '@/composables/useSetOrder.js';

const settle = () => new Promise((r) => setTimeout(r));

function setup(save) {
    const server = ref([{ id: 1 }, { id: 2 }, { id: 3 }]);
    const onError = vi.fn();
    const order = useSetOrder({
        read: () => server.value,
        save: async (ids) => {
            const ok = await save(ids);
            if (ok) server.value = ids.map((id) => ({ id }));
            return ok;
        },
        reload: (done) => done(),
        onError,
    });
    return { ...order, server, onError, ids: () => order.tracks.value.map((t) => t.id) };
}

describe('set order', () => {
    it('shows a move at once and saves the whole order', async () => {
        const save = vi.fn(async () => true);
        const { move, ids } = setup(save);
        move(2, -1);
        expect(ids()).toEqual([1, 3, 2]);
        await settle();
        expect(save.mock.calls).toEqual([[[1, 3, 2]]]);
        expect(ids()).toEqual([1, 3, 2]);
    });

    it('does nothing past either end', () => {
        const save = vi.fn();
        const { move } = setup(save);
        move(0, -1);
        move(2, 1);
        expect(save).not.toHaveBeenCalled();
    });

    it('sends quick moves one at a time, ending with the last order', async () => {
        const waiting = [];
        const save = vi.fn(() => new Promise((r) => { waiting.push(r); }));
        const { move, ids } = setup(save);
        move(2, -1);
        move(1, -1);
        move(1, 1);
        expect(save).toHaveBeenCalledTimes(1);
        waiting[0](true);
        await settle();
        expect(save).toHaveBeenCalledTimes(2);
        expect(save.mock.calls[1][0]).toEqual([3, 2, 1]);
        waiting[1](true);
        await settle();
        expect(ids()).toEqual([3, 2, 1]);
    });

    it('goes back to the saved order when saving fails', async () => {
        const { move, ids, onError } = setup(async () => { throw new Error('offline'); });
        move(0, 1);
        await settle();
        expect(ids()).toEqual([1, 2, 3]);
        expect(onError).toHaveBeenCalledOnce();
    });

    it('keeps a song that arrives while reordering at the end', () => {
        const { move, ids, server } = setup(() => new Promise(() => {}));
        move(0, 1);
        server.value = [...server.value, { id: 4 }];
        expect(ids()).toEqual([2, 1, 3, 4]);
    });
});
