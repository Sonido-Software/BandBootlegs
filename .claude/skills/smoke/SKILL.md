---
name: smoke
description: "Smoke test a change locally before it ships: read the diff, drive the pages and endpoints it touches in a real browser as a throwaway band, and report what breaks. Only Ben starts this, by typing /smoke."
disable-model-invocation: true
argument-hint: "[what to test: nothing (the current branch and uncommitted work), a commit or range, or 'all' for the whole app]"
---

# smoke

A local check that runs **before CI, never in place of it**. CI
(`.github/workflows/tests.yml`) is the fixed, repeatable net, but it never opens
a browser. This is the exploratory layer: read what changed and try what nobody
wrote a test for. Adapted from sonido's `/smoke`.

**Only Ben starts it, by typing `/smoke`.** No other skill runs it, `/sh`
included, nothing waits for it, and an agent doesn't follow this file unasked.

Target: `$ARGUMENTS` (empty means the current branch against `origin/master`,
plus uncommitted changes).

Local only. **Never production** (`bandbootlegs.com`, or `mini-db bandbootlegs`),
and never another app's hosts. It commits and pushes nothing.

## 1. How big

Whoever built the change does the run. The builder knows what it meant, so its
own happy path proves little: most of the pass goes to **read it back**, **what
the screen never sends** and **neighbours** in step 3.

Read the diff first (`git status --short`, `git diff HEAD --stat`,
`git diff origin/master...HEAD --stat`, untracked files too, then the files).
Size it by what could break that no test covers, not by the subject.

| The change | Run | Aim for |
|---|---|---|
| Docs, notes, skills, tests only, copy with no logic | **Skip.** Say so in one line. | |
| One page or endpoint, isolated | **Small:** one real pass through the screen, the boundary by direct call, one neighbour. | 10 minutes |
| Any of: who may see or do something (policies, bands, roles, transfers); what a share, contribute or join link gives away; uploads, storage keys or deleting objects; the player, encoding or peaks; the API other apps call; a layout, menu or theme every page shares | **Area:** step 3 in full for each area touched. | 30 minutes an area |
| `all` | **Full:** every area below. | 1 hour |

If anything in the Area row fits, it is Area.

## 2. Set up

The app is the main checkout at `https://waves.ddev.site`. If DDEV is not
running, say so and stop: the sandbox can't start it.

- **Checkout:** it must be on the branch under test (`git branch --show-current`).
  If it isn't, ask before switching: it may hold other work.
- **Frontend:** `cat public/hot` must name `https://waves.ddev.site:5173`, and
  `ddev exec 'curl -s -o /dev/null -w "%{http_code}" localhost:5173/@vite/client'`
  must say 200 (a stopped dev server can leave the file behind). If not, ask Ben
  to start `ddev vite`. Never run `npm run build`: without the dev server the
  browser gets a stale bundle, not this branch.
- **Migrations:** `ddev artisan migrate:status`. Name pending ones, then run
  `ddev artisan migrate`. If one would change or delete existing rows, ask first.
- **Data:** the local database is Ben's own and the only copy. Only touch
  accounts, bands and content this run made. Never sign in as Ben, reset his
  password, or drop, seed or bulk delete anything.
- **Storage:** uploads go to a real bucket. `grep ^AWS_BUCKET .env` must say
  `waves-dev`, the only bucket the helpers' browser can reach. If it says
  anything else, stop.
- **Queue:** `grep ^QUEUE_CONNECTION .env`. With `sync`, jobs run inside the
  request. With `database`, thumbnails, transcodes and deleting stored objects
  wait for a worker: run `ddev artisan queue:work --stop-when-empty` after an
  upload and again after the last `close()`, or the run leaves its files behind.

## 3. Drive it

Helpers are in `tests/smoke/lib.mjs`. Write a short script per scenario in the
scratchpad, with an absolute import, and make the output folder first:

```js
import { open, signUp, joinBand, newEvent, props, api } from '/home/benjaminheller/dev/bootleg/tests/smoke/lib.mjs';

const owner = await open(); // { size: [390, 844], mobile: true } for a phone
const member = await open();
try {
    await signUp(owner, 'Smoke Owner');
    await signUp(member, 'Smoke Member');
    const band = await joinBand(owner, member);
    const event = await newEvent(owner, { name: 'Smoke: rehearsal', event_date: '2026-12-01' });
    await member.page.goto(`https://waves.ddev.site${event.path}`);
    console.log((await props(member.page, event.path)).event.name);
    console.log((await api(member.page, 'PATCH', `/bands/${band.id}`, { name: 'Nope' })).status); // 403
    await member.shot('01-member-event');
    member.report('member opens the event');
} finally {
    await member.close(); // deletes the account it made
    await owner.close();
}
```

```bash
SMOKE_OUT=<scratchpad>/smoke node <scratchpad>/smoke/01-member.mjs
```

- `open()` reaches only the local app, its Vite server and the dev bucket, and
  records console errors, failed requests and 4xx/5xx; `report(label)` prints
  and clears them. A session with no `signUp()` is a signed out visitor.
- `signUp()` makes a user with a band of their own. `close()` belongs in a
  `finally`: it deletes the account, and with its last member the band, its
  content and its stored objects. If it prints `NOT DELETED`, say so in the
  report, with the email.
- `props(page, path)` is what the server gives a page now: the read back.
  `api(page, method, path, body)` calls an endpoint as the page would.
- `wav({ channels })` makes a small multitrack file for an upload input. For a
  photo, upload a screenshot the run took.
- `visitAll(session, paths)` loads pages and lists what went wrong on each.

For each thing the diff changes, cover:

- **The case it is about**, through the real screen, with a real save.
- **Read it back.** After every save, `props()` or reopen the page, and compare
  with what the screen showed. A 200 is not proof.
- **The edges the diff implies:** empty and missing values, the boundary of every
  rule (one under, exact, one over), a long name, an empty event and a full one, a
  phone (390x844), the same request sent twice.
- **Who is asking.** Owner, member, a user in another band, and signed out.
  Another band's ids must answer 403 or 404, in the URL and in the body
  (`event_id`, `track_ids`, `s3_key`).
- **What the screen never sends.** Call the endpoint with a field wrong, missing,
  an array where text belongs. A 500 is a defect.
- **Every reader of a changed response.** The same `Show` pages render for the
  owner and for each kind of share link: grep `resources/js/` and
  `app/Support/*Presenter.php` for who else uses the field, and open each.
- **What links give away.** Open a share link signed out: its props must not hold
  another token, a member's email or anything from another event. A revoked or
  wrong token must stop working, for the page and for its streams.
- **Neighbours.** One ordinary save on what shares the changed code.

Read every screenshot you take. An unread screenshot is not evidence.

Areas:

1. **Events and library:** events, tracks, photos, videos, collections, the
   "+ New" menu, breadcrumbs, moving and deleting.
2. **Uploads and player:** a multitrack `.wav`, a photo, cancelling an upload; the
   waveforms, mixer, labels and saved mix.
3. **Links:** event, track, media, collection and band pages signed out, and the
   contribute link, uploads included.
4. **Bands and access:** sign up, join link, roles, leaving, switching, transfers,
   connected apps, the profile page.

## 4. Traps

- **A cold dev server** bundles dependencies on the first visits: `504` on
  `/node_modules/.vite/deps/`, "Failed to fetch dynamically imported module", and
  odd Vue errors after it. Load the page again before believing any of them.
- **`Refused to set unsafe header "Host"`** in the console on a photo or video
  upload is old and harmless: the signed headers include one the browser sets.
- **On a `sync` queue** a photo's thumbnail and a video's transcode run inside the
  upload's own request. Slow there is not slow in production, and an ordering bug
  a real queue would show stays hidden.
- **Moved content outlives the account.** Deleting a band deletes what it holds
  now. Content transferred to another band goes with that band.
- **An abandoned multipart upload** leaves parts in the bucket that no row knows
  about. Cancel through the screen rather than closing the browser.
- **Email stays local**, in Mailpit (sign up sends a verification mail). Check
  that `MAIL_HOST` in `.env` is `127.0.0.1`, and read it with
  `ddev exec curl -s localhost:8025/api/v1/messages`.
- **Headless audio:** a script can check that playback starts and the clock moves,
  not how it sounds. Say so; don't claim audio was heard.
- **Links are secrets**, local ones too: the helpers hide tokens, so keep them out
  of the report.

## 5. Rules for a finding

- **Reproduce it twice** before reporting it.
- **New or old.** Read the same path on the base (`git show origin/master:<file>`).
  A bug production already has is reported separately and never blocks the change.
- **Try before saying it cannot be tested.** Run it and quote the error.
- **Say what you saw and what you inferred**, apart.

## 6. Report

Lead with the verdict and what it covers: `Smoke (Small) on <commit hash>, plus
uncommitted changes: no blockers`. Then, briefly:

- what was exercised, pass or fail,
- each defect: steps, expected, actual, evidence, new or already live,
- what was not tested and why.

## 7. Keep what it found

Fix defects only if Ben asked for that; otherwise report them and wait. A fix
gets a deterministic PHPUnit or Vitest test where one can catch it; if only a
browser can, say so. If the next run would need a helper you wrote, add it to
`tests/smoke/lib.mjs`.
