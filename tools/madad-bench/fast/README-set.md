# The test set of fast and swallowed talk

Natural quick speech of real people in English, Urdu and Arabic, cut into pieces of 5 to 30 seconds with a true text that people wrote.
The sound, the texts and the lists never go into this repository. They are made again on a computer from open recordings, as told here.

## Where the sound comes from

| Language | Recordings | Licence | Note |
|---|---|---|---|
| English | AMI Meeting Corpus, meetings EN2001b, EN2001d, EN2002c, EN2009c; for more numbers six meetings with a scenario and ten others (their names stand in `make_en.py` beside the lists) | CC BY 4.0 | words with times were written by people |
| Urdu | IndicVoices (AI4Bharat), the open archive `v1_Urdu_train.tgz` that its public page names; only free talk and conversations | CC BY 4.0 | speakers from India |
| Arabic | MASC, test part (and the Gulf speakers of its dev part) | CC BY 4.0 for the work of its authors | collected from YouTube; the rights of the videos are not addressed, so it is for measuring inside the company only and is never shared or shipped |
| Noise | DEMAND, street and office | CC BY-SA 3.0 | its page also has a field that says CC BY 4.0; we keep to the stricter one |

Nothing here needs a sign-in. Do not look up who speaks.

## How a piece is chosen

1. A piece is one speaker, begins and ends in a pause, and keeps up to 300 ms of that pause on both sides.
2. Speed is counted in vowel sounds a second while the person speaks (pauses over 0.3 s taken out). Arabic is written without short vowels, so there it is letters a second.
3. `fast` is the fastest third of about 90 minutes. `normal` is 15 minutes from the middle third, drawn by a fixed dice.
4. `fast-facts` are more pieces with the same speed that have a number or a date in the true text. They count only for numbers, dates, names and "not".
5. `pairs` are the pieces with a rare word of a dangerous pair, such as fifteen / fifty or can / can't. They count only for the pairs.
6. Changed copies of ten minutes of `fast`: quiet word ends, first or last sound cut, a second person, noise, phone sound. Copies that are only played faster are an extra test and never count as fast talk.
7. No piece is chosen or left out because of what an engine heard, with one exception: the changed copies in Arabic are drawn only from captions that two free engines found to be word for word.

The reader of the app marks the numbers, dates and "not" in the true text. In quick talk it is wrong now and then, so these marks were read again one by one:
all of them in Urdu and Arabic, the numbers and dates in English. A wrong mark is taken out for everybody (the newest `eye` file beside the lists), and no value is written in by hand.
Nobody whose own language is Urdu or Arabic has read them yet.

A list that was handed over never changes under its name. A new state gets a new name (`-v2`, `-v3`), and no piece changes its text, its sound or its half. Saved answers are matched by the id and the checksum of the sound.

Every piece belongs to one of two halves, `learn` or `locked`: by whole speakers in English and Urdu, by whole videos in Arabic. Look at the texts and mistakes of `learn` as much as you like.
Of `locked` only the totals are looked at, in the first and in the last measurement, and nobody changes anything because of it.

## What to know before you believe a number

- English: colleagues in meetings. Urdu: India, not Pakistan. Arabic: many countries, very few speakers from the Gulf.
- One man in the English meetings and at least three people in the Arabic videos are in both halves. So the Arabic locked half is a little easier than it should be, and the Gulf pieces are judged as a whole, never by halves.
- Names and who-does-what are marked by a program and were only read in samples.
- The numbers of speakers and videos in the lists can be turned back by anybody who has the recordings. Keep the lists private too.
- Arabic captions sometimes tidy up what was said. A piece whose caption is not word for word is marked `caption only` and never counts for wrong or missing words.
- The engines may have learnt from these open recordings.
