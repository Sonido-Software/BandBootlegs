import { describe, expect, it } from 'vitest';
import { findSongs } from '@/lib/library.js';

const songs = [
    { id: 1, name: 'Northbound', event: { name: 'Harbor Hall' }, duration_seconds: 287 },
    { id: 2, name: 'Glass Harbor', event: { name: 'Tuesday rehearsal' }, duration_seconds: 342 },
    { id: 3, name: 'Loose jam 10', event: null, duration_seconds: null },
    { id: 4, name: 'loose jam 2', event: null, duration_seconds: 60 },
];
const ids = (...args) => findSongs(songs, ...args).map((t) => t.id);

describe('findSongs', () => {
    it('searches the song and its event', () => {
        expect(ids('harbor')).toEqual([1, 2]);
        expect(ids('REHEARSAL')).toEqual([2]);
    });

    it('needs every word, across both names', () => {
        expect(ids('glass tuesday')).toEqual([2]);
        expect(ids('glass hall')).toEqual([]);
    });

    it('keeps the order it was given until a column is picked', () => {
        expect(ids('  ')).toEqual([1, 2, 3, 4]);
    });

    it('sorts either way, with songs that lack the value last', () => {
        expect(ids('', { by: 'name', up: true })).toEqual([2, 4, 3, 1]);
        expect(ids('', { by: 'length', up: true })).toEqual([4, 1, 2, 3]);
        expect(ids('', { by: 'length', up: false })).toEqual([2, 1, 4, 3]);
        expect(ids('', { by: 'event', up: false })).toEqual([2, 1, 3, 4]);
    });
});
