# Playback metrics

The player bar and the mixer report how each song played, to the "Band Bootlegs"
project in PostHog. `lib/playbackMetrics.js` works the figures out and
`lib/playbackReport.js` sends them.

Two settings turn it on: `VITE_POSTHOG_KEY` and `VITE_POSTHOG_HOST`. They are read
when the site is built, so a change needs a deploy. Without them nothing is sent.

## The reports

**`playback_started`**: a song was asked for. **`playback_ended`**: that play is
over. Both carry the same `play_id`. They are sent separately because a phone can
close a page in the background without a word: that play is a start without an ending.

**`mixer_loaded`**: a song's mixer became ready, failed, or was left before that.

### On all three

| Property | Meaning |
| --- | --- |
| `player` | `bar` or `mixer` |
| `song_id`, `show_id` | the song and its show, by number |
| `song_seconds` | the song's length |
| `signed_in` | whether the listener was signed in |
| `$device_type` | `Mobile`, `Tablet` or `Desktop` |
| `$os`, `$os_version`, `$browser`, `$browser_version` | system and browser. Instagram, Facebook and the Google app are named when a link was opened inside them |
| `connection_type`, `connection_speed` | `wifi`, `cellular`…, and `4g`, `3g`… Not from iPhones or Firefox |

### On a start and its ending

| Property | Meaning |
| --- | --- |
| `trigger` | `tap`: somebody picked the song. `auto`: it followed the one before by itself. `resume`: it went on after its earlier play was reported as over |
| `started_hidden` | start only: the screen was locked or the app in the background |

### On an ending

| Property | Meaning |
| --- | --- |
| `ending` | `finished`; `skipped` (another song was picked); `paused` (paused, then left or put away); `left` (closed or navigated away while it played, signed out, or the other player took over); `failed`; `blocked` (the browser refused to start it) |
| `heard_sound` | whether any sound came out |
| `wait_seconds` | from the tap, or the end of the song before, to the first sound |
| `gave_up_after_seconds` | instead of `wait_seconds` when no sound came |
| `seconds_heard` | seconds of the song played |
| `stalls`, `stalled_seconds` | times the music stopped to load, and for how long in total. Loading after a seek doesn't count |
| `stalled_at_end` | it was over while still stalled |
| `error` | kind of error: `load_failed` (the file could not be opened: gone, refused or not a format the browser plays; browsers do not say which), `network` (lost halfway), `decode`, `http_403`… |
| `retries`, `retry_worked` | automatic second tries, and whether the last one brought sound (bar only) |
| `outside_pauses` | pauses by something other than our buttons: a call, another app, headphones unplugged |
| `was_hidden`, `ended_hidden` | the page was in the background at some point, or at the end |
| `nudges`, `snaps` | mixer: times a channel was sped up or slowed down to get back in time, or was moved there at once. Only the fallback does this |

### On the mixer's reports

| Property | Meaning |
| --- | --- |
| `result` | `ready`, `failed` or `left` (`mixer_loaded` only) |
| `ready_seconds`, `gave_up_after_seconds` | from opening the song to ready, or to giving up (`mixer_loaded` only) |
| `engine` | `decoded`: the app decodes every channel, exactly in time. `elements`: the fallback, one ordinary audio player per channel |
| `fallback_reason` | `unsupported` or `no_web_audio` (the browser can't), `timeout` (over 20 seconds), `network`, `http_…`, `bad_file`, `decode`, `other` |
| `channels` | number of channels |

## Reading the figures

- Read shares, not totals: ad blockers stop some reports, and a report that can't
  be sent is dropped.
- A paused song is reported as over when the page goes to the background, since
  that may be the last we hear of it. Resuming it starts a new play, so for waits
  look at `tap` and `auto` only.
- The mixer's `wait_seconds` is short: the button only works once it's ready. Its
  real wait is `ready_seconds`.
- For how often the mixer falls back, count `result = ready` only. Leaving the page
  cancels what is still loading, which looks like a `network` fallback.
- A locked screen and an app in the background look the same to a page.
- Every page load counts as a new person in PostHog. Nothing links two visits.
- iPhones report iOS 18.6 from iOS 26 on; go by the browser's version there.

## Never sent

Names, email addresses, song or show titles, and page addresses: a shared page's
address is what lets people in. `playbackReport.js` drops every property that isn't
on its list, and any text that isn't a short code. PostHog is asked not to work out
a location, and the project drops IP addresses.
