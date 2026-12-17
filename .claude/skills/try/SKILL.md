---
name: try
description: "Set up local data so Ben can try a change in the browser, then hand him the URL to open. Use when asked to set up local data, seed some records to test something, or get a screen ready to look at locally. Also run by /sh, so he can try a change while its PR is in review."
argument-hint: "[what to set up, e.g. an event with 30 photos and two multitrack songs]"
---

# try

Ben wants to see a change working locally. Make sure the local app runs the
branch, set up the data that shows it, and finish with a URL he can open.
`$ARGUMENTS` says what to set up. If it is empty, work it out from the branch's
diff and say what you chose.

Local only. **Never production** (`bandbootlegs.com`, or `mini-db bandbootlegs`).

## 1. Read the change first

`git diff origin/master...HEAD` plus any uncommitted work. Decide which
screen(s) prove the change and what data each one needs: the case the change
is about, the ordinary case next to it, and a boundary (empty, a long name, a
member rather than the owner, a signed-out visitor on a share link, a phone
width) if the change has one. Pick the URL now. The data serves the URL.

## 2. The local app

| | |
|---|---|
| URL | `https://waves.ddev.site` |
| Login | `ben@mysonido.com` (user 1, his own password; never reset it) |
| Database | Postgres `db`: `ddev exec "psql -c '...'"` |
| Storage | `.env`'s `TRACKS_DISK` bucket (R2) |

This is Ben's own local data, and the only copy. Never drop, reset, re-seed or
bulk delete anything in it. Find his band with
`ddev exec "php artisan tinker --execute='echo App\Models\User::find(1)->bands()->get([\"bands.id\",\"name\"]);'"`.

## 3. Make sure local runs this branch

- **Checkout:** the main checkout must be on this branch (`git branch --show-current`).
  If it isn't, ask before switching: it may hold other work.
- **Frontend:** `cat public/hot` must name `https://waves.ddev.site:5173`. If
  it's missing, the browser gets the stale prod build, not this branch: ask Ben
  to start `ddev vite` in his own terminal. Never run `npm run build`.
- **Migrations:** `ddev exec php artisan migrate:status`. Run pending ones with
  `ddev exec php artisan migrate`, naming them first. If one would change or
  delete existing rows, ask first.
- **Queue:** `QUEUE_CONNECTION` is `sync` locally, so peaks and thumbnails run
  inline. If `.env` says otherwise, `ddev exec php artisan queue:work --stop-when-empty`
  after creating tracks or media.

Never start a PHP server on a port or hand over a container IP.

## 4. Look before writing

Query what is there before adding anything: Ben's bands and their members,
existing events, tracks (with channels and peaks), media and collections. Reuse
records where they fit and add only what is missing. Name new ones so they read
as test data and are easy to find again (realistic, but recognisable as a set,
e.g. events called "Try: …").

## 5. Create the data

Prefer **Eloquent in tinker**, so model hooks run (share tokens, band scoping,
ordering). Put the script in `storage/app/` (the web container can't see the
scratchpad), and delete it after:

```php
<?php // storage/app/try.php
$user = App\Models\User::find(1);
$band = $user->currentBand();   // or the band the change is about
// create records here, with band_id and user_id set; echo the ids you make
```

```bash
ddev exec "php artisan tinker --execute='require storage_path(\"app/try.php\");'"
```

For bulk rows or flags where no hook matters, use SQL through `psql`.

- **Files:** a track or photo row with no object behind it shows as broken.
  Reuse existing objects (point new rows at an existing key) where that is
  enough. Upload new ones only when the change needs them, keep them small
  (a few seconds of `.wav`, small images), and put them under the band's
  normal prefix through `TrackStorage` / `MediaStorage`. Check `AWS_BUCKET` in
  `.env` isn't the production bucket before writing anything to it; if unsure,
  ask.
- **Other users:** a second member (for member-versus-owner cases) is a new
  user with an obviously fake email (`try-member@example.test`) and a known
  password, added to the band through `band_user`.
- **No email to anyone.** `MAIL_MAILER` may be real SMTP locally. Don't
  trigger mail, and say so if a model sends one on create.
- Keep the new ids, and the SQL that undoes any change to an existing record,
  for the hand over.

## 6. Check it

Read the data back and confirm it is what the screen will show (counts, the
edge case rows, the order). Then check the app serves it:

```bash
ddev exec 'curl -s -o /dev/null -w "%{http_code}\n" -H "X-Forwarded-Proto: https" -H "Host: waves.ddev.site" http://127.0.0.1/<path>'
```

That proves only that the route answers. For a public share page, `shot
https://waves.ddev.site/<path> /tmp/claude-…/try.png` and read the screenshot.
For a signed-in page, sign in as a test user you created (never Ben's login)
with a Playwright script (see the sandbox notes on `shot`), or say the page
itself wasn't loaded. A row in the database isn't proof: a list can filter it
out (wrong band, wrong event).

## 7. Hand over

Lead with the URL, as a full link to the exact screen, then:

- **Sign in as** the test user, if it isn't Ben's own login.
- **What to look for:** the specific things on that screen that show the
  change, including the edge case and where to find it (which event, which row,
  which channel).
- **What wasn't checked**, plainly (the page wasn't opened, `ddev vite` wasn't
  running, audio wasn't played).
- **What was created**, with ids, objects uploaded, and what changed, with the
  undo SQL. Offer to clean it up, but don't unless asked.

Keep it short.

If the code changes while he is trying it, tell him in one line what is
different. Don't reset or delete his records without asking.
