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
| `sada` (EchoNova) | `POST /v1/speech-to-text/sync`, `GET` and `DELETE /v1/speech-to-text/jobs/{id}` | 25 December 2026 |
| `munsit` | `POST /api/v1/audio/transcribe` (munsit and munsit-en-ar) | 25 December 2026 |
| `soniox-async-v6` | `POST /v1/files`, `POST /v1/transcriptions`, `GET /v1/transcriptions/{id}`, `GET /v1/transcriptions/{id}/transcript`, and `DELETE` for both | 25 December 2026 |
| `groq-whisper` | `POST /openai/v1/audio/transcriptions` (whisper-large-v3 and -turbo) | 25 December 2026 |
| `gemini-3.8-flash`, a judge | `POST /v1beta/models/{model}:generateContent` | 25 December 2026 |
| `gpt-6.3-astra`, a judge | `POST /v1/responses`, `DELETE /v1/responses/{id}` | 25 December 2026 |
| `gpt-6-luna`, which only reads | `POST /v1/responses` in one piece when the request names this model, `GET /v1/models/gpt-6-luna` | 27 December 2026 |
| `soniox-live` | WebSocket `/transcribe-websocket` (stt-rt), `POST /v1/auth/temporary-api-key` | 25 December 2026 |
| `claude-messages`, which only reads | `POST /v1/messages`, as a stream or in one piece, and `GET /v1/models/claude-sonnet-5-6` | 25 December 2026, the second one 27 December |

| Fault | What happens |
|---|---|
| `slow` | the right answer, 5 seconds late (`ms` says another time) |
| `never` | no answer, until the caller leaves |
| `gone` | the connection breaks in the middle of the answer, or `missing` characters before its end |
| `broken` | a 200 whose JSON stops in the middle, or `missing` characters before its end |
| `stalls` | half of the answer, or all but `missing` characters, then nothing until the caller leaves |
| `stops` | a stream that begins well and ends with an error in the middle (`claude-messages` and `soniox-live`) |
| `empty` | a 200 without a word, as if nobody spoke |
| `nonsense` | a 200 in the right shape, with words and a number that nobody said |
| `refuses` | the model will not answer this question (judges, `claude-messages` and `gpt-6-luna`) |
| `no-key` | the key was taken away: 401 |
| `no-money` | the money is used up: 402, or what this engine sends. OpenAI sends a 429, as for `busy`; Groq a 400; Azure a 403 |
| `busy` | too many requests: 429. It says how long to wait only when the real one does; with `ms` it always does, in whole seconds |
| `down` | the engine is overloaded: 503, for Munsit 500, for Claude 529 |
| `repeats` | an error that says the key, every text of the request, the id in its address and the words of the clip again: none of it may reach a log |

The clip and the whole request are kept, whatever the fault. `on` breaks one kind of request only, a method or one
address of the table: `{ on: 'DELETE' }` lets the clip through and refuses the deletes. Each kind has one fault at a
time, so an engine can be `slow` for its clips and `busy` for its deletes; where two fit, the more exact `on` wins.

`repeats` takes the words from the row that would have given the answer, and says every text whatever its length, but no
sound. When there is nothing to say again, a log test would pass by mistake. So a clip without a row, a row without
words, or a request that the engine refuses anyway gets a 500 that says why. It keeps and deletes nothing.

## Start it

```
node tools/madad-pretend-engines/cli.mjs --port 8795 --answers answers.json --fail azure-mai=slow
```

The first line it prints says where it is: `{"ready":true,"port":8795,"address":"http://127.0.0.1:8795"}`. Without
`--port` it takes any free port. Send your driver there in place of the vendor's `https://…` host and keep the rest of
the address. Any made-up key with "test" or "pretend" in it will do. Never use a real key here: one without these words
gets a 500, and is not kept.

What counts as a key: the value of every header, name in the address, form field, field of JSON (at any depth) and
cookie whose name has "key", "token", "auth", "cookie", "secret" or "password" in it, and everything in the header
`Sec-WebSocket-Protocol`, where a browser has to put Soniox's key. When a header comes twice, or several cookies or
protocols in one, each value must be made up. Only a yes, a no, a number of at most 9 digits and the name
`soniox-api-key` pass without the words. These names are no keys: `tokens` and `max_tokens`, `keywords`, `key_terms`,
`author`, `Idempotency-Key`, `Sec-WebSocket-Key`, `prompt_cache_key`, and `key` in a pair such as
`{"key": "domain", "value": "Health"}`. A body with a key in it is kept as it reads, not letter for letter, and one that
names a key but cannot be read is not kept.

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
| `asks` | only a request with this text in its words. For judges, and for `claude-messages` and `gpt-6-luna`, which hear no clip |
| `longer_than_ms` | only a longer piece, for a second look at more of the call |

| What it gives | |
|---|---|
| `text` | the words. An empty text is a clip without speech |
| `draft` | for `soniox-live`: the words it shows before it is sure; without it they are those of `text` |
| `translated` | for `soniox-live`: the translation, when the request asks for one |
| `after_ms` | how long the engine takes |
| `words` | `[{ "text", "start_ms", "end_ms", "confidence" }]`; without it the words are spread over the clip |
| `confidence`, `locale` | of the whole phrase, where the engine gives one |
| `phrases` | in place of `text`: several phrases, each with `text`, `words`, `confidence` and `locale`, as when the language changes |
| `ms` | the length to say, for a file that is not decoded |
| `id` | `null`: `scribe-v3` keeps the transcript but does not say its id, so nobody can delete it |
| `hears` | for a judge: the words at the doubtful place. It answers with the reading that has them, A or B, and `other` when none has |
| `writes` | what `claude-messages` or `gpt-6-luna` writes. For a judge its whole answer, letter for letter: a wrong JSON, or `{"answer":"A","words":"seven"}` for a judge that always likes the first one |
| `finish` | how it ended, in place of the good end: `MAX_TOKENS` or `SAFETY` for `gemini-3.8-flash`; `max_output_tokens`, `content_filter` or `failed` for `gpt-6.3-astra`, the first two also for `gpt-6-luna`; `processing` for `sada` (too long: a 202 without the words, and the job goes on); `error` for `soniox-async-v6`; `max_tokens` or `refusal` for `claude-messages` |
| `job_ms`, `job_ends` | for `sada` with `processing`: how long the job goes on after the 202 (50 when not said), and `failed` for one that does not end well |

A judge takes only rows with `hears` or `writes`, `claude-messages` and `gpt-6-luna` only rows with `writes`, and every other engine only
rows with words. One row can have both.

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
| `engines.fail('azure-mai', 'slow', { ms, times, on, missing })` | `PUT /_pretend/fault` with `{"engine", "fault", "ms", "times", "on", "missing"}` | broken until it is mended, or for the next `times` requests |
| `engines.mend('azure-mai')` | `DELETE /_pretend/fault?engine=azure-mai` | whole again; without a name, all of them |
| `engines.requests({ engine })` | `GET /_pretend/requests?engine=azure-mai` | every request, in order. With `&sound=no` only the number of `bytes` stands where sound was |
| `engines.holding('marker')` | `POST /_pretend/holding` with `{"text": "marker"}` | the requests that hold this text anywhere |
| `engines.copies({ engine })` | `GET /_pretend/copies?engine=scribe-v3` | what the engines keep of us: `{ engine, kind, id, request, deleted }` |
| `engines.clear()` | `DELETE /_pretend/requests` | forgets the requests and the copies |

A request is `{ n, engine, method, path, headers, parts or body, clips, clip, at_ms, ended_ms, status, fault, hung_up }`. `clips`
are all sounds it holds and `clip` is the one the engine heard, or the first: also when the request was refused or went
to a wrong address, because the sound has left the house all the same. `hung_up` is true when the caller left before the
whole answer was there. `status` is null when no answer went out. A request that cannot be read at all gets a 500, and
its headers and body are not kept. A request to an address that no engine has is kept too, with `engine` null. Over the
address, bytes that are no text come as `base64`.

A copy is there as soon as the engine has heard the clip, also when the answer is late, broken or never sent. `request`
is the number `n` of the request that made it. After a test every copy whose id reached the driver must have `deleted:
true`. Nobody can delete the others: an answer that never came or was cut before the id, an `id` of null, and what a
judge keeps (`kind` is `log`). Those a driver must report as left behind.

`holding` looks in the address, the headers, the body, every part and its file name, and undoes the escapes of JSON and
of an address first, also those of JSON that stands inside a text. It looks for the text exactly as you write it. It
does not listen to sound.

Requests live in memory only, and only programs on this computer can reach them.

## What is copied, and what is a guess

A pretend engine is never nicer than the real one. What its page does not say is a guess: check it with a real key and
correct it here. Where a page gives a limit without the answer above it, the answer here is an error.

`azure-mai`

- No word has a confidence, and a phrase's confidence is 0 unless the row says otherwise. Microsoft says it is always 0
  for its LLM speech; whether MAI gives a real one is not on its page.
- Words come only with `enhancedMode.modelOptions.timestamps: "word"`. Options beside `enhancedMode` are ignored without
  a word.
- A word is written in small letters where the phrase has a capital, as in Microsoft's sample.
- `combinedPhrases` has a line end between the phrases.
- A swear word comes as asterisks unless `profanityFilterMode` is `None`. Here "damn" stands for all of them.
- It takes the languages of its page: MAI-Transcribe-2 lacks Welsh, Croatian, Javanese, Burmese and Serbian. Names go in
  as `phraseList: { "phrases": [] }`: 200 names for MAI-Transcribe-2, 10,000 words for 2.5.
- Only WAV, MP3, FLAC and OGG.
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

- The spaces between the words are in `words` too, with the type `spacing`. Another type comes from the row: `{ "text":
  "(laughter)", "type": "audio_event" }`.
- How sure it is comes as `logprob`, a natural logarithm: 0 is certain.
- Noises are written into the text and the words, as `(noise)` here, unless the request says `tag_audio_events=false`.
  So a clip without speech is not empty.
- It keeps the transcript until it is deleted, and the id stands at the end of the answer.
- A list is the same field several times. One text with a JSON list in it is refused.
- Guesses: how a noise reads and where it stands; the status and code for a sound that is no sound or is too short, for
  `enable_logging=false`, and for deleting an unknown id (404); that a comma stays on its word.

`gpt-transcribe`

- No word and no time. `include[]=logprobs` gives pieces of words, each with a natural logarithm. A piece here has 4
  letters.
- The key goes behind the word `Bearer`. `response_format` is `json` only. A code that is no language is refused.
- An account without money gets a 429 with the code `credit_balance_exhausted`: waiting does not help there.
- Guesses: the codes in the other errors, the 413 for a file above 25 MB, that a file name without a known ending is
  refused, and that `languages` is always there.

`sada`

- The text alone: no word has a time, and nothing says how sure it is.
- Spoken Arabic numbers become digits unless `numbers_as_digits` is `false`. Here only one to ten, a hundred and
  thousands do.
- Arabic that was sent as `en` comes back garbled: each Arabic word is "zub".
- The same sound with the same options gives the same job as it is now, unless a new `Idempotency-Key` is sent: 1 to 200
  printable characters without a space.
- A clip that takes too long is a 202 without the words. The job goes on: read it at its `resultUrl`, or send the same
  request again. It can be deleted when it is done, not before.
- `language` in the answer is what was asked for, so `auto` stays `auto`.
- The job stays with the vendor until it is deleted.
- Guesses: that a deleted job comes back when the same request is sent again; that a failed one then gives a 503, costs
  nothing, and the words of its `error`; that the whole clip is one segment.

`munsit`

- `munsit-en-ar` gives word times only when asked. How sure it is comes only when asked. A language it does not know is
  no error.
- **No page shows how a copy is deleted.** So no such call exists here: every delete gets a 404 and the copy stays in
  `copies`. A driver must not take that 404 for "it is gone".
- `munsit` hears Arabic only, and `munsit-en-ar` may write Arabic in English when it is told `en`: neither is played.
- Guesses: the code for a sound it cannot read (40001), an empty list where no times were asked for, and that raw
  samples are refused.

`soniox-async-v6`

- One clip needs four requests before its words are there, and two deletes after it.
- A transcription is `queued`, then `processing`, for at least 50 ms (`after_ms` says longer). It cannot be deleted or
  fetched in that time (409).
- One whose file is deleted too early fails with `file_not_found`. A file that is no sound fails with
  `invalid_audio_file`.
- A token is a part of a word; a space in front of it starts the next word.
- `slow` delays each of its requests: use `on` for one of them.
- `context` is a plain text or an object. `soniox-live` takes the object only.
- Guesses: `invalid_request` as the kind of a wrong request, and the 503: the page has one for the live addresses only.
  One page calls a failed one `error`, another `failed`: here it is `error`.

`groq-whisper`

- Where nobody spoke it writes "Thank you.", and only `no_speech_prob` and `avg_logprob` of the segment say so.
- No word says how sure it is. The text starts with a space.
- When the spend limit is reached it sends a 400 with the code `blocked_api_access`.
- The real one also takes a `url` in place of the file. This one fetches nothing and says so with a 500.
- Guesses: the whole answer around the segments (no page shows one), the kind of each error, `Retry-After: 2`, and the
  limit of 25 MB. It does not say the `prompt` back, as Whisper sometimes does: use a row for that.

`gemini-3.8-flash`

- The JSON it writes is a text inside the JSON of the answer.
- With a schema it writes the schema's fields. A row that `hears` has the fields `answer` and `words`: a schema with
  other ones gets a 500, and needs `writes`.
- It keeps the question in its logs unless the request says `store: false`. Such a copy cannot be deleted.
- A question it will not answer gets a 200 with `promptFeedback` and without `candidates`.
- The key goes into the header `x-goog-api-key`. In the address it is not taken here, because it would stand in logs.
- Guesses: the body of every error; 401 for a wrong key (one page says 401, another counts it among the 400s); the
  status name beside the 402; a fence around the JSON when the request does not ask for JSON; an answer without `parts`
  for an empty text.

`gpt-6.3-astra`

- The first item of `output` is the model's thinking, without a word of the answer. The answer is in the `message` after
  it.
- A question it will not answer is a `refusal` in place of the text; one that was cut off is a 200 with the status
  `incomplete`.
- A strict schema must ask for every field and allow no other one.
- The real one also takes the `file_id` of an uploaded clip. This one has no uploaded files and says so with a 500.
- It keeps the answer unless the request says `store: false`.
- Guesses: an unknown id at the delete, and a fence around the JSON when the request has no schema.

`gpt-6-luna`

- It has the address of `gpt-6.3-astra`: the `model` of the request says which of the two answers, and each breaks alone.
- With `reasoning.effort` `none` there is no thinking in front of the answer.
- `input` is one text here. The real one also takes a list, and a stream; this one says so with a 500.
- Guesses: the words of its errors.

`claude-messages`

- The stream comes in pieces of 37 bytes: they end in the middle of a line and of a letter.
- Unless the request turns thinking off, the first block is thinking and has no text. Sonnet does not take `disabled`,
  and Opus takes neither `disabled` nor `between_tools`.
- `temperature`, `top_p` and `top_k` are refused from version 2026-10-21 on.
- A refusal is a 200 with the `stop_reason` `refusal`. Too many people at once is a 529.
- Not played: the cache (its counts are always 0), tools, and the change to another model after a refusal.
- Guesses: the words of each error, and `Retry-After: 1`.

`soniox-live`

- It hears `pcm_s16le`. A run of words ends after 200 ms of silence: leave that much between two lines of a tape, and
  each line finds its row by its loudness. Below 2% of the loudest sample of a run is silence, so a real voice works
  too.
- While a run lasts, its words come one for each 300 ms, not final and all of them again in every answer. When it ends
  they come once as final ones, at their own times.
- `<end>` comes only with `enable_endpoint_detection`, after `max_endpoint_delay_ms` of silence (2,000 when not said).
  The real one often finds the end sooner.
- An empty text ends the stream. `keepalive` and `finalize` (with its `<fin>`) work. After 20 s without sound and
  without a keepalive it sends a 408 and closes.
- The key comes with the connection: `Authorization: Bearer <key>`, or the list of protocols `soniox-api-key, <key>`.
  One that stands only in the first message gets a 401, as Soniox does it from 15 January 2027 on; this engine plays
  that time already. The same key may stand there once more, another one gets a 400. So do both ways at once, the name
  without a key or with two, and an `Authorization` that is no `Bearer <key>`.
- All of this is an error message after the connection opened, never a failed handshake. The key is looked at when the
  first message comes; the real one does it after about a second when none comes.
- A connection may be opened early and kept with `keepalive` before its first message. The real one gives it 40 s for
  each, and then closes with 1001; here it is the same 20 s and 408 as later.
- A lent key starts with `snx_temp_` and works both ways. An older one with `temp:` works in the header only.
- `gone`, `broken`, `stalls` and `stops` happen at the first answer with words. `broken` spoils that one, and the stream
  goes on.
- It is kept as one request with the method `WS`: `body` is every text, one in a line; the part `audio` is the whole
  sound; `clips` is each run of words. `status` is 101, or the `error_code` it ended with.
- Guesses: when words become final, that a translation comes with them, and the 201 for a lent key. In the list of
  protocols: that `soniox-api-key` is what comes back in `Sec-WebSocket-Protocol` (one of the two must, or a browser
  hangs up), that its name is taken only as it is written here, and the 400 for the other order and for a `temp:` key.
