# Madad bench

Measures what matters for the call window: how often a **key fact** (price, percent, number, date, time, weekday, duration,
"not") is wrong on the screen **without a mark**. A wrong fact with a red line or a question is safe. A wrong fact without one is a
*silent mistake*, and that number decides every accuracy gate.

## What it counts

What was said and what stands on the screen are lined up once (`counting.py`), and words and facts are counted in that one line-up. In it every
fact is one word, however it is written: "fifteen percent" and "15%" are the same word. So one price gives one result, and two prices that changed
places are two wrong prices.

| Result | Meaning |
|---|---|
| right | it stands there |
| right, still red | it stands there, but with a red line: right, and nobody can use it yet |
| with a red line | wrong or gone, and a red line stands at that place (safe) |
| **wrong** | **another value stands there and nobody is warned.** A lost "not" is wrong too: the sentence now says the opposite |
| **never said** | **nobody said it, it stands there, and nobody is warned.** An added "not" turns the meaning round like a lost one |
| lost, part lost | nothing stands there, or the value without its unit ("9,000" for "9,000 riyals", "5" for "5 pm") |

Two numbers always stand together: of the facts **without a red line**, how many are right (goal: 99 of 100), and of **all facts that were said**, how
many stand there at all. An engine that writes nothing makes no mistake in the first one and gets 0 in the second one.

- **Behind every percentage: its exact 95% range and the number of facts.** Voices that read the same sentence do not make it more facts.
- The gate ("1 in 100"): 95% sure that at most 1 fact in 100 is wrong and nobody is warned. It opens with 0 wrong at 299 facts, 1 at 473, 2 at 628,
  3 at 773, 4 at 913. "Not proven" is not "nearly passed".
- What was said is known, because we chose the values or a person wrote them down. The reader only finds what stands on the screen, and a mistake of
  the reader is no mistake of the caption: such a fact is right, but "the rules do not understand it".
- A red line covers a fact only where it stands. A grey "Not checked" is no warning.
- English words that a caption writes in Arabic or Urdu letters (invoice, انوائس) are right and have their own number. So are English facts, by what a
  person reads: "ڈیسمبر 19" is December 19, and "سیون ہنڈر ڈالر" is another price than six hundred dollars. A word the reader knows stays what it is:
  تین is three and never ten, منٹ is a minute and never a month.
- One table per language, engine and sound. Never one average across languages.
- `test_counting.py` holds the count itself to account: a perfect engine gets everything right in every way of writing, and three terrible ones
  (a "not" in every line, every price on the wrong thing, nothing at all) never pass the gate.

- Names are key facts too: the people, companies and places of `names.tsv`, all invented. Six in ten stand on the list a user would write before the
  call (`MADAD_NAMES`), the others do not, because nobody lists every name; each group has its own row. A name is right in every spelling people use
  for it (the table holds them), also in the other letters. Another word at its place is a wrong name, and so is a name that nobody said.

Not counted yet: two people talking at once. A round does not count translations. People or judges read them, see `translations/`: `heard.py` lets an
engine translate lines of a round while it hears them, as in a call, and `translations.py` makes the judges' packets and the numbers.

## Layers of test sound

1. **Computer voices** (this folder, runs every night): the reading lists and the sound-alike pairs (7/9, 15/50, 60/7…) spoken by
   licence-checked voices, then made worse: phone (8 kHz G.711), WhatsApp (Opus 16 kbit/s), street and office noise (10 dB),
   2% lost packets, a second voice at the same time. **Good for finding bugs, never for a claim**: computer voices are easier than people.
2. **People reading** the same lists on their own phones, with written permission.
3. **Real calls** played by two people with planned price changes.

Sound of people never goes into this repository: codes instead of names, encrypted storage, a delete date.
30% of speakers are locked from the first day and are opened only for a release decision.

## Run

```
export MADAD_STARTER=<folder with key_facts.py, score.py, data/, reading/>
export MADAD_BENCH_WORK=<folder outside the repository for sound, runs and logs>
python3 build.py                 # sentences + hand facts; checks the reader against every true sentence
python3 speak.py espeak          # computer voices, Urdu and English (also: piper --lang en)
python3 degrade.py               # phone, whatsapp, street, office, loss2, overlap

python3 bench.py --lang ur --path full --ear1 A --ear2 B --others C,D     # the whole way: the number that counts
python3 bench.py --lang ar,ur,en --engines A,B                            # every engine alone, clip by clip
python3 compare.py runs/<one>/table.json runs/<two>/table.json            # the same command twice: within 1 point

./run_layer1.sh                  # all of it; ./install_nightly.sh runs it at 03:30
python3 -m unittest test_counting test_bench test_path test_real_way test_assemblyai_check      # tests of the bench itself
python3 -m unittest test_names                                            # in a run of its own: the rules read the list of names at their start
```

A round, with sentences nobody has heard before:

```
python3 round.py 7 --rules <commit> --ear2 B --changed "what changed since the last round" --book ROUNDS.md
python3 round.py 7 --rules <commit> --ear2 B --fresh                      # hears everything again: twice the same command, twice the same table
python3 round.py 7 --rules <commit> --ear2 B --talks ar,ur                # a look at these kinds of talk as soon as they are heard; the whole round follows
python3 round.py 7 --rules <commit> --count runs/<folder>                 # counts a finished run again, after the count itself was mended
python3 round.py 7 --rules <commit> --way <commit> --ear2 B               # every line through the product's own code of that commit: the number that counts
python3 one_model.py python3 early.py 7 A                                 # hears the clips of round 7 that are spoken already
```

`bench.py` writes a folder with `table.md` (to read), `table.json` (to compare), `rows.jsonl`, `manifest.json` and, for the whole way, the
messages of every call. Useful switches: `--sound clean,phone`, `--voices`, `--lines 20`, `--minutes 10` (stops, and the same command goes on
later), `--usd 1` (stops when paid engines have cost that much), `--fresh --out runs/<name>` (asks everything again).

A large model waits for its turn by itself: an engine of this computer (`nominal_ms`) takes the turn when it has something new to hear, and only
then. Start other programs that load one, such as the voices or `same_words.py`, with `python3 one_model.py <command>`.

Counting again needs no engine. When every answer is kept, none is started: no key, no money, no turn. That holds as long as the engine's command
and its program are the same. Another program is started once, to hear which settings it has now.

An engine that fails three times in a row gets a clip that it has answered before. If it fails there too, the engine is down and the run stops; if
not, those clips are the trouble, they count as failed, and the run goes on.

## A round

A rule that was made for a sentence is right for that sentence. So every round brings new ones: `new_sentences.py` fills the frames in `frames/`
with new values (the number of the round is the seed), `round_sound.py` lets the voices take turns, `bench.py` plays the whole way with the rules of
one commit (`rules.py` builds them), and `round.py` writes one table for each kind of talk (Arabic, Urdu, English, Urdu with English, Arabic with
English), the five mistakes that cost a user most, and one line for the book.

- Only the first hearing counts. The same number again with other rules takes seconds, needs no key and shows only whether something got worse.
- New values in known frames still flatter the rules, because whoever builds them has seen the frames. `MADAD_LOCKED` names a folder with frames that
  no builder has seen. They have their own tables, and their sentences never leave `locked.json`.
- `python3 new_sentences.py 3 --each 50 --names` makes a round only of sentences that hold a name. Then `round.py 3 ...` as always.
- `python3 new_sentences.py 4 --each 150 --since 4` takes only wording that is new since round 4: in frames/ it stands under "# round 4". New values in a
  known sentence show less than a new sentence. Round 4 brings limits ("not more than", "at least"), "nobody", "without", "neither ... nor", today and
  tomorrow, and months. A new frame has to pass two looks before its round: a reader of the true text finds exactly its facts, or we know why
  not, and an engine that writes everything right gets everything right.
- Two prices in two coins in one sentence have a line of their own: when they change places, every number and every coin is still there.
- `python3 read_check.py 1000 --start 7` asks the rules alone, without sound: do they read what was said, in words and in digits, do two right ears
  agree, does a wrong one get a red line, and the same for translations we wrote ourselves. It tests the rules, never an engine or a translator.
- The voices are programs of their own, named in `voices.json` in the work folder:
  `{"supertonic": {"cmd": [python, "voice_supertonic.py", model folder], "jobs": 2}, "matcha": {"cmd": [python, "voice_matcha.py", model folder, vocoder folder]}}`
  On a busy computer more jobs with one thread each (`MADAD_VOICE_THREADS=1`) are three times as fast as few jobs with four.

## The whole way

A user never sees an engine, only what is left on the screen at the end. So the bench plays a *tape*: the sentences of one voice as the other
side of a call, with pauses. `path_full.py` does with it what the app does: ear 1 writes, ear 2 hears the finished line again, the shared rules
compare, listen again up to three times, and ask where nobody knows. It gives the messages of the call record
contract (one line, one record), and `record.py` takes from it what stands on the screen at the end. The relay, the app or a saved call can take the
place of `path_full.py` without a change in the count.

- `path_full.py` is a model of the app, and a model can be kinder or harder than the app. `round.py --way <commit>` leaves it out: `real_way.py` builds
  the app's record (`services/madad-record`) and the relay that hears a line again (`services/assist-relay`) of that commit, and only the engines
  pretend: they say what was kept of the real ones. A goal is met only with a number that was made this way. The model stays for ideas that the
  product does not have yet.
- A question ("15% or 50%?") counts as a red line, never as right. What is wrong under a grey "Not checked" counts as wrong, and has its own row.
- Time is counted, not waited for: an engine's measured milliseconds move a clock. Engines on this computer count with a fixed time, because how
  fast they are beside other work says nothing about the product. Every row that rests on such a time says "assumed".
- A tape is full of prices, a real call is not: "red lines a minute" of a tape is for comparing two runs, not for the limit of 2 a minute.

## Real calls

`layer3.py` takes a call with two sides in, makes the sheets for two natives, counts it and says when it has to be deleted; the commands stand at its top.
Two things decide what the table is worth, and where the sound goes:

- **Talk that the cut missed.** Quiet talk can end up without a line, and then no engine is asked about it. So every sheet ends with a few empty rows:
  the natives hear the whole call and write down the time, who speaks and the words. The table and the page say how many such places there are. They are
  in no percentage. A "-" under "The words" says that there are none. When nobody filled this in, the page says that such talk is not in the numbers.
  A row that is filled in without its label (W1, C1) has no place and is left out: the page says how many. Write the label and take the sheet in again.
- **Who may get the sound.** `take --companies Soniox,Microsoft` writes into the call's file what the permission allows. Without it, and in old files, the
  sound stays on this computer. `count` asks this for every call before the first one is heard, and refuses an engine that would send the sound
  anywhere else. Which engine runs where stands in `ears.json`: with `nominal_ms` it runs on this computer, any other needs `"company": "Soniox"`,
  or it gets no call at all.

## An ear

Every engine is a program that reads one question a line and writes one answer a line (JSON, see the top of `ears.py`), so a local model, a
cloud engine and a stand-in for tests all run the same way. Add one in `ears.json` in the work folder:

```json
{"my-engine": {"cmd": ["python3", "~/ears/my_engine.py"], "nominal_ms": 500}}
```

`nominal_ms` only for engines on this computer. A cloud engine has none, may have `"jobs": 4`, gives `cost_usd` with every answer, and gets its
key from the environment: never from a file here. A local model that can hear several clips side by side has `"together": 8`: on a busy computer that
is much faster. It must write the same words as when it hears them one by one: `python3 one_model.py python3 same_words.py 2 <engine>` proves it.

Needs ffmpeg, opus-tools (`opusenc`, `opusdec`), espeak-ng, Python 3.12 with numpy and mlx-whisper (Apple silicon).
A run that was stopped goes on where it stopped. A voice nobody could understand is not used (eSpeak's Arabic drops the short vowels),
and every voice also has its own row, because a mistake of the voice is not a mistake of the ear.

`recordings.py` sets a vendor's old model beside its new one, for finished recordings: made-up recordings with two or three voices, the server's own
requests, and a table with key facts, words, speakers and times. The commands stand in [match/KEYS-DAY.md](match/KEYS-DAY.md), section 7.

`assemblyai_check.py` asks AssemblyAI one question with a real test key: does a request for a recording take `disfluencies: false`, and what becomes of
"um" and "uh"? Six short requests, less than one US cent, every transcript deleted right away.

Every run keeps its date, engine, model revision, settings, tool versions and money in `manifest.json`, so a run next month can be
compared with this one. Voices and noise: see [LICENCES.md](LICENCES.md).
