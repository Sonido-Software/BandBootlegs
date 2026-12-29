# Band Bootlegs

Band Bootlegs is a Laravel + Inertia + Vue app for uploading, browsing, and sharing
audio. Multitrack `.wav` files are streamed with a per-channel waveform mixer
(wavesurfer.js + Web Audio). **Events** group tracks and collect photos/videos
from a show, rehearsal, or session, and anything can be shared via an
unguessable public link.

## Environment & commands

This project runs under **ddev** (PHP 8.4, Node 24, PostgreSQL 18). Run tooling
*through* ddev, never bare:

- `ddev artisan …`, `ddev composer …`, `ddev npm …`
- `ddev artisan test` — run the test suite (PHPUnit, `tests/Feature`)
- `ddev artisan migrate`
- `ddev artisan queue:work` — required for background jobs (queue is the
  `database` driver); peaks extraction and thumbnails won't run without it

### Frontend / hot reload

- **Don't run `vite build` / `npm run build`.** Development is HMR via the Vite
  dev server. After editing Vue/JS, HMR picks it up — no build step.
- Start it with **`ddev vite`** (custom command wrapping `npm run dev` inside the
  web container; run it in its own terminal and leave it open). It writes
  `public/hot` → `https://waves.ddev.site:5173`, which ddev-router exposes over
  TLS. Verify with `cat public/hot` and `curl -sk https://waves.ddev.site:5173/@vite/client`.
- The on-disk `public/build/manifest.json` is a **stale prod build**. Feature
  tests that render a brand-new Inertia page must call `$this->withoutVite()` in
  `setUp()`, or they fail with "Unable to locate file in Vite manifest".

## Architecture

- **Stack:** Inertia 2 + Vue 3, PrimeVue 4 (Aura theme, dark mode via `.dark`),
  Ziggy for `route()` in JS, Uppy for uploads, wavesurfer.js for waveforms.
- **Storage:** object storage is the `tracks_disk` filesystem (Cloudflare R2 via
  the `s3` driver in prod; `local` works for dev). `App\Services\TrackStorage`
  and `App\Services\MediaStorage` share the S3 plumbing through the
  `App\Services\Concerns\InteractsWithS3` trait. Large files (multi-GB video,
  `.wav`) upload **direct to the bucket** via S3 multipart, signed by app
  endpoints (no Companion). Keys are band-scoped: `bands/{id}/…` for track
  channels, `media/bands/{id}/*` for media — ownership is enforced from the key
  prefix on the upload endpoints (no row exists yet). Objects uploaded before
  bands keep their old `users/{id}/` keys.
- **Bands:** a `Band` owns all content (`band_id` on events, tracks, media,
  collections, channel templates); `user_id` there only records who created it.
  Users join bands through `band_user` (role `owner` or `member`) and work in
  `users.current_band_id` — use `$this->band($request)` in controllers for
  listings and new content. Opening another band's item switches to it
  (`enterBand`). The band's `share_token` is its public page (`/u/{token}`);
  its `invite_token` is a rotating join link (`/join/{token}`, owner-minted, no
  email step). A band always keeps at least one owner. Items and whole events
  can move between a user's bands (`transferTo`): they leave the old band's
  event/collections, and stored objects keep their original band's key prefix,
  so never infer a saved row's owner from its key.
- **Models & relationships:** a `Track` belongs to at most one `Event`
  (`tracks.event_id`, nulled on event delete — events are folders, not playlists).
  `Media` (photos/videos) likewise optionally belongs to an `Event`.
  *Cross-event playlists are a planned separate "tags" relationship — keep it
  distinct from events; it is not built yet.*
- **Jobs:** `ExtractPeaks` (waveform envelope from a `.wav`) and
  `GenerateThumbnail` (downscaled JPEG for images via GD; videos are skipped —
  poster frames would need ffmpeg).
- **Sharing:** `share_token` on `Track`, `Event`, and `Media` powers public,
  unauthenticated routes. A shared event streams its own tracks/media through
  the event token, so members don't each need their own link.
- **Authorization:** policies are auto-discovered (`App\Policies\{Model}Policy`):
  any member of the owning band may view/edit content; only the band owner
  renames the band or toggles its public page. Controllers call
  `$this->authorize(...)`; form requests authorize via `$user->can(...)`.

## Conventions

- Match the surrounding code's comment density and style — existing files favor
  short "why" comments over narration.
- Keep controllers thin; storage/IO logic lives in the `Services`.
- New Inertia pages go under `resources/js/Pages/<Area>/`; shared public pages
  render under `PublicLayout`, authenticated ones under `AuthenticatedLayout`.
- Navigation: Events (home after login), Library (`/tracks`, `/videos`,
  `/photos` behind `LibraryTabs`), Collections. Detail pages get a
  `breadcrumbs` prop from their controller (parents only, following the data,
  not the URL) and pass it to the layout; phones turn the last one into the
  back link.
- The layout's global "+ New" menu reaches page upload code through
  `resources/js/lib/newActions.js`: a page that can take uploads calls
  `useNewActions({...})`, and picks made elsewhere are stashed and replayed on
  the page that can.

## Git

- **Never commit (or push) unless I explicitly ask you to in that message.**
  Finishing or verifying work is not a request to commit — leave the changes
  staged-or-unstaged and wait. "Execute/implement/fix X" means write the code,
  not commit it.
- Work goes through pull requests: `/start` plans it and makes the branch,
  `/sh` commits, pushes and opens the PR, `/try` sets up local data to see it,
  and `/land` merges it. `/smoke` is an optional browser check that only Ben
  starts. Never commit to `master` directly. A push to `master`
  deploys to production (Forge push-to-deploy).
