// Browser helpers for /smoke runs (.claude/skills/smoke/SKILL.md). Not a test
// suite: an agent writes a short script per run in the scratchpad and imports this.
//
//   SMOKE_OUT=/path/for/screenshots node my-script.mjs
//
// In the Claude sandbox *.ddev.site resolves to nothing, so the host is mapped to
// the web container and X-Forwarded-Proto is sent, as /opt/sandbox/bin/shot does.
// Where ddev-router answers, neither is needed and both are skipped.
import { randomBytes } from 'node:crypto';
import { lookup } from 'node:dns/promises';
import { createRequire } from 'node:module';

export const HOST = 'waves.ddev.site';
export const BASE = `https://${HOST}`;
export const OUT = process.env.SMOKE_OUT || process.cwd();

const VITE_PORT = '5173';
// The dev bucket only: any other bucket on the same account is out of reach.
const DEV_BUCKET = 'waves-dev';
const EMAIL_DOMAIN = 'example.test';

function playwright() {
    const require = createRequire(import.meta.url);
    for (const path of ['/opt/playwright/node_modules/playwright', 'playwright']) {
        try {
            return require(path);
        } catch {
            // try the next one
        }
    }
    throw new Error('Playwright not found. In the sandbox it lives in /opt/playwright.');
}

const isApp = (url) => url.hostname === HOST && url.port === '';
const isVite = (url) => url.hostname === HOST && url.port === VITE_PORT;
const isBucket = (url) => url.hostname.endsWith('.r2.cloudflarestorage.com')
    && (url.hostname.startsWith(`${DEV_BUCKET}.`) || url.pathname.startsWith(`/${DEV_BUCKET}/`));
const isAllowed = (href) => {
    if (!URL.canParse(href)) return false;
    const url = new URL(href);
    return isApp(url) || isVite(url) || isBucket(url);
};

/** Drops the host, and hides share tokens and signed query strings, which are never logged. */
const short = (text) => text
    .replaceAll(BASE, '')
    .replace(/\?[^\s]*(X-Amz-|signature=)[^\s]*/g, '?…')
    .replace(/\b[A-Za-z0-9]{32,}\b/g, '…');

/**
 * Opens a browser that can only reach the local app, its Vite server and the dev
 * bucket, and records console errors, failed requests and 4xx/5xx answers.
 * Each session has its own cookies: open two for an owner and a member.
 */
export async function open({ size = [1440, 900], timezoneId = 'America/Los_Angeles', mobile = false } = {}) {
    const { chromium } = playwright();
    const container = await lookup('ddev-waves-web', { family: 4 }).catch(() => null);
    const browser = await chromium.launch({
        args: container ? [`--host-resolver-rules=MAP ${HOST} ${container.address}`] : [],
    });
    const context = await browser.newContext({
        viewport: { width: size[0], height: size[1] },
        ignoreHTTPSErrors: true,
        serviceWorkers: 'block',
        timezoneId,
        ...(mobile ? { isMobile: true, hasTouch: true } : {}),
    });
    const log = { console: [], failed: [], bad: [], blocked: new Set() };

    await context.route('**/*', async (route) => {
        const url = new URL(route.request().url());
        if (url.protocol === 'data:' || url.protocol === 'blob:') {
            return route.continue();
        }
        if (!isAllowed(url.href)) {
            log.blocked.add(url.hostname);
            return route.abort();
        }
        if (!container || isBucket(url)) {
            return route.continue();
        }
        if (isVite(url)) {
            // ddev-router adds the TLS; the container itself speaks plain http.
            const response = await route
                .fetch({ url: `http://${container.address}:${VITE_PORT}${url.pathname}${url.search}` })
                .catch(() => null);
            return response ? route.fulfill({ response }) : route.abort('connectionrefused');
        }
        return route.continue({ headers: { ...route.request().headers(), 'x-forwarded-proto': 'https' } });
    });
    // Hot reload isn't wanted mid-run: accept Vite's socket and say nothing on it.
    await context.routeWebSocket((url) => url.hostname === HOST, () => {});

    context.on('page', (page) => {
        page.on('pageerror', (e) => log.console.push(`[pageerror] ${short(page.url())} :: ${short(e.message)}`));
        page.on('console', (m) => {
            const from = m.location()?.url;
            // A refused outside host also logs an error: that is the fence, not a defect.
            if (m.type() !== 'error' || (from && URL.canParse(from) && !isAllowed(from))) {
                return;
            }
            log.console.push(`[console] ${short(page.url())} :: ${short(m.text()).slice(0, 300)}`);
        });
        page.on('requestfailed', (r) => {
            // Aborted means the page moved on before the answer came: not a failure.
            if (isAllowed(r.url()) && r.failure()?.errorText !== 'net::ERR_ABORTED') {
                log.failed.push(`${r.method()} ${short(r.url())} ${r.failure()?.errorText}`);
            }
        });
        page.on('response', (r) => {
            if (r.status() >= 400 && isAllowed(r.url())) {
                log.bad.push(`${r.status()} ${r.request().method()} ${short(r.url())}`);
            }
        });
    });
    const page = await context.newPage();
    const session = { browser, context, page, log, account: null };

    session.forget = () => {
        log.console = [];
        log.failed = [];
        log.bad = [];
    };

    /** Saves a screenshot and returns its path. Read the file: an unread screenshot is not evidence. */
    session.shot = async (name, target = page) => {
        const path = `${OUT}/${name}.png`;
        await target.screenshot({ path });
        return path;
    };

    /** Prints what went wrong since the last report, then forgets it. */
    session.report = (label) => {
        const counts = { console: log.console.length, failed: log.failed.length, bad: log.bad.length };
        console.log(
            `--- ${label}: console errors ${counts.console}, failed requests ${counts.failed}, 4xx/5xx ${counts.bad}, blocked outside hosts: ${[...log.blocked].join(', ') || 'none'}`,
        );
        for (const line of new Set([...log.console, ...log.failed.map((l) => `failed ${l}`), ...log.bad])) {
            console.log(`   ${line}`);
        }
        session.forget();
        return counts;
    };

    /** Deletes the account this session made, then closes the browser. Call it in a `finally`. */
    session.close = async () => {
        try {
            if (session.account) {
                await deleteAccount(session);
            }
        } catch (e) {
            console.log(`   NOT DELETED: ${session.account.email} (${short(e.message)})`);
        } finally {
            await browser.close();
        }
    };

    return session;
}

export async function settle(page, ms = 400) {
    await page.waitForLoadState('networkidle', { timeout: 6000 }).catch(() => {});
    await page.waitForTimeout(ms);
}

/**
 * Calls an endpoint as the open page would: its cookies, XSRF token and Inertia
 * headers. The page must already be on the app. A validation error is a 422, and
 * a redirect is followed, so `url` is where the user would have landed and
 * `json.props` what that page was given.
 */
export async function api(page, method, path, body) {
    return page.evaluate(
        async ({ method, path, body }) => {
            const token = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) ?? [])[1] ?? '');
            const version = JSON.parse(document.getElementById('app')?.dataset.page ?? '{}').version ?? '';
            const response = await fetch(path, {
                method,
                cache: 'no-store',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': token,
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Inertia': 'true',
                    'X-Inertia-Version': version,
                },
                body: body === undefined ? undefined : JSON.stringify(body),
            });
            const text = await response.text();
            let json = null;
            try {
                json = JSON.parse(text);
            } catch {
                // not JSON
            }
            return {
                status: response.status,
                url: response.url,
                json,
                text: json === null ? text.slice(0, 2000) : undefined,
            };
        },
        { method, path, body },
    );
}

/** The props the server gives a page now. Use it to read back what a screen saved. */
export async function props(page, path) {
    const { status, json } = await api(page, 'GET', path);
    if (status !== 200 || !json?.props) {
        throw new Error(`${short(path)} answered ${status} without page props`);
    }
    return json.props;
}

/**
 * Signs up a throwaway user, who gets a band of their own as its owner, and opens
 * Events. close() deletes the account, and with it the band and its content.
 */
export async function signUp(session, name = 'Smoke Test') {
    if (session.account) {
        throw new Error('This session already has an account. Open another session for a second user.');
    }
    const { page } = session;
    const account = {
        name,
        email: `smoke-${randomBytes(6).toString('hex')}@${EMAIL_DOMAIN}`,
        password: randomBytes(12).toString('hex'),
    };
    await page.goto(`${BASE}/register`, { waitUntil: 'load' });
    const response = await api(page, 'POST', '/register', { ...account, password_confirmation: account.password });
    // Only a 422 made nobody. A 500 may come from the page after the redirect, so close() must still clean up.
    if (response.status !== 422) {
        session.account = account;
    }
    if (response.status !== 200) {
        throw new Error(`Sign up answered ${response.status}: ${short(JSON.stringify(response.json ?? response.text)).slice(0, 300)}`);
    }
    await page.goto(`${BASE}/events`, { waitUntil: 'load' });
    await settle(page);
    account.band = (await props(page, '/events')).auth.band;
    return account;
}

/** Puts `member`'s user in `owner`'s current band, through its join link. */
export async function joinBand(owner, member) {
    const { band } = (await props(owner.page, '/events')).auth;
    const invite = await api(owner.page, 'POST', `/bands/${band.id}/invite`);
    const response = await api(member.page, 'POST', new URL(invite.json.invite_url).pathname);
    if (response.status !== 200) {
        throw new Error(`Joining the band answered ${response.status}`);
    }
    return band;
}

/** Makes an event in the current band and returns its id and path. */
export async function newEvent(session, fields = {}) {
    const response = await api(session.page, 'POST', '/events', { name: 'Smoke event', type: 'rehearsal', ...fields });
    const [path, id] = /\/events\/(\d+)$/.exec(new URL(response.url).pathname) ?? [];
    if (!id) {
        throw new Error(`No event made: ${response.status} ${short(JSON.stringify(response.json ?? '')).slice(0, 300)}`);
    }
    return { id: Number(id), path };
}

/**
 * A short 16-bit .wav with a different tone on each channel, for a file input:
 * `input.setInputFiles({ name: 'smoke.wav', mimeType: 'audio/wav', buffer: wav({ channels: 4 }) })`.
 */
export function wav({ channels = 2, seconds = 2, sampleRate = 48000 } = {}) {
    const frames = Math.round(seconds * sampleRate);
    const size = frames * channels * 2;
    const buffer = Buffer.alloc(44 + size);
    buffer.write('RIFF', 0);
    buffer.writeUInt32LE(36 + size, 4);
    buffer.write('WAVEfmt ', 8);
    buffer.writeUInt32LE(16, 16);
    buffer.writeUInt16LE(1, 20); // PCM
    buffer.writeUInt16LE(channels, 22);
    buffer.writeUInt32LE(sampleRate, 24);
    buffer.writeUInt32LE(sampleRate * channels * 2, 28);
    buffer.writeUInt16LE(channels * 2, 32);
    buffer.writeUInt16LE(16, 34);
    buffer.write('data', 36);
    buffer.writeUInt32LE(size, 40);
    for (let frame = 0; frame < frames; frame++) {
        for (let channel = 0; channel < channels; channel++) {
            const sample = Math.sin((2 * Math.PI * 220 * (channel + 1) * frame) / sampleRate) * 0.3;
            buffer.writeInt16LE(Math.round(sample * 32767), 44 + (frame * channels + channel) * 2);
        }
    }
    return buffer;
}

/** Loads each path and lists what went wrong on it. */
export async function visitAll(session, paths) {
    const results = [];
    session.forget();
    for (const path of paths) {
        const response = await session.page.goto(`${BASE}${path}`, { waitUntil: 'load' });
        await settle(session.page);
        const { log } = session;
        const problems = [...new Set([...log.console, ...log.failed.map((l) => `failed ${l}`), ...log.bad])];
        session.forget();
        results.push({ path: short(path), status: response?.status() ?? null, problems });
    }
    return results;
}

/**
 * Deleting the last member's account deletes the band and its stored objects. A
 * band that still has a member passes to them, and goes when their session closes.
 */
async function deleteAccount(session) {
    const { email, password } = session.account;
    // A fresh page: the script may have left this one anywhere, signed out included.
    const page = await session.context.newPage();
    await page.goto(`${BASE}/login`, { waitUntil: 'load' });
    await api(page, 'POST', '/login', { email, password });
    const { auth } = await props(page, '/profile');
    if (auth.user.email !== email) {
        throw new Error('signed in as somebody else');
    }
    await api(page, 'DELETE', '/profile', { password });
    await page.goto(`${BASE}/login`, { waitUntil: 'load' });
    const { status } = await api(page, 'POST', '/login', { email, password });
    if (status !== 422) {
        throw new Error(`the login still answers ${status}`);
    }
}
