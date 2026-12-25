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

## MA-13a

How well the calls are heard, in weekly counts, and what that costs. No word, name, number that was said, or id of anybody is
in the two tables (`madad_numbers`, `madad_screen_numbers`). The page is Admin › Usage › Calls: how well we hear, for the super
admin.

### `POST /api/internal/madad/calls/numbers`

For the relay, at least every 2 minutes while a call goes on, and at its end. That rhythm is a must: a recording that is
erased for good takes its call with it, and what was spent since the last part is then booked nowhere. A part counts once: sent
again it changes nothing, also with other numbers in it.

```json
{"call": "01J…", "part": 3,
 "rows": [{"language": "ar-AE", "engine": "mai-2.5", "job": "ear2", "asked": 12, "right": 10, "wrong": 1,
           "tries": 14, "no_timeout": 1, "within_1200": 9, "within_2500": 12, "within_6000": 13,
           "sound_ms": 61000, "cost_micro_usd": 6100}],
 "screen": [{"language": "ar-AE", "clear": 9, "marked": 1, "question": 1, "unchecked": 1, "clear_checked": 2,
             "clear_wrong": 0, "red_lines": 3, "red_gone_6000": 2, "speech_ms": 75000}]}
```

`200 {"counted": true}`, or `{"counted": false}` for a part that was counted before.

- `call`: the recording's id, one that got a ticket (MA-04d). `part`: 1, 2, 3 … A part goes on with the same number until it is
  answered.
- `rows` and `screen`: at most 100 each, one of them not empty. A count that is left out is 0.
- `language`, `engine`, `job`: only what `config('madad.MA-13a')` lists. Arabic also by country when it is known (`ar-AE`),
  `ar-mixed` and `ur-mixed` with English words inside. `job`: `ear1`, `ear2`, `again`, `judge`, `translation`.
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

## MM-12

What both sides said yes to in a call, saved in the file of that call. Nothing but the relay writes it: no app sends an
agreement, and none can.

### `POST /api/internal/madad/calls/agreement`

For the relay, once each time the deal of a call becomes `agreed` ([MADAD_CONTRACT.md](MADAD_CONTRACT.md), 6.3), and again with
the same body until it is answered. The next one goes only after the answer to the one before.

```json
{"call": "01J…", "file_v": 1, "langs": ["en", "ar"], "agreed_at": "2027-01-05T11:19:50+03:00",
 "items": [{"topic": {"id": "website", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}},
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
  server adds from its own rows. An item may be the one of `agreed.changed`; its `id` and `version` are not read. One with an
  `offer` is not agreed and is refused. An empty list takes back ("Taking back").
- `words`: the value as the card has it, written by code (tokens/words/values.json), in all three languages, digits 0-9. The
  server refuses words that say another number than `value`, or other money in English. The names and `words` are at most 80 letters.
- `value`: a kind of the contract (4.3) but `per`, `not`, `yesno` and `word`; or `{"kind": "text", "names": {…}}`.
- `proof`, in this order: where the value was said (one or more), our user's yes, their yes. A yes is a line of this call, or
  `user` with `said_by` for one by hand. The value stands in a line of this call, or in a `call`, `voice_note` or `document` of the
  same file. Their line begins after the value was said and read back. The server's own reader must not hear a no, a "yes, but", an
  "inshallah" or another price in these lines.

**Versions.** The text is frozen: from whom (the person's name), when the call was (their time zone), the points. A changed deal
is a new version of the call's agreement, or, in a later call, of the file's newest agreement about one of these points. The
earlier version stays as it was. A new yes writes nothing when every point is the same: its topic, its name in each language and
its value with unit and `per`. After an agreement was taken back, a new yes begins a new one.

**Taking back.** `"items": []` says that nothing of this call is agreed any more; `agreed_at` is then that moment, and `langs`
may be missing. `file_v` is not compared: another file may have been chosen since. The server takes back what this call agreed
until then in every version and in **every file**: `withdrawn`, never deleted, its facts wait for the person again, and its link
shows nothing. What another call agreed stays. The answer is `"saved": false` with the last agreement that was taken back, the
same however often it comes, and `null` for both when there was none. Of the refusals below only `404`, `call_over` and `422`
are possible.

**A moved call.** When the person files the call under another person or project later, or takes it out of its project, what it
agreed there is taken back in the same moment, as its facts leave there. Where it is filed now nothing is agreed by that. A
contact or a rule that files a call out of the Inbox changes nothing.

**Once.** The `agreed_at` of an agreement counts once for each call, in the same minute and at any time later.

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
- `agreed_at` is the `agreed_at` that the relay sent, in UTC. An app whose own deal has a later one waits: this version is not
  the one its person sees, unless nothing but the moment changed (then no new version is written).
- `taken_back`: nothing of the call is agreed any more. A new yes in the call makes a new agreement, and then that is told.
- `404` while nothing is saved (the relay saves ten seconds after the yes, or at the end of the call: ask again), for every
  other person's call, for a recording in the Trash, and for a call that was moved out of the project it was agreed in.

## MM-13a

No address yet.

## MM-15

No address yet.

## MM-16

No address yet.
