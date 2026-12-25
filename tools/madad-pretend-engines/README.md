# The pretend engines

One small program that answers like the speech engines' own addresses, breaks when you tell it to, and remembers every
request it got. Drivers, the listen-again loop and the security tests run against it, with no key, no internet and no
bill.

You need Node 22 or newer. There is nothing to install. Run the commands from the repository's main folder.

| Engine | Address it plays | Read on |
|---|---|---|
| `azure-mai` | `POST /speechtotext/transcriptions:transcribe` (MAI-Transcribe-2.5 and -2) | 25 December 2026 |
| `assemblyai-sync` | `POST /v1/transcribe` (universal-3-6-pro), `GET /v1/warm` | 25 December 2026 |

| Fault | What happens |
|---|---|
| `slow` | the right answer, 5 seconds late (`ms` says another time) |
| `never` | no answer, until the caller leaves |
| `gone` | the connection breaks in the middle of the answer |
| `broken` | a 200 whose JSON stops in the middle |
| `empty` | a 200 without a word, as if nobody spoke |
| `nonsense` | a 200 in the right shape, with words and a number that nobody said |
| `no-key` | the key was taken away: 401 |
| `no-money` | the money is used up: 402, or what this engine sends |
| `busy` | too many requests: 429 with `Retry-After`, 1 second (`ms` says another time) |

An engine has one fault at a time. The clip and the whole request are kept, whatever the fault.

## Start it

```
node tools/madad-pretend-engines/cli.mjs --port 8795 --answers answers.json --fail azure-mai=slow
```

The first line it prints says where it is: `{"ready":true,"port":8795,"address":"http://127.0.0.1:8795"}`. Without
`--port` it takes any free port. Send your driver there in place of the vendor's `https://…` host and keep the rest of
the address. Any key will do, but there must be one: never use a real key here.

A test in JavaScript needs no second program:

```js
import { PretendEngines } from './madad-pretend-engines/server.mjs';
const engines = await PretendEngines.start({ answers: [{ clip: 1, text: 'The price is 9,000 riyals.' }] });
```

## The answers

A list of rows. The first row that fits the clip gives the answer.

```json
[
  { "clip": 1, "longer_than_ms": 3000, "text": "So the price is 9,000 riyals." },
  { "clip": 1, "engine": "azure-mai", "text": "The price is 7,000 riyals.", "after_ms": 400 },
  { "clip": 2, "text": "" },
  { "text": "Any other clip." }
]
```

| When it fits | |
|---|---|
| `clip` | a number: the highest sample of the clip. Give each line of a made tape its number as its loudness, and the row finds it however the clip was cut. Or a text: the SHA-256 of the samples (of the whole file for FLAC, OGG and MP3, which are not decoded) |
| `engine`, `lang` | only this engine, only this language in the request |
| `longer_than_ms` | only a longer piece, for a second look at more of the call |

| What it gives | |
|---|---|
| `text` | the words. An empty text is a clip without speech |
| `after_ms` | how long the engine takes |
| `words` | `[{ "text", "start_ms", "end_ms", "confidence" }]`; without it the words are spread over the clip |
| `confidence`, `locale` | of the whole phrase, where the engine gives one |
| `phrases` | in place of `text`: several phrases, each with `text`, `words`, `confidence` and `locale`, as when the language changes |
| `ms` | the length to say, for a file that is not decoded |

One engine writes a wrong number, and the others are right: put the row of that engine first. The same way it writes
another name, or loses a "not".

```json
[
  { "clip": 1, "engine": "azure-mai", "text": "The price is 7,000 riyals." },
  { "clip": 1, "text": "The price is 9,000 riyals." },
  { "clip": 2, "engine": "azure-mai", "text": "We can deliver on Sunday." },
  { "clip": 2, "text": "We can not deliver on Sunday." }
]
```

A clip that no row fits gets a 500 that names the clip, so a hole in the table never looks like silence.

## Break it, and ask what left the house

| In JavaScript | Over the address | |
|---|---|---|
| `engines.answers(rows)` | `PUT /_pretend/answers` with the rows | new rows in place of the old ones |
| `engines.fail('azure-mai', 'slow', { ms, times })` | `PUT /_pretend/fault` with `{"engine", "fault", "ms", "times"}` | broken until it is mended, or for the next `times` requests |
| `engines.mend('azure-mai')` | `DELETE /_pretend/fault?engine=azure-mai` | whole again; without a name, all of them |
| `engines.requests({ engine })` | `GET /_pretend/requests?engine=azure-mai` | every request, in order |
| `engines.holding('marker')` | `POST /_pretend/holding` with `{"text": "marker"}` | the requests that hold this text anywhere |
| `engines.clear()` | `DELETE /_pretend/requests` | forgets them |

A request is `{ n, engine, method, path, headers, parts or body, clip, at_ms, status, fault, hung_up }`. `hung_up` is
true when the caller left before the whole answer was there. `status` is null when no answer went out. A request to an address that no engine has is
kept too, with `engine` null. Over the address, bytes that are no text come as `base64`.

`holding` looks in the address, the headers, the body, every part and its file name, and undoes the escapes of JSON and
of an address first. It looks for the text exactly as you write it. It does not listen to sound.

Requests live in memory only, and only programs on this computer can reach them.

## What is copied, and what is a guess

A pretend engine is never nicer than the real one. What its page does not say is a guess: check it with a real key and
correct it here.

`azure-mai`

- No word has a confidence, and a phrase's confidence is 0 unless the row says otherwise. Microsoft says it is always 0 for its
  LLM speech; whether MAI gives a real one is not on its page.
- Words come only with `enhancedMode.modelOptions.timestamps: "word"`. Options beside `enhancedMode` are ignored without
  a word.
- A word is written in small letters where the phrase has a capital, as in Microsoft's sample.
- Guesses: the HTTP status of each error (400, 401, 403 for the money, 429), `Retry-After`, that two languages or
  `ar-AE` are refused, empty lists for a clip without speech, and the `locale` when no language was asked for (`en`).

`assemblyai-sync`

- Errors are `application/problem+json` with `status`, `title` and `detail`.
- Words are always there, but their times only with `timestamps: true`. A word it cannot place has no times: a row says
  so with a word without `start_ms` and `end_ms`.
- A word is written without the comma or full stop it has in the text.
- `sample_rate` or `channels` make any sound raw samples; raw samples need both.
- Guesses: what comes without `X-AAI-Model` (400), an account without money (402), the title for a wrong language code
  (`Bad Request`), and the answer to a clip without speech (an empty text, no words, a confidence of 0).
