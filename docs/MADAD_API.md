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
| `<card>.door.php` | `/madad/window` | `madad.door.…` | Whoever has a one-time address: the way into a window of the app ([AG-17](#ag-17)) |
| `<card>.window.php` | `/madad/window/…` | `madad.window.…` | Whoever came through that door, for the one call they came for, with the locks of the web door in place of its sign-in |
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

1. `web/routes/madad/<card>.api.php` (or `.web.php`, `.relay.php`, `.public.php`, `.door.php`, `.window.php`): paths and names without the prefix, as the
   door adds it. One method for each address. Every app address names its right: `abilities:library:read` for one that only
   reads. One that is no GET needs a right to write, and answers a viewer of the workspace with 403, because they open
   things there and change nothing: `abilities:sessions:write` with `EnsureCanRecord::class.':ownContent'` for what belongs
   to a project, `abilities:stt:token` with `EnsureCanRecord::class` for a live ticket. An address whose other answers come
   first asks `Workspaces::assertMay()` itself.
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
| The owner once they are a viewer there, for a change | 403 | | |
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
  `flag` and `mixes`, and stands on the short list `MADAD_NOBODYS` in MadadRoutesTest: whoever adds one reads its answer first.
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
{"file_id": "01J…", "file_v": 1, "langs": {"me": "ur", "them": "ar-AE"}}
```

- `file_id`: the project chosen for the call. Left out, the last choice stays; `null` means no file.
- `file_v`: the number of the choice the app knew when its person picked, as in the last answer; `0` before the first. When another
  choice counts by now (the call was moved on the website), `file_id` changes nothing: the answer names the choice that counts.
  Left out, `file_id` counts in any case. So an app sends a pick once without `file_v`, because the newest pick counts; again with
  it, when the answer was lost; and no `file_id` when it only asks for the next ticket. When it told more than one pick without an
  answer, the choice that counts can be an older one of its own: then it sends the newest once more, without `file_v`.
- `langs`: the language of each side, `null` for one that nobody has said. Send it with every ticket, and ask for a new ticket when
  a language changes: for a customer's call it decides whether there is one ([MX-42](#mx-42)).

`200`, never kept by a cache:

```json
{"url": "wss://relay.example.com/v1/call", "token": "…", "expires_at": "2026-12-25T12:15:00+00:00", "rights": ["ear2", "checks"],
 "file_id": "01J…", "file_v": 1}
```

`file_id` and `file_v` are the choice that counts and its number, always: `null` when the call has no file, `0` when nobody chose yet.

The app opens `url` with the token in the `Authorization` header, never in the address. A ticket lasts 15 minutes; ask
for the next one 2 minutes before its end. When there is no ticket the captions go on without checks.

| Answer | When (in this order) |
|---|---|
| `404 session_not_found` | Not a recording this device made in this workspace |
| `409 session_not_recording` | The recording is over, or older than 4 hours |
| `404 file_not_found` | `file_id` is not the person's own project in this workspace |
| `403 not_allowed` | The person may only view in this workspace |
| `403 turned_off`, `feature`: `call_checks` | Every part is turned off for this person |
| `403 turned_off`, `feature`: `madad` | Madad in calls is switched off for everybody (MM-14d) |
| `403 turned_off`, `feature`: `madad`, `reason`: `language` | A side speaks a language that is not open for customers ([MX-42](#mx-42)) |
| `403 turned_off`, `feature`: `madad`, `reason`: `language_unknown` | Nobody knows yet what a side speaks, and not every language is open for customers ([MX-42](#mx-42)) |
| `403 feature_not_in_plan` | The plan does not give it (`feature`, `lowest_plan`) |
| `402 budget_exhausted` | `reason`: `ai_paused` (AI is paused for everybody), `call` (this call has used up its checks), `held` (what is left of the month is held back for the person's other calls: try again after a few minutes) or `month` (the month is used up) |
| `503 provider_not_configured` | No relay, no key, or no engine that may be used |
| `503 relay_unavailable` | The relay does not answer, or does not take these tickets yet; also when it lists `trial` in `/healthz` and the server is no trial (`MADAD_ALL_ON`) |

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
| `rights` | Any of `ear2`, `again`, `checks`, `sentences`, `web`, `agreed`, `translate`, `ear2_me`, `every_line`. What is not named is a no. `ear2_me`, never without `ear2`: the second ear hears every line of our user too, not only one with a fact, a name or an unsure word. `every_line`, never without `translate`: a model translates every finished line, not only a doubtful one (below, "Every line"). It is in no ticket unless the server names that model and the person has the switch `md_every_line`, and in none that a phone asks for |
| `langs` | As the app sent them, without a side whose language nobody has said. The relay takes them for the sum in `translator` until it has heard two lines of that side |
| `file_id`, `file_v` | The chosen project, and which choice it is |
| `pack_v` | In every ticket with a file: when something of what this project knows was saved or taken away last, in milliseconds on the clock of the pack's `version`. A pack with a lower `version` can lack it, so the relay asks for the pack once more. It is a few seconds too high rather than too low |
| `quiet` | The numbers of the checks that are off for this person, [MM-07a](#mm-07a); missing when none is |
| `trial` | The numbers of the checks that this person has only as one of our trial, [MM-07a](#mm-07a): each of their cards says "test"; missing when none is |
| `cents` | What this call may still spend from now on, in US cents: at most 50 in a whole call, less what was reported for it. The relay spends no more than `cents` less what it spent on the call and did not report yet, and reports a call's costs with its recording when the call ends |
| `translator` | Only when every line of this call is translated: `{"cents": 60, "ar_ur": 120}`, what its translator may spend from now on, in US cents, beside `cents` and never out of it. `ar_ur` counts instead of `cents` from the moment at which both sides speak Arabic and Urdu with each other; the relay knows that from `langs` and from the lines, and once it has heard it, it stays so until the call ends. Less what was reported for the translator of this call, and never more than the person has left this month after `cents`. Missing: a translation is paid with `cents`, as before |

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

## MA-12

What a call leaves for its person to check. After the call the best transcript is laid beside what stood on the screen. Where a
price, a percent, a date or a "not" differs, that is a point: "listen again". There are at most five, money first. The best
transcript is only the better hearing, not the truth, so nothing in a transcript is changed here.

Nobody starts it. The lines of the call do when they are kept (MA-12b), and so does the first look at the list when there are
none. It waits for the best transcript, and at most ten minutes for a second engine that listens again.

### `GET /api/madad/calls/{session}/to-confirm`

`{session}` is the recording's id. Needs the right `library:read` and the flag `md_window`.

```json
{
  "state": "done",
  "points": [
    {"id": "9f2c51d07ab3e846", "side": "them", "at_ms": 754200, "kind": "amount", "screen": "4,500 SAR", "transcript": "4,000 SAR", "why": "differs"}
  ],
  "answered": 1
}
```

- `state`: `waiting` (the best transcript is still to come, or the two are being compared: ask again later), `done`, or `none`
  (nothing to compare: no captions, no transcript, it failed, or most lines of one of them are in letters or a language that cannot
  be compared, such as French). `points` is empty unless it is `done`.
- `points`: those still open. `done` with no points and `answered: 0` means that nothing differed.
- `side`: `me`, `them`, or `both` when one microphone heard everybody. `at_ms` is where to play from.
- `kind`: `amount`, `per`, `percent`, `date`, `weekday`, `month`, `day`, `event`, `time`, `prayer`, `duration`, `not`, `number` or
  `code`. Show a kind you do not know without a name.
- `screen`, `transcript`: the words of each. `null`: it has none for this place.
- `why`: `differs`, `only_on_the_screen`, `only_in_the_transcript` or `was_never_cleared` (the screen never said "clear"). The last
  one needs the lines of the call.
- `answered`: how many points were answered already.

A point goes away when it is answered, and when its words in the transcript are written anew. When another transcript becomes
the best one, or the captions are sent again, the two are compared again. An answer is about the two texts its person saw. Where
both still say that, also in other words ("fifteen thousand" for "15,000"), it counts, so nobody is asked twice. It counts for one
point. Another wrong price of the same line stays on the list, and a third price at the same place is a new question.

### `PUT /api/madad/calls/{session}/to-confirm/{point}`

Which one was right. Needs the right `sessions:write` and the flag `md_window`.

```json
{"right": "transcript"}
```

`right` is `screen`, `transcript` or `neither`, and `null` takes the answer back. It has to be there. `200` is the list as above,
without the point. An answer changes no transcript: a person who wants it put right there edits its line.

| Answer | When | The app |
|---|---|---|
| `404 not_found` | The person does not have the call window (`md_window`) now | hides the list |
| `404 session_not_found` | Not the person's own recording in this workspace, or deleted | hides the list |
| `403 not_allowed` | `PUT` only: the person may only view in this workspace | shows the list without its buttons |
| `404 point_not_found` | `PUT` only: compared again meanwhile, and the point is gone | reads the list again |
| `422 validation_failed` | `PUT` only: `right` is missing or another word | is a mistake in the app |

The points hang on the live transcript, as readable there as its own text and lines, and go with it in every way a recording can
go. They are not in the person's export: both transcripts they come from are. A point's id tells nobody its words. In the
server's own code `App\Services\Madad\ComparedAfterCall` has `of($recording)` and `answer($recording, $id, $right)`, for the page
of a recording.

The weekly numbers (MA-13a) are counted with it, once in the life of a call, in the week it began, and only for a call whose
lines were kept: `clear_checked` and `clear_wrong` for each language, and `final_checked` and `final_same` for the first ear of
a translated call. They hold no word of the call.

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

When they are kept, the best transcript is compared with them (MA-12).

They hang on the live transcript, packed and sealed. They go with it in every way a recording can go, stay when only the sound
is deleted, and stand in the person's own export as `live-captions-records.json`. Records that cannot be opened never stop an
export: they are left out, and `could_not_be_opened` names their file at that recording in `manifest.json`. No address gives
them back. In the server's own code `App\Services\Madad\CallLines::of($recording)` does, for the export and for one page of the
console: `/app/recordings/{id}/captions` (MA-12c) lays them beside the transcript, for the person whose recording it is alone.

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
- `speaks`: what this side was heard to speak, when that is not what `language` says. It counts for the languages that are open
  for customers (MX-42) and for nothing else: the engine is asked with `language`. Leave it out when nothing was heard yet. An
  app that does not listen for the language, as the phone, says `auto` for `me`: then nobody knows what is spoken in the call,
  whatever it is set to.
- `chosen`: the user picked this language. Only then does the engine keep to it. Leave it out for a language that was
  guessed, or words in another one are lost.
- `file_id`: the project of the call. Its names are heard better and are never translated.
- `sample_rate`, `reports_all`: as in `POST /api/stt/token`.

`200` is the answer of `POST /api/stt/token` (`provider`, `mode`, `expires_at`, `keyterms`, `grants`, `grant_id`) with
`"translate": "on"`, and `"names_cut": true` when the project has more names than an engine may be told (100): the likeliest
were told. Every grant has the protocol `soniox_rt_header`: open `ws_url` with `api_key` in the `Authorization`
header, and send `init_messages` as they are. The key is in none of them. `audio.frame_ms` is 20 here, shorter than at
`POST /api/stt/token`: with pieces of that length each word is there sooner. A stream lasts at most 15 minutes
(`max_session_seconds`, less when the person has less left): ask here again before that and let the new stream take over
while the old one still runs. Report each `grant_id` with `POST /api/usage` as soon as all its streams have ended, also
with 0 ms: until then they keep their places. No report while one of them still runs, as the first one frees both. After a
lost connection send the report of the dead streams first, then ask for new ones.

While Admin counts the open live streams (off by default, [API.md](API.md), "since 2.0.0-da"), the answer also has
`other_engine`: whether another engine has room for the call's captions now. Should this one refuse a stream as full, ask
`POST /api/stt/token` at once with `changes_engine: true` and its name in `refused`: the captions go on there without a
translation. For 60 seconds this device then gets `503 translation_unavailable` here.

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
| `403 turned_off`, `feature`: `madad` | Madad in calls is switched off for everybody (MM-14d) |
| `403 turned_off`, `feature`: `madad`, `reason`: `language` | A side speaks a language that is not open for customers ([MX-42](#mx-42)) |
| `403 turned_off`, `feature`: `madad`, `reason`: `language_unknown` | Nobody knows yet what a side speaks, and not every language is open for customers ([MX-42](#mx-42)) |
| `403 feature_not_in_plan` | The plan has no translated captions (`feature`: `call_translate`) |
| `403 not_allowed` | The server asks for `reports_all` and the app does not send it |
| `403 budget_exceeded` | The server's month is used up |
| `403 limit_reached` | The person's minutes are used up (`limit`: `monthly_minutes`) |
| `403 feature_not_in_plan` | The plan has no engine for live captions (`feature`: `live_captions`) |
| `429 live_sessions_open` | Too many live sessions of this person have no usage report yet |
| `503 translation_unavailable` | Too many starts this minute, no room for another stream, another translated call of this person, a third stream for one side, more than 16 streams of this person in 15 minutes, the engine has just refused this device, or it gave no key. Also when the plan does not have this engine: then the wait is an hour |

After `503` ask `POST /api/stt/token` at once and show captions without a translation. `Retry-After` (also
`retry_after_ms`) says when to ask here again. A call never waits for its translation.

One device starts at most 4 calls a minute, one person 6, one workspace 20 and everybody together 100. At most 48 streams are
open at the same time, which is 24 calls (`open_streams` in `config/madad.php`): under half of the 100 the engine gives us, as
Live Translate and the captions of a busy minute need theirs from the same 100. A person has one translated call at a time.
In that call each side may have one new stream beside its old one, also when all places are taken. The old one counts until
it is reported or its time is over, and until then a third one gets the `503`. One person starts at most 16 streams in 15
minutes, whatever was reported about them; then `Retry-After` says when the oldest one is over for certain.

Admin counts what was given and refused here with the live captions (Settings, Monthly limit).

Before Madad opens: the price of a translated side in the price table (0.18 dollars an hour, today it counts as 0.12), and
more streams at the same time asked from the engine. Short grants (`streaming.short_grants`) are not needed for this address:
its streams end after 15 minutes either way.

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
- Madad in calls is switched off for everybody (MM-14d): then every call that was asked about stands in `stop`.

`422 validation_failed`: not a list, more than 1,000, or an entry that is no id. An id that was not asked about never stands
in the answer. No answer, or one that is not exactly this form, changes nothing: the relay asks again after 15 seconds, and
the end of the ticket stays the last stop. AI that is paused for everybody does not end a running call; the next ticket is
refused. Engines that were switched off are not named here either: the relay reads those itself.

## MA-14a

Which engines, judges and models may check what was said in a call. A super admin switches them on Admin › Engines for calls. A
row is open only while nothing in it is missing: its price, its time limit, how long the company keeps what it gets, how that
is deleted, that it does not train on it, its name on our privacy page, and a key of its own.

What hears a call live is not switched here: live captions go to the engine chosen in Admin › Settings
(`POST /api/stt/token`), translated calls to Soniox (MA-06a), whatever stands below.

### `GET /api/internal/madad/engines`

For the relay, which asks every 15 seconds. Never kept by a cache, so a switch counts with the next question:

```json
{
  "engines": {
    "mai-2.5": {"enabled": true, "model": "MAI-Transcribe-2", "region": "southeastasia", "timeout_ms": 4000, "relays": 1},
    "gemini-3.8-flash": {"enabled": true, "model": "gemini-3.8-flash", "timeout_ms": 5000, "opted_out": true, "relays": 1}
  },
  "models": {"claude-sonnet-5-6": {"timeout_ms": 5000}},
  "asks": {"first_look": {"models": ["claude-sonnet-5-6"], "timeout_ms": 5000, "most_asks": 1000, "most_cents": 320}},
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
  allows our account, all relays together, because the customers' transcripts run in the same accounts. `null`: we have no such
  number for its clips (`limits` in `config/madad.php`). `streams` are live connections; a call with translation takes two.
  The relay opens none: the apps do, and the server counts them for everybody together (at Soniox 48, as in MA-06a).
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

A part may also hold `checks` and `quiet`: see [MM-07a](#mm-07a).

- `call`: the recording's id, one that got a ticket (MA-04d). `part`: a whole number from 1 to 100,000 that only goes up within
  a call; numbers may be left out. A part goes on with the same number until it is answered.
- `rows`, `screen`, `checks` and `quiet`: at most 100 each, one of them not empty. A count that is left out is 0.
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

`cost_micro_usd` is booked with the count, both or neither, as `call_checks` in the usage ledger of the person whose call it is, and a translation
as `call_translator` when the ticket of that call named money for its translator.
Whose it is comes from the server's own row of the call. So the person's next ticket holds that much less.

| Answer | When |
|---|---|
| `404 session_not_found` | No call with a ticket has this id, its last ticket ended more than 24 hours ago, or the checks are off for its person and its last ticket has ended. A call that runs while somebody turns them off still books what it spent |
| `422 validation_failed` | Anything but known names and whole numbers in their limits. Nothing is counted. The message names the row and the field, never what was sent |

After the call the server adds `final_checked` and `final_same` (what the best engine heard in the whole recording) with
`CallNumbers::count()`; the relay cannot send them.

## MM-03d

### When a paper is read for facts

A PDF, a photo of a paper, a Word file, an Excel file, a text file and pasted text of a project give facts too, with the page, the cell or the line
as their place. Nothing from a paper is ever "agreed": at most it was offered, and a number that only one of two readers saw
waits for the person's look (`check`).

- **Words that a model read** (a scan, a photo, a PDF in Arabic or Urdu) are read a second time, from the two halves of the page,
  drawn larger. When one line is not the same in both, letter by letter, sign by sign (a comma, a dash or a bullet says nothing) and in the same place, everything that was read with it (up to
  five pages) or stands behind it gives only facts that wait (`proof_state` `waiting`), also a name, a condition or a day: a misread name can stand far
  over its price. The same when one of these pages, or one half of it, could not be
  read, or not a second time, or when one of the readings has a word that it could not read. A line in which a stamp or a stain hides something gives nothing, and the reading
  ends with the reason `pages`.
- **Tables:** each number is looked at with the head of its column. A row says "Item: Care | Price SAR: 750", a column of days
  says of what ("Date (Painting): 15/01/2027"). Where nobody can tell which head belongs to a cell, there is none. From the first
  row on that does not fit its columns (words, or days, in a column of prices; words in every cell; another number of cells; a line
  between two rows), every number under these heads waits: that row can be the title or the heads of another table (`UnderHeads`).
- **Every fact of a paper with a number or a word for money in it waits for the person's look**, whatever kind of fact it is and wherever it
  stands: each number can be a sum of money. Known are all digits, and the words of `KeyFacts` in English, Arabic, Urdu and Roman Urdu; "a tenner" is none.
- **Two more kinds always wait:** `quantity` ("4 visits": the "a month" can stand somewhere else) and `scope` ("not included"
  can stand over a list). That their words were read right does not say what they belong to.
- **A share of a price** ("30 percent more") is a `condition` with its words, never a `price`.

No address starts it; the server does, for the person who made the project:

- **By itself:** a paper of at most 10 pages that came in the last 7 days, when it fits into what is left of the project's month.
- **After a yes to its price:** a longer one and every older one. Its pages are counted for nothing (those with a word or a
  picture on them; 3,000 letters of a file without pages count as one). Until the yes its `state` in the list of sources
  (MM-15) is `null`. The addresses for the price and the yes come with their page.
- **Its price:** 15 US cents for each question of up to five pages and 5 for each page, several papers added up one by one: more than was paid for
  the first 13, never less. Many short lines without pages count as the pages that cost as much as their questions.
- **In time:** a second reading that is not there after 100 seconds is not waited for. The paper is read all the same, and its lines wait.
- **Once:** the very same paper twice in one project is read once.
- **A switch of its own:** papers ship switched off, and `MADAD_PAPERS=true` turns them on (then `php artisan config:cache` and
  `php artisan queue:restart`). Off stops papers and nothing else: none is read, counted or paid for, one that waits or is in the middle keeps its place with the reason `off`, and calls are
  read as before. The list of papers says `ai_unavailable`. What was found in papers already stays. On again, what waited goes on.
- A paper that is deleted takes along what it said, also what the person answered. One that moves to another project is
  forgotten in the old one and counts as new there, or as old when it came more than 7 days ago.

### `GET /api/madad/projects/{project}/files/{file}/pages/{page}`

One page of a PDF, or a photo of a paper as its page 1, as a picture, for "Check this": the person looks at the page a fact came from. App token, right
`library:read`, flag `md_people`. `page` counts from 1; it is the number in a fact's place (`P2:L14` is line 14 of page 2).

Answers `200` with `image/png`, at most 1568 pixels on the long side, and `Cache-Control: no-store, private`. The server makes
the picture for this answer and keeps it nowhere; the app must not keep it either.

| Answer | When |
|---|---|
| `404 page_not_found` | Not the person's own project in this workspace, not a file they added to it, not a PDF, or a page it does not have. All of these say the same |
| `429 rate_limited` | More than 20 pages in a minute, from all the person's devices together, or another page of theirs is being made right now (`Retry-After: 1`): ask for one page after the other |
| `503 not_available` | This server cannot read PDFs at the moment |

## MC-13

The page that follows a running call in the browser, for the person whose call it is and nobody else. It only reads.

### `GET /madad/calls/{session}`

`{session}` is the recording's id. The page itself holds no word of the call, no name in its title or address, and no ticket;
its script asks for one. It may reach the relay and nothing else outside the website (`connect-src`). When the call is over, or
older than 4 hours, the answer leads to the recording's own page.

The script is not one of the website's own: it is built from the computer app's sources, which hold the page
(`node scripts/callPage.mjs ../web/public/call-page` in `desktop/`), and copied into `web/public/call-page/` at a deploy. The
folder's `manifest.json` names each file with its SHA-384; the deploy checks them (`--check`), and the browser does too
(`integrity`). Without the folder the page says that it is not ready yet.

### `POST /madad/calls/{session}/ticket`

With the page's session and its CSRF token, sent nothing else. At most 30 a minute for one person. `200`, never kept by a cache:

```json
{"url": "https://relay.example.com/v1/call/view", "token": "…", "expires_at": "2026-12-25T12:15:00+00:00"}
```

The ticket is the one that can only read (MA-04d, "What a ticket says"). The page sends it in the `Authorization` header, never in
an address, and asks for the next one 2 minutes before its end.

| Answer | When (in this order) |
|---|---|
| `429 rate_limited` | More than 30 in a minute (`Retry-After`) |
| `404 session_not_found` | Not this person's own recording in the workspace they are in |
| `409 session_not_recording` | The call is over, or older than 4 hours |
| `403 turned_off`, `403 feature_not_in_plan` | Every part of the checks is off for this person, or not in the plan |
| `503 provider_not_configured`, `503 relay_unavailable` | No relay or no key, or the relay does not answer |

**What the relay must do** (`viewers.rs`): take this kind of ticket at this one address only, refuse every other
website (`Origin`), send and never read, take `vars`, `proof` and the numbers of rules out of what it passes on, and end the
stream with the ticket.

## MM-04a

What a call left, and what our user says about it. From a call nothing is a deal by itself: what the other side said yes to
waits until our user taps "Right".

### `GET /api/madad/calls/{recording}/after`

For the page after a call, asked by the person who made the recording. Flag `md_window`, right `library:read`. A recording of
somebody else, also of a teammate, one in Trash and an unknown one answer `404`.

```json
{
  "kept": true,
  "state": "ready",
  "file": {"id": "01…", "name": "James · Harbor Foods", "kind": "client"},
  "steps": [
    {"what": "promise", "id": "01…", "topic": {"id": "contract", "kind": "promise", "names": {"en": "Contract", "ar": "العقد", "ur": "معاہدہ"}},
     "by": "me", "due": "2026-12-28", "late": false, "times": 1, "proof": [{"kind": "call", "…": "…"}]}
  ],
  "open": [
    {"what": "promise", "id": "01…", "topic": {"…": "…"}, "by": "them", "due": "2026-12-27", "late": false, "times": 2, "proof": ["…"]},
    {"what": "offer", "id": "01…", "topic": {"…": "…"}, "kind": "payment", "by": "me", "value": {"kind": "percent", "value": 50}, "status": "offered", "at": "…", "proof": ["…"]}
  ],
  "learned": [
    {"id": "01…", "topic": {"id": "website", "kind": "price", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}}, "kind": "price",
     "by": "me", "value": {"kind": "amount", "value": 5000, "unit": "SAR"}, "tax": "plus", "status": "accepted", "yes_by": "them",
     "at": "2026-12-25T10:14:32+03:00", "proof": [{"kind": "call", "…": "…"}, {"kind": "call", "…": "…"}]},
    {"id": "01…", "topic": {"…": "…"}, "kind": "price", "by": "them", "value": {"kind": "amount", "value": 2000, "unit": "SAR"}, "status": "accepted", "yes_by": "me",
     "answer": "fixed", "at": "…", "proof": ["…"],
     "now": {"id": "01…", "topic": {"…": "…"}, "kind": "price", "by": "them", "value": {"kind": "amount", "value": 1800, "unit": "SAR"}, "status": "agreed",
             "at": "…", "proof": [{"kind": "user", "…": "…"}]}}
  ]
}
```

| Field | Rule |
|---|---|
| `kept` | `false`: a call that was only read, and nothing of it was kept. Then `reason` is `keep_nothing`, `state` is `ready` and every list is empty: the page says one sentence and shows nothing else |
| `state` | `reading`: more may come, ask again in 10 seconds. `ready`: this is all. What is known already is there in both |
| `reason` | beside `"kept": true` only `language`: the language of this call is not open for customers yet ([MADAD_OPEN.md](runbooks/MADAD_OPEN.md)), so nobody read it. The page says so, and never that nothing was agreed. Once the language is open the call is read in the night, and the field is gone |
| `file` | the person or project the recording is in, or null. Without one nothing is read for facts, and the lists are empty |
| `private` | only with the flag `md_page` ([AG-17](#ag-17)). `true`: the call is about something that nobody sends on. `null`: its words are not written down yet, so nobody knows |
| `steps` | what was promised in this call and is not kept yet, by both sides: the earliest day first, those without a day last |
| `open` | at most six: what was promised before this call and is not kept, by its day; then offers nobody answered |
| `learned` | at most five, one for each topic: first what somebody said yes to, then what both sides read back to each other, then other values, then the rest. An answer changes neither the order nor the place |
| `status` | `accepted`: a yes that waits for our user. Never write "agreed" for it: "James said yes. Is that right?". `agreed`: a deal. `said`, `offered`, `cancelled` as in the call record |
| `yes_by` | who said the yes: `me` or `them`. `by` is who named the value. "James said yes" is right only for `them` |
| `soft` | `true` when the value was said as "about" so much: the page says "about" too |
| `answer` | what our user said about it: `right`, `fixed`, `not_important`; missing while they said nothing |
| `now` | only after a correction: what stands in its place |
| `checked` | `false` until our user answers one of the three, as in [MM-05](#mm-05). Until then nothing of it is said, compared or told in a call ([MADAD_PACK.md](MADAD_PACK.md), rule 4) |
| `kind`, `topic`, `by`, `value`, `tax`, `at`, `due`, `late`, `times`, `proof` | as in [MM-05](#mm-05). `value` is missing for what has none, such as a name: then the words of the proof say it |

A line that was edited since, or a recording that is gone, takes its facts with it: they are not in the answer.

A call read without saving has no recording. Its app asks with the `client_ref` it gave that call:
`{"kept": false, "reason": "keep_nothing", "state": "ready", "file": null, "steps": [], "open": [], "learned": []}`.

### `POST /api/madad/facts/{fact}/answer`

Right, Fix or Not important, from the page after a call, the page before one or the person's page. Flag `md_window` or
`md_people`, right `sessions:write`; a viewer of the workspace gets `403 not_allowed`. A fact of somebody else answers `404`.

- `{"answer": "right"}`: what was accepted is a deal from now on. What was only said or offered stays that, and is heard right.
- `{"answer": "fix", "text": "4,500"}`: what our user typed, one line of at most 200 characters. It is read as strictly as a
  call: one clear value of the same kind. A number without its money has the money of the value it corrects ("4,500" for
  5,000 SAR is 4,500 SAR), and `per` and `tax` stay as they were unless the text names others ("4,500 a year"). A price takes
  no share ("10%"). A day without its year is the first one from the call on, in the person's time zone. The old value stays
  readable, and is replaced. A promise keeps its `by`
  only when the new words are a day or a number and nothing else. With any sentence it may be another promise, or somebody else's
  ("The buyer sends the drawings", "I will get them from the client"), so it has no `by` from then on: nobody is said to have
  promised it, and the day stays known.
- `{"answer": "not_important"}`: it is in no list and no question any more.

`200` with the fact as it stands now, in the shape of `learned`; after a correction it is the new one:

```json
{"fact": {"id": "01…", "topic": {"…": "…"}, "kind": "price", "by": "me", "value": {"kind": "amount", "value": 4500, "unit": "SAR"}, "status": "agreed", "at": "…", "proof": [{"kind": "user", "…": "…"}]}}
```

The same answer sent twice does no harm. "Not important" can still become "Right"; a correction is the last word about the old
value, and the new one can be answered like any other.

| Error | When |
|---|---|
| `422 fix_needs_value` | no clear number in the text, or more than one: "about 4,500", "4,500 or 5,000" |
| `422 fix_needs_included` | the fact says what is included, and the text says neither "included" nor "not included" |
| `422 fix_needs_day` | a day that nobody can tell: "soon", "next week". A promise that never had a day takes such words as they are |
| `422 validation_failed` | another `answer`, a correction without `text`, a text of several lines or over 200 characters |
| `409 fact_changed` | it was corrected before, or its line was edited meanwhile. Nothing changed: ask for the page again |

No error repeats what was typed.

### `POST /api/madad/topics/{topic}/answer`

"Two prices. Which one is right?" The question comes with the page before a call, one at a time:
`{"topic_id": "01…", "topic": {"…": "…"}, "facts": [{"…": "…"}, {"…": "…"}]}`, the newer value first, both in the shape of
`learned`. `topic_id` goes into this address. The same flags, right and `404` as above.

- `{"fact_id": "01…"}`: this one is the deal from now on, whichever was said last, and the other one is behind it. `200` with
  `fact` as above. A fact of another topic answers `404`. Did nobody say yes to one of the two, then the chosen one is no deal:
  it stays `offered`, as the last price that was named, and the other one is behind it.
- `{"later": true}`: `200` with `{"fact": null}`. The question does not come again on the same day of our user.

Two values disagree only when one of them claims to be settled: a deal, or a yes that waits, beside a yes or a document that
came later. A document from before the yes is behind it. What was only said or offered in a call is how people talk about a price.

A **second price for a thing that has one** is asked about too, also when both were only offered. Reading never puts it in the
place of the first one: a price of a table for the printer can be taken for that of the printer, and no list of words finds every
such sentence. Until the person answers, the first price stays as it was, and the new one is in no pack, no comparison and no
sentence before a call. Only a line that names the old price itself changes it without a question: "not 1,200 but 1,000", "1,000
instead of 1,200". "Sorry, 1,000" and "I can do 1,000 instead" wait and are asked about. The same goes for the yes: a price that was
said yes to stays `accepted` when either side names another number later. Words that say no to it ("too much", "I do not want it", "no,
wait") or that name the old price still take the yes back.

Two numbers in one line are treated the same: "1,200, sorry, 1,000" keeps the 1,200, and the 1,000 waits and is asked about, also when
the model gave only the first one. When the second number is for something else ("sorry, the ink is 340"), nothing is asked.

An answer to one of the two never makes the other one disappear. "Not important" on one: the other one is the price of the thing now,
or it is asked about beside the next one. "Right" after "Not important": the other one waits again. "Fix" on one: what was typed is
asked about beside the other one, and stands meanwhile, unless the other one is a deal or was answered with "Right"; then that one
stands, and what was typed is an `offered` price that waits.

## MM-04b

People & projects: everybody our user talks with, one of them, and the label. All three need the flag `md_people`; the two
that read need the right `library:read`, the label `sessions:write` (a viewer of the workspace gets `403 not_allowed`). Every
answer is made new and kept nowhere. Only our user's own files are here: one that a teammate shared with them is not in the
list, and its page answers `404`, as any other file of somebody else.

Values go out as kind, value and unit with the names of their topic in three languages; the screen writes the words. A new
file, a new name, moving calls and documents stay with today's addresses of a project (docs/API.md), the place of a person with
`/where` ([MM-05](#mm-05)), and the words of the rules with their own addresses.

### `GET /api/madad/projects`

```json
{
  "projects": [
    {
      "id": "01…", "parent_id": null, "name": "James · Harbor Foods", "kind": "client", "pinned": false,
      "calls": 3, "voice_notes": 0, "documents": 1, "read": {"done": 4, "of": 4},
      "knows": 4, "agreed": 1, "open": 2,
      "last_call_at": "2026-12-15T10:00:00+03:00", "next_call_at": null,
      "last_agreed": [
        {"what": "agreed", "id": "01…", "topic": {"id": "website", "kind": "price", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}},
         "by": "them", "value": {"kind": "amount", "value": 5000, "unit": "SAR"}, "tax": "plus", "at": "2026-12-01T15:12:00+03:00"}
      ],
      "to_settle": [
        {"what": "promise", "id": "01…", "topic": {"…": "…"}, "by": "them", "at": "…", "due": "2026-12-27", "late": false, "times": 2},
        {"what": "offer", "id": "01…", "topic": {"…": "…"}, "by": "me", "value": {"kind": "percent", "value": 50}, "at": "…"}
      ]
    }
  ],
  "loose": {
    "count": 2,
    "calls": [{"id": "01…", "title": "Call with Ahmed", "title_source": "person", "source_app": "whatsapp", "started_at": "2027-01-06T15:00:00+03:00", "duration_ms": 360000}]
  },
  "suggestion": {"project_id": "01…", "reason": "number", "call_ids": ["01…"]}
}
```

| Field | Rule |
|---|---|
| `projects` | every file that is not archived, all in one answer. Pinned ones first, then by the next call, then by the last one, then by name |
| `kind` | the label: `client`, `supplier`, `developer`, `team`, `project`, `interview`, or null |
| `calls`, `voice_notes`, `documents`, `read`, `knows`, `agreed`, `open`, `last_call_at` | as `counts` and `read` of the [page before a call](#get-apimadadprojectsprojectbefore): the two never say two things |
| `next_call_at` | when a preparation of the Call Assistant for this file is planned, the first one that is still to come; else null. Nothing else knows of a call that is to come |
| `last_agreed` | at most two sure deals, the newest first |
| `to_settle` | at most three open points, the most urgent first, in the order and with the fields of `open` before a call. A `value` only when one was said |
| `loose` | calls that are over and in no file, without voice notes: `count` of all, `calls` the newest 50. The fields have the names of the library |
| `suggestion` | one question for the calls in `loose.calls`, or null: `reason` `number` when they came from a number of this file's contacts (with the country's code or without it), else `name` when the caller has the name or the address of a contact, or the name of the file or a part of it around the "·". A number or a name that two files have gives no question. Nothing is filed until our user says so |

No proof is here; each one is on the page. `checked` is `false` on a point nobody has looked at, as on the page. The list says nothing of rules, also not how many there are.

### `GET /api/madad/projects/{project}`

```json
{
  "project": {"id": "01…", "name": "James · Harbor Foods", "kind": "client"},
  "next_call_at": null, "last_call_at": "2026-12-15T10:00:00+03:00", "read": {"done": 4, "of": 4},
  "counts": {"calls": 3, "voice_notes": 0, "documents": 1, "knows": 4, "agreed": 1, "open": 2, "rules": 2},
  "topics": [
    {
      "state": "changed", "id": "01…", "topic": {"id": "pages", "kind": "quantity", "names": {"en": "Number of pages", "ar": "…", "ur": "…"}},
      "by": "them", "value": {"kind": "count", "value": 8, "unit": "page"}, "at": "2026-12-01T15:06:38+03:00", "proof": [{"kind": "call", "…": "…"}],
      "before": {"value": {"kind": "count", "value": 6, "unit": "page"}, "at": "2026-11-24T11:09:00+03:00"},
      "open": []
    }
  ],
  "calls": [{"id": "01…", "title": "…", "title_source": "auto", "source_app": "zoom", "started_at": "…", "duration_ms": 1860000, "facts": 5}],
  "documents": [{"id": "01…", "name": "Quotation-v2.pdf", "mime": "application/pdf", "pages": 3, "status": "ready", "added_at": "…", "facts": 2}]
}
```

`topics` has one row for each topic something is known about. The deals come first, then what papers say, what is open and what
was only said, each the newest first.

| `state` | What stands in `value` |
|---|---|
| `agreed` | the deal, and it is sure |
| `changed` | the same, and another value was the deal before: `before` has it with its day |
| `unsure` | the last deal, but a call after it is not read yet, or a yes to another value waits. Say when it was agreed, never that it is |
| `cancelled` | a deal that was called off |
| `document` | what a paper says; nobody agreed to it in a call |
| `open` | what waits for an answer: it stands in `open` too |
| `said` | what one side said (`by`) |
| `noted` | what our user wrote themselves |

| Field | Rule |
|---|---|
| `by`, `value`, `tax`, `at`, `proof` | as before a call. The quote is in the proof, and every row has one that opens. `value` is missing when no value was said |
| `before` | only beside a deal. What our user corrected was never the deal, so it is not here |
| `outcome` | `kept` or `broken`, for a promise that is over |
| `checked` | as before a call: `false` on a row or an open point that nobody has looked at |
| `open` | what is still open about the topic, as before a call, with its own proof; `times` says how often a thing was promised. It can stand beside a deal: the deal holds until both say yes to another one. All of them together are `counts.open` |
| `counts` | as in the list, and `rules`: how many private rules this file has. Never their words or numbers |
| `calls`, `documents` | the newest 500 of each, voice notes among the calls. `facts`: how many of the facts that stand come from it |
| `status` | of a document: `ready`, `extracting` or `failed` |

A yes to something without a topic that waits for our user has a row without `topic`. `knows` does not count it, `open` does.

### `PATCH /api/madad/projects/{project}`

`{"kind": "supplier"}`, or `{"kind": null}` for no label. It answers `{"project": {"id": "01…", "name": "…", "kind": "supplier"}}`.
Another word, or none at all, is `422 validation_failed`. It changes nothing else, whatever else is sent.

## MM-05

What one person or project (a `clients` row) knows, made ready before a call. Both answers are made new each time from the
facts whose proof opens now, and are kept nowhere. Only the `sentences` of the page are written once and kept.

### `POST /api/internal/madad/calls/pack`

For the relay, once our user picked a file for a call that runs, and again after a change of it. Flag `md_check`.

Body: `{"call": "<recording id>", "file_id": "<project id>"}`, both needed (else 422).

- `200`: the call pack, as [MADAD_PACK.md](MADAD_PACK.md) says it. It holds the private rules, so it never leaves the relay.
  `silent_rule` is `true` while the person has a rule that is not in it or that no code can compare: then nothing they type goes to a model.
  A rule that is written or changed during a call counts from the next pack on, and the relay asks for that one with the next ticket.
- `404` with nothing about why: the call is not there, is over or in Trash; the file is not there, or was not made by the
  person of the call in the workspace of the call; the flag is off for that person.

The person and the workspace are read from the call, never from the body. The file is always named: one that the call was
filed in, or whose name or number is on the screen, is only a suggestion until our user picks it.

### `GET /api/madad/projects/{project}/before`

For the person's own app, on the page before a call. Flag `md_window`, right `library:read`. A file of somebody else, also
of a teammate in the same workspace, answers `404`.

```json
{
  "file": {"id": "01…", "name": "James · Harbor Foods", "kind": "client"},
  "where": {"country": "GB", "city": "london", "tz": "Europe/London", "country_names": {"en": "United Kingdom", "ar": "…", "ur": "…"},
            "city_names": {"en": "London", "ar": "لندن", "ur": "لندن"}},
  "where_guess": null, "where_ask": false,
  "read": {"done": 4, "of": 5},
  "counts": {"calls": 3, "voice_notes": 1, "documents": 1, "knows": 4, "agreed": 1, "open": 3, "last_call_at": "2026-12-15T10:00:00+03:00"},
  "last_agreed": {
    "id": "01…", "topic": {"id": "website", "kind": "price", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}},
    "by": "them", "value": {"kind": "amount", "value": 5000, "unit": "SAR"}, "tax": "plus", "closed_by": "user",
    "at": "2026-12-01T15:12:00+03:00", "proof": [{"kind": "call", "…": "…"}]
  },
  "which": null,
  "open": [
    {"what": "promise", "id": "01…", "topic": {"…": "…"}, "by": "them", "due": "2026-12-27", "late": false, "checked": false, "times": 2, "proof": ["…"]},
    {"what": "yes_waits", "id": "01…", "topic": {"…": "…"}, "by": "me", "yes_by": "them", "value": {"…": "…"}, "at": "…", "proof": ["…"]},
    {"what": "offer", "id": "01…", "topic": {"…": "…"}, "by": "me", "value": {"…": "…"}, "at": "…", "proof": ["…"]}
  ],
  "sentences": {"state": "ready", "items": [
    {"id": "s1", "lang": "en", "text": "Will the logo payment come by 27 December?", "meaning": {"ar": "…", "ur": "…"}}
  ]}
}
```

| Field | Rule |
|---|---|
| `file.kind` | `client`, `supplier`, `developer`, `team`, `project`, `interview`, or null |
| `where`, `where_guess`, `where_ask` | where the person is, or the question for it: see the next address |
| `read` | how many calls, voice notes and documents are read, of all. `done` < `of`: something is still being read, or could not be |
| `counts` | `calls` that are over, `voice_notes` and `documents` of the file; `knows`: on how many topics something is known; `agreed`: sure deals; `open`: all open points, also those after the sixth; `last_call_at` or null. The same numbers as in the list of all files |
| `last_agreed` | the newest deal that is sure, or null. After a call that nobody read yet there is none that is older. A thing both sides called off, or agreed to be `included`, has the `value` `{"kind": "scope", "value": "cancelled"}` |
| `which` | the question about two values of one topic ("Two prices. Which one is right?"), or null: its shape and its answers stand with [`POST …/topics/{topic}/answer`](#post-apimadadtopicstopicanswer). While it is asked, and after "Later" for the rest of that day, the yes to that topic is not in `open`: nothing is asked twice. The person's page has it all the time |
| `open` | at most six, in this order: promises over their day, a yes that waits for our user ("Right?"), promises by their day, offers nobody answered. Words that nobody has looked at settle nothing: a promise they call off stays, the day the person looked at stays beside a new one, and so does an offer beside a newer word |
| `by` | who said it: `me` or `them`; missing for a document |
| `yes_by` | with `yes_waits` only: who said yes to it, `them` ("They said yes. Right?") or `me`. A yes from before the topic was closed is not asked about, and one to a promise stands with the promises |
| `soft` | `true` when the value was said as "about" so much: the page says "about" too |
| `value`, `proof` | in the shape of the call record ([MADAD_CONTRACT.md](MADAD_CONTRACT.md), 4.3 and 6.1). Every entry has a proof |
| `tax` | `plus` or `included`, only when it was said |
| `due`, `late` | the last day a promise fits, and whether it is over in the person's own time zone. Without a clear day there is no `due`, and it is never `late` |
| `times` | how often it was promised |
| `checked` | `false`: read in a finished call, a voice note or a paper, and the person has not looked at it yet. It is for the page to say so beside its words; no app does that yet. Missing for everything else |
| `sentences` | "You can begin with": what our user can ask first. `state` `none`: nobody writes any, so the page says nothing of them. `writing`: they are on their way, ask again every ten seconds. `ready`: `items` has up to three, or none when nothing that was written was good enough. An app that finds no `sentences` takes it as `none` |
| `sentences.items` | `lang` and `text`: in the language of the calls (`en`, `ar` or `ur`); `meaning`: the same in the two others |
| `agreed_page` | the newest page that both sides said yes to, as a quote with its day ([MADAD_PACK.md](MADAD_PACK.md), section 6). Missing without one. It is a document: nothing above is another because of it |

It shows nothing of a private rule, also not that there is one.

A model writes the sentences behind the page, once for what the page shows (`last_agreed`, `open`). It gets the names of
the topics and what is known about them in our own words: no quote, no rule, no topic that is a person,
and no point that nobody has looked at. Each
sentence is one question about one of these points, and it is kept only when code finds in all three languages no
number, day or "not" that the point does not have, no yes or offer in the name of our user, and nothing that shows a
private rule or goes against it; the rules are looked at again each time the page is shown. When the page shows
something else by then, the old ones are not shown any more and new ones are written. There is no question to the model,
and `state` is `none`, without a point on the page, while a call of the file is being read, without the right
`sentences` (MM-01), with the AI of the file off, without AI money, and when the switch `before_call` in Admin is off or
its limits for one call are reached. They go with the file, and stand in the export of the account (`sentences` of the
project in `manifest.json`).

### `GET /api/madad/projects/{project}/where`

Where the person of a file is. The days off and the clock on their side come from it, so it counts only once our user has
said it with one tap. For the page before a call and the person's page: flag `md_window` or `md_people`, right
`library:read`. A file of somebody else answers `404`.

```json
{
  "where": null,
  "where_guess": {"country": "PK", "city": "karachi", "tz": "Asia/Karachi", "country_names": {"en": "Pakistan", "ar": "باكستان", "ur": "پاکستان"},
                  "city_names": {"en": "Karachi", "ar": "كراتشي", "ur": "کراچی"}, "from": "file"},
  "where_ask": true,
  "choices": {
    "cities": [{"id": "karachi", "country": "PK", "names": {"en": "Karachi", "ar": "كراتشي", "ur": "کراچی"}}],
    "countries": [{"id": "PK", "names": {"en": "Pakistan", "ar": "باكستان", "ur": "پاکستان"}}]
  }
}
```

| Field | Rule |
|---|---|
| `where` | what our user said, or null. `city` and `city_names` only when they said a city; `tz` is missing for a country with several clocks (the United States) as long as no city is known: then the page shows no time there |
| `where_guess` | a question, never an answer ("Is Ahmed in Karachi, Pakistan?"), or null. It is true nowhere before the tap. `from`: `file` = what our user said in another file with the same number or address; `number` = the country code of the numbers in this file, when they all say one country (then there is no city) |
| `where_ask` | whether the page may ask at all, with or without a guess. False once our user has answered, skipped the question or taken their answer away, here or in another file of the same person, and for the kinds `project` and `team` |
| `choices` | everything for "Another place": the cities that the prayer times know, and every country. Cities of one country stand together |

### `PUT /api/madad/projects/{project}/where`

The answer. The same flags and `404`; right `sessions:write`, and a viewer of the workspace gets `403 not_allowed`. It answers
with `where`, `where_guess` and `where_ask`.

- `{"country": "PK", "city": "karachi"}`, or `{"country": "PK"}` when the city is not in the list.
- `{"country": null}`: Skip, or the answer is taken away. The question does not come back by itself; on the person's page our
  user can always say it.
- `422 validation_failed` with `error_codes` for `country` or `city`: not in the list, or a city of another country. What
  stood before still stands.

The place goes with the file when it is deleted, and stands in the account's own export (`projects[].where` in
`manifest.json`). Nobody else sees it, also not a teammate the file is shared with.

### `GET /api/madad/projects/{project}/speak`

Whether the people of a file, and our user, are men or women. Arabic and Urdu have other words for each ("I will do it", "you
said"), so a line of a call that is translated into them is asked for in the right form. Only our user says it; nobody guesses it,
and no program fills it in. The apps ask when a call gets its person, so what is changed during a call counts from the next one, or when
the person is picked again. The form of a person counts only in a call that has the very same name for the other side, titles
included; capital letters and the spaces around it do not count. In a number only the digits count. A call that names nobody (no name, a
number, a code of Google Meet or Zoom, a title made only of words such as "weekly sync") has the form of the one person of the file that
our user picked, when that person stands there with a name and not as a number too. In every other
call nothing is said of them: another caller, a shorter name, a title that may name somebody, or no name while the file has more people.
The server and the apps are held to the same table (`services/madad-record/tests/same_name.json`). The same flags, right and `404` as `where`.

```json
{"me": "him", "people": [{"name": "Sara", "spoken_to_as": "her"}, {"name": "Omar", "spoken_to_as": null}]}
```

| Field | Rule |
|---|---|
| `me` | our user, as they say it in their profile (`spoken_to_as` of `GET /api/account`): `her`, `him`, or null, which is "not said" |
| `people` | the contacts of the file, at most 20. Without contacts it is the person the file is named after; a file of the kinds `project` and `team` without contacts has nobody |
| `spoken_to_as` | `her`, `him`, or null: not said. Then a translation takes the polite form that fits both |

### `PUT /api/madad/projects/{project}/speak`

`{"name": "Omar", "spoken_to_as": "him"}`, or `null` to take it back. The answer is the one of `GET`. The same rights as
`PUT …/where`. `422 validation_failed` with `error_codes` for another word, or for a name that is not in the file.

It is the same answer that a page after a call asks for ("How should the page speak to Sara?"). It goes with the file when it is
deleted, stands in the account's own export, and is seen by nobody else.

## MM-06c

No address yet.

## MM-07a

How often each check of a call was wrong, in weekly counts (`madad_check_numbers`, `madad_quiet_numbers`), and which checks are
off. As above: no word, name, number that was said, or id of anybody. The page is Admin › Usage › Checks: how often are they
wrong?, for the super admin.

No address of its own: two more lists in a part of `POST /api/internal/madad/calls/numbers`, counted with it, both or neither.

```json
{"call": "01J…", "part": 3,
 "checks": [{"language": "ar-AE", "check": 1, "shown": 2, "wrong": 1, "not_important": 0, "closed": 0, "answered": 1,
             "expired": 0, "taken_back": 0}],
 "quiet": [{"language": "ar-AE", "check": 1, "rule": "part_or_change", "times": 3},
           {"language": "ar-AE", "check": 0, "rule": "year", "times": 1}]}
```

- `language`: of the other side, as above. `check`: 1 to 9, the card's number (docs/MADAD_CONTRACT.md, 6.1).
- `shown`: cards that stood on a screen, each once. The rest says how a card left (`reason` of `check.gone`): `not_important`,
  `wrong`, `closed`, `answered`, `expired` as they are; `taken_back` for `replaced`, `fact_changed`, `line_gone`, `file_changed`
  and `call_ended`. A card may leave in a later part than it came in. Of one part at most 3 `wrong` count for a check.
- `quiet`: how often a rule held a card of this check back. `check` 0: it held a number back before any check looked at it.
  `rule`: only what `config('madad.MM-07a.rules')` lists, with the names of `services/madad-checks`.
- The server counts the calls itself: a call once for each check that came in it, and once for each that was called wrong. For
  the second a person counts once a week for a check, however many calls they have.
- Who called a check wrong is remembered in two places, only as long as it is needed: as a keyed hash of the person, the check
  and the week (`madad_check_marks`) until the week is over, and in the call's own row (`madad_calls`, `checks_came` and
  `checks_wrong`) until 24 hours after its last ticket, when no part is taken any more. A job at midnight UTC clears both.

**The ticket** (MA-04d) names the checks that are off for its person: `"quiet": [4]`. The field is missing when none is. The
relay makes no card for them, and so no sentence to say for one. What the call writes down goes on: with check 9 off both sides
still agree, and it is saved.

A kind is off by hand, by the rule, or by its number (`MX-43.found` in web/config/madad.php, under 90 of 100 or never counted).
By its number it is off for everybody who is not on the list `madad_trial`, and only a better count lifts it. The people on that
list have it, and each of its cards says "test": the ticket names those checks for them in `trial`. The three words "test",
"تجريبي", "ٹیسٹ" stand in desktop/src/madad/cards/cardText.ts, not in tokens/words/call.json, as the names of the countries do.

- **In a call that runs** it counts from the next ticket on, after 15 minutes at the latest. An open card of that check is taken
  back then, with its sentence. Switched on again, it speaks again from the next ticket on, but a
  promise or a word (checks 5 and 8) that came up before that has no card in this call any more.
- **One number, one card:** when a price breaks a rule (check 6) and is another one than agreed as well (check 1), the card of
  the check that is left stands there.
- **Check 7 is always on:** the page has no button for it and the rule leaves it alone. "Not sure I heard this" is made by the recording app and not by the relay, and
  without it a number that two ears heard differently would look sure.
- **By the rule, for new people only:** once a day, when the exact 95% range proves that more than 1 in 20 of a check's shown
  cards were wrong in this week and the three before it, and `wrong` came from at least 5 different calls, of one
  person at most one a week: nobody does it alone. Whose first call with checks was before that moment keeps the check.
- **By hand, for everybody:** the super admin, on the page. Only there it is switched on again; the rule then counts it anew
  from the next Monday.

## MM-12

What both sides said yes to in a call, saved in the file of that call. Nothing but the relay writes it: no app sends an
agreement, and none can.

### `POST /api/internal/madad/calls/agreement`

For the relay, once each time the deal of a call becomes `agreed` ([MADAD_CONTRACT.md](MADAD_CONTRACT.md), 6.3), and again with
the same body until it is answered. The next one goes only after the answer to the one before.

```json
{"call": "01J…", "file_v": 1, "langs": ["en", "ar"], "agreed_at": "2027-01-05T11:19:50+03:00",
 "items": [{"version": 1, "topic": {"id": "website", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}},
            "words": {"en": "4,500 SAR", "ar": "4,500 ريال", "ur": "4,500 ریال"},
            "deal": {"value": {"kind": "amount", "value": 4500, "unit": "SAR"},
                     "proof": [{"kind": "this_call", "line_id": "me-140", "start_ms": 552000, "end_ms": 563700, "said_by": "me",
                                "quote": "الموقع بـ4,500 ريال", "quote_lang": "ar"},
                               {"kind": "user", "text": "I said it", "at": "2027-01-05T11:19:40+03:00", "said_by": "me"},
                               {"kind": "this_call", "line_id": "them-251", "start_ms": 571200, "end_ms": 572500, "said_by": "them",
                                "quote": "Yes, that's right.", "quote_lang": "en"}]}}]}
```

`200 {"saved": true, "agreement": "01J…", "version": 1}`. `saved` is `false` when no agreement was written; `agreement` and
`version` then name what stands there already.

- `call`: the recording's id. Workspace, person and file are read from the server's own row of the call. A message that names
  one of them is refused.
- `file_v`: the number of the file choice under which the deal was made, as in the ticket. Another file since: the deal is not
  put into it.
- `langs`: the languages of the card, in its order: one to three of `en`, `ar`, `ur`.
- `items`: at most 12 points, **only those agreed in this call**, all of them each time. What was agreed in an earlier call the
  server adds from its own rows. An item may be the one of `agreed.changed`; its `id` is not read. Its `version` (1 or more) is saved
  with the point; without one the point is saved too, and `keeps` cannot name it later. One with an `offer` is not agreed and is refused. An empty list takes back ("Taking back").
- `keeps`, may be missing: at most 64 topics (`id`, `names`, `version`, `yes`), and never a value. A relay that was started again
  in the call names here what was agreed in this call before it was there, as the app has it: the `version` of the item, and
  `yes`, their yes in its proof (the `line_id`, or the `at` of one by hand). Such a point stays as the server saved it, but only
  when both are the ones it was saved with. Our user can confirm a yes by hand while no relay is there, and then the server has an
  older value: that one goes, because a missing point is asked again and a wrong number is not. A `version` or a `yes` that is
  missing or cannot be right keeps nothing, and the rest of the message counts: it may take a deal back. The relay says it 40
  seconds after it was started again (the one before tries every 30), with the next yes, or when the call ends, also when nothing
  new is agreed. A topic without a saved point of this call is nothing. A point of this call that is in neither list goes; one
  that an earlier call agreed stays, because a yes that is not saved does not end a saved one.
- `words`: the value as the card has it, written by code (tokens/words/values.json), in all three languages, digits 0-9. The
  server refuses words that say another number than `value`, or other money in English. The names and `words` are at most 80 letters.
- `value`: a kind of the contract (4.3) but `per`, `not`, `yesno` and `word`; or `{"kind": "text", "names": {…}}`.
- `proof`, in this order: where the value was said (one or more), our user's yes, their yes. A yes is a line of this call, or
  `user` with `said_by` for one by hand. The value stands in a line of this call, or in a `call`, `voice_note` or `document` of the
  same file. Their line begins after the value was said and read back. The server's own reader must not hear a no, a "yes, but", an
  "inshallah" or another price in these lines.

**Versions.** The text is frozen: from whom (the person's name), when the call was (their time zone), the points. A changed deal
is a new version of the call's agreement, or, in a later call, of the file's newest agreement about one of these points. The
earlier version stays as it was. When the points stand in two agreements of the file, each of them gets its next version, in one
step or not at all, so no old value stands beside the new one; a point that none of them has goes into the one that would go on
alone, and the answer names the one with the higher number. When this call leaves only one of them, what stood there before it
counts again. A new yes writes nothing when every point is the same: its topic, its name in each language,
its value with unit and `per`, and for a point of this call its `version` and their yes. The same value agreed once more in the
call (another price was named in between) is the next version, or `keeps` could not name it later. When a version was taken back, the newest one before it that still stands counts again, and a
new yes about one of its points goes on with it, one number above all versions there were. With none left it begins a new one.

**Taking back.** `"items": []` without `keeps` says that nothing of this call is agreed any more (with `keeps`: only those points
are left, in a new version of the same yes, and the rules above count); `agreed_at` is then that moment, and `langs`
may be missing. `file_v` is not compared: another file may have been chosen since. The server takes back what this call agreed
until then in every version and in **every file**: `withdrawn`, never deleted, its facts wait for the person again, and its link
shows nothing. The answer is `"saved": false` with the last agreement of the call that was taken back, the same however often it
comes, and `null` for both when there was none. Of the refusals below only `404`, `call_over` and `422` are possible.

A point goes wherever it stands, so a version of a later call that carried it on is taken back too. What else that one says stays
agreed: in an older version that says all of it and still stands, or else in a next version, the frozen text without these points.
Its `lines.without` names the calls whose points are out. It is sent to nobody by itself.

**A moved call.** When the person files the call under another person or project later, or takes it out of its project, all this
happens in the same moment, as its facts leave there. The move is also a new choice of the file for the call: its row names the
new project under the next `file_v`, and what still comes for the old one is refused. Where the call is filed now nothing is agreed
by that. A contact or a rule that files a call out of the Inbox changes nothing.

**Once.** The `agreed_at` of an agreement counts once for each call, in the same minute and at any time later. So every message
that says something else has its own. When both had said yes before that moment (a point went after the yes, or an older price
counts again), `yes_at` says when, with its offset. The saved version has that time, and without `yes_at` the one that it had before.

| Answer | When |
|---|---|
| `404 session_not_found` | No call with a ticket has this id, its newest ticket has no `agreed`, `md_agreed` is off for its person, or the person is blocked, may not record in the workspace any more, or put the recording in the Trash |
| `409 call_over` | The call, or its last ticket, ended more than 10 minutes ago |
| `409 call_without_file` | No file was chosen for the call, or it was deleted: ask first whose call it is |
| `409 file_changed` | `file_v` is not the choice that counts now. What was agreed is not put into the new file |
| `409 older_agreement` | A later agreement of this call is saved already |
| `422 validation_failed` | Anything else but this form. Nothing is saved. The message names the item, never what was sent |

A `404`, `409` or `422` stays the same when it is asked again.

## MM-12b

### `GET /api/madad/calls/{session}/agreement`

Which saved agreement is the one of this call, for the person whose call it is: the app has the deal from the relay and needs
the id for its link. Right `library:read`, flag `md_agreed`.

```json
{"data": {"agreement": "01J…", "version": 2, "langs": ["en", "ar"], "agreed_at": "2027-01-05T08:19:50.000000Z", "taken_back": false}}
```

- It is the newest one that **this** call made. A later call may have made the next version; that one is the later call's.
- `langs` are the languages of the card, in its order. No name, word or number of the agreement is in the answer.
- `agreed_at` is when both had said yes, as the relay sent it (`yes_at`, else `agreed_at`), in UTC. An app whose own deal has a later one waits: this version is not
  the one its person sees, unless nothing but the moment changed (then no new version is written).
- `taken_back`: nothing of the call is agreed any more. A new yes in the call makes a new agreement, and then that is told.
- `404` while nothing is saved (the relay saves ten seconds after the yes, or at the end of the call: ask again), for every
  other person's call, for a recording in the Trash, and for a call that was moved out of the project it was agreed in.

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
  count. A link that ended or was taken back never opens again, not from a restored backup either: `takeBack` tells the
  list of deletions (below).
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
models is open on Admin › Engines for calls (MA-14a); which models it asks stands in `config/madad.php`, `MM-14b`. None is asked
while Madad in calls is switched off (MM-14d).

### `asks` in `GET /api/internal/madad/engines`

```json
"asks": {
  "first_look": {"models": ["claude-sonnet-5-6"], "timeout_ms": 5000, "most_asks": 1000, "most_cents": 320},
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
- `fast`: only ever in `sentence`, and only as `true`. Then Claude Opus 5.5 is asked with `speed: "fast"`: sooner, for twice the
  price. **Missing means no**: the question goes without `speed`, at the usual price. It is off until somebody switches it on.

### Every line

`MADAD_TRANSLATES` says who translates each finished line of a call (`config/madad.php`, `MX-59`). `soniox`, also when it is
not set: the engine that hears, and a model only for a line in which the app finds a doubt. Or the name of a model. Then, while the
row of that model is open on Admin › Engines for calls, `asks` has one more kind, and a ticket with `translate` also has the right
`every_line`, but only for the people of the switch `md_every_line` (Admin › Interface flags), which is off for everybody by itself, and only
on a computer. The phone does not show `translation.was` and `translator_used_up_ms` yet, so whoever reads there would not learn that a number
has changed: until it does, no phone gets the right, whoever has the switch.

```json
"every_line": {"models": ["gpt-6-luna"], "timeout_ms": 2000, "most_asks": 3000, "most_cents": 120}
```

- It is no kind of Admin › AI in calls and has no row there. Without the setting it is nowhere: no row, no right, no kind.
- One model, the one that is named: `gpt-6-luna` or `claude-sonnet-5-6`. Or two with a comma, `claude-sonnet-5-6,gpt-6-luna`: then
  `models` has both. They get each line at the same moment, and the second one stands in where the first one is late, down or not right.
  When only one of the two is open, that one is asked alone. For a model of a third company the relay needs a way first, and
  then the company stands in `MA-04d.rights.every_line`; one that nothing else in a call asks also needs its facts in `MX-59` and its
  price in `config/assist.php`.
- A direction may have a translator of its own, behind a semicolon: `gpt-6-luna; ar-en ar-ur ur-ar=claude-sonnet-5-6`. Then `asks` also has
  `"by_direction": {"ar-en": ["claude-sonnet-5-6"], "ar-ur": ["claude-sonnet-5-6"], "ur-ar": ["claude-sonnet-5-6"]}`, and `models` is for every
  direction that is not in it. The six are `en-ar`, `en-ur`, `ar-en`, `ar-ur`, `ur-en` and `ur-ar`, each with one model or two with a
  comma. Only who is named for a direction steps in there, so for customers the cheap one stands behind the `=` too:
  `gpt-6-luna; ar-en ar-ur ur-ar ur-en=claude-sonnet-5-6,gpt-6-luna`. An empty list is nobody: the setting says `soniox` there, or the
  model of that direction is shut, and no other one takes its place that was not named for it. Then the translation of the engine that hears stays. A direction that is none, or that stands there
  twice, shuts all of it. A relay that does not know `by_direction` asks `models` for every line.
- `timeout_ms` is `MADAD_TRANSLATES_MS` (2000 when it is not set). So long a line waits, in the relay and in the app, which hears it from
  the relay (`every_line_ms`): 3000 at the most. Then the translation of the engine that hears stays. The app counts from the last word
  that was spoken, and the engine that hears needs about 0.9 s until it calls the line finished: of 2000 the model has 1000. An answer
  that comes later, until 6 s after that word, takes the place of a line with a mark. With two models the line is the first one's: when
  the second one stood in because the first was late, the first one's text takes its place as soon as it comes. A good text gives way
  only to one that our check calls right, and a line changes once. When our user has decided about something in the line, a good text
  stays, and one with a mark gives way only to a right one.
- `most_asks` counts the questions of each model: two models for one line have twice as many, 5000 at the most.
- **The translator has money of its own.** `MADAD_TRANSLATES_CENTS` (60 when it is not set) is for a whole call, and
  `MADAD_TRANSLATES_CENTS_AR_UR` (120) for one in which both sides speak Arabic and Urdu with each other: there both directions go to the
  dear model. The second one is never less than the first. A number that is none, or 0, shuts the model. The ticket has both as
  `translator` ([what a ticket says](#what-a-ticket-says)), beside `cents`, so the second ear, the look and the reading after the call keep all of theirs. `most_cents` of the row is
  the larger one, for a relay that does not know `translator` yet: there every translation is paid with `cents`, as before.
  - The costs stand in the usage ledger as `call_translator`. They count for the month like `call_checks`: the limit of the month stays, a
    ticket holds both sums back from it, and `cents` comes first. So with little left in the month the call goes on and its translator has
    less, or nothing. `402` comes only when both are 0.
  - Two models are paid with the same sum. 12 cents of it, or a fifth when that is less, are only for the one that stands in: `gpt-6-luna` takes
    about 4 cents for an hour of talk, `claude-sonnet-5-6` about 110. When the first one has nothing left the other one goes on alone, the relay says `translator: "used_up"`,
    and the window says it in one calm sentence at that place. No line is lost, and the first one does not come back in this call for a
    few cents that a newer ticket brings. It does come back when both sides speak Arabic and Urdu after all, because that call has the larger
    sum: then the relay says `translator: "on"`, the window takes the sentence away, and the real end is told at its own place. An app that
    does not know `on` leaves the sentence where it was. The dear model leaves the 12 cents also where a direction names it alone.
  - **Which sum it is.** A side speaks what its last two lines in a row were heard in. Until then it speaks what `langs` of the ticket says,
    and when a newer ticket names another language, that one counts from then on. A line of one or two words ("yes", "ok") says nothing
    about the language, here as in the app. So for somebody who says nothing else no ticket has a language: they count as speaking what
    the lines of the other side are translated into. A side that says nothing at all is not known, and the smaller sum counts. A relay that
    starts again in the middle of a call without any of this pays nothing with the larger sum, and says nothing of an end until it knows.
  - A relay that has started again (`ready` with `resumed: false`) takes the ticket's money for what is left, though some of it may be spent
    since. So the computer's app asks for a new ticket at once when the one it has is older than a minute, and again until it comes, also on
    the next connection. When the server says that nothing is left (`402`), the old ticket does not count any more either: the app leaves the
    relay, as it does when a ticket ends and there is no other. What can still be spent twice stands in
    [the runbook](runbooks/MADAD_OPEN.md).
  - The ticket after a restart names a rest, and not of how much. So in a call that begins at a relay with a later ticket than its first one the
    first model leaves the whole 12 cents, or all when it is less, and the one that stands in goes on as long as without the restart. When its
    part is used up too, no model is asked, and the line has the translation of the engine that hears.
  - **A ticket in the middle of a call**, as after a change of its languages, names what is left of both sums, whatever languages the money was
    spent in. The relay goes on counting from the beginning of the call, so no ticket brings money twice. A call that has once been between
    Arabic and Urdu keeps the larger sum. For a closed language there is no ticket at all, and what was spent before still counts with the
    next one. The relay takes a part that was booked less than 30 seconds before a ticket for not counted in it: until the next ticket it
    spends that much less, never more. When that is a lot (a quarter of the sum, as after the server was away), the dear model waits for that ticket,
    and the relay doesn't say `used_up`.
  - Join the relay first and the server after it: a relay that does not know `translator` would let the larger `most_cents` take from `cents`.
- What one call may cost all together is 150 cents. `MADAD_CALL_CENTS` (1 to 1000) makes it more on a server for our own trial, so
  that `claude-sonnet-5-6` for every line leaves something for the checks. It counts for everybody on that server: never on the live one.
- `MADAD_LOOK_CENTS` (1 to 1000) is for the same server alone. The look for problems (`first_look`) then has money of its own in each
  call, on top of `MADAD_CALL_CENTS`: it is the `most_cents` its row begins with, the ticket has both together, and the row says as
  `keeps_cents` how much of the call is for everything else. The look never takes a cent of that, also when a ticket has less than both
  together, and a share of the call ("the last fifth is for lines with a fact") is a share of that. Without the setting there is no
  `keeps_cents`, and all is paid from one purse. When the money of the look is over the relay says `looks: "off"` once; the checks
  by code, the second ear, the translation and the captions go on.
- `question` is there only when `MADAD_TRANSLATES_QUESTION` names a file, to try another text for the first model of `models` without building
  anything (in every direction where that one is asked; a setting that names nobody there is shut by a file): `{"text": "…", "into": {"ar": "…", "ur": "…"}}`. `text` is what the model is told, with `{from}`, `{to}` and `{into}` where the two
  languages and the words of `into` for the second one go; for a language that `into` does not have, its name goes there. It has to say
  what `<line>` is. It may also have `text_into_english` (another text for a translation into English), `to_whom: true` (it also wants to
  know who is spoken to, and of both whether that is a man or a woman), `when_known` (what one without `to_whom` is told as well when our
  user has said that of one of them), `when_not_known` (the same when they have said it of nobody), `rules` (`{"ur": "…"}`: what else
  counts for a translation into this language; `text` needs the place `{rules}` for it, and without rules nothing stands there),
  `examples` (`about`, and `rows` with `en`, `ar_said`, `ar`, `ur`, perhaps `who`, and perhaps `into`, a list of the only languages it is
  for), which stand behind it, and `last`, which stands behind all of it.
  All together have 6,000 letters at the most. The relay's own two have the same shape
  (`services/madad-translate/data/every_line_question.json` for OpenAI, `every_line_question_long.json` for Anthropic). A file that is
  none shuts the models.
- `gpt-6-luna` is shut twice, for everybody: OpenAI is in `engines_not_allowed`, and our privacy page does not name it (`privacy_page` in
  `MX-59`). While one of the two stands, neither its name nor the key of OpenAI reaches the relay, whoever has the switch, and a model of
  another company that is named beside it is asked alone.
- The switch is read again for each ticket, and for a call that runs with the others that it may lose: taken from a person, their call goes
  on, and only a doubtful line goes to a model.

### What the server asks itself

`before_call` and `after_call` are never in `asks`. The server calls `AiSteps::ask()` right before every single question, with
how often this call was asked and what that has cost. It reads the switch and the company's key again each time, also in a job
that runs for minutes, and names no model of a company that told us to wait (`wait_seconds`, MA-14a). `null`: the question is
not sent.

**Count first, then ask.** `AiSteps::ask()` keeps no count, it trusts the one it is given: two questions of one call at the same
moment would both hear yes for the last free place. So whatever calls it takes its place before it sends anything, in one
transaction:

1. Lock a row of this call that exists already (`lockForUpdate`), and only then read how often the kind was asked and what that
   has cost. All jobs of the call lock the same row.
2. Call `AiSteps::ask()` with these two numbers and the most that this question can cost. `null`: end here, nothing is counted.
3. Write one question more and that most to what it has cost, and commit.

Only then is the model asked, outside of the transaction. With its answer the real cost takes the place of the most. A question
that was sent stays counted, also without an answer.

**`after_call` counts in the books.** Only one job at a time reads a finished call or a paper, so nobody else can take the last
place. Its count is the usage ledger: the questions of this call in the last 24 hours and what they cost, each booked at its most
before it is sent. A question holds at most 200 lines. A longer call is read in parts, each saved by itself, and a part that was
paid is not paid again. Of a paper only the one question is held against the two limits: its whole price was shown before, and
somebody said yes to it. What may not be asked now waits, and no try is counted:

| Reason | Why | Goes on |
|---|---|---|
| `key` | the kind or all of Madad in calls is switched off, or the company does not take our key | the night after it is on again, or with the next call of the project |
| `money` | one of the two limits is reached, or the money of the month is used up | the same |
| `busy` | the company told us to wait, or could not be reached | after 10 minutes |

A row that is missing, broken or out of range is off, never "without a limit": 0.5 to 10 seconds (`before_call` up to 60,
`after_call` up to 600), 1 to 5,000 questions, 1 to 1,000 US cents.

## MM-14d

One switch for all of Madad in calls: the first row of Admin › AI in calls. A super admin switches it, after "Confirm it's
you", and each change stands in the audit log. It is off at the start, and also when what is saved is missing, broken or
cannot be read (`App\Services\Madad\CallSwitch`, the setting `madad.in_calls`).

While it is off:

- `POST /api/madad/calls/{session}/ticket` and `POST /api/madad/calls/{session}/ear1` answer `403`, whatever the person's plan
  is, and `CallTicket::view` refuses in the same way:

  ```json
  {"message": "The translation and the checks are turned off for now, but everything else in your call goes on.", "code": "turned_off", "feature": "madad"}
  ```

  Show `message` once (its Urdu stands in `web/lang/ur.json`) and never offer a plan for it. The checks before it stay as they
  are: somebody else's call is still `404`, one that is over `409`, and a person without the flag hears what they heard before.
- `POST /api/internal/madad/calls/must-stop` names every call. The relay asks every 15 seconds and ends such a call within 20:
  the app gets one message (`checks`, `stopped`: "Checks are paused. Captions continue.") and the close code `4401`, asks for
  the next ticket and hears the refusal above.
- `asks` in `GET /api/internal/madad/engines` is empty, and `AiSteps::ask()` is `null`: no model is asked anything for a call,
  also not by a job of this server that is in the middle of its work. The switches of the kinds and of the engines keep their
  places.
- `POST /api/madad/projects/{project}/try` (MM-15b) answers the same `403`: it is one more way to ask for the checks.
- `POST /api/stt/token`, `POST /api/usage` and the recording go on as before, and so does what the relay reports about a call
  that is over (MA-13a).

**The translated streams do not go through the relay**, and the server cannot end one that runs: it lasts until its own end,
15 minutes at the latest. So an app that hears `turned_off` with `feature` `madad` for its next ticket in the middle of a call
hands its captions over at once, as it does before the end of a grant: `ear1` refuses, `POST /api/stt/token` gives today's
captions, and then the translated streams are closed and reported.

This is not the pause of the AI features (`ai_paused`): that one ends no running call and no captions.

A new address that gives a call something of Madad asks `CallSwitch::check()` right before it asks the plan.

## MX-42

Which languages are open for customers in calls: Admin › AI in calls, five switches, one for each kind of talk that has its own
quality number: English, Arabic, Urdu, Arabic with English, Urdu with English. All are closed at the start, and also when what is
saved is missing or broken (`App\Services\Madad\LanguageSwitch`, the settings `madad.open.<kind>`). The super admin and our test
accounts (`workspaces.is_test`) are never asked: they have every language.

What the two sides speak decides, and both have to be open. `ear1` counts both sides also when one gets no stream, and of each
side what it is set to and what was heard: neither opens what the other one closes.

| A side speaks | It needs |
|---|---|
| English | English |
| Arabic, Urdu | the language, and the language with English: English words can come at any time, and nobody knows it before |
| nobody knows it (`null`, `auto`, or an app that sends no languages) | all five |
| any other language | never open: nobody measured it |

Closed, `ticket` and `ear1` answer as while Madad in calls is off (MM-14d), so an app that knows only that switch does the right
thing: it hands the captions over to today's and closes the translated streams. `reason` says that it is about this call:

```json
{"message": "The translation and the checks aren’t ready for the language of this call yet, but everything else in your call goes on.", "code": "turned_off", "feature": "madad", "reason": "language"}
```

While nobody knows what a side speaks, the other one is open and at least one language is, the `reason` is `language_unknown`, with a
message that says nothing of a language: it can still turn out to be an open one. In every other case it is `language`.

It comes after the switch for everybody and before the plan: nobody is offered a plan for a language that is closed. A running call
keeps the languages of its newest ticket (`madad_calls.langs`). When one of them is closed, `must-stop` names the call and it loses
the checks within 20 seconds; the translated streams end as in MM-14d. When the language of a call becomes an open one, the next
ticket is given. `POST /api/stt/token` and the recording never ask this switch.

After this no the computer app sends no sound and no words of the call to the relay. It asks for a ticket again as soon as the
languages of the call change, and every 10 minutes because the language may be open by then. The sound that came in until then is
thrown away, and a new connection gets none of the lines before. The window says it once and calmly (`checks_why`: `language` or
`language_unknown`, docs/MADAD_CONTRACT.md) and the captions go on. What our user is heard to speak counts from 3 lines on (5 in
English), as for the other side.

**Today's captions do not name the language of a line** (the engines are asked for it only in translated streams). A customer's call
that begins on Auto has only those, so nothing is heard of its language and it stays `language_unknown` until somebody picks one. The
same is true for our user's own side when they read another language than the call is in.

So `langs.me` is `null` as long as no translated stream hears both sides of the call, whatever it is set to: at its start, while the
engine has no room, after a break. `langs.them` stays what the call is set to, so a closed language is still called closed. The app
asks for a ticket again at the moment other streams hear the call. While all five are open a ticket is given each time, over the
connection that is there. If one is not, the ticket is refused and the app sends nothing more. That no ends no translated stream and
keeps nobody from asking for one: it is what the call waits for.

**The phone does not listen for the language of a call.** Somebody can go on in Urdu in a call that is set to English, and nobody
would notice. So it never says what our user speaks (`langs.me` is `null`, `speaks` is `auto`), and a customer's call there has
Madad only while all five are open. Its sentence says nothing of a language. The same holds for the translated captions of a call that
is only read on the computer (`speaks` is `auto` there too).

A finished call follows the same five switches, by the languages its lines are in (3 lines and a tenth of what one voice says). In a
closed one it is not read for its file, no page is made of it, it costs nothing and is none of the pages of the month. The page after
the call says so (`reason`: `language`). It is read in the night after its language was opened. Voice notes, papers and what was read
before stay as they are.

Into which language a call is translated is not asked.

## MM-01b

After a restore from a backup the site stays closed until the list of deletions has run (docs/runbooks/BACKUP_RESTORE.md).
The list holds a kind, an id and two times, never a word. These kinds are a project's memory: `own_rule`, `topic`, `fact`,
`agreement` (taken back), `agreement_deleted` and `agreement_link` (taken back). What goes with its project, its call or its
file needs no line: it goes with them again.

- When a new version of an agreement is sent, the links it already has get a line too (`AgreementLinks::newVersionSent`, told
  by the model). An older copy does not know the new version: there the links would show the price before and take a yes to it.
  After a restore they are shut, and the person sends the agreement again.
- Somebody who leaves a workspace has each of their links taken back one by one. In an older copy they may have to stay in it,
  when everybody who could take it over came later; their links stay shut.
- Delete a row, or set `withdrawn_at`, through its model (`$rule->delete()`, `$link->update([…])`): the model tells the list.
  A query that deletes or changes many rows at once tells nobody, and `EveryDeletionIsListedTest` goes red for it, also
  for one that starts at the door's own `$this->rows(ClientFact::class)`. It does not see a query kept in a variable first.
- A new table behind the door: add its kind to `ProjectFacts::deletions()`, or its reason to `modelsWithoutAKind()` in that test.

## MM-15

"Teach Madad": what a file was taught from, and pasted text as one more source, behind `md_window`. Only the person who made
the file gets them, in the file's workspace; for everybody else, a teammate and a shared project too, both are a 404. Reading
needs `library:read`. Adding needs `sessions:write` and a role that may change its own content, and takes 20 texts a minute
from one app (`429`).

| Address | What it does |
|---|---|
| `GET /api/madad/projects/{project}/sources` | The newest 200 calls, voice notes, documents and pasted texts, newest first. `meta.total` says how many there are |
| `POST /api/madad/projects/{project}/sources/text` | Keeps `text` (at most 100,000 letters) as a source: `201` with it. `name` is what the person calls it (one line, at most 200 letters); without one it is the first line |

```json
{"id": "01KDB2", "name": "WhatsApp chat with James", "kind": "text", "pages": null, "messages": null,
 "at": "2026-12-25T15:20:00+00:00", "ms": null, "state": "reading"}
```

- **`kind`:** `call`, `voice_note`, `document` or `text` (pasted, or a message that came through a request link). `pages` is there for a document that has them, `ms` for a
  call and a voice note. `messages` is `null` for now.
- **`state`:** `read`, `reading` (also while a call is still sent or written down) or `unread` (it could not be read: no words,
  sound only, a file that does not open, a picture). `null` when nobody has begun to read it, also while the language of the
  call is not open ([MX-42](#mx-42)): show no word for it, never "Read".
- A call that still runs, one in Trash and the project's own instructions are no sources and are not in the list.
- **Pasted text is somebody's words, often the other side's.** It is stored as a document of the file, sealed like the others,
  and takes the person's storage (`507 storage_full`). It makes no rule, no deal and no instruction, and nothing read in it is
  "agreed" by itself. An app never puts it into the field of a rule.
- The same text again within 10 minutes is the same source (`200`), so an app may send it once more when an answer was lost.
  While the first is still being saved the answer is `409 busy`: try again in a moment.
- A source is taken away as today: `DELETE /api/clients/{id}/files/{file}` for a document or a pasted text, and moving the call.

## MM-15a

"Your rules" of a file ("Not below 4,500 SAR"), one set of addresses for the computer, the phone and the website, behind
`md_window`. Only the person who made the file gets them, in the file's workspace; for everybody else, a teammate and a
shared project too, every one is a 404. Reading needs `library:read`. The others need `sessions:write` and a role that may
change its own content, and take 60 calls a minute from one app (`429`).

| Address | What it does |
|---|---|
| `GET /api/madad/projects/{project}/rules` | The rules in the order they were added |
| `POST /api/madad/projects/{project}/rules/read-back` | What the typed words mean, before anything is saved: `kind`, `op`, `value`, `language`, `which_money`, `watched` |
| `POST /api/madad/projects/{project}/rules` | Adds one: `201` with the rule |
| `PUT /api/madad/projects/{project}/rules/{rule}` | The whole rule again, in the same place of the list; the old words are gone |
| `DELETE /api/madad/projects/{project}/rules/{rule}` | `204`. Really gone: for an Undo the app sends the words once more |

**What an app sends:** `text` (the words the person typed, one line, at most 500 letters), `op` (`at_least`, `at_most`,
`never`), `kind` (`price`, `payment`, `date`, `scope`, `quantity`, `person`, `place`, `promise`, `condition`, `other`) or a
`topic_id` of the same file, whose kind then counts, and `language` (`en`, `ar`, `ur`, `ur-Latn`) when it is known. `PUT` also
needs the `updated_at` the screen had (`422` without it), so a change made on another screen meanwhile is never lost unseen. To read back, only `text` is needed.

```json
{"id": "01KDB2", "topic_id": null, "kind": "price", "op": "at_least", "value": {"kind": "amount", "value": 4500, "unit": "SAR"},
 "text": "Not below 4,500 SAR", "language": "en", "private": true, "watched": true, "updated_at": "2026-12-25T08:20:00+00:00"}
```

- **The number is read by code, never guessed and never sent.** `at_least` and `at_most` need exactly one. `never` needs none
  and keeps a day or a number it names. The value has the shape of the call record, with `per` when it was typed.
- **Money:** "riyals" are the ones this file already speaks of. When that can be more than one country's, the word stays and
  `which_money` is `true`: the screen asks, and the person types the code. A bare number of a price or a payment is in the
  money of the file, else the answer is `rule_needs_money`.
- **Read back:** `op` and `kind` are `null` when the words do not say them for sure. Then the person picks; an app never
  fills them in by itself.
- **`watched`:** `false` when nothing said in a call can break the rule: a `never` that names neither a topic nor a number, a day
  or a time ("Never in instalments"). It is saved all the same, but Madad stays silent about it, so the screen says that where
  the person writes it and offers the topics of the file. Read back, it is `null` as long as `op` is.
- There is no field for where a rule came from. A call, a file, a page or an AI makes none: the most they can do is put
  words into the field for the person to save.
- Never show a rule in a window that is being shared, and never put its words into an error, a log or a report.

| HTTP | `code` | Meaning |
|---|---|---|
| 422 | `rule_needs_number` | No number was read in the words |
| 422 | `rule_one_number` | Two numbers, a range, or one that can be read in two ways ("4.500") |
| 422 | `rule_needs_money` | A price without a currency, in a file that has none or more than one |
| 422 | `rules_full` | The file has 50 rules |
| 409 | `rule_changed` | It was changed somewhere else since `updated_at`; nothing was saved |

`App\Services\Madad\Rules` is the only way to the rules; the website's tab uses the class itself.

## MM-15b

"Try a sentence": what Madad would show in a call if the other side said this. The relay decides it with the checks of a call;
this server only sends it the pack of the project ([MADAD_PACK.md](MADAD_PACK.md)) and the words. Nothing of it is kept: no
word is in a table, a log or an error, on either side.

### `POST /api/madad/projects/{project}/try`

`{"text": "The website is 4,000 riyals."}`, at most 300 letters, in any language. The project is the caller's own. The flag is
`md_people`, the right `sessions:write`, as it costs money.

```json
{"answer": "card", "card": {"id": "card-them-1-1", "check": 1, "level": "amber", "title_key": "check.agreed_differently", "vars": {…}, "proof": […]}}
```

| `answer` | `card` | What it means |
|---|---|---|
| `card` | the card of a call, as the relay sends it in a call ([MADAD_CONTRACT.md](MADAD_CONTRACT.md)) | This is what the call would show first. A card whose `proof` names a rule says something private |
| `quiet` | `null` | It was looked at, and the call would show nothing |
| `not_checked` | `null` | Nobody could look at it just now. It is not "nothing": say so |
| `off` | `null` | Only a check that is off for this person had something to say. It is not "nothing": say so. An older app says "could not look at it just now" |

| Answer | When |
|---|---|
| `402 budget_exhausted` | The month's AI money is used up (`reason`: `ai_paused`) |
| `403 turned_off`, `feature`: `call_checks` | The checks are switched off for this person |
| `403 turned_off`, `feature`: `madad` | Madad in calls is switched off for everybody (MM-14d) |
| `403 feature_not_in_plan` | The plan has no checks |
| `404` | Not the caller's own project, or the flag is off |
| `422 validation_failed` | No sentence, or more than 300 letters |
| `429 rate_limited` | More than 20 tries in an hour or 100 in a day, on all devices of the person together. `in` says which (`an_hour`, `a_day`), `most` how many there are, `Retry-After` the seconds |
| `503 relay_unavailable` | The relay does not answer, takes no calls now, or is an older one; also when it lists `trial` in `/healthz` and the server is no trial (`MADAD_ALL_ON`) |

A try that was refused by the relay counts too. What it cost is in the usage ledger as `sentence_tries`, in the month of the
person and outside the money of their calls (`call_checks`).

### `POST /v1/madad/try` on the relay

Only for this server: `X-Assist-Timestamp` and `X-Assist-Signature` as on every internal address
([API_ASSIST.md](API_ASSIST.md)), over this path. At most 288 KiB.

```json
{"text": "The website is 4,000 riyals.", "pack": {…}, "wall": "2026-12-25T18:40:00+03:00",
 "me": {"lang": "en", "tz": "Asia/Riyadh", "country": "SA"},
 "them": {"lang": "en", "tz": "Europe/London", "country": "GB", "city": "london"}}
```

The body may also have `quiet` and `trial`, as in the ticket.

`200 {"answer": "card", "card": {…}, "micro_usd": 412}`; `micro_usd` in millionths of a US dollar. A model is asked at most
twice, for at most 3 cents each time. The language is taken from the words. `401` for a signature that does not fit, `404` while calls are off, `413`, `422 unreadable`, and
`503 relay_busy` while 8 others are tried or 32 requests are still being read: calls come first.
nginx in front of the relay needs a place for this address (services/assist-relay/DEPLOY.md); without it every try is
`relay_unavailable`.

## MM-15d

"Good answer" and "Correct it" under a tried sentence.

**A correction teaches, it is not only counted.** What the person writes ("We agreed on 4,000 in the second call") goes to
[`POST …/sources/text`](#mm-15), as pasted text does: it is read, and what is found in it stands under "Check" before it counts.
It makes no rule and no deal by itself.

### `POST /api/madad/projects/{project}/try/rating`

`{"check": 1, "good": true}`: `check` is the number of the card that came (1 to 9), or `0` when the answer was `quiet`; `good` is
`false` for "Correct it". `204`. The project is the caller's own, else `404`; flag `md_people`, right `sessions:write`, a viewer
of the workspace gets `403 not_allowed`, at most 20 a minute from one app. Only the two fields are read: a sentence, a card or a
correction never goes there.

It adds one to the week's count of that check (`madad_try_numbers`: week, check, good, wrong; no person, no workspace, no
project), of one person once a day for the same word about the same check. The super admin sees the counts in a column of their
own on Admin › Usage › Checks: how often are they wrong? No check goes off by them: only real calls decide that (MM-07a).

## MA-10d

"Remember this for Khalid?": a corrected name is heard right in that person's next call. No address of its own.

### `remembered` in `POST /api/vocabulary/replacements` ([API.md](API.md), "Vocabulary")

Such a rule only rewrites the text of later transcripts. While `md_people` is on for the person who sends it, a rule with a
`client_id` also puts its `to` among that person's own words (`keyterms`), which a live call listens for, and the answer says so:

```json
{"replacements": [{"from": "Fara", "to": "Farah", "match_case": false, "whole_word": true}], "remembered": "listed"}
```

| `remembered` | What it means | What the app says |
|---|---|---|
| `"listed"` | The name is among the person's words now, or was already (in any capitals) | "“Farah” is remembered for Khalid" |
| `"full"` | The person has 200 words. The rule is saved, nothing is pushed out | "“Farah” is written from now on. The word list of Khalid is full, so a live call may still get it wrong." |
| `null` | It is no name for a list: no capital letter (except in a script without them), a number in digits or words, or longer than a word may be | "“Farah” is remembered for Khalid" |

The newest correction counts for the older ones of that person too: after "Fara → Farah" and then "Farah → Farrah" both are
written "Farrah", and "Farah" is no longer among the words. An older one that would change what the newest one writes goes
as well. A correction that is taken back this way ("Farah → Fara") leaves
one rule, the newest. `replacements` in the answer is the list as it is then. And while `md_people` is on, `learn` in
`PATCH /api/transcripts/{id}` doesn't offer to turn one person of the project, or one of its words, into another: the line is
changed, and no rule is made of it.

While `md_people` is off, and for a rule without a `client_id`, the key is not there and nothing is put on a list. An app that
doesn't know the key misses only the sentence of the full list. The words are in no log and no error.

After an edit the apps offer new words without a digit while `md_people` is on: no engine is ever given one.

## MM-15c

Old calls as a source: calls and voice notes of a file that were there before Madad and that nobody read. The price comes
first and nothing is read without a yes to that very sum. All of it is behind `md_people`, for the person who made the file, in
the file's workspace; for everybody else, a teammate and a shared project too, every address is a 404. Looking needs
`library:read`. The others need `sessions:write` and a role that may change its own content, and take 30 calls a minute from
one app (`429`).

| Address | What it does |
|---|---|
| `GET /api/madad/projects/{project}/old-calls` | The whole state, below. An app asks again every few seconds while `waiting` is more than 0 |
| `POST /api/madad/projects/{project}/old-calls/read` | `{"calls": 12, "usd": 2.4}`, the `offer` the person saw and said yes to: `202`, or `409 price_changed` and nothing is read |
| `POST /api/madad/projects/{project}/old-calls/stop` | Those that wait do so no more. What was read stays, and the one that is read now is finished |
| `POST /api/madad/projects/{project}/old-calls/voice` | "Which one is you?": `{"recording_id": "01KDB2", "voice": "Speaker 1", "usd": 0}`; `"voice": null` is "Not sure" |

Every answer is the whole state, so an app draws the screen from the last one:

```json
{"data": {
  "price": {"calls": 14, "minutes": 420, "usd": 2.8}, "offer": {"calls": 12, "minutes": 360, "usd": 2.4}, "credits_left_usd": 2.41,
  "left_out": 1, "done": 3, "waiting": 0, "asked": false, "failed": [{"why": "try_again", "calls": 1}], "waits_for": null,
  "questions": [{"recording_id": "01KDB2", "name": "Budget call", "at": "2026-11-25T10:00:00+00:00", "usd": 0,
    "voices": [{"voice": "Speaker 1", "lines": [{"text": "I can send the offer tomorrow.", "language": "en", "at_ms": 4200}]},
               {"voice": "Speaker 2", "lines": [{"text": "We need it before the end of the month.", "language": "en", "at_ms": 9100}]}]}],
  "off": null}}
```

- **`price`** is for every call nobody read, **`offer`** for what one yes can be for now: the newest ones that the month's AI
  credits still pay, at most 200. The button names the `offer`, never the `price`. `offer` is `null` while calls wait that somebody
  said yes to, when not even one fits, and when `off` says why nothing can be read (`code` and a sentence for the person).
- **`usd`** is a little more than reading was measured to cost, rounded up to the cent. What was really spent is in the usage
  ledger as `client_call_facts`. Reading uses AI credits and none of the plan's minutes.
- **It costs more by now** (`409 price_changed`): the answer has the new `offer`. Show it and ask again; never send it by itself.
- **Two devices** that say yes read once and pay once: the second one gets the same `202`.
- **`failed`:** `try_again` (they are in `price` again) or `refused` (the AI did not accept the words; asking again seldom helps).
  Calls that were stopped are in `price` and not in `failed`.
- **`asked`:** calls wait that the person said yes to. Only then say "Reading earlier calls" and offer Stop: a call that ended just
  now is in `waiting` too, is read by itself, and is not stopped.
- **`waits_for`:** `credits` (they go on when there are new ones) or `ai` (it cannot be reached, is switched off, or the language of a call is not open yet); else `null`.
- **`left_out`:** recordings that were uploaded or came through a link. Nobody knows their day, so they are not read.
- **`questions`**, three at most: recordings with one channel and two voices. Until it is answered nothing in that call counts as
  agreed. One with `usd` 0 still waits and is read with the answer. The others were read already and are read once more, for the
  `usd` that stands there: send it back as the yes to it. "Not sure" costs nothing and is not asked again.
- `lines` are words of the call: for the person's own screen, never for a log, a report or a window that is being shared.

| HTTP | `code` | Meaning |
|---|---|---|
| 409 | `price_changed` | It costs more than `usd`, or fewer calls fit the credits; `offer` is the new one (`null` for an answer) |
| 409 | `busy` | Another device said yes at this very moment. Try again in a moment |
| 409 | `being_read` | This call is being read right now: the answer can be given again when it is done |
| 409 | `ai_notes_off`, `ai_unavailable` | The file has its AI notes off, or nothing can read: no key, no model, or the reading is switched off in Admin |
| 403 | `ai_budget_reached`, `feature_not_in_plan`, `turned_off` | As for the call notes |
| 422 | `no_such_voice` | Not one of the two voices, or nobody asked for this call to be read |

`App\Services\Madad\OldCalls` is behind these addresses and behind the part over a project's recordings on the website.

Papers of a project that wait for a yes to their price are on the website only (`App\Services\Madad\OldPapers`): the same yes for the
`usd` that was shown, and the same refusals, with 409 `price_changed` (it brings the new `price`) and 409 `not_enough_credits` (what is
left of this month's AI credits is less than the papers cost; nothing was read and nothing was paid).

## MM-16

No address yet.

## MM-16b

### `POST /api/madad/calls/who`

Who may be on the call: what stands first in the list our user picks from, before they typed anything. Flag `md_window`, right
`sessions:write`; a viewer of the workspace gets `403 not_allowed`, because only who can record needs it. It is a POST so that a
name or a number stands in no address, and so in no log. It keeps nothing and changes nothing.

Body, each part may be missing: `{"name": "Ali Hassan", "number": "+966 50 123 4567", "title": "Weekly call | Zoom", "app": "zoom"}`.
`app` is the app of the call as in a recording's `source_app`.

```json
{"files": [{"id": "01…", "name": "Harbor Foods", "kind": "client", "why": "name"}, {"id": "01…", "name": "Ali Hassan", "kind": null, "why": "name"}], "more": true}
```

| Field | Rule |
|---|---|
| `files` | at most two of our user's own files, or none. Two equal ones are both there |
| `why` | `number`: the last ten digits are the same. `email`: the address is. `name`: the whole name is. `title`: the name stands in the title as whole words. `last`: the one they last spoke to in this app. In this order; among equal ones the file they spoke to last comes first, then the newest |
| `more` | more files fit than the two that are shown: the page offers the search |

- **It is a question, never an answer.** Anybody can take any name for a meeting. The app opens no file, asks for no ticket and
  shows nothing of a file until our user picked it (`file.pick`), also when only one is suggested.
- `last` comes only when the screen says nothing about who it is: nothing was read, or a title that holds only what the app
  writes itself ("Zoom Meeting", "WhatsApp voice call 0:12", a meeting's code). A name, a number or any other word that no
  file has can be a new person, and gets no suggestion. The page says it in words of its own ("your last call here"), never
  with the look of a match.
- The same name counts in other Arabic letters (علي, علی), with emoji, and with what a meeting adds ("(Guest)", "(Host)").
  A name that is only similar, or the same one in another script, is not suggested: they may be two people.
- A teammate's file, one of another workspace and a deleted one are never suggested, and nothing tells that they are there.

## AG-17

### A call about something private

A call about health, a court case, or bank codes and passwords gets "Keep it for me" marked and never a summary, in "What now?" on
the web and in the call window. The person can still choose the summary. Code decides it from the words of the call and a table
(`private_subjects` in `page_words.json`: English, Arabic, Urdu, Roman Urdu), and in doubt the call is private: so is one of which more than a
fifth of the words are in a language that the table cannot read, a line with the number of a card or an account, also when
it is read out in parts, one with a code beside its digits or within three lines of them, one with six digits that are no amount, and one that speaks of the family or
comforts the other one. A table finds what is said plainly, not what is only hinted at. The server reads the finished words whenever the page is opened (`Agreed/Draft/PrivateSubject.php`), so a
corrected call is judged anew, and while they are written down again no way is marked; the window reads the live lines with the same rules (`desktop/src/madad/now/private.ts`). One of the two is
enough. A mistake becomes a row in `private_calls.json` first, which both read as their test.

### Check and Send in a window of the app

Behind `md_page`. The call window opens "Check" and "Send" of one call in a window of its own, so nobody has to sign in on the web
first. When anything of it fails, the browser opens as before.

**`POST /api/madad/calls/{session}/page-address`** (`sessions:write`, 20 a minute). The app makes a random proof, keeps it, and sends
its SHA-256: `{"proof": "<64 hex digits>"}`. The answer: `{"page": "/madad/window#<secret>", "seconds": 60}`. 404: not their call, no
file, another workspace, or the flag is off.

1. The window opens that address at the person's own server. What stands behind "#" is sent to no server, so it is in no log.
2. `GET /madad/window` is an empty page. Its script takes the secret out of the address, and `proof` and `how` from
   `window.madadWindow`, which the app puts there, and sends them with `POST /madad/window`.
3. The secret works once, for 60 seconds, and only with the proof. Any try uses it up. Only its hash is kept (`PagePass`). What
   does not open says never why.
   Somebody who has something to read on the web first (the notice about recording) gets no address, so the browser opens at once.
4. The window gets one cookie, `echoledger_page`: only for `/madad/window`, gone with the window, and after 4 hours in any case. The person is
   signed in nowhere: not on the web, and not for any other call. So it is not in their list of signed-in browsers (`WebSessions`), but "Sign out
   the others" ends it too.
5. Behind it are Check, Send, the two files and the sound of this one call (`AG-17.window.php`), by the controllers of the web. Each
   request asks again whether the app that asked is still signed in (its token there, and not past its end), in this workspace, with this person in it (`InWindow`). At most
   600 requests a minute, counted by person.

No link leads out. The window is told to go by two addresses that have no page; the app acts when it is led there:
`/madad/window/closed` (the person is done) and `/madad/window/over` (signed out, deleted, switched off, too late, or an error: the
browser opens). `X-Frame-Options: DENY` stays on every page, as the window loads the page itself and never frames it.

## AG-02

A page both sides answer after a call: yes, changes or no. It is on the address of MM-13a, with a link for each person, so we
know who answered. A key of 22 letters and digits is one of these; 43 signs are a link of MM-13a, which stays as it was. It
stands behind `md_page` of the page's owner (`App\Services\Madad\PageSwitch`): off, or not in the list of switches yet, every
address answers `404`.

| Address | What it does |
|---|---|
| `GET /m/a/{key}` | The page as it stands, or its lock. Shows only: not one row changes, whoever opens it. `?lang=`, `?step=` one of its sheets (below) |
| `POST /m/a/{key}` | One press, by `answer` (below) |
| `GET /m/a/{key}/copy` | The same in all its languages, as `agreement-record.html`. Behind the lock too |
| `GET /m/a/{key}/copy?as=calendar` | Their days as `dates.ics`, once everybody said yes. Before that: the page |

| `answer` | With it | What it does |
|---|---|---|
| `digits` | `digits`: four, also ٤٧١١ or ۴۷۱۱ | Opens the lock on this phone |
| `opened` | `code` | The page was on a screen for a moment. Always `204`, counts once, never as an answer |
| `yes` | `fingerprint`, `code`, `name`, `picks`: the offered answers they picked, as JSON | Yes to this version |
| `no` | `fingerprint`, `code`, `reason` (`not what we said`, `more time`, `talk first`, `do not want`), `words` (at most 500 letters) | No |
| `changes` | `fingerprint`, `code`, `name`, `changes`: a JSON list as `Agreed\Page` takes it, at most 20 changes with at most 20 `only_if` each | Asks for changes. The server gives every change and every new line an id of its own |
| `back` | `fingerprint`, `code`, `last` (all three from the page) | Takes back the changes or the no that the page showed, and no other |

`fingerprint` and `code` stand in the page that was opened. The code is the name of the press: the same press sent twice is
saved once and gets the same answer; other words under a code that was used are `422`. `last` is the hash of the answer to take
back: sent twice it takes nothing more away, and when they answered again since, it is `409`.

| HTTP | When |
|---|---|
| `200` | Saved, or right digits |
| `404` | Guessed, ended, taken back, replaced by a newer link, not sent yet, not whole, or the switch is off. Always the same page |
| `409` | The page or their own answer is another one now (it is shown), or everybody said yes already |
| `422` | Not saved: something is missing or wrong, a code older than 24 hours, another website, the lock is closed, the owner's own press, 30 days are over, nobody waits for this person, or the answer has more than 8 KB as it would be kept |
| `429` | 20 answers came through this link within 24 hours or 60 in all, or 200 to this page through every link together, in every version. The first 5 of each link always pass, so nobody uses up the answers of another person. The page says to write to the owner, who can still change it; a new link starts at 0 |

- **Its steps are pages from the server** and work without a script: `?step=yes` one last look with the name, `?step=no` the
  reasons, `?step=change` their list of changes (AG-08 below), `?step=done` what comes next. A step that is not theirs to take shows the page to read. `pick[<question>]=<number>` is an offered answer they
  picked and did not confirm yet.
- **A yes is only for what was read.** Buttons and links carry `seen`, the first 16 signs of the fingerprint. When another version
  came meanwhile, the page to read comes back with "This has changed since you opened it", never a sheet, also when the press
  failed for another reason too. `?step=yes` without `seen` is the page to read.
- **An old yes that comes again** after a new version gets `409` and the new page, not a "thank you".
- **The calendar file** has their own days and the days that are for everybody. A time is a real time only when both
  sides have the same clock then; else it is a whole day with the time in its words. A line has no zone of its own, so with two
  clocks every time on the page, in the copy and in the calendar asks: "4:00 PM (Riyadh or London time?)". No link and no alarm is in it.
- **The lock.** A link opens by itself for 24 hours after it was sent. Then it asks for the last four digits of the person's
  phone. Five wrong ones pause it for an hour, fifteen close it for good: the owner makes a new link. Something that is not
  four digits is no try. A phone that answered, opened the page or typed the digits stays open for 30 days (cookie, only for
  this link). With no phone number known only such a phone opens it later, or the owner sends it again.
- **A link ends** 90 days after it was last sent or used, at once with the page (taken back or closed), and when the same
  person gets a new one.
- **One press is one transaction**: the project is locked, then the page is read whole, counted by `Agreed\Page`, and the
  press is added. Two in the same second go one after the other, and the second one sees what the first one did.
- **Presses are only added** (`client_agreement_events`), each with the hash of the one before. Every night at 04:10
  (`madad-pages-are-whole`) every page is read whole, and the admins are told once of one that somebody changed in the
  database. It is shown to nobody when the change still counts; with a changed old answer it stays open (below), and the
  message says so. Its lines and names are not in that message.
- **A look opens only what counts.** Each press has a small head (who, what, when, its hash), and a page is read from the heads:
  the words and changes in a press are opened when it is the one that counts now. In `Page::events()` a press that was not opened has
  `shut` and no `data`. An old press that somebody changed in the database is therefore found by the night check, not by a look;
  the page itself is right, because that press counts no more.
- A press through a link rings the owner's bell like an answer of MM-13a. It moves no fact and changes no recording.

For the server's own code; everything of a page goes through the door of its project:

```php
$door = ProjectFacts::of($projectId, $workspaceId, $userId);
$pageId = $door->addPage($body, $ownerId, $otherIds, Kind::Confirm, $recordingId);        // a draft; nobody sees it
$door->press($pageId, fn (Page $page, int $at) => $page->send($page->fingerprint(), $at)); // any press of the owner; throws Refused
$door->page($pageId);                                                                      // the Page to read, or null

['link' => $link, 'url' => $url] = $pageLinks->make($pageId, $projectId, $workspaceId, $userId, $personId, $last4, $email, $language); // after it was sent
$pageLinks->address($link);          // the same address again for its owner; null when it is over
app(AgreementLinks::class)->sentAgain($link); // a message with it went out again: 24 hours without the lock, 90 days in all
```

`make` for somebody who is on the page but not among those who must answer gives a link to read. While a new version of an
agreement waits for its owner's signature, its links answer `404`.

## AG-10

A page after a call (AG-02) as a file, and the page that says whether such a file is the original. Behind `md_page` like the page.

| Address | What it does |
|---|---|
| `GET /m/a/{key}/pdf` | The PDF. Behind the lock of the page too: a locked one leads to the page. `?lang=` for the page in between |
| `POST /m/a/{key}/pdf` | Asks for the PDF of an agreed page when it is not there, and shows a page that opens it once it is made |
| `GET /m/a/{key}/word` | The same text as `.docx`, open to work with |
| `GET /check`, `POST /check` | Whether a PDF is the original. No key, no session, no cookie. `404` while `md_page` is on for nobody |

- **The text is that of the page** (`Agreed\PageLook`), in its order and in every language of it, side by side. Under it: who sent
  it and when, who said yes and when, the short form of the fingerprint (`9E9P-16E8`), and the address of the check page.
- **Made once and kept.** `MakeAgreedPaperJob` makes the PDF after the last yes and keeps it in `client_agreement_papers`,
  encrypted, one for each version. Whoever opens the address later gets the same bytes. A `GET` never makes one.
- **The same page gives the same bytes.** Nothing in the file is random and its date is that of the last press, so one that is made
  again after a restored backup is still the original. Another version of mPDF or of a font may give other bytes: that is why it is kept.
- **Before everybody said yes** the PDF and Word say so, and that a yes is only possible on the page. They tell nobody what somebody
  else answered, they have no mark, and nothing is kept.
- **`/check`** takes `sha256` and `mark` from the script on it, which reads the file in the browser, or the `file` itself (up to 10 MB)
  from a browser without a script; it is read and gone with the request. The answers: *original* (its SHA-256 is one that we kept),
  *changed* (another SHA-256, but the mark of a paper that we kept stands in it), *not known* (everything else: also the PDF of a page
  that was deleted, one from a program that gave it a new identity, and Word). It names no person and no page.
- **The mark** is the first of the two identity numbers of a PDF (`/ID`). Programs keep it when they change a file and save it.
- **No certificate** is in the PDF: one of our own making brings a warning in Adobe.
- The letters are Inter and IBM Plex Sans Arabic (`resources/fonts/papers`, both under the Open Font License); names in other
  alphabets use mPDF's own fonts. Urdu is written in the Arabic hand (Naskh): mPDF cannot set Nastaliq.

```php
app(AgreedPapers::class)->make($pageId, $projectId, $workspaceId, $userId); // the kept paper, made when there is none; null when not agreed
MakeAgreedPaperJob::dispatch($pageId, $projectId, $workspaceId, $userId);   // after a press of the owner that made the page agreed
```

An answer through a link sends the job by itself. The owner's own press (they accept every change) has to send it: AG-09.

## AG-08

What the other person changes on a page after a call, and the files they add. Same address, same switch `md_page`, same lock.

| Address | What it does |
|---|---|
| `GET /m/a/{key}?step=change` | Their list of changes, then the page with them in it: a pencil on every line |
| `GET /m/a/{key}?edit=<n>` | The line with the number `n` (from 0) with a field for each part of its value. From the pencils of the page to read |
| `POST /m/a/{key}` with `do` | The next step (below). Saves nothing, so it takes no `answer` |
| `POST /m/a/{key}` with `answer=changes` | Sends the list with their name. Also takes `files`: the ids of at most 3 files, with commas |
| `POST /m/a/{key}/files` | A file begins, or one of its parts. Only the page's own script comes here |

| `do` | What it shows next |
|---|---|
| `line:<n>`, `new` | The sheet of a line, or of a new one |
| `put:<n>`, `put:` | The list with what they typed in `f[…]`: `why` (`said`: we said something else in the call; `want`: I want it different), `money`, `unit`, `percent`, `date`, `time`, `text`, `only_if[]` (ids of other changes), for an open question `offer` (its number, `other`, `open`), for a new line `group` and `who`. Something missing or not clear: `422`, the sheet again with all they typed and one sentence |
| `out:<n>` | The list, with this line taken away from the page |
| `drop:<id>`, `unpick:<n>` | The list without this change, and without those that were only for it (the page says so) |
| `file:<ids>`, `nofile:<id>` | The list with these files, or without one. A file that was not sent is erased at once |
| `list`, `question` | The list as it is; the sheet for a question to the owner |

- **The list is saved nowhere until it is sent.** It travels in the form (`changes`, `picks`, `files`, `name`), never in an address.
  At most 20 changes, 500 letters each, one for each line. The answer that is sent has at most 8 KB as it is kept, so a list
  of many long lines is refused at Send with "too much", and the list stays. What they sent before is where the next list begins; the
  newest one that was sent is the one that counts.
- **A value stays a value.** A line with an amount, a percent or a day takes only another one of these, typed in fields and never
  read out of words. A number with a currency, a percent, or a day such as "tomorrow" in words is refused with a sentence that says
  where to put it. Other words are a new line or a question.
- **A question is a question.** It is saved as `no` with the reason `talk first`, never as a change.
- **What they type is only text**: escaped on every page, never an order to anything.
- **Files are never read**, so none can change a line. They are checked as those of a request link (`App\Services\Sharing\RequestLinks`):
  PDF, Word (`.docx`), text, PNG, JPEG, WebP by what is in them, 20 MB each. A wrong ending is refused, and a file is stored with the
  ending of what it really is; whoever shows or saves a shorter name cuts it before the ending. No Excel yet: a request link takes none either.
- **A file begins** with `code`, `name`, `type`, `size` and `sha256` in the form, and answers `{"id", "part_bytes", "missing": [0, 1, …]}`.
  Each part comes as raw bytes with `Upload-Code`, `Upload-Id`, `Upload-Chunk-Index` and `Upload-Chunk-Sha256` in the headers and
  gets the same answer; with nothing missing the file is whole. The same file once more goes on where it stopped. `422` has
  `note` and `say`, the sentence in the reader's language.
- **Kept encrypted** at `page-files/`, one row each (`client_agreement_files`), counted in the storage of the page's owner from the
  first moment. With their storage full the page says only that no more files can be added; the changes can still be sent. At most 9
  files of one person on a page, 30 new ones a day through a link.
- **Sent with the answer or not at all**: `press` in the row is the press of the answer (`answerOf($person)['press']`). When the changes
  are sent again, the files in the list go along to the new press. One that was picked and not sent is erased after 48 hours.
  They go with the project, and into the owner's export.
- Without a script the page has no button for files, and all the rest works.

## AG-09

The owner's side of a page after a call that is out: what the other side answered, and the owner's own answer. On the web, signed in,
behind the switch `md_page`; without it, for somebody else's page and for a page that was never sent every address answers 404.

| Address | What it does |
|---|---|
| `GET /madad/pages/{page}/answer` | The page as it stands: changes to answer, a no, waiting, agreed or ended. `?show=change`: the owner's own changes. `?lang=`: `en`, `ar`, `ur` |
| `POST /madad/pages/{page}/answer` with `do` | One press (below). `303` when it was saved, `200` for a step that saves nothing, `422` when something is missing, `409` when the page changed meanwhile |
| `GET /madad/pages/{page}/answer/files/{file}` | A file that came with an answer, always as a download |

| `do` | What it does |
|---|---|
| `reply` | Answers every change: `a[<change>]` is `accept`, `keep` or `offer`, with `o[<change>][money\|percent\|date\|time]` for an offer; `note` for the other side, at most 500 letters |
| `send_new` | Sends the page with the owner's own changes, `list`; also after a no while somebody else asks for changes |
| `close`, `take_back` | Ends the page: nothing is agreed, its links stop |
| `change`, `line:<n>`, `new`, `put:<n>`, `out:<n>`, `drop:<id>` | The next step of the owner's own changes. Saves nothing |

- **Every press says what it was for**: `seen` is `Page::standing()`, the version and every answer to it. An answer that came or was taken
  back meanwhile changes it, then nothing is saved and the page shows what is true now. `version` tells a press that came twice from
  one that came too late: the second one is told that an answer was sent before it, and that only that one counts.
- **"Both said yes" comes only from the state of the page**, never from a press or an address. All changes accepted exactly as asked, within
  7 days, is agreed at once; anything else is the next version, and everybody says yes to that one.
- **Only for the owner**: what the call says (`Answering\CallWords`: found by code, with the minute, never sure where two readings differ; it
  names only the part of a line that it looked for, "50% was said at 9:31", and does not know what a number was about), and
  their private rules (`Answering\OwnRules`), checked on the whole page an answer or a change of their own would make. What breaks a rule needs one more
  press: `sure` holds the keys of the rules they were shown (`CannotAnswer::$rules`), each for one line. One more that is broken asks again and names all of them;
  a choice that breaks none asks nothing. A note with the number of a private rule in it is never sent, unless that number stands on the page or in a sentence of
  the fair answer as it is.
- **The way to the call**: `ProjectFacts::callOfPage(page)`, for the owner's screen alone. Null when the page was made without a call, or when the call is
  gone or in another project now: then nothing is said about a call.
- **The `note`** goes only to those whose changes it answers. Their page shows it above the lines; nobody else's does. It stands only over the version it was
  sent with: over a later one it could say what is not true any more.
- **The fair answer** is made of fixed sentences with the values of the page (`Answering\FairAnswer`), in the language of who asked. No model.
  It never says that something was said in the call. With more than one who asked there is none: one text goes to all of them.
  When somebody asked or took back while the owner was reading, the box is emptied: its text was about other wishes.
  It follows what the owner chooses, until they change a word of it. `FairAnswer::follow` looks once more before it is saved: a text that
  fits what was chosen is never touched; one that is made of these sentences alone is written again from the last choice, and what they took out stays
  out; a text with words of their own is never changed, and when one of these sentences in it does not fit, it is not sent (`text_other`). Each offer says
  the name of its line and only what is another one than on the page (never the old percent beside a new amount), and the script writes a day with
  the words of `page_words.json`, so both sides know a sentence again.
- **The bell** says which answer came ("An answer to your page: 3 changes") and leads here: no name, no price, no day, no word of theirs, because a bell is
  saved as plain text and read on lock screens. The email stays general.
- **A new version for the other person** (`Agreed\PageNews`, on `/m/a/{key}`) shows only what reads differently against the last version *they* had
  open or answered, and the whole page one press away. Each of their own wishes says what became of it: "As you asked" stands only where the
  page now says exactly what they asked for (read from the page, never from the button the owner pressed), else "Not as you asked". Nobody reads
  what somebody else asked for and did not get. `Page::said(n)` opens an earlier press for it, checked against its fingerprint. Whoever saw none reads all of it. Their name stands there already when they
  gave it to an earlier version. An open question that has its answer now is "Your answer" only for who gave it, else "Answered now".
- `drop` and `unpick` of AG-08 say why a change stays (`parts_more`, `price_needed`), and a question is known by the question marks of every script.

## AG-11

An agreement that both sides sign, made from a page that both said yes to. It has a switch of its own, `md_sign`, and needs `md_page` too; while one of them is off,
for somebody else's page and for a page with nothing to sign every address answers 404. `md_sign` is off for everybody until a lawyer has read the standard sentences.

| Address | Who | What it does |
|---|---|---|
| `GET /madad/pages/{page}/sign` | the owner | With the id of a confirmed page: the names, the address for the code and the standard sentences. With the id of an agreement: where it stands. Saves nothing. `?lang=`: `en`, `ar`, `ur` |
| `POST /madad/pages/{page}/sign` with `do` | the owner | `read` shows the whole paper and saves nothing; `edit` goes back to the form; `sign` makes the agreement and signs it in one step, or signs a new version; `mail` gives another address for the code; `take_back` ends it |
| `GET /m/a/{key}/sign` | the other person | The sheet to sign on, behind the link and its lock. Without a version to sign it leads to the page |
| `POST /m/a/{key}/sign` with `do` | the other person | `code` sends the code, `sign` signs. `303` when it was signed, `422` when something is missing or wrong, `429` when there were enough codes for a day |

- **Nothing half stays behind.** Until the owner signs, nothing is saved. Then the agreement (`Kind::Agreement`), its row in `client_agreement_signings` and the first signature are
  saved in one transaction that holds the project; pressed twice or in two windows it is one agreement. The confirmed page stays as it is.
- **The lines are those of the page, word for word** (`Signing\AgreementMaker`). New are only the full names with company and city, which are asked and never filled in, the standard
  sentences that are on, and one sentence of the owner without a price, a percent or a day. Questions nobody answered are left out, and the owner is told. `Signing\LineTags` tells the owner
  where each line comes from; the other person does not see it.
- **The owner signs first** and is known by their account; the page cannot be sent before that. The other person is known by a code. Every new version needs both again.
- **The code** (`Signing\SignCodes`): six digits, only to the address that the owner gave, never to one that is typed on the page, and never the owner's own. 10 minutes, 5 tries, one signature,
  one email a minute and ten in a day. It is for one text and one address: with another version or another address it opens nothing. Only a keyed mark of it is saved. The email goes out at
  once and not through the queue, where it would be written down. A wrong, an old, a used and a never sent code get the same answer.
- **A signature** (`Signing\Signatures`) is lines, sent as points and never as a picture, or typed letters. What was signed with (page, version, fingerprint, name, lines, how we knew them,
  internet address) is one text, encrypted, and the SHA-256 of that text is the name of the press in the chain of the page. A row that was changed, moved or taken out breaks it: then nothing is shown as signed.
  Rows of signatures are never changed and go only with their project. `Page` alone says whether it is signed.
- **In the same second** the one who came first counts. A press that finds the text changed, taken back or signed already leads to the page, which says what is true now, and costs no try.
- **What nobody signs here**: a house or land, a family matter, an inheritance, a power of attorney, a cheque. No list of words finds all of them, and a list stops work that is none ("Al Noor Real
  Estate"). So the owner is asked before each of their signatures, `office` = `yes` or `no`, and nothing is chosen for them. Without an answer nothing is signed; a yes stops the paper, nothing is saved,
  and the page stays confirmed. `Signing\OfficePaper` (words in `resources/madad/sign/office_papers.json`) only shows beside the question the first line that sounds like it, or that the call did. It never
  stops anything, and it does not read the names.
- **The line of names** (`Signing\Between`, `Body::BETWEEN`) stands first on every screen and in the files. As the owner typed it, it may sound like a price ("Two Dollars Shop"). Nobody changes it in a later
  version, neither the owner nor the other person: the sheet, the signatures and the PDF name the same two people as the text. With a wrong name the agreement is taken back and made again. Signed with another
  name than the one in the agreement, the owner reads both.
- **The way back**: until a version is sent, its owner can take the agreement back with `do` = `take_back` on `madad.pages.sign`, also one that was never sent. While a new version waits for their signature or to be
  sent, they can change it once more (`madad.pages.answer?show=change`). After it was sent, both stand on `madad.pages.answer`.
- **From the page to the agreement**: the screen of a confirmed page has the button (`madad.pages.answer`). A change or a no to an agreement is answered on the same screens as for a page
  (`Answering`), and a new version leads to `madad.pages.sign`. The messages, the email and the preview picture call it an agreement (`send/words-sign.php`, `public/images/page-preview-sign-*.png`).
- **The PDF** of a signed agreement has both signatures and the whole proof: from which summary, how each was known, the internet addresses, the fingerprint. It is made once for each version and kept in
  `client_agreement_signed_papers`. A file from before that table stays where it is, `/check` still knows it, and a new one is made when somebody opens it. The other person gets it with "Get a copy" on
  their own page. Word has the text and the names, not the addresses.
- **Standard sentences** stand in one table, `resources/madad/sign/standard_sentences.json`: country, language, version, `checked_by_lawyer`, on or off. New words are a new row with the next version. While a
  sentence is not checked, the owner reads "Ask a lawyer to check these sentences once". Nothing here says what a page or a signature is worth before the law.
- **For two people**: a page with more people can only be confirmed.

## MX-44

`POST /api/madad/projects/{project}/names`: "Add this name" on a word of the captions. Flag `md_window`, right `sessions:write`, 30 a minute.

- Body: `{"name": "Zentrix"}`, as the person wrote it. It begins with the word as it was heard, so a wrong hearing is written right here.
- Answer: `201 {"name": "Zentrix", "in_call": true}`, the name as the list has it. `in_call`: a call that runs with this project has a ticket with the right `checks`, so the relay reads its names, and the ears may be told this one. Only then the app says that the name is known from the next line on; else it says that it is on the list. The same name again gives the one that is there and brings it forward.
- The name goes among the own words of this project (`client_keyterms`), never among the words of the workspace. Only the owner of the project can do it; anybody else's project is `404`.
- Refusals: `422 validation_failed` (no letter, more than five words, too long, an address), `422 name_is_number` (a number, a day or a time: the call pack leaves those out, so nobody is told that it is known), `409 names_full`.
- The call pack has the name at once (kind `product`), and its version goes up. An engine takes only the first names, some of them ten: so the five names that were added last in a call stand behind the first five of the project, in this call and in later ones (`client_keyterms.added_in_call_at`, empty for every other word). In a call the app then asks for a new ticket (`Calls::knows_more`); its later `pack_v` makes the relay read the file again. From the next line on both the second ear and the captions know the name. The first ear takes it with its next stream.
- A day, a month, a price word or a number word is told to no ear. Of "April Johnson" they get `Johnson`, and the captions know the whole name. Of "June" they get nothing, and in the captions it stays the month: `in_call` is `false` then. Both stand on the list as they were typed.
- No model is asked: a name is compared by its sound over all three alphabets. Its other spellings are made when they always were, before the next call.
- **A line that is there already stays as it was heard.** No language model and no list corrects it backwards.

The phone does the same (`CallNames`, `CallChecks.knowsMore`). In the window the command is `madad_name_add(call, file, name)`. It goes out only while this computer records that call and the call is with that file at this moment; else `call_over` or `not_picked`.

A name counts as known only from the list: a fact of the kind `name` with a `ref`, in the state `clear`. The captions draw a fine dotted line under it. Every other word stays plain.

## AG-13

The page after a call on the phone of its owner: "What now?", "Check", "Send" and the answer. It is the same page as in the browser (AG-05,
AG-06, AG-09) with the same rules: `Checking\CheckPage`, `Sending\SendPage` and `Answering\AnswerPage` decide, `OnPhone\*` only writes it down
for an app. Every sentence comes in the language of `?lang=` (`en`, `ar`, `ur`; else English), and every button comes as the press it is, so an
app has no rule of its own. A call or page of somebody else, a call without a project and an agreement to sign answer 404. All answers have
`Cache-Control: no-store, private`.

| Address, behind `md_page` | Right | What it does |
|---|---|---|
| `GET /api/madad/calls/{session}/page` | `library:read` | "What now?" and "Check" in one answer (below). Changes nothing, asks no model, costs nothing |
| `POST …/page/want` | `sessions:write` | The owner wants the page. `voice`: which voice is theirs |
| `POST …/page/change` | `sessions:write` | One press of "Check": `do`, `id` and what stands in `with`. Gives the same as the GET |
| `POST …/page/next` with `seen` | `sessions:write` | The page is made, for its owner alone. Gives the same as `GET …/send` |
| `GET /api/madad/pages/{page}/send` | `library:read` | To whom, the message and its meaning, and what happened since |
| `POST /api/madad/pages/{page}/send` | `sessions:write` | `how` (`whatsapp`, `link`), `locks` (on unless it is `false`), `last4`, `language`, `message`, `reminder`, `again` (the same message once more, while `asks` is `press`). Gives `open` (the chat in WhatsApp) and `text` (the message with its link, for WhatsApp or a share sheet). **Nothing goes out from the server** |
| `POST /api/madad/pages/{page}/pressed` | `sessions:write` | "Yes, I pressed Send in WhatsApp" |
| `GET /api/madad/pages/{page}/file/pdf` | `library:read` | The page as a PDF |
| `GET /api/madad/pages/{page}/answer` | `library:read` | `screen`: `changes`, `no`, `waiting`, `agreed`, `ended`; each change with `old`, `new` and its `ways` |
| `POST /api/madad/pages/{page}/answer` | `sessions:write` | `do`: `look` writes the fair answer and saves nothing; `reply`, `take_back` and `close` are presses, with `seen` and `version` as in AG-09 |

What the first address gives:

- `state`: `none` (nobody asked for a page), `who` (which voice is theirs?), `waiting`, `ready`, `failed`, `sent`.
- `asks`: whether the app may ask "What now?" by itself. False while the call is not read, when nothing was found, for something private and
  after it was sent. `has_price`: whether a price or a day is in it, and not only a task. False too when no page is left
  this month, for its button would lead nowhere. A file that was brought in is read by no model until its owner wants the page: `asks` is true
  when our own rules find an amount or a date in its words, and `heard` stays empty. `later`: its words or their reading are still to come, so
  the app looks again; when it is false the answer stands. **An app never shows a name, a price or a day of it on a lock screen.**
- A call about health, a court case or bank codes is judged as on the web (AG-17), from its finished words each time it is asked for: `marked` is
  `keep`, `because` says why (the app shows it), `asks`, `later` and `has_price` are false, and nothing of the subject goes to a notice. The
  person can still choose the summary.
  While the words are written down again `marked` is null and `asks` is false.
- `marked`: `confirm`, `keep` or null. **With only one side recorded it is null**, `check.each` is true, and every line has its own `tick`: a
  line without one stays off the page.
- `heard`: names and values for beside "What now?". A line with an open question has an empty value: there is never one sure number when two
  readings disagree. Before there is a page the name is empty and the value is a quote: what was heard in the words it was said in, without
  what is in doubt, and never a price that code read out of them. `heard_note` says that the owner has not looked at all of it yet (else empty);
  it stands above the lines.
- `check`: the lines in the language of the other person (`means` in the owner's own), one `question` at a time with its `presses`, `seen` for `next`.
  A line about something free or in the price has the name of the thing ("Delivery") and nothing that was said. What was said ("“The
  delivery is free.”") and what was said about it later ("“But I have to ask my boss.”") are in `only_you`: for our user alone, on no page,
  in no message and in no file. Our reading never writes that something is in the price and asks nothing about it. `gift` is the press for
  it: `in_price` says that it is, `as_said` takes that back. It is null on every other line, on one with an open question and on one without
  a name: such a line waits until our user wrote its words.
  `check.send` is the message as it will go out (`message`, `means`, `lock_text`), to be read before the press; null while no page can be made.
- `call.is_call`: it was a call, not a file or a voice note that was brought in. Only after a call may the page open by itself.

Each answer has `words`: every sentence of these screens that does not depend on the call, by its name. The names of Send begin with `send_`.
`GET …/send` also has `title` and `text` for what is waited for now.

A press that changed nothing gives `message`, `code` and `field`: 422 when something is missing or not clear, 409 when the page changed meanwhile.
The names of `code` are the keys of `views/madad/{check,send,answer}/words.php`.
