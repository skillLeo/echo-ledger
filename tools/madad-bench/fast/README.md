# Fast and swallowed talk, measured

What each ear writes alone, what Madad shows in the end, and which mistakes stand there without a mark.

    python3 measure.py table <set.jsonl> ... --out <folder>

makes the whole table again from the kept answers. It asks nobody and costs nothing. A judgement is kept too (`judged.sqlite`), so only what changed is judged again:
seconds, and a few minutes when the counter itself changed. **It reads only the half `learn`.** `--locked "<why>"` opens the locked half as well, once, at the end of a
card; date and reason go into `locked-opened.txt`. All other steps are at the top of `measure.py`.

## The files it writes

| file | what it is |
|---|---|
| `table.md` | for each language and kind of talk: wrong words in 100 (another word, missing, added), and numbers, dates, names, "not", who does what: wrong or lost **without a mark**, with a mark, only "not checked"; the dangerous pairs one by one |
| `table.json` | the same as numbers |
| `counts.json` | the numbers of each single piece, no words: for `compare` |
| `places-learn.jsonl` | every mistake of the half `learn` with its line. Nothing of the half `locked` is ever written there |

## What is kept, in `$FAST`

| file | what it is |
|---|---|
| `answers/<ear>.jsonl` | one line for each piece: `id`, `sha` of the sound, `clip` (own or longer), `text`, `words` with `start_ms`, `end_ms` (0 = the first sound of the talk for the live ears, the start of the clip for the others) and `conf`, `ms` until it was there |
| `live/<ear>/` | everything a live ear sent, so it can be read again without paying |
| `played.jsonl` | what stood on the screen after a piece went through the product's relay and record, with the marks |
| `wanted.jsonl` | longer clips that Madad asked for and nobody has heard yet |

An answer is never paid twice. When the sound of a piece changes, its old answer is refused.

## To measure a change

- **Another ear or another way to ask it:** a new name in `FAMILY`, its answers in `answers/<name>.jsonl`, then `table`.
- **A change in the relay or the record:** build it with `../real_way.py <commit>`, set `MADAD_WAY` to the program, then `play` and `table`. `play` knows which program made a line and plays it again for another one.
- **Better or worse?** `python3 measure.py compare <folder before> <folder after>` puts two `--out` folders beside each other. Make the second table with `--places <folder before>` (and with `--shown <lines>` for a rule that is
  not built in yet: a file with id, sha, text, red, grey, state for each piece), so that both are counted against the same true text. Both tables must come from the same lists and the same version of the
  counter, else `compare` stops. With fewer than five speakers it says "cannot be said"; Gulf is compared as a whole, never by halves. It says "better" or "worse" only when 95 of 100
  draws say so. Look at the row of the lines that are not checked too: when more lines leave the count, fewer mistakes are no progress.
- **A change of the sound before the ears:** a new set with new ids or shas, and all steps again.

## How it counts

`judge.py`, `same.py`, `same_name.py` and `same_number.py` carry out the rule that was frozen before an engine heard a piece.

- **A mark** counts only if it touches the wrong place. Of a fact with two wrong parts both need one. A grey place ("not checked") inside a line that Madad did
  check is no mark: its mistake counts as without a mark, and the number is told beside it.
- **Needless marks:** red marks on lines that are wholly right, in 100 such lines. Beside it stands how many words red touches and how many of them are right, so a
  mark over half a line is seen too.
- **A line that Madad itself calls not checked:** its words count, for they stand on the screen; its facts do not count, and the number of such lines has its own column.
  Below the table stands the share with them, and what each ear alone does on the lines Madad checked. A share gets smaller when bad lines leave it, and that is no progress.
- **No answer** has its own column and counts for nothing else. Urdu in Hindi letters is no answer, as in the product: the relay throws it away and asks the next ear.
  When an ear has no answer to some pieces, a line below the table compares all ears on the pieces where each of them has one.
- **Where the true text is wrong:** when three companies wrote the same other word at a place, it is taken out for all. This looks at every ear that is kept, also at
  those that `--ears` hides. A word that three ears all left out stays in the count: swallowed words are what is measured here.
  `eye-v2.json` beside the set names places where the app's reader reads the true text wrong: no fact there, for anybody.
- **Arabic words** count only in pieces with the mark `word for word`; a set without marks counts none.
- **Ranges** come from drawing the speakers and recordings again 10,000 times. With no mistake in N the range goes up to 3 in N.

A number may be compared only between ears that heard the same pieces: the table counts only the pieces that every ear in it has heard.

## What it does not show

- No sound judge: they are shut in the product today, so none is played.
- The ears are asked without names, as in a call where nobody has saved any.
- Whisper large-v3 runs on this computer in the place of the same model at a company. Its times say nothing about that company.
- Each piece is a call of its own. Many lines at the same moment, and what an ear learns from the lines before, are not in it.

## Tests

    python3 -m unittest test_fast test_measure

With `MADAD_WAY` they also go through the product's own relay and record.
