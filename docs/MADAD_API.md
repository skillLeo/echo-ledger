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

## MA-02a

No address yet.

## MA-04d

No address yet.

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
same press sent twice is saved once.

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
  (the link of this `request_id` was taken back or ended: press again), `busy` (it is being made, try again). `403`: this
  person may only watch in the workspace; they can still take a link back.
- For each answer the person's bell rings once: `kind` `agreement_answered` in `GET /api/activity`, with `agreement_id` and
  `client_id`. At most one email an hour goes out for an agreement, and none when emails about sharing are off. Neither says
  a name, a price, a topic, the client's words or whether it was a yes.

## MM-15

No address yet.

## MM-16

No address yet.
