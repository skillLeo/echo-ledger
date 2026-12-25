# The pretend engines

One small program that answers like the speech engines' own addresses, breaks when you tell it to, and remembers every
request it got. Drivers, the listen-again loop and the security tests run against it, with no key, no internet and no
bill.

You need Node 22 or newer. There is nothing to install. Run the commands from the repository's main folder.

| Engine | Address it plays | Read on |
|---|---|---|
| `azure-mai` | `POST /speechtotext/transcriptions:transcribe` (MAI-Transcribe-2.5 and -2) | 25 December 2026 |
| `assemblyai-sync` | `POST /v1/transcribe` (universal-3-6-pro), `GET /v1/warm` | 25 December 2026 |
| `scribe-v3` | `POST /v1/speech-to-text` (scribe_v3), `DELETE /v1/speech-to-text/transcripts/{id}` | 25 December 2026 |
| `gpt-transcribe` | `POST /v1/audio/transcriptions` | 25 December 2026 |
| `gemini-3.8-flash`, a judge | `POST /v1beta/models/{model}:generateContent` | 25 December 2026 |

| Fault | What happens |
|---|---|
| `slow` | the right answer, 5 seconds late (`ms` says another time) |
| `never` | no answer, until the caller leaves |
| `gone` | the connection breaks in the middle of the answer |
| `broken` | a 200 whose JSON stops in the middle |
| `empty` | a 200 without a word, as if nobody spoke |
| `nonsense` | a 200 in the right shape, with words and a number that nobody said |
| `refuses` | the model will not answer this question (`gemini-3.8-flash` only) |
| `no-key` | the key was taken away: 401 |
| `no-money` | the money is used up: 402, or what this engine sends. OpenAI sends a 429, as for `busy` |
| `busy` | too many requests: 429. It says how long to wait only when the real one does; with `ms` it always does, in whole seconds |
| `down` | the engine is overloaded: 503 |

An engine has one fault at a time. The clip and the whole request are kept, whatever the fault. `on` breaks one kind of
request only, a method or one address of the table: `{ on: 'DELETE' }` lets the clip through and refuses the deletes.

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
| `hears` | for a judge: the words at the doubtful place. It answers with the reading that has them, A or B, and `other` when none has |
| `writes` | for a judge: its whole answer, letter for letter: a wrong JSON, or `{"answer":"A","words":"seven"}` for a judge that always likes the first one |

A judge takes only rows with `hears` or `writes`, and every other engine only rows with words. One row can have both.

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
| `engines.fail('azure-mai', 'slow', { ms, times, on })` | `PUT /_pretend/fault` with `{"engine", "fault", "ms", "times", "on"}` | broken until it is mended, or for the next `times` requests |
| `engines.mend('azure-mai')` | `DELETE /_pretend/fault?engine=azure-mai` | whole again; without a name, all of them |
| `engines.requests({ engine })` | `GET /_pretend/requests?engine=azure-mai` | every request, in order |
| `engines.holding('marker')` | `POST /_pretend/holding` with `{"text": "marker"}` | the requests that hold this text anywhere |
| `engines.copies({ engine })` | `GET /_pretend/copies?engine=scribe-v3` | what the engines keep of us: `{ engine, kind, id, request, deleted }` |
| `engines.clear()` | `DELETE /_pretend/requests` | forgets the requests and the copies |

A request is `{ n, engine, method, path, headers, parts or body, clip, at_ms, status, fault, hung_up }`. `hung_up` is
true when the caller left before the whole answer was there. `status` is null when no answer went out. A request to an
address that no engine has is kept too, with `engine` null. Over the address, bytes that are no text come as `base64`.

A copy is there as soon as the engine has heard the clip, also when the answer is late, broken or never sent. After a test
every copy must have `deleted: true`. `request` is the number `n` of the request that made it.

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

`scribe-v3`

- The spaces between the words are in `words` too, with the type `spacing`. Another type comes from the row:
  `{ "text": "(laughter)", "type": "audio_event" }`.
- How sure it is comes as `logprob`, a natural logarithm: 0 is certain.
- It keeps the transcript until it is deleted.
- Guesses: that a list is read as JSON or as the same field several times; the status and code for a sound that is no
  sound or is too short, for `enable_logging=false`, and for deleting an unknown id (404); that a comma stays on its word.

`gpt-transcribe`

- No word and no time. `include[]=logprobs` gives pieces of words, each with a natural logarithm. A piece here has 4 letters.
- The key goes behind the word `Bearer`. `response_format` is `json` only.
- An account without money gets a 429 with the code `credit_balance_exhausted`: waiting does not help there.
- Guesses: the codes in the other errors, the 413 for a file above 25 MB, and that `languages` is always there.

`gemini-3.8-flash`

- The JSON it writes is a text inside the JSON of the answer.
- A question it will not answer gets a 200 with `promptFeedback` and without `candidates`.
- The key goes into the header `x-goog-api-key`. In the address it is not taken here, because it would stand in logs.
- Guesses: the body of every error; 401 for a wrong key (one page says 401, another counts it among the 400s); the status name
  beside the 402; a fence around the JSON when the request does not ask for JSON; an answer without `parts` for an empty text.
