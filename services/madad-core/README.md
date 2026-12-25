# madad-core

The part of Madad that decides whether a caption line can be trusted. It reads the key facts of a line (prices,
percents, numbers, how long, times, dates, weekdays, prayer times, codes and every "not"), finds the names of the call,
compares what two speech engines heard, and decides what the window shows when a line settles. Languages: Arabic
(standard and Gulf), Urdu, Roman Urdu and English.

It only reads. It never changes a word that was heard. It uses no language model, no network and no clock, and it
writes nothing to a log.

## Modules

| Module | What it does |
|---|---|
| `key_facts` | Reads the facts of a line (`read`), reads a short yes/no answer (`answer`), tells "kal" apart by its verb (`which_day`), and finds text in the wrong letters (`wrong_script`). |
| `compare` | Lines up two readings of the same sound word by word (`two_ears`), and compares a line with its translation, where a fact counts wherever it stands (`translation`). A fact that only one of them has is a doubt: a lost "not" most of all. Tells which two readings sound alike (`sound_alike`). |
| `names` | The names of this call: found by their sounds (Khalid, Khaled and خالد are one name), written the way the list writes them (on the screen only), and compared between the two ears. The list never decides what was said. |
| `settle` | The moment a line settles: which ear's words are shown, which facts get a red line, a quiet second listen, or are clear at once, where each of them stands in the shown line, and every place where the screen writes something in another way than the ear did (`changes`: the names of the list, coins, a "not" that was glued to a name). |
| `listen_again` | The listen-again loop for one doubt: a longer clip, an engine of another family, then a judge; two different engines must agree. |
| `caption_line` | A calm caption line: words change in place, never jump. |
| `difflib` | Python's `SequenceMatcher` (no junk, no auto-junk), so word alignment is the same in every reader. |
| `text`, `value` | Letters, digits and folding (spelling forms and marks do not count); numbers that compare like the reference (7000 = 7000.0). |

## The tables

`data/` holds the word lists and the shared test tables. The tables are the truth and this crate is the reference; the
PHP reader follows it (it keeps a byte-identical copy of the files, checked by a test). Every new mistake becomes a new
case in a table first; then every reader is fixed until all cases pass. All sentences are invented: never add words from
a real call.

## Rules the code keeps

- Positions count characters (Unicode code points). Convert to UTF-16 only at the border (`text::utf16_offset`).
- A number never equals a text, and `7000` equals `7000.0`.
- No regular expressions: each pattern is written out by hand, alternatives tried in order.
- A line that cannot be read is skipped. Nothing here panics on any input.
- No word, name or number of a call goes into a log, a panic message or an error.
- Never put a price, a number or a date into an engine's names list or hint, and never use the price in a person's file
  as a vote: the price someone says now is the one that matters.

## Tests

```sh
cargo test --locked                          # every table and unit test
cargo clippy --locked --all-targets -- -D warnings
cargo test --release --test speed -- --ignored --nocapture   # budget: under 1 ms a line, 100 names on the list
```
