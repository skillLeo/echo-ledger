# Madad API

The addresses Madad adds to the server, one heading per card. They stand apart from [API.md](API.md), and none of them
exists until the door is open.

## The doors

`MADAD_OPEN=true` (`config/madad.php`, `open`) opens them. They are shut by default, and anything but a clear yes (`true`,
`1`, `on`, `yes`) keeps them shut: every address below then answers 404. The routes are cached on a server, so after opening
run `php artisan config:cache` and `php artisan route:cache` again. Shutting needs only `config:cache`, as every address asks
the setting first.

`App\Providers\MadadServiceProvider` reads every file in `web/routes/madad/`. The file's ending says who it is for:

| File | Address | Route name | Who gets in |
|---|---|---|---|
| `<card>.api.php` | `/api/madad/…` | `api.madad.…` | A signed-in app, with today's app locks (sign-in, suspension, app version, platform, 240 calls a minute) |
| `<card>.web.php` | `/madad/…` | `madad.…` | A signed-in person in the browser, with the console's locks and 600 calls a minute |
| `<card>.relay.php` | `/api/internal/madad/…` | `api.internal.madad.…` | The relay, by its signature ([API_ASSIST.md](API_ASSIST.md), "Internal") |
| `<card>.public.php` | `/m/{token}…` | `public.madad.…` | Whoever has the link, without sign-in ("Pages opened by a link") |

The locks are those of today's addresses, and `MadadRoutesTest` compares them: a lock those get must come to these doors too.

- A page of the web door that changes something adds `EnsureConsoleAccess::class.':full'` itself. The door asks only for
  the console that reads.
- The relay's signature lets the same request through again for 60 seconds, so every relay address that writes must do no
  harm when it comes twice.

### Pages opened by a link

`App\Http\Middleware\MadadPublicPage` stands around every one of them:

- The address holds the link's secret, `{token}`, 43 characters (32 random bytes in base64url), and nothing else. Store and
  look up its SHA-256 only, as `App\Services\ShareLinks` does.
- A card answers 404 for every link that does not open. The visitor then gets one and the same page, whether the link is
  unknown, has ended, was taken back, has no link's form, or the flag is off.
- A right link always opens. Wrong links are counted for each network (an IPv6 address by its /64): 30 in 10 minutes, or the
  card's own `wrong_links` in `config/madad.php`; past that a wrong link gets `429` with `Retry-After`. An answer that is an
  error counts as wrong, a form sent back (422) does not. One network may make 120 requests a minute.
- Every answer, also 404, 429 and 500, carries `Cache-Control: no-store`, `X-Robots-Tag: noindex, nofollow` and
  `Referrer-Policy: no-referrer`.
- There is no session and no cookie. So there is no `$errors` in a view, no `old()`, and no CSRF token, which nothing needs:
  another website has nothing to use.
- `GET` changes nothing.

A new public file is a decision: its name goes into `MADAD_PUBLIC_FILES` in `MadadRoutesTest`, or the test fails.

## Adding addresses

A card changes only its own files and its own lines, so two cards never meet:

1. `web/routes/madad/<card>.api.php` (or `.web.php`, `.relay.php`, `.public.php`): paths and names without the prefix, as the
   door adds it. One method for each address. Every app address names its right: `abilities:library:read`.
2. The card's flag. An app's address and a page add `EnsureMadadOpen::class.':md_window'`, which answers 404 while the flag
   is off for the person asking (`:gt_captions,md_window` opens for any one of them). The relay's and the public addresses
   have nobody signed in, so the card asks `InterfaceFlags::active()` for the person whose call or link it is, and answers
   404 itself.
3. `web/tests/Feature/Madad/routes/<card>.php`: a case for each address (below).
4. `web/config/madad.php`: the card's own array, read as `config('madad.<card>.<name>')`.
5. This page: the text under the card's own heading.

### The case file

`MadadRoutesTest` fails for an address with no case, no name, no right or no flag, for one that leaves a lock out, and for a
name used twice. It then calls each address:

| Who calls | App | Page | Relay |
|---|---|---|---|
| Nobody | 401 | 401 | 401 |
| The owner with every right but the one it needs | 403 | | |
| A device's token | | | 401 |
| Another person of the same workspace | 404 | 404 | |
| Another workspace | 404 | 404 | |
| The owner, in their other workspace | 404 | 404 | |
| Things that do not belong together (`mixes`) | 404 | 404 | 404 |
| The owner, or the relay, while the flag is off | 404 | 404 | 404 |
| The owner, or the relay | the case's `answer` | the case's `answer` | the case's `answer` |

```php
return [
    'api.madad.notes.show' => [
        'method' => 'GET',
        'right' => 'library:read',
        'flag' => 'md_window',
        'answer' => 200,
        // Makes the owner's own thing; `body` when the address reads one.
        'make' => fn (Device $owner) => ['uri' => '/api/madad/notes/'.madadNote($owner)->id],
    ],
    'public.madad.page' => [
        'method' => 'GET',
        'flag' => 'md_agreed',
        'answer' => 200,
        // The secrets of three links: one that opens, one that ended, one that was taken back.
        'links' => fn (Device $owner) => ['right' => $a, 'ended' => $b, 'taken back' => $c],
    ],
];
```

- `answer` is a success (200, 201, 202 or 204); any other would prove nothing.
- `flag` is one name or a list; for the try with the flag off, all of them are off. An app that has to know why may answer
  `403` with the code `turned_off` there: its case says `'off' => 403`.
- A relay address that names nothing, is sent nothing and answers nothing of a person says `'nobodys' => true` in place of
  `flag` and `mixes`.
- An address that names two things or more, in its path, its query or its body, needs `mixes`:
  `fn (Device $owner, Device $stranger) => [['uri' => …, 'body' => …]]`, calls by the owner with one thing of their own and
  one of the stranger's. Every relay address needs them too.
- An address that names no thing at all (a list, or one that makes something new) sets `'list' => true`, and `make` also
  returns `secret`, a text only its owner may read. Others then get the same answer without that text.
- For a public page the test compares an unknown link, one that ended, one that was taken back, one with no link's form and a
  right one while the flag is off: the same status, headers and body, in about the same time. It also fails when a `GET`
  writes to the database, when an answer sets a cookie, and when the secret reaches a query or the log.

The test is one file: `vendor/bin/pest tests/Feature/Madad/MadadRoutesTest.php`.

# Cards

## MA-14b

The keys calls are heard and checked with. A super admin types them on Admin › Keys for calls, one for each company, from a
project or account of its own: the key the server uses for the transcripts, the Call Assistant or AI notes is refused there,
so that calls never use up their limits.

### `GET /api/internal/madad/engine-keys`

For the relay. Never kept by a cache:

```json
{"keys": {"groq": {"key": "…"}, "soniox": {"key": "…", "region": "us"}}}
```

- The names: `soniox`, `groq`, `elevenlabs`, `assemblyai`, `gemini`, `azure_mai`, `openai`, `echonova`, `munsit`,
  `anthropic`.
- `region` stands where a company's keys belong to one place, by the name `services/madad-engines` has for it. A key is not
  known at another place, so the relay uses this one.
- A company is missing when it may not be used, has no key, or when the server uses the same key for something else by now.
  The relay then goes on without it. With no company left, `keys` is `{}`; so it is while the list of closed companies
  (`madad.MA-04d.engines_not_allowed`) is missing or names a company nobody knows.
- The relay keeps the keys in memory only, and forgets one that is missing in the next answer.

## MA-04d

A ticket lets the app send the sound of one captioned call to the relay, and names what the person may use in that call.

### `POST /api/madad/calls/{session}/ticket`

`{session}` is the recording's id. Needs the right `stt:token`. At most 30 a minute for one person. Every field may be
missing:

```json
{"file_id": "01J…", "langs": {"me": "ur", "them": "ar-AE"}}
```

- `file_id`: the project chosen for the call. Left out, the last choice stays; `null` means no file.
- `langs`: the language of each side, when known.

`200`, never kept by a cache:

```json
{"url": "wss://relay.example.com/v1/call", "token": "…", "expires_at": "2026-12-25T12:15:00+00:00", "rights": ["ear2", "checks"]}
```

The app opens `url` with the token in the `Authorization` header, never in the address. A ticket lasts 15 minutes; ask
for the next one 2 minutes before its end. When there is no ticket the captions go on without checks.

| Answer | When (in this order) |
|---|---|
| `404 session_not_found` | Not a recording this device made in this workspace |
| `409 session_not_recording` | The recording is over, or older than 4 hours |
| `404 file_not_found` | `file_id` is not the person's own project in this workspace |
| `403 not_allowed` | The person may only view in this workspace |
| `403 turned_off` | Every part is turned off for this person |
| `403 feature_not_in_plan` | The plan does not give it (`feature`, `lowest_plan`) |
| `402 budget_exhausted` | AI is paused for everybody (`reason`: `ai_paused`), or the person's month is used up |
| `503 provider_not_configured` | No relay, no key, or no engine that may be used |
| `503 relay_unavailable` | The relay does not answer, or does not take these tickets yet |

A person has US$3 of checks a month, and each running call holds back at most US$0.50 of it (`config/madad.php`). The next
ticket of a call holds no second amount. The money is free again when the call is over and its last ticket has run out,
30 seconds later.

### What a ticket says

A compact JWS signed with Ed25519; `web/tests/Feature/Madad/fixtures/call_ticket.json` is a finished example, and the relay
tests against the same file.

| Claim | |
|---|---|
| `iss`, `aud` | `echoledger`, `madad-call` |
| `sub`, `ws`, `sid`, `dev` | The person, the workspace, the recording and the device, as text |
| `n`, `jti` | The number of this ticket among those of its call, from 1, and its own id |
| `iat`, `exp` | Seconds, 900 apart |
| `rights` | Any of `ear2`, `again`, `checks`, `sentences`, `web`, `agreed`. What is not named is a no |
| `langs` | As the app sent them |
| `file_id`, `file_v` | The chosen project, and which choice it is |
| `cents` | What is held back for this call. The relay counts for the call, not for each ticket, and takes off what it spent and did not report yet |

No ticket holds a name, a title or a price.

The web page that follows a call gets another kind (`CallTicket::view`), with no address yet: `aud` `madad-view` and `role`
`viewer`, no right, no money and no file.

### `GET /api/internal/madad/call-keys`

For the relay. The public keys, the newest first; an empty list while there is no key:

```json
{"keys": [{"kid": "k7Qm2xVw", "alg": "EdDSA", "public": "…"}]}
```

An admin makes the key on Admin › API Credentials › New key for calls. Its private half never leaves the server. A new key
takes over by itself: the old one goes on signing until the relay has fetched the new one and then not asked again for 60
seconds (it asks again after 30 when an answer was lost), and stays in the list for 16 minutes after that. This holds for one
relay, and there must be only one: a second one could miss the new key for up to 10 minutes.

For a stolen key: make a new one, then "End the old key now". The old one ends at the server at once, and at the relay with
its next look, within 10 minutes. Until then calls have captions without checks.

## MA-06a

The live streams of a translated call: one engine hears each side and translates it while it is said.

### `POST /api/madad/calls/{session}/ear1`

`{session}` is the recording's id. Needs the right `stt:token`, and the flag `gt_captions` or `md_window`.

```json
{
  "sides": {
    "me": {"language": "ur", "chosen": true, "into": "ar"},
    "client": {"language": null, "into": "ur"}
  },
  "file_id": "01J…",
  "sample_rate": 16000,
  "reports_all": true
}
```

- `sides`: one or both, with the names of `POST /api/stt/token`. `client` is the other people, `them` in the call's record.
- `into` (`ar`, `ur` or `en`): for `client` the language our user reads, for `me` the language the other side hears. The
  server does not compare it with `language`: a side that already speaks it gets a translated stream all the same.
- `language`: what this side speaks. Missing or `null`: nobody knows yet, and the engine listens for Arabic, Urdu and
  English. English may always be mixed in.
- `chosen`: the user picked this language. Only then does the engine keep to it. Leave it out for a language that was
  guessed, or words in another one are lost.
- `file_id`: the project of the call. Its names are heard better and are never translated.
- `sample_rate`, `reports_all`: as in `POST /api/stt/token`.

`200` is the answer of `POST /api/stt/token` (`provider`, `mode`, `expires_at`, `keyterms`, `grants`, `grant_id`) with
`"translate": "on"`. Every grant has the protocol `soniox_rt_header`: open `ws_url` with `api_key` in the `Authorization`
header, and send `init_messages` as they are. The key is in none of them. A stream lasts at most 15 minutes
(`max_session_seconds`, less when the person has less left): ask here again before that and let the new stream take over
while the old one still runs. Report each `grant_id` with `POST /api/usage` as soon as all its streams have ended, also
with 0 ms: until then they keep their places. No report while one of them still runs, as the first one frees both. After a
lost connection send the report of the dead streams first, then ask for new ones.

When captions are switched off for this server, `provider` is `null`, `mode` is `off` and `translate` is `off`.

| Answer | When (in this order) |
|---|---|
| `404` | The door is shut, or both flags are off for this person |
| `429 rate_limited` | More than 30 keys a minute for this device, together with `POST /api/stt/token` |
| `403 not_allowed` | The person may only view in this workspace |
| `422` | A field is not as above |
| `404 session_not_found` | Not a recording this device made in this workspace |
| `409 session_not_recording` | The recording is over, or older than 4 hours |
| `404 client_not_found` | `file_id` is not the person's own project in this workspace |
| `403 feature_not_in_plan` | The plan has no translated captions (`feature`: `call_translate`) |
| `403 not_allowed` | The server asks for `reports_all` and the app does not send it |
| `403 budget_exceeded` | The server's month is used up |
| `403 limit_reached` | The person's minutes are used up (`limit`: `monthly_minutes`) |
| `403 feature_not_in_plan` | The plan has no engine for live captions (`feature`: `live_captions`) |
| `429 live_sessions_open` | Too many live sessions of this person have no usage report yet |
| `503 translation_unavailable` | Too many starts this minute, no room for another stream, another translated call of this person, a third stream for one side, more than 16 streams of this person in 15 minutes, or the engine gave no key. Also when the plan does not have this engine: then the wait is an hour |

After `503` ask `POST /api/stt/token` at once and show captions without a translation. `Retry-After` (also
`retry_after_ms`) says when to ask here again. A call never waits for its translation.

One device starts at most 4 calls a minute, one person 6, one workspace 20 and everybody together 40. At most 6 streams are
open at the same time, which is 3 calls (`config/madad.php`): the engine gives us 10, and Live Translate and the captions of
a busy minute need theirs from the same 10. A person has one translated call at a time. In that call each side may have one
new stream beside its old one, also when all places are taken. The old one counts until it is reported or its time is over,
and until then a third one gets the `503`. One person starts at most 16 streams in 15 minutes, whatever was reported about
them; then `Retry-After` says when the oldest one is over for certain.

Admin counts what was given and refused here with the live captions (Settings, Monthly limit).

Before Madad opens: the price of a translated side in the price table (0.18 dollars an hour, today it counts as 0.12), and
more streams at the same time asked from the engine. Short grants (`streaming.short_grants`) are not needed for this address:
its streams end after 15 minutes either way.

## MC-13

No address yet.

## MM-06c

No address yet.

## MM-13a

No address yet.

## MM-15

No address yet.

## MM-16

No address yet.
