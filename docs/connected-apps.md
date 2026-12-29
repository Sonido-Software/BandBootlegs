# Connected apps

GigWithMe (`~/dev/gigwithme`) can create a band's events here and get upload
links for them. A band's owner allows it; the permission covers that one band.

## Connecting

1. The app sends the owner to
   `/connect?app=gigwithme&return=…&state=…&challenge=…&external_id=…&external_name=…`.
   `challenge` is the SHA-256 (hex) of a secret verifier it keeps.
   `App\Services\ConnectService` accepts only apps in `config('services.connect')`
   and an https `return` that is exactly their callback path on one of their
   hosts (`CONNECT_GIGWITHME_HOSTS`), so the code can't be sent anywhere else.
2. The owner picks one of the bands they own and approves. They go back to
   `return?code=…&state=…`, or `?error=cancelled&state=…`.
3. The app's server swaps the code: `POST /api/connect/token {code, verifier}`
   gives `{token, band}`. A code works once, for 10 minutes, and only with its
   verifier. We keep hashes of codes and tokens, never the values.

Owners disconnect it on the band page. The app can too: `DELETE /api/connection`.
Its events and upload links stay either way.

## Creating an event

`POST /api/events` with the bearer token and
`{ref, name, type, date, location?, url?, upload_link_days?}`:

- `ref` is the app's own id. Asking again returns the same event.
- If the band has exactly one event of that type on that date, made by hand,
  that one is used as it is. What people wrote is never edited.
- `url` is the app's own page for it, shown to the band as "View in GigWithMe"
  on the event. Asking again updates it. A link off the app's hosts is ignored.
- `upload_link_days` also returns an upload link (an `EventInvite`,
  `/contribute/{token}`). Asking again extends the same link, or makes a new
  one if a member turned it off.
- Moving an event to another band drops its `ref` and `url`.
