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
   door adds it. One method for each address. Every app address names its right: `abilities:library:read` for one that only
   reads. One that is no GET needs a right to write and `EnsureCanRecord`, as today's addresses do, because a viewer of a
   workspace opens things there and changes nothing: `abilities:sessions:write` with `EnsureCanRecord::class.':ownContent'`
   for what belongs to a project, `abilities:stt:token` with `EnsureCanRecord::class` for a live ticket.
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

## MC-13

No address yet.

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
| `file` | the person or project the recording is in, or null. Without one nothing is read for facts, and the lists are empty |
| `steps` | what was promised in this call and is not kept yet, by both sides: the earliest day first, those without a day last |
| `open` | at most six: what was promised before this call and is not kept, by its day; then offers nobody answered |
| `learned` | at most five, one for each topic: first what somebody said yes to, then what both sides read back to each other, then other values, then the rest. An answer changes neither the order nor the place |
| `status` | `accepted`: a yes that waits for our user. Never write "agreed" for it: "James said yes. Is that right?". `agreed`: a deal. `said`, `offered`, `cancelled` as in the call record |
| `yes_by` | who said the yes: `me` or `them`. `by` is who named the value. "James said yes" is right only for `them` |
| `answer` | what our user said about it: `right`, `fixed`, `not_important`; missing while they said nothing |
| `now` | only after a correction: what stands in its place |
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
  5,000 SAR is 4,500 SAR). The old value stays readable, and is replaced.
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
| `422 fix_needs_day` | a day that nobody can tell: "soon", "next week". A promise that never had a day takes such words as they are |
| `422 validation_failed` | another `answer`, a correction without `text`, a text of several lines or over 200 characters |
| `409 fact_changed` | it was corrected before, or its line was edited meanwhile. Nothing changed: ask for the page again |

No error repeats what was typed.

### `POST /api/madad/topics/{topic}/answer`

"Two prices. Which one is right?" The question comes with the page before a call, one at a time:
`{"topic_id": "01…", "topic": {"…": "…"}, "facts": [{"…": "…"}, {"…": "…"}]}`, the newer value first, both in the shape of
`learned`. `topic_id` goes into this address. The same flags, right and `404` as above.

- `{"fact_id": "01…"}`: this one is the deal from now on, whichever was said last, and the other one is behind it. `200` with
  `fact` as above. A fact of another topic answers `404`.
- `{"later": true}`: `200` with `{"fact": null}`. The question does not come again on the same day of our user.

Two values disagree only when one of them claims to be settled: a deal, or a yes that waits, beside a yes or a document that
came later. What was only said or offered in a call is how people talk about a price.

## MM-05

What one person or project (a `clients` row) knows, made ready before a call. Both answers are made new each time from the
facts whose proof opens now, and are kept nowhere.

### `POST /api/internal/madad/calls/pack`

For the relay, once our user picked a file for a call that runs, and again after a change of it. Flag `md_check`.

Body: `{"call": "<recording id>", "file_id": "<project id>"}`, both needed (else 422).

- `200`: the call pack, as [MADAD_PACK.md](MADAD_PACK.md) says it. It holds the private rules, so it never leaves the relay.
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
  "last_agreed": {
    "id": "01…", "topic": {"id": "website", "kind": "price", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}},
    "by": "them", "value": {"kind": "amount", "value": 5000, "unit": "SAR"}, "tax": "plus", "closed_by": "user",
    "at": "2026-12-01T15:12:00+03:00", "proof": [{"kind": "call", "…": "…"}]
  },
  "open": [
    {"what": "promise", "id": "01…", "topic": {"…": "…"}, "by": "them", "due": "2026-12-27", "late": false, "times": 2, "proof": ["…"]},
    {"what": "yes_waits", "id": "01…", "topic": {"…": "…"}, "by": "them", "value": {"…": "…"}, "at": "…", "proof": ["…"]},
    {"what": "offer", "id": "01…", "topic": {"…": "…"}, "by": "me", "value": {"…": "…"}, "at": "…", "proof": ["…"]}
  ]
}
```

| Field | Rule |
|---|---|
| `file.kind` | `client`, `supplier`, `developer`, `team`, `project`, `interview`, or null |
| `where`, `where_guess`, `where_ask` | where the person is, or the question for it: see the next address |
| `read` | how many calls, voice notes and documents are read, of all. `done` < `of`: something is still being read, or could not be |
| `last_agreed` | the newest deal that is sure, or null. After a call that nobody read yet there is none that is older |
| `open` | at most six, in this order: promises over their day, a yes that waits for our user ("Right?"), promises by their day, offers nobody answered |
| `by` | `me` or `them`; missing for a document |
| `value`, `proof` | in the shape of the call record ([MADAD_CONTRACT.md](MADAD_CONTRACT.md), 4.3 and 6.1). Every entry has a proof |
| `tax` | `plus` or `included`, only when it was said |
| `due`, `late` | the last day a promise fits, and whether it is over in the person's own time zone. Without a clear day there is no `due`, and it is never `late` |
| `times` | how often it was promised |

It shows nothing of a private rule, also not that there is one.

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

## MM-06c

No address yet.

## MM-13a

No address yet.

## MM-15

No address yet.

## MM-16

No address yet.
