import { usePage } from '@inertiajs/vue3';

// Sends playback reports to PostHog. Not posthog-js: that adds the page address
// to everything it sends, and a shared page's address is what lets people in.
// What each report means: docs/playback-metrics.md.

// Nothing else leaves the app, whatever a caller passes.
const ALLOWED = new Set([
    'player', 'play_id', 'song_id', 'show_id', 'song_seconds', 'trigger', 'started_hidden',
    'ending', 'heard_sound', 'wait_seconds', 'gave_up_after_seconds', 'seconds_heard',
    'stalls', 'stalled_seconds', 'stalled_at_end', 'error', 'retries', 'retry_worked',
    'outside_pauses', 'was_hidden', 'ended_hidden',
    'result', 'ready_seconds', 'engine', 'fallback_reason', 'channels', 'nudges', 'snaps',
]);
// Text is one of our own short codes, so an address can't slip in through one.
const CODE = /^[\w-]{1,40}$/;

const allowed = ([name, value]) => ALLOWED.has(name)
    && (typeof value === 'boolean' || Number.isFinite(value) || (typeof value === 'string' && CODE.test(value)));

// In order: most browsers also claim to be Chrome or Safari. Apps that open
// links in a browser of their own come first, as they play audio their own way.
const BROWSERS = [
    ['Instagram', /Instagram ([\d.]+)/],
    ['Facebook', /FBAV\/([\d.]+)/],
    ['Google app', /GSA\/([\d.]+)/],
    ['Microsoft Edge', /Edg(?:e|A|iOS)?\/([\d.]+)/],
    ['Samsung Internet', /SamsungBrowser\/([\d.]+)/],
    ['Opera', /(?:OPR|OPiOS|OPT)\/([\d.]+)/],
    ['Chrome iOS', /CriOS\/([\d.]+)/],
    ['Firefox iOS', /FxiOS\/([\d.]+)/],
    ['Firefox', /Firefox\/([\d.]+)/],
    ['Chrome', /Chrome\/([\d.]+)/],
    ['Safari', /Version\/([\d.]+).*Safari\//],
];

/** Major and minor only: enough to tell versions apart, too little to tell people apart. */
const short = (version) => version?.split(/[._]/).slice(0, 2).join('.');

/** Device, system and browser, under PostHog's own names for them. */
export function describeDevice(nav, platformVersion = null) {
    const ua = nav.userAgent ?? '';
    // iPads say they are Macs; no Mac has a touch screen.
    const iPad = /iPad/.test(ua) || (/Macintosh/.test(ua) && nav.maxTouchPoints > 1);
    const iPhone = /iPhone|iPod/.test(ua);
    const android = /Android/.test(ua);

    let os = 'Other';
    let osVersion;
    if (iPhone || iPad) {
        os = 'iOS';
        osVersion = short(/ OS ([\d_]+) like Mac/.exec(ua)?.[1]);
    } else if (android) {
        os = 'Android';
        // Chrome puts "Android 10" on every phone and tells the truth only when asked.
        osVersion = short(platformVersion || /Android ([\d.]+)/.exec(ua)?.[1]);
    } else if (/Windows/.test(ua)) {
        os = 'Windows';
        if (platformVersion) osVersion = parseInt(platformVersion, 10) >= 13 ? '11' : '10';
    } else if (/Macintosh/.test(ua)) {
        os = 'Mac OS X';
        osVersion = short(platformVersion); // the user agent is stuck at 10.15
    } else if (/CrOS/.test(ua)) {
        os = 'Chrome OS';
    } else if (/Linux/.test(ua)) {
        os = 'Linux';
    }

    let [browser, pattern] = BROWSERS.find(([, p]) => p.test(ua)) ?? ['Other'];
    const browserVersion = parseFloat(short(pattern?.exec(ua)[1]));
    if (browser === 'Safari' && os === 'iOS') browser = 'Mobile Safari';

    return {
        $device_type: iPad || (android && !/Mobile/.test(ua)) ? 'Tablet' : (iPhone || android ? 'Mobile' : 'Desktop'),
        $os: os,
        $os_version: osVersion,
        $browser: browser,
        $browser_version: Number.isNaN(browserVersion) ? undefined : browserVersion,
    };
}

const randomId = () => Array.from(crypto.getRandomValues(new Uint8Array(12)), (b) => b.toString(16).padStart(2, '0')).join('');

/**
 * @returns {(event: string, properties: object) => void}  never throws, never waits
 */
export function createReporter({ key, host, signedIn = () => false, nav = navigator, post = (...args) => fetch(...args) }) {
    if (!key || !host) return () => {};

    // New on every page load and kept nowhere, so it can't follow anyone.
    let visit = null;
    // Once per page, so a play's start and ending can't disagree.
    let device = {};
    try {
        device = describeDevice(nav);
        nav.userAgentData?.getHighEntropyValues?.(['platformVersion'])
            .then((v) => { device = describeDevice(nav, v.platformVersion); }, () => {});
    } catch { /* the version in the user agent will do */ }

    return (event, properties) => {
        try {
            visit ??= randomId();
            const body = JSON.stringify({
                api_key: key,
                event,
                distinct_id: visit,
                timestamp: new Date().toISOString(),
                properties: {
                    ...device,
                    // Not on iPhones, nor in Firefox.
                    connection_type: nav.connection?.type,
                    connection_speed: nav.connection?.effectiveType,
                    ...Object.fromEntries(Object.entries(properties).filter(allowed)),
                    signed_in: !!signedIn(),
                    $geoip_disable: true,
                    $process_person_profile: false,
                },
            });
            // keepalive: the last report goes out while the page closes. Plain
            // text skips the browser's permission request before every report.
            post(`${host.replace(/\/+$/, '')}/i/v0/e/`, {
                method: 'POST',
                body,
                headers: { 'Content-Type': 'text/plain' },
                keepalive: true,
                credentials: 'omit',
                referrerPolicy: 'no-referrer',
                priority: 'low', // the music comes first
            })?.catch?.(() => {});
        } catch { /* a lost report is fine; a broken player isn't */ }
    };
}

export const sendReport = createReporter({
    key: import.meta.env.VITE_POSTHOG_KEY,
    host: import.meta.env.VITE_POSTHOG_HOST,
    signedIn: () => usePage().props?.auth?.user,
});
