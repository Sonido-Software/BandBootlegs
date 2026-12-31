import { describe, expect, it } from 'vitest';
import { barsPath, envelopeBars, rulerTimes, songBars } from '@/lib/waveform.js';

describe('waveform', () => {
    it('takes the loudest point of either sign for each bar', () => {
        expect(envelopeBars([0.1, -0.5, 0.2, -0.1, 0.9, -0.3, 0, 0], 2)).toEqual([50, 90]);
    });

    it('never makes more bars than there are points', () => {
        expect(envelopeBars([0.5, -0.5], 100)).toEqual([50]);
        expect(envelopeBars([], 100)).toEqual([]);
    });

    it('draws the whole song from its loudest channel, skipping ones without a waveform', () => {
        expect(songBars([[0.1, 0, 0.8, 0], [], [0.4, 0, 0.2, 0]], 2)).toEqual([40, 80]);
        expect(songBars([], 2)).toEqual([]);
    });

    it('keeps silence visible as a thin line', () => {
        expect(barsPath([0])).toBe('M500.0 47.0V53.0');
    });

    it('labels round times, clear of the end', () => {
        expect(rulerTimes(342)).toEqual([0, 60, 120, 180, 240, 300]);
        expect(rulerTimes(302)).toEqual([0, 60, 120, 180, 240]);
        expect(rulerTimes(0)).toEqual([]);
    });
});
