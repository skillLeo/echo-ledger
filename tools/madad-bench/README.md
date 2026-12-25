# Madad bench

Measures what matters for the call window: how often a **key fact** (price, percent, number, date, time, weekday, duration,
"not") is wrong on the screen **without a mark**. A wrong fact with a red line or a question is safe. A wrong fact without one is a
*silent mistake*, and that number decides every accuracy gate.

## What it counts

For every key fact that was really said:

| Result | Meaning |
|---|---|
| right | the screen shows it |
| marked | wrong on the screen, but with a red line or a question (safe) |
| missing | not on the screen at all |
| **silent** | **wrong on the screen and no mark** |
| invented | on the screen, but nobody said it |

- The true facts come from hand-written tables, never from the reader that is being judged. If the reader misreads a true sentence,
  the run lists it instead of quietly dropping the fact.
- A mark covers a fact only where it is (`[start, end]` in the shown text). A red line somewhere else never makes a silent mistake safe.
- The 1-in-100 line: 95% sure that at most 1 key fact in 100 is silent and wrong. It needs at least 300 facts (0 allowed),
  500 (1), 800 (3), 1,000 (4). It is checked on the exact number, never on a rounded one.
- One table per language, engine and sound condition. Never one average across languages.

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
python3 hear.py --engine whisper-large-v3-mlx --out runs/<name>
python3 bench_score.py --json runs/<name>/table.json runs/<name>/rows.jsonl
python3 compare.py runs/<A>/table.json runs/<B>/table.json    # same command twice: within 1 point
./run_layer1.sh                  # all of it; ./install_nightly.sh runs it at 03:30
python3 -m unittest test_bench   # tests of the bench itself
```

Needs ffmpeg, opus-tools (`opusenc`, `opusdec`), espeak-ng, Python 3.12 with numpy and mlx-whisper (Apple silicon).
A run that was stopped goes on where it stopped. A voice nobody could understand is not used (eSpeak's Arabic drops the short vowels),
and every voice also has its own row, because a mistake of the voice is not a mistake of the ear.

Every run keeps its date, engine, model revision, settings, tool versions and money in `manifest.json`, so a run next month can be
compared with this one. Voices and noise: see [LICENCES.md](LICENCES.md).
