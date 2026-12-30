# madad-engines

The engines that hear a caption line a second time. A short clip goes in, `{text, words, confidence, ms}` comes out, the
same shape for every vendor. A judge hears the clip with two readings of one place and says which one was spoken.

It only hears. It never changes a word, and it does not decide what the window shows: that is `madad-core`.

## Use it

```rust
let key = Key::new(&key_from_the_vault);
let engine = registry::engine("assemblyai-sync", &key, &settings)?;
let heard = engine.hear(&Clip::new(samples), &Ask::new("ar", &names)).await?;
```

- `Clip`: 16 kHz, one channel, 16 bit, in memory only.
- `Ask`: the language (`ar`, `ur`, `en`, also `ar-AE`, `ur-Latn`, `ar-mixed`), whether English is mixed in, and the
  names of the call, the likeliest first.
- `Heard`: the text, the words with their times and confidence, the measured time, what the vendor bills, the cost, and
  how many names were left out. An empty text is an answer: no words were heard.
- `Settings`: `enabled`, `model`, `region`, `timeout_ms`, `sound`, `opted_out`, `relays`, `counted`. An engine is off until the
  settings turn it on. `set_enabled(false)` turns it off in the middle of a call. `sound` says whose voices the clips hold:
  `customers`, also when it is left out, or `test`. `Settings::on()` is for test sound. `relays` is how many relays share
  the vendor's account. `counted`: the caller keeps to the limits of our account itself, so the built-in ones, those of a
  small plan, do not count too.
- Make each engine once in a process and keep it: its limits and its deletes are counted there.
- `hear_and_tell()` says with the answer whether the clip went out. `RateLimited` and `Auth` come from our own checks too,
  and those cost nothing.
- An engine these settings do not allow is made all the same, without its driver, and answers with the reason to every
  clip: `NotBuilt`, `NotOptedOut`, `NotForCustomers`.
- One call is one request to the vendor, or one job. Nothing is tried again here: the next engine in the row is faster
  than a second try.

## Rules the code keeps, for every engine

| Rule | Where |
|---|---|
| An engine that is off, has no driver or no key, or does not hear the language sends nothing. | `engine` |
| A term with a number in it is never sent: no digit of any script, no price, percent, number, duration, time, date or code in Arabic, Urdu, Roman Urdu or English. A day, a month, a word for a price or a small number is cut out, also of a name: of "April Johnson" goes "Johnson", of "Khalid Three" "Khalid", of "Monday" nothing. Those words are `hint_words` in madad-core's `number_words.json`, and the server makes the same cut by the same table (`hint_terms.json`). A price in a hint makes an engine hear the old price. Only the count of dropped terms comes back. | `terms`, `hint_words` |
| The key is in one header, on every request, and shows as `***` anywhere else. A driver never holds it. | `key`, `http` |
| Fixed HTTPS hosts from the registry. No redirects, no proxy, at most 2 MB of an answer. A wait a vendor asks for, in seconds or as a date, counts for at most five minutes, also when it comes with a 503. | `http` |
| An answer is checked once, whoever gave it: no more than 60 characters and 20 words a second (and 200 and 20 more), or it is `TooLarge`; words out of order, outside the clip or not the same as the text (a hole looks like silence) are left out, and the text stays; a mark alone is no word; nothing but names we sent is silence, which an engine often fills with the first ones of its list; the lowest confidence of a word is the clip's; one line of plain text, without control or direction characters, and with marks of our own (`___`, `{{`, `===`) broken up. | `answer` |
| The clips stay under half of what the vendor takes from one account, so that our customers' transcripts in the same account go through. More are answered with `RateLimited` and not sent. After a 429 no clip goes out for as long as the vendor asks, or 30 s; `give_way()` does the same when a transcript has met the limit. | `quota` |
| A time limit: 4 s, 5 s for a judge, or `timeout_ms`. | `engine`, `judge` |
| Customers' sound goes only to an engine whose row says how long the vendor keeps a clip, that it does not train on it, how the copy is deleted, and that our privacy page names it. A model in preview (`previews`) gets test sound only. | `privacy`, `info` |
| A vendor that trains on what it gets until it is told not to gets nothing, no test sound either, before the settings say `opted_out`. | `info` |
| A vendor's copy is deleted after use, also after a failure, a time-out, a broken connection, or when the caller goes away. Nobody waits for it. | `copies` |
| A copy that may be left is said: no id came back, or the delete had no success (a 404 is none, unless an earlier try may have worked). One log line for each, `vendor_copy_left` or `vendor_copy_not_found`, with the engine's name and without an id; `copies_left()` counts them, and `copies_gone()` is then false. | `copies` |
| What a restart forgot is found in the vendor's own list, by our mark, at the start and every ten minutes, and deleted once it is two minutes old. Only where the vendor has such a list (`privacy.deletes`). | `copies` |
| A clip's samples are overwritten when its last copy is dropped. | `clip` |
| An error is a name and at most a status or a wait. It holds no key, address or heard word. The same for `Debug` texts and log lines. | `error` |
| A confidence comes from the vendor or is `None`. It is never made up. | `engine` |

The judge is asked twice at the same time, the second time with A and B changed. Two different answers mean "cannot
tell". The same other word in both is no vote either, since an order spoken in the call would give it twice: it is told
only to count how often it would have been right (`Choice::settles`). "A" with the words of B is no vote, and the same
the other way round. The judge is told the language, the sentence with a gap and the two readings, and nothing else (`judge`).

## The engines

`madad-clip --list` prints every engine with its models, languages, regions, limits and price, what the vendor does with a
clip (`privacy`), and what it still needs before it can be asked (`needs`).

| Id | Vendor | Hears | Key |
|---|---|---|---|
| `soniox-async-v6` | Soniox | Arabic, Urdu, English and 60 more | `SONIOX_API_KEY` |
| `mai-2.5` | Microsoft | Arabic, Urdu, English and 57 more | `AZURE_SPEECH_KEY` |
| `assemblyai-sync` | AssemblyAI | Arabic, Urdu, English and 29 more | `ASSEMBLYAI_API_KEY` |
| `scribe-v3` | ElevenLabs | Arabic, Urdu, English and many more | `ELEVENLABS_API_KEY` |
| `gpt-transcribe` | OpenAI | Arabic, Urdu, English | `OPENAI_API_KEY` |
| `groq-whisper` | Groq | Arabic, Urdu, English | `GROQ_API_KEY` |
| `sada` | EchoNova | Arabic, English | `ECHONOVA_API_KEY` |
| `munsit` | Munsit | Arabic | `MUNSIT_API_KEY` |
| `munsit-en-ar` | Munsit | Arabic with English inside, English | `MUNSIT_API_KEY` |
| `gemini-3.8-flash` (judge) | Google | Arabic, Urdu, English | `GEMINI_API_KEY` |
| `gpt-6.3-astra` (judge) | OpenAI | Arabic, Urdu, English | `OPENAI_API_KEY` |

Microsoft's usual model, MAI-Transcribe-2, does not hear Welsh, Croatian, Javanese, Burmese and Serbian. The preview
MAI-Transcribe-2.5 does, but previews get test sound only, so these five are not in the list of `mai-2.5`.

An engine without a driver can already stand in a row of engines: it answers `NotBuilt`, and the next one is asked.

AssemblyAI, ElevenLabs and EchoNova train on what they get until the account opts out, Google until billing is on. Do that
first, let a second person check it, and then set `opted_out`.

## The command

`madad-clip` is one engine as one process, for a test bench. It prints one line of JSON when it is ready. Then it reads
one line of JSON for each clip and prints one line for each, until its input ends.

```sh
cargo build --locked --release --bin madad-clip
ASSEMBLYAI_API_KEY=... target/release/madad-clip --engine assemblyai-sync --region eu --opted-out
```

```json
{"ready":true,"engine":"assemblyai-sync","family":"assemblyai","langs":["af","ar","..."],"settings":{"model":"universal-3-6-pro","region":"eu","with_english":false,"timeout_ms":4000,"max_names":100,"options":{"...":"..."}}}
```

Use only invented sound, or sound the speaker has allowed for tests: the clips go to the vendor, and the words are
printed.

A line in:

```json
{"id":"7","wav":"/sound/7.wav","lang":"ar","names":["Khalid"]}
```

- `id` comes back as it is. `wav` is a file of 16000 Hz, one channel, 16 bit; another one is refused, not converted.
- `lang` is one of `langs`, or `ar-mixed` for Arabic with English words in it.
- `names` may be left out. A name with a number in it is never sent, a day, a month or a price is cut out of it, and at most `max_names` go.

Its line out, one of these:

```json
{"id":"7","text":"...","words":[{"text":"...","conf":0.61,"start_ms":100,"end_ms":420}],"ms":640,"cost_usd":0.0001}
{"id":"7","error":"timeout","ms":4000}
```

- `conf` is there only when the vendor gives one for the word. `words` is empty for an engine without word times.
- `ms` is the measured time to the vendor and back.
- `error` is one of these words. The reason in full is a note on standard error.

| Error | Meaning |
|---|---|
| `timeout` | No answer in time. |
| `busy` | The vendor asks to wait (429). |
| `refused` | The vendor refused the key or the request (another 4xx, or a redirect). |
| `bad_sound` | The file is not there, is not such a WAV, or is too short or too long for the engine. |
| `network` | The vendor could not be reached. |
| `vendor_error` | The vendor failed (5xx), or its answer could not be read. |
| `unsupported` | The engine does not hear this language. |
| `bad_line` | The line in is not one it can read. `id` is `null` when that could not be read either. |

| Option | What it does |
|---|---|
| `--engine <id>` | The engine. |
| `--region <name>`, `--model <name>` | One of the engine's own from `--list`; the first one when left out. |
| `--with-english` | The speakers mix English words in. |
| `--opted-out` | Our account at the vendor has opted out of training. An engine whose `needs` say so does not start without it. |
| `--timeout-ms <n>` | The time limit of one clip; 4000 when left out. |
| `--parallel <n>` | How many clips at once; 1 when left out. With more, the answers come as they are done: go by `id`. A clip waits while more are open than half of the vendor's limit allows, or after a 429. |
| `--list`, `--help` | Every engine as a line of JSON; the help. |

The key is read from the engine's environment variable (the table above) and from nowhere else. When it cannot start, the
first line is `{"ready":false,"error":"no_key"}`, or `not_built` for an engine without a driver, `not_opted_out`, or
`bad_option`.

At the end of its input it answers the clips that are still open, waits for the deletes at a vendor that keeps copies,
and ends. So end it by closing its input; a killed one may leave a copy at the vendor.

| Exit code | Meaning |
|---|---|
| 0 | The input ended, and every line has its answer. |
| 1 | The input or the output broke. |
| 2 | An option, an id, a region or a model it does not know. |
| 3 | No key. |
| 4 | This engine has no driver yet, or `--opted-out` is missing. |

## Add a driver

Every engine is registered, with its facts and its price, in a file of its own: `src/engines/<id>.rs`, or
`src/judges/<id>.rs` for a judge (`-` and `.` become `_`). To build one, change only that file and add its test file, so
several drivers can be built side by side.

1. Open the vendor's pages again. Correct `INFO` where they changed, and write in the file's first comment what was
   read, with the link and the day. What a page does not say stays there as "not confirmed", and in `privacy` and `quota`
   as `None`.
2. Write the driver: a struct with the `Http` and the model from `Setup`, and `Driver` for it. `send` gets a `Call` that
   is checked already, builds a request with `self.http.post(...)` or `post_json(...)`, and turns the answer into
   `Answer`. `src/engines/assemblyai_sync.rs` is the example.
3. Turn it on in `INFO`: `build: Build::Engine(|setup| Arc::new(MyEngine::new(setup)))`. A judge implements
   `JudgeDriver` and uses `Build::Judge`. In `options` name what the request always asks for (verbatim, number
   formatting, word times, the form of the sound), as the vendor names it. `madad-clip` shows it, so two runs of the test
   bench can be compared.
4. Add `tests/<id>.rs`.

An engine that is not registered yet also needs one line in `src/engines/mod.rs`, in `registry::ALL`, in
`tests/registry.rs` and in the table above.

What a driver keeps to:

- Verbatim on; numbers as words, or number formatting off, where the vendor has the option; no audio events; no speaker
  labels; no translation.
- `call.language.codes()` for a vendor that takes several languages, `call.language.code` for one that takes one.
- `call.terms` as they are. A vendor that rewrites its text with the list after hearing gets no list
  (`TermRules::NONE`).
- The sound: `clip.wav()`, `clip.pcm()` or `clip.wav_base64()`. In a multipart request `file_part` and `json_part` make
  the parts, `Form::text` the plain fields; a list is the same field again (`languages[]` goes out as it is written).
- Every id from an answer goes through `path_id` before it stands in a path.
- When the vendor keeps a copy: `keeps_copy: true`, and `call.copies.delete_later(...)` as soon as the id is known, before
  the next request. The last one added is deleted first. Take the id with `reply.id("field")` from what `http.send` gave,
  before `reply.json()`: an answer that broke off or is too large still has it. Every `POST` the vendor may have taken needs one delete;
  one without counts as a copy that may be left.
- `linger()` is how long the call goes on in the background to learn that id: as long as the vendor may work on a clip,
  60 s when the driver says nothing. `missing_is_gone()` is false when only a success to a delete counts, and
  neither 410 nor a 404 after a try whose answer was lost.
- When the vendor can list what it keeps: send `copies::OURS` in its field for a mark of our own, give the marked ones in
  `kept_copies()`, and say `AfterUseAndForgotten` in `privacy.deletes`.
- Pieces of words are joined into words, and a word gets the lowest confidence of its pieces. No confidence, no word
  times: `None` and an empty list.
- A judge's driver sends `question.instruction` and the clip, asks for `answer_schema()` where the vendor can hold a
  model to a schema, and hands back the text the model wrote. A refusal is an empty text.
  The request holds `judge::MAX_OUTPUT_TOKENS` in the vendor's own field.
- When the vendor names the languages it heard: `call.language.agrees(...)?` before the answer goes back.
- When it gives a confidence for pieces that are no words (tokens, phrases): the clip gets `engine::lowest(...)` of them, no
  mean. The words' own ones are looked at for every engine.
- The price: `Rate::Steps` where the vendor counts whole seconds or whole credits.
- No `unwrap` on anything a vendor sent, and no log line in a driver.

### The tests every driver must have

`testing` has a pretend vendor on 127.0.0.1. No test talks to a real one, and every sentence in a test is invented.

1. `check_engine(&Contract { ... })`, or `check_judge`, once for each request the driver makes. It checks what is the
   same for all: 400, 401, 402, 403, 413, 429 with and without `Retry-After`, 500, 503, a redirect, the time limit, an
   answer that is cut off or not the vendor's JSON, a connection that breaks in the answer, a 50 MB answer, no connection,
   the off switch, another language, no
   key, a clip that is too short, prices and dates in the names list in four languages, that the key is in one header and
   in no error or `Debug` text, and that no log line at any level holds the key, a heard word or a name.
2. The exact request: path, headers, every field, the model, the form of the language, the sound's format, and the
   request without names. What `options` says (`testing::option`) is what was sent.
3. English mixed in, when the vendor can be told.
4. A realistic answer with invented words: text, words, times in milliseconds, confidence, `billed_ms` and the cost.
5. An empty text, and an answer without confidence or times: nothing is made up.
6. For a vendor that keeps a copy: the deletes after an answer, after a failure at each step, and after the time limit
   (`tests/delete_after_use.rs` shows how).

## Tests

```sh
cargo test --locked
cargo clippy --locked --all-targets -- -D warnings
cargo clippy --locked -- -D warnings   # as it is shipped, without the pretend vendor
```
