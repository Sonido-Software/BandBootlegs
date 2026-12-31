import { describe, expect, it } from 'vitest';
import { formatDuration, formatTotal, setSummary } from '@/lib/format.js';

describe('format', () => {
    it('writes song lengths', () => {
        expect([59.6, 60, 342, 3725, null].map(formatDuration)).toEqual(['0:59', '1:00', '5:42', '1:02:05', '']);
    });

    it('writes set lengths in words', () => {
        expect([20, 60, 3600, 4020].map(formatTotal)).toEqual(['', '1 min', '1 hr', '1 hr 7 min']);
    });

    it('sums up a set, with songs whose length is unknown', () => {
        expect(setSummary([{ duration_seconds: 120 }, { duration_seconds: null }])).toBe('2 songs, 2 min');
        expect(setSummary([{ duration_seconds: null }])).toBe('1 song');
    });
});
