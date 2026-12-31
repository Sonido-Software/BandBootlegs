import { describe, expect, it, vi } from 'vitest';
import { createReporter, describeDevice } from '@/lib/playbackReport.js';

const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.1 Mobile/15E148 Safari/604.1';
const PIXEL = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Mobile Safari/537.36';
const MAC = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15';
const device = (userAgent, extra = {}, version) => {
    const d = describeDevice({ userAgent, ...extra }, version);
    return [d.$device_type, d.$os, d.$os_version, d.$browser, d.$browser_version];
};

const reporter = (options = {}) => {
    const post = vi.fn(() => Promise.resolve());
    const send = createReporter({ key: 'phc_test', host: 'https://ph.test/', nav: { userAgent: IPHONE }, post, ...options });
    return { post, send, sent: () => JSON.parse(post.mock.calls[0][1].body) };
};

describe('describeDevice', () => {
    it('tells phones, tablets and computers apart', () => {
        expect(device(IPHONE)).toEqual(['Mobile', 'iOS', '18.6', 'Mobile Safari', 26.1]);
        expect(device(PIXEL, {}, '16.0.0')).toEqual(['Mobile', 'Android', '16.0', 'Chrome', 140]);
        expect(device(PIXEL.replace(' Mobile', ''))).toEqual(['Tablet', 'Android', '10', 'Chrome', 140]);
        expect(device(MAC, { maxTouchPoints: 0 })).toEqual(['Desktop', 'Mac OS X', undefined, 'Safari', 18.1]);
        expect(device(MAC, { maxTouchPoints: 5 }).slice(0, 2)).toEqual(['Tablet', 'iOS']);
    });

    it('names the app a shared link was opened in', () => {
        expect(device(`${IPHONE.replace(/Version.*/, '')}Mobile/15E148 Instagram 390.0.0.28 (iPhone15,2)`)[3]).toBe('Instagram');
        expect(device(IPHONE.replace('Version/26.1', 'CriOS/140.0.1'))[3]).toBe('Chrome iOS');
    });

    it('survives a browser it does not know', () => {
        expect(device('curl')).toEqual(['Desktop', 'Other', undefined, 'Other', undefined]);
    });
});

describe('createReporter', () => {
    it('sends nothing without a key or a host', () => {
        for (const missing of [{ key: undefined }, { key: '' }, { host: undefined }]) {
            const { post, send } = reporter(missing);
            send('playback_started', { song_id: 1 });
            expect(post).not.toHaveBeenCalled();
        }
    });

    it('sends one report, without a referrer, that outlives the page', () => {
        const { post, send, sent } = reporter({ signedIn: () => ({ id: 7, name: 'Ann' }) });
        send('playback_started', { song_id: 12, trigger: 'tap' });
        const [url, options] = post.mock.calls[0];
        expect(url).toBe('https://ph.test/i/v0/e/');
        expect(options).toMatchObject({ method: 'POST', keepalive: true, credentials: 'omit', referrerPolicy: 'no-referrer' });
        expect(sent()).toMatchObject({
            api_key: 'phc_test',
            event: 'playback_started',
            properties: { song_id: 12, trigger: 'tap', signed_in: true, $geoip_disable: true, $process_person_profile: false },
        });
        expect(options.body).not.toContain('Ann');
    });

    it('never lets a title, a name or a page address out', () => {
        const { post, send, sent } = reporter();
        send('playback_ended', {
            song_id: 12,
            title: 'Secret Song',
            name: 'Ann',
            url: 'https://bandbootlegs.com/e/token',
            error: 'Failed to load https://bandbootlegs.com/e/token',
            fallback_reason: '/e/token',
            show_id: { name: 'Secret Show' },
        });
        expect(post.mock.calls[0][1].body).not.toMatch(/Secret|Ann|token|bandbootlegs|localhost/);
        const { properties } = sent();
        expect(Object.keys(properties).filter((k) => !k.startsWith('$')).sort()).toEqual(['signed_in', 'song_id']);
    });

    it('shrugs off a report that cannot be sent', async () => {
        for (const post of [() => { throw new Error('blocked'); }, () => Promise.reject(new TypeError('offline')), () => undefined]) {
            expect(() => reporter({ post }).send('playback_started', {})).not.toThrow();
        }
        expect(() => reporter({ signedIn: () => { throw new Error('no page yet'); } }).send('playback_started', {})).not.toThrow();
        await new Promise((r) => setTimeout(r)); // an unhandled rejection would fail the run
    });
});
