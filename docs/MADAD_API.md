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

## MA-02a

No address yet.

## MA-04d

No address yet.

## MC-13

No address yet.

## MM-06c

No address yet.

## MM-13a

No address yet.

## MM-15

No address yet.

## MM-15a

"Your rules" of a file ("Not below 4,500 SAR"), one set of addresses for the computer, the phone and the website, behind
`md_window`. Only the person who made the file gets them, in the file's workspace; for everybody else, a teammate and a
shared project too, every one is a 404. Reading needs `library:read`. The others need `sessions:write` and a role that may
change its own content, and take 60 calls a minute from one app (`429`).

| Address | What it does |
|---|---|
| `GET /api/madad/projects/{project}/rules` | The rules in the order they were added |
| `POST /api/madad/projects/{project}/rules/read-back` | What the typed words mean, before anything is saved: `kind`, `op`, `value`, `language`, `which_money` |
| `POST /api/madad/projects/{project}/rules` | Adds one: `201` with the rule |
| `PUT /api/madad/projects/{project}/rules/{rule}` | The whole rule again, in the same place of the list; the old words are gone |
| `DELETE /api/madad/projects/{project}/rules/{rule}` | `204`. Really gone: for an Undo the app sends the words once more |

**What an app sends:** `text` (the words the person typed, one line, at most 500 letters), `op` (`at_least`, `at_most`,
`never`), `kind` (`price`, `payment`, `date`, `scope`, `quantity`, `person`, `place`, `promise`, `condition`, `other`) or a
`topic_id` of the same file, whose kind then counts, and `language` (`en`, `ar`, `ur`, `ur-Latn`) when it is known. `PUT` also
takes the `updated_at` the screen had; without it the change always wins. To read back, only `text` is needed.

```json
{"id": "01KDB2", "topic_id": null, "kind": "price", "op": "at_least", "value": {"kind": "amount", "value": 4500, "unit": "SAR"},
 "text": "Not below 4,500 SAR", "language": "en", "private": true, "updated_at": "2026-12-25T08:20:00+00:00"}
```

- **The number is read by code, never guessed and never sent.** `at_least` and `at_most` need exactly one. `never` needs none
  and keeps a day or a number it names. The value has the shape of the call record, with `per` when it was typed.
- **Money:** "riyals" are the ones this file already speaks of. When that can be more than one country's, the word stays and
  `which_money` is `true`: the screen asks, and the person types the code. A bare number of a price or a payment is in the
  money of the file, else the answer is `rule_needs_money`.
- **Read back:** `op` and `kind` are `null` when the words do not say them for sure. Then the person picks; an app never
  fills them in by itself.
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

## MM-16

No address yet.
