# madad-engines

The engines that hear a caption line a second time. A short clip goes in, `{text, words, confidence, ms}` comes out, the
same shape for every vendor. A judge hears the clip with two readings of one place and says which one was spoken.

It only hears. It never changes a word, and it does not decide what the window shows: that is `madad-core`.

## Use it

```rust
let key = Key::new(&key_from_the_vault);
let engine = registry::engine("assemblyai-sync", &key, &Settings::on())?;
let heard = engine.hear(&Clip::new(samples), &Ask::new("ar", &names)).await?;
```

- `Clip`: 16 kHz, one channel, 16 bit, in memory only.
- `Ask`: the language (`ar`, `ur`, `en`, also `ar-AE`, `ur-Latn`, `ar-mixed`), whether English is mixed in, and the
  names of the call, the likeliest first.
- `Heard`: the text, the words with their times and confidence, the measured time, what the vendor bills, the cost, and
  how many names were left out. An empty text is an answer: no words were heard.
- `Settings`: `enabled`, `model`, `region`, `timeout_ms`. An engine is off until the settings turn it on.
  `set_enabled(false)` turns it off in the middle of a call.
- One call is one request to the vendor, or one job. Nothing is tried again here: the next engine in the row is faster
  than a second try.

## Rules the code keeps, for every engine

| Rule | Where |
|---|---|
| An engine that is off, has no driver or no key, or does not hear the language sends nothing. | `engine` |
| A term with a number in it is never sent: no digit of any script, no price, percent, number, duration, time, date or code in Arabic, Urdu, Roman Urdu or English. A price in a hint makes an engine hear the old price. Only the count of dropped terms comes back. | `terms` |
| The key is in one header, on every request, and shows as `***` anywhere else. A driver never holds it. | `key`, `http` |
| Fixed HTTPS hosts from the registry. No redirects, no proxy, at most 2 MB of an answer. | `http` |
| A time limit: 4 s, 5 s for a judge, or `timeout_ms`. | `engine`, `judge` |
| A vendor's copy is deleted after use, also after a failure, a time-out, or when the caller goes away. Nobody waits for it. | `copies` |
| An error is a name and at most a status or a wait. It holds no key, address or heard word. The same for `Debug` texts and log lines. | `error` |
| A confidence comes from the vendor or is `None`. It is never made up. | `engine` |

The judge is asked twice at the same time, the second time with A and B changed. Two different answers mean "cannot
tell". It is told the language, the sentence with a gap and the two readings, and nothing else (`judge`).

## The engines

`registry::ALL` has every engine with its models, languages, regions, limits and price, and says which ones have a driver.

| Id | Vendor | Hears | Key |
|---|---|---|---|
| `soniox-async-v6` | Soniox | Arabic, Urdu, English and 60 more | `SONIOX_API_KEY` |
| `mai-2.5` | Microsoft | Arabic, Urdu, English and 62 more | `AZURE_SPEECH_KEY` |
| `assemblyai-sync` | AssemblyAI | Arabic, Urdu, English and 29 more | `ASSEMBLYAI_API_KEY` |
| `scribe-v3` | ElevenLabs | Arabic, Urdu, English and many more | `ELEVENLABS_API_KEY` |
| `gpt-transcribe` | OpenAI | Arabic, Urdu, English | `OPENAI_API_KEY` |
| `groq-whisper` | Groq | Arabic, Urdu, English | `GROQ_API_KEY` |
| `sada` | EchoNova | Arabic, English | `ECHONOVA_API_KEY` |
| `munsit` | Munsit | Arabic | `MUNSIT_API_KEY` |
| `munsit-en-ar` | Munsit | Arabic with English inside, English | `MUNSIT_API_KEY` |
| `gemini-3.8-flash` (judge) | Google | Arabic, Urdu, English | `GEMINI_API_KEY` |
| `gpt-6.3-astra` (judge) | OpenAI | Arabic, Urdu, English | `OPENAI_API_KEY` |

An engine without a driver can already stand in a row of engines: it answers `NotBuilt`, and the next one is asked.

Before a real call goes to AssemblyAI, the account must have opted out of model training. Only then does the vendor keep
no sound and no text.

## Add a driver

Every engine is registered, with its facts and its price, in a file of its own: `src/engines/<id>.rs`, or
`src/judges/<id>.rs` for a judge (`-` and `.` become `_`). To build one, change only that file and add its test file, so
several drivers can be built side by side.

1. Open the vendor's pages again. Correct `INFO` where they changed, and write in the file's first comment what was
   read, with the link and the day. What a page does not say stays there as "not confirmed".
2. Write the driver: a struct with the `Http` and the model from `Setup`, and `Driver` for it. `send` gets a `Call` that
   is checked already, builds a request with `self.http.post(...)` or `post_json(...)`, and turns the answer into
   `Answer`. `src/engines/assemblyai_sync.rs` is the example.
3. Turn it on in `INFO`: `build: Build::Engine(|setup| Arc::new(MyEngine::new(setup)))`. A judge implements
   `JudgeDriver` and uses `Build::Judge`. In `options` name what the request always asks for (verbatim, number
   formatting, word times, the form of the sound), as the vendor names it, so two runs of a test bench can be
   compared.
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
  the next request. The last one added is deleted first.
- Pieces of words are joined into words, and a word gets the lowest confidence of its pieces. No confidence, no word
  times: `None` and an empty list.
- A judge's driver sends `question.instruction` and the clip, asks for `answer_schema()` where the vendor can hold a
  model to a schema, and hands back the text the model wrote. A refusal is an empty text.
- No `unwrap` on anything a vendor sent, and no log line in a driver.

### The tests every driver must have

`testing` has a pretend vendor on 127.0.0.1. No test talks to a real one, and every sentence in a test is invented.

1. `check_engine(&Contract { ... })`, or `check_judge`, once for each request the driver makes. It checks what is the
   same for all: 400, 401, 402, 403, 413, 429 with and without `Retry-After`, 500, 503, a redirect, the time limit, an
   answer that is cut off or not the vendor's JSON, a 50 MB answer, no connection, the off switch, another language, no
   key, a clip that is too short, prices and dates in the names list in four languages, and that the key is in one header
   and in no error or `Debug` text.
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
