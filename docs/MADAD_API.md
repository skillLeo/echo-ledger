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
| `POST /api/madad/agreements/{agreement}/links` | `sessions:write` | Marks this version as sent and makes a new address. `request_id` (1 to 64 letters, digits, `_`, `-`), a new one for each press. 20 a minute |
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
  answer asks again with the same `request_id` and gets the same address for 15 minutes; a new `request_id` makes a second
  link, and the first goes on.
- `409` from `POST`: `newer_version` (a newer version was sent, send that one), `agreement_taken_back`, `link_taken_back`
  (the link of this `request_id` was taken back or ended: press again), `busy` (it is being made, try again). `POST` and
  `DELETE` answer `403` to somebody who may only watch in the workspace; their links do not open meanwhile.
- For each answer the person's bell rings once: `kind` `agreement_answered` in `GET /api/activity`, with `agreement_id` and
  `client_id`. At most one email an hour goes out for an agreement, and none when emails about sharing are off. Neither says
  a name, a price, a topic, the client's words or whether it was a yes.

## MM-15

No address yet.

## MM-16

No address yet.
