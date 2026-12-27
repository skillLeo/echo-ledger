# Which engine hears best, each language alone

The same calls for every engine, at the speed of speech, one table for each kind of talk: Arabic, Urdu, English, Urdu with English, Arabic with English.
Only measuring: nothing here is part of the app. Words, facts and the rule for a switch are those of the bench one folder up.

```sh
export MADAD_STARTER=<folder with key_facts.py>  MADAD_BENCH_WORK=<the bench's folder, with its rounds and its sound>
export MADAD_RULES=$(python3 ../rules.py <commit>)          # the rules of the app read the facts
python3 tapes.py $DIR/calls                                   # 80 calls, 175 minutes, 1750 different sentences of rounds 5 and 6, clean / phone / street / two voices at once
python3 live.py soniox $DIR/calls $DIR/answers --plan         # asks nobody: how many calls, minutes, dollars
el-secret --env SONIOX_API_KEY=soniox-test-api-key -- python3 live.py soniox $DIR/calls $DIR/answers --usd 0.38
python3 count.py $DIR/calls $DIR/answers --out table.md
python3 finished.py whisper $DIR/calls $DIR/finished --plan   # the engines for finished calls: the same calls, each sent whole
python3 tapes.py $DIR/second --rounds 007,008,002 --talks ur --voice matcha      # Urdu: only the voice that learned from Urdu speakers, see below
python3 gaps.py make $DIR/gaps                                # three small tests for finished calls: years and long numbers, speakers, a list of names
python3 -m unittest test_live test_finished test_tables test_gaps test_change    # pretend engines: no key, no internet, no money
```

- **Many sentences in one stream**, about 22 with pauses of 1.3 to 2.1 seconds, never one stream for one sentence: so it is in a call, some accounts may open only a few
  streams a minute, and a list of names is paid again in each of them.
- **Settings are the app's.** `assemblyai-now` is exactly what the captions of a customer ask for today. Where an engine has more than one good setting, it is chosen on
  other calls (round 4), never on those of the table.
- **Switch** only with at least 10% fewer wrong words, not more wrong facts, not fewer facts that are right, and in 95 of 100 draws of the sentences.
- **The cut between two sentences.** An answer has no sentences of ours, only words with a time, and `assemblyai-stt-3-7-realtime` spreads the words of a turn evenly over it,
  so the clock alone gives a word to the wrong neighbour. `cuts` in `live.py` moves the cut, never a word, to where both sentences fit. Checked on 350 sentences of an engine
  with real word times: 2 changed. With the even ones the wrong words went from 45 to 1. **This and count.py stay as they are.** If they have to change, the sound that showed
  why may no longer decide between two engines: take sentences that nobody has heard.
- **Urdu needs an Urdu voice.** `supertonic` reads Urdu from Hindi letters, as somebody from India would: nothing that was measured with it is proven. So Urdu calls are made with
  `--voice matcha`, a computer voice that learned from Urdu, or with `--spoken <folder>` from voices of people from Pakistan. Nobody of ours speaks Urdu with English, so that waits
  for them. The voice is not the only reason for Hindi letters: `assemblyai-stt-3-7-realtime`, `gpt-live-transcribe` and `gpt-realtime-whisper` write many of them for `matcha` too,
  with Urdu named as the language.
- A person reads a sample of the mistakes of each engine (`--look`) before a table counts: a way to write that our reader does not know is no mistake of the engine.

## What was heard before

Rounds 5 and 6 are open: our rules for numbers, dates and names were repaired with what **Soniox v6** and **Whisper** wrote for them. No other engine here has heard them.
So our reader knows the spelling of Soniox and Whisper best, and any doubt goes against the new engines, not for them. The voices are computer voices: **not yet checked with
real people.** Locked sentences are never taken.

## The engines, from their makers' own pages, read on 27 December 2026

Live. All of them name Arabic and Urdu, but none of the general ones says anything about Gulf Arabic. Prices without tax, for one hour.

| Engine (exact name) | Price | Mixed with English | Limits | Does it keep or learn from the sound? | Pages |
|---|---|---|---|---|---|
| Soniox `stt-rt-v6` | $0.12, with translation $0.18; a list of names is paid again in every stream | yes, with language hints | 10 streams at once, 300 minutes each | keeps nothing of live sound, never learns from it | soniox.com/pricing · docs.soniox.com/stt/rt/limits-and-quotas · /security-and-privacy |
| AssemblyAI `assemblyai-stt-3-7-realtime` | $0.30 while the stream is open | yes, without naming a language | free account: 5 new streams a minute; paid: 200 | learns from it, unless it goes to its European servers or a paid account switches that off (Data Controls); then it keeps nothing | assemblyai.com/docs/streaming · /docs/data-retention-and-model-training |
| AssemblyAI `universal-3-6-pro` | $0.45 | yes | the same | the same | the same |
| OpenAI `gpt-live-transcribe` | $1.02 | yes, with a list of languages | not on the free tier | does not learn; may keep it 30 days to look for misuse | developers.openai.com/api/docs/models/gpt-live-transcribe · /guides/your-data |
| OpenAI `gpt-realtime-whisper` | $1.02 | one language | the same | the same | the same |
| Microsoft `MAI-Transcribe-2-Streaming` (preview, not for customers yet) | $0.54 until 31 December 2026 | yes, without naming a language | one hour a stream; Central US, Sweden Central, Southeast Asia | keeps no live sound | ai.azure.com/catalog/models/MAI-Transcribe-2-Streaming · learn.microsoft.com, mai-transcribe-2-streaming-realtime |
| ElevenLabs `scribe_v3_live` | $0.22 | yes, `multilang_mode` | 6 to 45 streams at once, by plan | learns from it, unless switched off (Terms and Privacy, Data use); keeping nothing is for large customers only | elevenlabs.io/docs/overview/models · /pricing/api · /privacy-policy |
| Munsit `munsit`, `munsit-en-ar` (Arabic only; made for the dialects) | $0.30: 100 credits a minute, seen in its own bills | `munsit-en-ar` | 5 streams for a key, at the speed of speech | keeps the sound and the text of files until they are deleted, says nothing about live sound; own addresses for the Emirates and Saudi Arabia: computer voices only | docs.munsit.com/speech-to-text/streaming · /transcribe#audio-retention · munsit.com/pricing |

Finished calls.

| Engine | Price | Good to know | Pages |
|---|---|---|---|
| ElevenLabs `scribe_v3`, `scribe_v2` | $0.20 | the language is always named: left alone it wrote Urdu in Hindi letters in a public test | elevenlabs.io/docs/api-reference/speech-to-text/convert |
| Groq `whisper-large-v3` | $0.111 | keeps nothing by default; free plan: 100 calls and 2 hours of sound a day, 30 minutes an hour | console.groq.com/docs/speech-to-text · /docs/rate-limits · /docs/your-data |
| AssemblyAI `assemblyai-stt-3-7` | $0.21 | in Europe `api.eu.assemblyai.com`, where sound is not used to learn from | assemblyai.com/docs/pre-recorded-audio/select-the-speech-model · /select-the-region |
| AssemblyAI `universal-3-5-pro` | $0.21 | **its maker switches it off on 1 March 2027**, and then sends such a call to 3.7 by itself | assemblyai.com/docs/getting-started/model-versions-and-deprecations |
| AssemblyAI `universal-2` | $0.15 | what the app's server asks this maker for when a customer chose Arabic or Urdu, always together with English; no end date | the same |
| Microsoft `MAI-Transcribe-2.5` | not looked up: the plan takes $0.54, the price of the live one | 65 languages, 9 regions | learn.microsoft.com, mai-transcribe |

## A customer whose language is Auto

Our server names no language to Universal-3.6 Pro then, and to Soniox English, Urdu and Arabic only as a hint. `live.py` asks in the same way with `--choice auto`; `--choice server` is
Soniox as the server asks it when a language was chosen. Without a choice Soniox is asked as Madad asks: only the language and English.

`change.py` is the other way for Auto: Universal hears first, and Soniox takes over in the running call when Urdu is noticed. It opens a real stream to Soniox at that moment, with or without the
last seconds of sound, and counts what was lost at the change. No app does this today. Its table counts what stands on the screen, after the app's own conversion of Hindi letters.

```
python3 live.py assemblyai-now <calls> <answers> --choice notice --usd 1.00      # as on Auto, and it says which language it heard
python3 change.py notice <calls> <answers>                                       # free: how fast each rule notices Urdu, and how often by mistake
python3 change.py run <calls> <answers> --rule letters2 --keep turn --usd 0.20
python3 change.py count <calls> <answers> --ways assemblyai-now-notice,soniox-auto,changed-letters2-turn
```

What was heard on 27 and 28 December 2026, with people who read aloud (FLEURS, Google, CC BY 4.0: calm and clear, for Urdu and Arabic only women, the Arabic from Egypt): 50 sides of calls,
154 minutes, each engine on Auto. Wrong words in 100:

| call | spoken | Universal-3.6 Pro, today | Soniox for everybody | change to Soniox when Urdu is noticed, last sentence kept |
|---|---|---|---|---|
| only English | English | 2.7 | 4.0 | 2.7 |
| only Urdu | Urdu | 14.1 | 11.4 | 11.1 |
| only Arabic | Arabic | 8.3 | 3.2 | 8.3 |
| each side its own language | English | 2.4 | 4.6 | 2.4 |
| each side its own language | Urdu | 11.1 | 9.1 | 8.8 |
| one person speaks both | English | 21.2 | 4.4 | 4.4 |
| one person speaks both | Urdu | 13.9 | 7.3 | 7.0 |

`letters2` noticed Urdu in 25 of 25 sides, after 2.7 s on a calm line, and changed none of the 25 others. With the last sentence kept no more words were gone at the change than with Soniox alone;
without it 17 in place of 7. The first new word came 2.9 s after Urdu was noticed. The Urdu numbers are too few to decide anything about numbers: 9 of 60 wrong with both.
An English call with only a few Urdu words was not tried, and no app was: this program made the change.

With the computer voices the same rule changed 1 of 16 Arabic calls by mistake.

A long silence in a call is no broken line: only after the end of the sound an engine gets 45 seconds (`WAIT_S` in `live.py`) for its last answer. Until 28 December the 45 seconds counted in the
middle of a call too, and one call with 46 seconds of silence was given up seven times.
