# The day the test keys are there

The commands in order. All of them together cost about US$3 by the vendors' price lists of 25 December 2026. Only
made-up voices go out. Every step can be stopped with Ctrl-C and started again: what has an answer is not asked again.

A key never stands in a file, in a command or in a log. `el-secret --env VARIABLE=<name in the Keychain> -- <command>`
puts it in one environment variable of one command. `el-secret --has <name>` says whether it is there.

## 1. Once, without a key

```sh
export MADAD_STARTER=<folder with key_facts.py>
export MADAD_BENCH_WORK=<the bench's folder, with its rounds and its sound>
DIR=<a folder outside the repository>
(cd services/madad-engines && cargo build --locked --release --bin madad-clip)
CLIP=$PWD/services/madad-engines/target/release/madad-clip
cd tools/madad-bench/match                 # python3 is one with numpy, as for the bench, and ffmpeg is there
export MADAD_RULES=$(python3 ../rules.py <commit>)     # the rules of the app that customers get: they read and compare what was heard
echo "$MADAD_RULES"                        # must be a path. Empty: see what rules.py said, and do not count
python3 match.py clips $DIR
python3 match.py run $DIR --program $CLIP --plan
```

`clips` cuts the clips of `clips.json` and refuses one whose checksum is another. The first time takes ten
to twenty minutes. Another version of ffmpeg may make other clips for `phone`: then use the computer that made the list.

`--plan` asks nobody. It says for every engine how many clips it gets, what they cost and what is missing. An engine
with "a driver" behind it cannot be asked yet, whatever keys there are.

Use a normal build. One with the feature `testing` can be sent to a pretend vendor.

## 2. Twenty clips for each engine

One engine after the other, as soon as its key is there. This one is for Soniox:

```sh
el-secret --env SONIOX_API_KEY=soniox-test-api-key -- \
  python3 match.py run $DIR --program $CLIP --engines soniox-live --sound clean --each 4 --usd 0.05
```

| Engine | Key | Also needed | 20 clips | All 1149 clips |
|---|---|---|---|---|
| `soniox-live` | `SONIOX_API_KEY=soniox-test-api-key` | | US$0.002 | US$0.15 |
| `soniox-live-names` | the same | `MADAD_NAMES=$DIR/rounds/<round>.names` | US$0.002 | US$0.15 |
| `soniox-async-v6` | the same | | US$0.001 | US$0.09 |
| `mai-2`, `mai-2.5` | `AZURE_SPEECH_KEY=azure-test-api-key` | | US$0.009 each | US$0.56 each |
| `gpt-transcribe` | `OPENAI_API_KEY=openai-test-api-key` | | US$0.004 | US$0.24 |
| `assemblyai-sync` | `ASSEMBLYAI_API_KEY=assemblyai-test-api-key` | `--opted-out assemblyai-sync` | US$0.004 | US$0.26 |
| `scribe-v3` | `ELEVENLABS_API_KEY=elevenlabs-test-api-key` | `--opted-out scribe-v3` | US$0.003 | US$0.17 |
| `sada` | `ECHONOVA_API_KEY=echonova-test-api-key` | `--opted-out sada` | US$0.002 for 12 | US$0.13 for 702 |
| `munsit`, `munsit-en-ar` | `MUNSIT_API_KEY=munsit-test-api-key` | `--region munsit=global,munsit-en-ar=global` | US$0.004 for 20 | US$0.27 for 1155 |
| `groq-whisper`, `groq-whisper-turbo` | `GROQ_API_KEY=groq-test-api-key` | see below | US$0.006 each | US$0.36 each |

- `--opted-out` is a promise: somebody has turned off training in the vendor's account and has seen that it is off. When
  nobody has looked, leave it out. The engine is then not asked.
- The test key of Munsit works only at the global address. The driver's first one is in the Emirates.
- The price list has one price for both models of Microsoft, that of `mai-2`. The bill for `mai-2.5` is lower.
- Groq's test key has a free plan of its own: 100 clips a day for each of the two models, and one comes back every 14 minutes and
  24 seconds (its answers say so: `x-ratelimit-limit-requests`). A whole round does not fit into a week of that, so take about 50
  lines of a language, the same ones for both models. The customers' account may have the same limit: look before a release.

Then look:

1. The last line says what the run has cost. Compare it with the vendor's own page, which may be some hours late.
2. The table says how many clips were answered. All 20 should be. `timeout` is an answer that took more than 4 seconds:
   too late for a call.

**Stop, and do not go on to step 3 with this engine, when**

- the vendor's page says more than the run did, by more than 5%,
- an answer is missing, or the run ended with "3 errors in a row". `refused` is the key or the account, `busy` is a limit,
- more than half of the words are wrong in a language that the vendor sells. Then a setting is wrong, not the engine.

## 3. All clips

The same command without `--sound clean --each 4`, with a ceiling a little above the table's last column. The twenty are
not paid again.

```sh
el-secret --env SONIOX_API_KEY=soniox-test-api-key -- \
  python3 match.py run $DIR --program $CLIP --engines soniox-live --usd 0.20
```

`soniox-live` hears at the speed of speech, four clips at a time: about 20 minutes. The others are faster.

With all keys at once it is one command. Only the engines with nothing missing are asked, side by side:

```sh
el-secret --env SONIOX_API_KEY=soniox-test-api-key -- \
el-secret --env AZURE_SPEECH_KEY=azure-test-api-key -- \
el-secret --env OPENAI_API_KEY=openai-test-api-key -- \
el-secret --env ASSEMBLYAI_API_KEY=assemblyai-test-api-key -- \
  python3 match.py run $DIR --program $CLIP --opted-out assemblyai-sync --usd 4
```

A run whose clips cost more than `--usd` does not start. The bench has a limit of US$5 a day for everything it asks. When
a run says that it is reached, go on the next day with the same command. Do not raise it.

## 4. The tables

```sh
python3 match.py count $DIR
```

They stand in `$DIR/table.md` and `$DIR/table.json`, one for each language. No key is needed, and nothing is asked.
`--lang ur` counts one language only.

The head of the page says which rules have counted, "the app's, commit ...". Without `MADAD_RULES` it says "the bench's Python rules": nobody's customer
has those, and the count takes minutes in place of seconds. In a new window set `MADAD_RULES` again. **Never compare two tables of other rules**: count
both again with the same commit. The answers are kept, so that costs nothing.

The clips of today are open sentences read by computer voices. They say which engines are worth a longer look. **They
name no winner**, and the table says so. A winner needs at least 30 locked sentences:

- Made-up ones: when a round with a locked part is ready, `python3 match.py clips $DIR --rounds 001,002` makes the list
  anew. Commit `clips.json` before any engine is asked, then do step 3 again. Only the new clips are paid.
- People: `--people <their folder>`, only on the computer of the person who keeps the voices, and only when every
  speaker has allowed it for the vendor that is asked. No sentence of the locked part is ever printed.

## 5. When a table names a winner

Change the name in `today` of `engines.json` for that language and that job, and for no other. Put the table beside the
change. "A person decides" means: fewer word mistakes and no more silent ones, but fewer facts that are right without a red
line. Then read the reason, and ask the person who answers for the captions. An engine that is for tests only is measured, but the table never names it as the winner.

## 6. A round, the whole way, with the real engines

The match says how an engine writes. A round says what is left on the user's screen: ear 1 live, ear 2 after it, the shared rules, listening again.
Both engines stand in `engines.json`, so nothing has to be written into `ears.json`. `soniox-live` is `live_ear.py`; `mai-2` needs `MADAD_CLIP`. The
round needs its sentences and its sound.

**Before the day, without a key:** play it once with a program that answers as a vendor would, from answers that are known. The table must be the same
as with the engines the answers came from; only the times may differ. Then once more with a vendor that drops lines, says "busy" and is late: the run
must reach its end, and say in the table how many clips got no answer.

**On the day:**

```sh
export MADAD_CLIP=$CLIP
cd tools/madad-bench
el-secret --env SONIOX_API_KEY=soniox-test-api-key -- \
el-secret --env AZURE_SPEECH_KEY=azure-test-api-key -- \
  python3 round.py 6 --rules <commit> --ear1 soniox-live --ear2 mai-2 --usd 2 --changed "the first round with the real engines"
```

- Only the first hearing of a round counts, so take one that nobody has heard. Its sentences are made, and its sound is spoken, before the day.
- A round of 1,194 clips is 85 minutes of sound. With what is heard a second time it costs about US$1 for both engines together. `--usd` stops the
  run, and the same command goes on.
- `soniox-live-names` is told the names of the call as the app tells them (`LikelyNames`): in the letters of the language that is spoken, and how they
  are written in the reader's. A round made with names keeps them in `rounds/<round>.names`. This is the ear 1 of the product.
- `--way <commit>` sends every line through the product's own code (`real_way.py`). The number that counts for a gate is that one.
- **Other rules on the same round:** the same command with another `--rules`. It takes no key and no money, because every answer is kept.
- The table is one for each kind of talk, and never one for all. It is about computer voices until people have spoken.

## 7. An old model against a new one

Before a new version of a vendor's model hears a customer, both are heard on the same sound. `→` in the table is from the old one to the new one.

**Finished recordings.** Out of the open sentences of a round: two or three voices in one room, and every second recording without a word about its
language. The commands of round 4 make 24 recordings, 46 minutes. Both models of Soniox cost US$0.16 for them, both of AssemblyAI US$0.36.

```sh
cd tools/madad-bench
python3 recordings.py make $DIR/recordings --round 4                                   # no key
el-secret --env SONIOX_API_KEY=soniox-test-api-key -- \
  python3 recordings.py ask $DIR/recordings soniox-old soniox-new --usd 0.50
el-secret --env ASSEMBLYAI_API_KEY=assemblyai-test-api-key -- \
  python3 recordings.py ask $DIR/recordings assemblyai-old assemblyai-new assemblyai-new-everywhere --usd 1
python3 recordings.py count $DIR/recordings soniox-old soniox-new                      # no key
python3 recordings.py count $DIR/recordings assemblyai-old assemblyai-new
```

**Live words:** `python3 match.py run $DIR --program $CLIP --engines soniox-live,soniox-live-v5 --usd 0.40`, with Soniox's key as in step 3.

The new one may take the old one's place when, in every language alone, it has no more wrong key facts and no fewer right ones, and its speakers and times are
as good. A difference that chance can make is written as one. When it is worse in one language, that language keeps the old model, or waits.

## 8. The engine's own translation

Soniox translates while it hears: one stream, US$0.18 an hour instead of US$0.12. That text is what a customer reads first. 60 lines for each of the six
directions are 27 minutes of sound, about US$0.08.

```sh
cd tools/madad-bench/translations
el-secret --env SONIOX_API_KEY=soniox-test-api-key -- \
  python3 heard.py 4 $DIR/translations.jsonl --usd 0.30
python3 translations.py packets $DIR/translated $DIR/translations.jsonl                # no key
```

Then the judges, as `translations.py` says: two for each packet, a third where they disagree, none of them from the company that translated. The judge sees
what was really said, so a word that was heard wrong counts against the translation too. That is the number a customer would feel.
