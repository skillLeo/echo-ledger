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
  error counts as wrong, but not `409`, `422` or `429`: a card gives those only for a link that opened. One network may make
  120 requests a minute.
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
- A relay address that is sent a list of things and answers for each says in which list of its answer the refused ones stand,
  as `'refused_in' => 'stop'`. The test then looks there for every id of the `mixes`, and for the owner's own while the flag is
  off, in place of a 404; the owner's own must not be there otherwise.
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
| `402 budget_exhausted` | `reason`: `ai_paused` (AI is paused for everybody), `call` (this call has used up its checks), `held` (what is left of the month is held back for the person's other calls: try again after a few minutes) or `month` (the month is used up) |
| `503 provider_not_configured` | No relay, no key, or no engine that may be used |
| `503 relay_unavailable` | The relay does not answer, or does not take these tickets yet |

A person has US$3 of checks a month, and each running call holds back at most US$0.50 of it (`config/madad.php`). The next
ticket of a call holds no second amount. The money is free again when the call is over and its last ticket has run out,
30 seconds later; so also when the recording was erased for good. What the call spent by then is booked (MA-13a): its row
stays for that, with ids, times and numbers only, and goes 3 days later (sooner with its person or its workspace).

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
| `cents` | What this call may still spend from now on, in US cents: at most 50 in a whole call, less what was reported for it. The relay spends no more than `cents` less what it spent on the call and did not report yet, and reports a call's costs with its recording when the call ends |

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

`{session}` is the recording's id, or that of a call read without saving (`keep: "nothing"`): its captions keep nothing. Needs the
right `stt:token`, and the flag `gt_captions` or `md_window`.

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
| `409 keep_nothing` | A call read without saving that another device opened, or that is older than 4 hours |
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

## MA-12b

What stood on the screen stays with the recording: the last record of every line of a captioned call, as
[MADAD_CONTRACT.md](MADAD_CONTRACT.md), section 4, writes it. The app sends them once, after the call and after its live
captions.

### `PUT /api/madad/calls/{session}/lines`

`{session}` is the recording's id. Needs the right `sessions:write`. At most 10,000 lines and 8 MB:

```json
{"contract": "1.3.0", "lines": [{"id": "them-142", "side": "them", "n": 142, "rev": 9, "state": "clear", "…": "…"}]}
```

- Lines only: never a card, a sentence or the deal. A line that was taken back (`line.gone`) is not among them.
- The order does not matter. The texts are kept to the last space.
- A line that stands there twice is kept once: the record with the higher `rev`.
- A field the server does not know is left out, and so is `meta`. A known field of another kind (a number where a text
  belongs) refuses all of it, so that nothing is kept by half.

`201` when they are kept, `200` when some were there already. The first ones count, and later ones change nothing:

```json
{"lines": 412, "contract": "1.3.0"}
```

| Answer | When (in this order) | The app |
|---|---|---|
| `404 not_found` | The person does not have the call window (`md_window`) now | comes again, for 14 days |
| `403 not_allowed` | The person may only view in this workspace | throws them away |
| `404 session_not_found` | Not the person's own recording in this workspace, or deleted | throws them away |
| `409 keep_nothing` | The call is read only and keeps nothing | throws them away |
| `409 audio_only` | The recording is kept as audio only | throws them away |
| `409 no_captions_yet` | The live captions are not here yet | comes again |
| `413 too_large` | More than 8 MB | throws them away |
| `422 validation_failed` | `errors` names the place, such as `lines.3.heard.text`, never what stands there | throws them away |
| `401`, `429`, any `5xx`, no answer at all | Signed out, too many at once, the server's own trouble, no internet | comes again, for 14 days |

They hang on the live transcript, packed and sealed. They go with it in every way a recording can go, stay when only the sound
is deleted, and stand in the person's own export as `live-captions-records.json`. Records that cannot be opened never stop an
export: they are left out, and `could_not_be_opened` names their file at that recording in `manifest.json`. No address gives
them back, and no page shows them. In the server's own code `App\Services\Madad\CallLines::of($recording)` does.

## MA-04e

A ticket lasts 15 minutes. With this question, which the relay asks every 15 seconds for all its calls at once, a person who
was removed, signed out or lost the plan loses the checks within seconds and not only when the ticket ends.

### `POST /api/internal/madad/calls/must-stop`

For the relay. The `sid` of each running call, at most 1,000 in one question:

```json
{"calls": ["01J…", "01J…"]}
```

`200`, never kept by a cache. A call that is not named goes on as it is:

```json
{"stop": ["01J…"], "without": [{"call": "01J…", "right": "checks"}]}
```

`stop` ends the call at the relay; the captions go on without checks. `without` takes one right away from a call that goes on:
only rights its newest ticket gave. A right that comes back later is in the next ticket, not here. `file` stands there when
the project chosen for the call is gone, or the person chose none: the relay forgets everything it has of that file, and the
call goes on.

A call stops when one of these is true. The answer never says which: they all look the same, and the app hears its reason
when it asks for the next ticket.

- The server has no ticket for this call, or its recording or its person is gone.
- The account is blocked.
- The person is not in the workspace any more, or may only view there.
- The device is signed out or removed, or its sign-in ran out.
- The recording is over, in the Trash, or older than 4 hours.
- Every part this call had is turned off for this person, or not in the plan any more.

`422 validation_failed`: not a list, more than 1,000, or an entry that is no id. An id that was not asked about never stands
in the answer. No answer, or one that is not exactly this form, changes nothing: the relay asks again after 15 seconds, and
the end of the ticket stays the last stop. AI that is paused for everybody does not end a running call; the next ticket is
refused. Engines that were switched off are not named here either: the relay reads those itself.

## MA-14a

Which engines, judges and models may get something of a call. A super admin switches them on Admin › Engines for calls. A row
can be on only while nothing in it is missing: its price, its time limit, how long the company keeps what it gets, how that is
deleted, that it does not train on it, its name on our privacy page, and a key of its own.

### `GET /api/internal/madad/engines`

For the relay, which asks every 15 seconds. Never kept by a cache, so a switch counts with the next question:

```json
{
  "engines": {
    "mai-2.5": {"enabled": true, "model": "MAI-Transcribe-2", "region": "southeastasia", "timeout_ms": 4000, "relays": 1},
    "gemini-3.8-flash": {"enabled": true, "model": "gemini-3.8-flash", "timeout_ms": 5000, "opted_out": true, "relays": 1}
  },
  "models": {"claude-haiku-5-5": {"timeout_ms": 5000}},
  "asks": {"first_look": {"models": ["claude-haiku-5-5"], "timeout_ms": 1200, "most_asks": 1000, "most_cents": 15}},
  "companies": {
    "azure_mai": {"at_once": null, "streams": null, "a_minute": 299, "a_day": null, "wait_seconds": 0},
    "gemini": {"at_once": null, "streams": null, "a_minute": null, "a_day": null, "wait_seconds": 0},
    "anthropic": {"at_once": null, "streams": null, "a_minute": 1999, "a_day": null, "wait_seconds": 41}
  }
}
```

- What is not named is off, also when its company has a key in `engine-keys`. `engines` holds the engines and the judges by
  their ids in `services/madad-engines`, with the settings that crate takes; `models` the models that read words of a call.
- `opted_out` stands only where an engine asks for it: an admin confirmed that training is switched off in our account.
- `asks` holds what the models may be asked during a call (MM-14b, below).
- `companies` has each company of an open row. The four numbers are the room of ONE relay: under half of what the company
  allows our account, all relays together, because the customers' transcripts run in the same accounts. `null`: the company
  names no such limit. `streams` are live connections; a call with translation takes two.
- `wait_seconds` above 0: the company told the server itself "too many". The relay sends nothing there until the seconds are
  over, and goes on without it.
- Nothing open is `{"engines":{},"models":{},"asks":{},"companies":{}}`. No answer, or one that is not exactly this form: the relay keeps
  what it has for one minute at most, then uses no engine.

## MA-13a

How well the calls are heard, in weekly counts, and what that costs. No word, name, number that was said, or id of anybody is
in the two tables (`madad_numbers`, `madad_screen_numbers`). The page is Admin › Usage › Calls: how well we hear, for the super
admin.

### `POST /api/internal/madad/calls/numbers`

For the relay, at least every 2 minutes while a call goes on, and at its end. The call outlives its recording: a part that
comes after the recording was erased for good is counted and booked like any other. It goes with its person and its workspace;
then the answer is `404`. A part counts once: sent again it changes nothing, also with other numbers in it.

```json
{"call": "01J…", "part": 3,
 "rows": [{"language": "ar-AE", "engine": "mai-2.5", "job": "ear2", "asked": 12, "right": 10, "wrong": 1,
           "tries": 14, "no_timeout": 1, "within_1200": 9, "within_2500": 12, "within_6000": 13,
           "sound_ms": 61000, "cost_micro_usd": 6100}],
 "screen": [{"language": "ar-AE", "clear": 9, "marked": 1, "question": 1, "unchecked": 1, "clear_checked": 2,
             "clear_wrong": 0, "red_lines": 3, "red_gone_6000": 2, "speech_ms": 75000}]}
```

`200 {"counted": true}`, or `{"counted": false}` for a part that was counted before.

- `call`: the recording's id, one that got a ticket (MA-04d). `part`: a whole number from 1 to 100,000 that only goes up within
  a call; numbers may be left out. A part goes on with the same number until it is answered.
- `rows` and `screen`: at most 100 each, one of them not empty. A count that is left out is 0.
- `language`, `engine`, `job`: only what `config('madad.MA-13a')` lists. Arabic also by country when it is known (`ar-AE`),
  `ar-mixed` and `ur-mixed` with English words inside, `other` for a language that is not listed. `job`: `ear1`, `ear2`, `again`,
  `judge`, `translation`, `checks` (is an advice proven), `answers` (What to say and the short answers), `missed` (What did I
  miss?). The last three have no facts: `asked`, `right` and `wrong` stay out, and the page shows a dash.
- Facts: `asked` (key facts it was asked about), `right`, `wrong`. The rest nobody could tell. So for `ear1` a fact is right when
  the loop ended clear and its word stayed.
- Tries: `tries` (clips sent, or lines for a translation), and of those without an answer why: `no_timeout`, `no_rate_limited`,
  `no_auth`, `no_refused`, `no_network`, `no_bad_answer`, `no_cannot_tell`, `no_other` (switched off, no driver, too short …).
- Speed: answers `within_1200`, `within_2500`, `within_6000` milliseconds; each counts the faster ones too.
- `sound_ms`, and `cost_micro_usd` in millionths of a US dollar.
- `screen`, what the person saw of a language: how the key facts stood in the end (`clear`, `marked` with a red line, `question`,
  `unchecked`); clear ones whose truth became known later (`clear_checked`) and how many of those were wrong (`clear_wrong`);
  `red_lines`, and those gone within 6 seconds; `speech_ms`.

`cost_micro_usd` is booked with the count, both or neither, as `call_checks` in the usage ledger of the person whose call it is.
Whose it is comes from the server's own row of the call. So the person's next ticket holds that much less.

| Answer | When |
|---|---|
| `404 session_not_found` | No call with a ticket has this id, its last ticket ended more than 24 hours ago, or the checks are off for its person and its last ticket has ended. A call that runs while somebody turns them off still books what it spent |
| `422 validation_failed` | Anything but known names and whole numbers in their limits. Nothing is counted. The message names the row and the field, never what was sent |

After the call the server adds `final_checked` and `final_same` (what the best engine heard in the whole recording) with
`CallNumbers::count()`; the relay cannot send them.

## MC-13

No address yet.

## MM-06c

No address yet.

## MM-13a

The page where a client says whether an agreement is right. It needs no account and no JavaScript, sends nobody on to another
address, and speaks the languages of the agreement (`?lang=`, else the browser's, else the agreement's first). It stands
behind `md_agreed` of the person who made the link.

| Address | What it does |
|---|---|
| `GET /m/a/{token}` | The newest version that was sent: from whom, when the call was, the points. `?step=different` shows the same points to tap, with a field; `?step=done` the last answer's page |
| `POST /m/a/{token}` | One answer: `answer` (`yes` or `different`), `fingerprint` and `code` from the page that was opened; with `different` also `line` (the tapped point, from 0), `words` (at most 500 letters), or both |
| `GET /m/a/{token}/copy` | The same in all its languages with the last answer, as `agreement-record.html` |

`POST` answers with a page too: `200` saved; `409` the text is another one now, and the page shows it; `422` not saved (no
code of an opened page or one older than 24 hours, sent from another website, too long, nothing said, or pressed by the
person who made the link, in a browser where they are signed in); `429` five answers came through this link in 24 hours. The
same press sent twice is saved once; another answer with a code that was used is `422`.

`App\Services\Madad\AgreementLinks` is the only way to the links:

```php
['link' => $link, 'url' => $url] = $links->make($agreementId, $projectId, $workspaceId, $userId); // version 1's id; the address is given this once
$links->sentAgain($link);                              // it was sent once more: open for 90 days from now; false when it is over
$links->takeBack($agreementId, $workspaceId, $userId); // every link to the agreement, from the next request on
```

- A link ends 90 days after it was last sent or answered, never later than 365 days after it was made. Opening it does not
  count. A link that ended or was taken back never opens again.
- It is also shut while its person only watches in the workspace, is deleting their account, or does not have `md_agreed`;
  when they leave the workspace it is taken back.
- `client_agreement_links` keeps the SHA-256 of the secret. `client_agreement_answers` is only ever added to: the version,
  the fingerprint of the text that was shown, the answer, the words (encrypted) and the time. Nobody knows who pressed, so
  every sentence says "someone with the link".
- The words are a stranger's: show them as text, and give them to no AI and no fact before the person tapped "Right".
- The names, topics and prices stand only in the page's body, never in its address, title, preview, headers or file name.

## MM-13b

The app's side of that page, for the person who made the agreement and nobody else: every other id answers `404`. It stands
behind `md_agreed`. `{agreement}` is the id of any version. The server sends nothing to the client: the app gets the address
and opens WhatsApp or the share sheet, and a person presses send.

| Address | Right | What it does |
|---|---|---|
| `GET /api/madad/agreements/{agreement}/links` | `library:read` | Whether a link is open and what came back |
| `POST /api/madad/agreements/{agreement}/links` | `sessions:write` | Marks this version as sent and makes a new address. `client_ref` (1 to 64 letters, digits, `_`, `-`), a new one for each press. 20 a minute |
| `DELETE /api/madad/agreements/{agreement}/links` | `sessions:write` | Takes back every link to every version: `204`, also when there is none |

```json
{"data": {
  "state": "open", "open": 1, "ends_at": "2027-03-25T10:00:00+00:00",
  "sent": {"version": 2, "at": "2026-12-25T10:00:00+00:00"},
  "first_yes": {"version": 2, "at": "2026-12-25T10:20:00+00:00"},
  "answers": [
    {"version": 2, "answer": "different", "line": 1, "words": "We said 40%.", "at": "2026-12-25T13:20:00+00:00"},
    {"version": 2, "answer": "yes", "line": null, "words": null, "at": "2026-12-25T10:20:00+00:00"}
  ]
}}
```

- `state` is `null` (no link was ever made), `open`, `taken_back` or `ended`. `sent` is the newest version that was sent; the
  page always shows that one. `first_yes` is the first yes to that version and never moves; it is `null` after a new version
  went out. `answers` are the newest 50 to all versions, newest first; `line` counts from 0.
- `words` are a stranger's: show them as text, and give them to no AI and no fact before the person tapped "Right".
- `POST` answers `201` with `{"data": {"url", "ends_at"}}`. The address is told here and nowhere else. An app that lost the
  answer asks again with the same `client_ref` and gets the same address for 15 minutes; a new `client_ref` makes a second
  link, and the first goes on.
- `409` from `POST`: `newer_version` (a newer version was sent, send that one), `agreement_taken_back`, `link_taken_back`
  (the link of this `client_ref` was taken back or ended: press again), `busy` (it is being made, try again). `POST` and
  `DELETE` answer `403` to somebody who may only watch in the workspace; their links do not open meanwhile.
- For each answer the person's bell rings once: `kind` `agreement_answered` in `GET /api/activity`, with `agreement_id` and
  `client_id`. At most one email an hour goes out for an agreement, and none when emails about sharing are off. Neither says
  a name, a price, a topic, the client's words or whether it was a yes.

## MM-14b

What a call may ask a model for. A super admin switches each kind on Admin › AI in calls, with its time limit and the most
questions and the most money one call may take of it. Everything is off at the start. A kind can be on only while one of its
models is open on Admin › Engines for calls (MA-14a); which models it asks stands in `config/madad.php`, `MM-14b`.

### `asks` in `GET /api/internal/madad/engines`

```json
"asks": {
  "first_look": {"models": ["claude-haiku-5-5"], "timeout_ms": 1200, "most_asks": 1000, "most_cents": 15},
  "sentence": {"models": ["claude-opus-5-5"], "timeout_ms": 1500, "most_asks": 75, "most_cents": 130}
}
```

- The kinds are those of the list of AI calls (`CallCosts::STEPS`): `translation`, `first_look`, `second_look`, `sentence`,
  `short_reply`, `answer`, `missed`, `keep_warm`. The ears and the judges are in `engines`. **A kind that is not named is off**:
  no question of it is sent from then on; one that is under way may end.
- `models`, in this order: the second is asked only when the first gave no answer that can be used. `keep_warm` is different: it
  asks each of them, but only the ones of a kind that is on.
- `timeout_ms`: the longest wait for the whole answer. For `sentence` and `short_reply` it is the wait for the first words; the
  whole answer then has the time limit of its model in `models`.
- `most_asks` and `most_cents` count for one call and one kind, all its models together. A question that was sent counts, also
  without an answer. A question is sent only when what the kind has cost so far and the most this question can cost fit into
  `most_cents`. Reached: the kind is quiet for the rest of the call; the captions and the checks by code go on.

### What the server asks itself

`before_call` and `after_call` are never in `asks`. The server calls `AiSteps::ask()` right before every single question, with
how often this call was asked and what that has cost. It reads the switch again each time, also in a job that runs for minutes.
`null`: the question is not sent.

A row that is missing, broken or out of range is off, never "without a limit": 0.5 to 10 seconds (`before_call` up to 60,
`after_call` up to 600), 1 to 5,000 questions, 1 to 1,000 US cents.

## MM-15

No address yet.

## MM-16

No address yet.
