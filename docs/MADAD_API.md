# Madad API

The addresses Madad adds to the server, one heading per card. They stand apart from [API.md](API.md), and none of them
exists until the door is open.

## The door

`MADAD_OPEN=true` (`config/madad.php`, `open`) opens it; it is shut by default, and every address below then answers 404.
The routes are cached on a server, so after a change run `php artisan config:cache` and `php artisan route:cache` again.

`App\Providers\MadadServiceProvider` reads every file in `web/routes/madad/`. The file's ending says who it is for:

| File | Address | Route name | Who gets in |
|---|---|---|---|
| `<card>.api.php` | `/api/madad/…` | `api.madad.…` | A signed-in app, with today's app locks (sign-in, suspension, app version, platform, 240 calls a minute) |
| `<card>.web.php` | `/madad/…` | `madad.…` | A signed-in person in the browser, with the console's locks and 600 calls a minute |
| `<card>.relay.php` | `/api/internal/madad/…` | `api.internal.madad.…` | The relay, by its signature ([API_ASSIST.md](API_ASSIST.md), "Internal") |

There is no door for a page without sign-in. A card that needs one asks for it first.

## Adding addresses

A card changes only its own files and its own lines, so two cards never meet:

1. `web/routes/madad/<card>.api.php` (or `.web.php`, `.relay.php`): paths and names without the prefix, as the door adds
   it. Every app address names its right: `->middleware('abilities:library:read')`.
2. `web/tests/Feature/Madad/routes/<card>.php`: a case for each address (below).
3. `web/config/madad.php`: the card's own array, read as `config('madad.<card>.<name>')`.
4. This page: the text under the card's own heading.

### The case file

`MadadRoutesTest` fails for an address with no case, no name or no right, and for one that leaves a lock out. It then calls
each address:

| Who calls | App | Page | Relay |
|---|---|---|---|
| Nobody | 401 | 401 | 401 |
| The owner with every right but the one it needs | 403 | | |
| A device's token | | | 401 |
| Another person of the same workspace | 404 | 404 | |
| Another workspace | 404 | 404 | |
| Ids that do not belong together, signed | | | 404 |
| The owner, or the relay | the case's `answer` | the case's `answer` | the case's `answer` |

```php
return [
    'api.madad.notes.show' => [
        'method' => 'GET',
        'right' => 'library:read',
        'answer' => 200,
        // Makes the owner's own thing; `body` when the address reads one.
        'make' => fn (Device $owner) => ['uri' => '/api/madad/notes/'.madadNote($owner)->id],
    ],
];
```

- An address with no id in it (a list, or one that makes something new) sets `'list' => true`, and `make` also returns
  `secret`, a text only its owner may read. Others then get the same answer without that text.
- A relay address has `mixes` in place of the two people: `fn (Device $owner, Device $stranger) => [['uri' => …, 'body' => …]]`,
  each a signed call whose ids do not belong together.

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

## MM-16

No address yet.
