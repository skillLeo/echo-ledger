# FLEURS: sentences that native speakers read aloud

Source: FLEURS, Google, CC BY 4.0 (huggingface.co/datasets/google/fleurs). Name it wherever a number from here is shown.
The sound and the sentences never go into git. This page was written before an engine was heard. If a rule changes later, say so beside the table.

**What it is good for: to compare engines. What it is not: proof.** It is calm read speech from encyclopedias and news, not talk, and the engines may have learned from it.
A low number here says nothing about a call. The only real proof is people who talk.

| | Urdu (`ur_pk`) | Arabic (`ar_eg`) | English (`en_us`) |
|---|---|---|---|
| Sentences in the test part, recordings | 230, 299 | 283, 428 | 350, 647 |
| Readers | only women | only women, from Egypt, reading written Arabic: **not the Gulf and no dialect** | women and men, American |
| Sentences with a number in digits | 39 | 44 | 69 |

## What we saw in the texts, and the rule for each

The first four rules change only how something is written (`even` in `fleurs.py`). They count for the sentence and in the same way for what an engine wrote.

1. **Numbers** stand mostly as digits (1990, 34) and sometimes as words (تیرہ, سو). Both are right: the ruler reads "انیس سو نوے" and "1990" as the same number.
   A number with an Urdu comma (19،500) becomes 19,500. Arabic digits with spaces (٢ ٠ ١ ١) become one number.
2. **A number that sticks to a word** (1920کے, 15اگست) gets a space. An ordinal stays as it is (11ویں).
3. **Two signs that are no word go away:** the small one behind a year (1990ء, "AD") and the Arabic stretching sign that some people write as a dash (ـ). Nobody says
   them, and the ruler's reader stops at them.
4. **Signs that nobody sees**, such as marks for the direction of writing, go away. Points, commas, quotation marks and brackets never count.
5. **A sentence is left out** when a sign or a number in it can be read aloud in two ways (3:2, 1000–1300, 29¾ × 24½, km/h), when it has Latin letters in Urdu or Arabic,
   when a number stands there twice, or when it has a name with a year in brackets. The list with the reasons is in `about.json`, beside the sound.
6. **English words** stand in Urdu letters (کمپیوٹر, ویب سائٹ). An engine that writes them in English letters is right too, and so is "ہوگی" for "ہو گی". Both are in the ruler already.
7. **Names** are foreign ones, and there are several good ways to write them in Urdu or Arabic. A name is right when one of the spellings stands on the screen that a person
   wrote down before, or when at least four consonants are the same (`name_stands`). Another word of the sentence is never the name. Names are counted beside the ruler, because its own list has only our names.
8. **Mistakes in the texts stay.** Some Urdu sentences are bad translations or have a wrong letter, and nobody knows if the reader read what is written or what is meant.
   All engines pay the same for it. So a number here is too high for every engine, and only the difference between two engines means something.
9. **What is counted is what stands on the screen:** Hindi letters go through the app's own `devanagari.ts` first, as in the table of the computer voices.
10. **A fact** is a number, price, per cent, time, date, month or day of the week. The ruler's reader finds it, and a person looked at each one ("سو جانا" is to sleep, not a hundred).

## How

```sh
python3 -IB fleurs.py spoken <fleurs> $DIR/ur --lang ur --about about.json --most 200        # the same for ar
python3 tapes.py $DIR/calls --spoken $DIR/ur --talks ur --each 20 --sounds clean,phone      # calls of 20 sentences, clean and like a phone line
python3 live.py soniox $DIR/calls $DIR/answers --plan                                       # the engines, as in README.md
python3 fleurs_count.py $DIR/calls $DIR/answers --rows $DIR/ur/rows.jsonl                   # the frozen ruler, after rules 1 to 4 and 9, and the names
python3 -IB fleurs.py auto <fleurs> $DIR/auto --about about.json --kinds ur,ar,en,sides,changes      # the calls for "Auto": two sides, nobody named a language
```

**Why 200 sentences for each language.** They have about 4,500 words. When one engine has 10 wrong words in 100 and another 7.5, the difference is about 110 words, four times
what chance does with so many sentences. With 4 against 3 it is still more than twice.

**The extra set only for numbers.** The 200 have few numbers (64 facts in Urdu, 69 in Arabic), and somebody had read answers to nearly all of them before the count was frozen. So every
sentence of FLEURS (dev and test) with a number that is in no other call makes a set of its own: 27 in Urdu with 43 facts, 27 in Arabic with 41 (six and three more had no
recording that fits its text). Chosen from the text alone, before an
engine heard one of them. It has only sentences with numbers, so its wrong words say nothing about usual speech. What decides was written down before, too:

- words: all 200, and the 117 whose answers nobody had read, must say the same. The 117 are Urdu only: 83 Urdu sentences had been read. In Arabic all 200 count in both tables, and
  Whisper's answers to four of them had been read before the freeze (F-ar-1730, 1748, 1835, 1976), so nobody may write that Arabic was untouched;
- numbers: all 200, and this extra set, must say the same.

**Added after the first answers were read** (27 December, 23:25). The ten rules above stay as they are, and so does the table that they make. Beside it `fleurs_count.py` can make a
second table that says "milder rules" over its numbers:

- `--after digits`: "2" for "دو" and "11واں" for "گیارہواں" are right. The ruler takes a small number word for no number at all, so an engine that writes digits was punished for a
  number that nobody said. Only the same number at the same place, and nothing inside of a fact. It is mild in both ways: "2" for "the second" and "2nd" for "two" count as right too.
- `--after join`: Arabic numbers that an engine wrote in parts are joined first. No app does this today.
- `--without ids.txt`: the same table without the sentences whose answers somebody had read before this count was frozen. An answer to "which engine" counts only when both tables
  say the same.
- `--still FROM,TO`: the internet line stood still then. Calls of that time give no seconds, but their words count.

**The calls for "Auto".** Five of each kind: only Urdu, only Arabic, only English, one side Urdu and the other English, and one person who changes the language at least three times,
every second time in one breath. Two files for each call, one for each side, on one clock.

- No sentence is said twice. The twin of a sentence in the other language comes only when nothing else is left, and never in the same call.
- One side is always a woman or always a man. Only English has men: they are the other side of the English calls and the English side of the calls with two languages.
- FLEURS names no reader. "One person who changes the language" is in truth women from Pakistan and women from America, equally loud. So the English there has no accent from Pakistan.
- Numbers are not spread evenly: the Urdu calls were made first and have most of the Urdu ones. The calls `sides` 01 to 04 have none at all, and 00 only English ones: they say
  something about words and letters, nothing about numbers. In Arabic every second sentence has a number, as long as there are some.
- While one side speaks, the other one is completely silent. A real line never is.

**Finished recordings: which engine comes first for Arabic** (Hassam's order of 28 December, 01:06). Written on 28 December before Soniox had heard one of these calls as a finished
recording. Read before: Whisper on our own Mac and AssemblyAI's Universal-2 on the read sentences, and both models of AssemblyAI on the computer voice.

- Each engine is asked as our server asks it for a finished recording: AssemblyAI (`assemblyai-2`, what the server takes for Arabic, and `assemblyai-3.7` beside it)
  and Soniox (`soniox_file.py ask soniox-file`). No list of names, one side in one file, no speakers told apart.
- Groq itself is not asked: our test key and the customers' key are one account with 100 questions a day. In its place stands Whisper large-v3 on our own Mac, "same model as Groq, on
  this Mac": the same model, the same language, temperature 0 and no prompt, as `GroqWhisperDriver.php` asks. What can differ: Groq may cut the sound in other pieces, and the numbers
  in its copy of the model may be rounded in another way. So a small difference to Whisper proves nothing about Groq.
- Two columns that are never added up: the 200 read Arabic sentences (women from Egypt, written Arabic), and the 16 calls of the computer voice in Gulf Arabic with English words
  (`ar-en`, the second set of the bench). Neither of them is a person from the Gulf who talks. That stands beside every number.
- An engine takes Groq's place only when the counting program says SWITCH against that Whisper in both columns, by the first rules: 10 of 100 wrong words fewer, not more wrong or lost facts, and no chance.
- When several do: the one with fewer wrong words in both columns. When each wins one column, or when they are less than 10 of 100 apart: fewer wrong facts, then the lower price.
- When the columns do not say the same, it is not decided, and the page says so. Then Groq stays first.
- What our server does behind Whisper (WhisperGuards takes out invented text, a second question when an answer looks broken) is not in the test. So Groq may be a little better in the app.
- Urdu and English in the same way, with the read sentences alone, and only to see: nobody ordered a change there.
