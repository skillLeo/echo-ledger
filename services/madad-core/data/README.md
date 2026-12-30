# Shared tables for key facts, names and the listen-again loop

This folder is the one copy of the word lists and test tables. The tables are the truth. The Rust crate
(`services/madad-core`) is the reference; the PHP reader follows it with a byte-identical copy in
`web/resources/madad/data/`, checked by a test. The first reader, in Python, is frozen: it is no reference any more.

| File | What it holds |
|---|---|
| `number_words.json` | number words, units, days, prayer times, "not" words, numbers that sound alike |
| `key_facts.json` | cases for reading facts, comparing two readings, readings that sound alike, yes/no answers, "kal", wrong script |
| `short_answers.json` | short answers that hold a yes word and a no word: the sure ones, and rows that every reader of an answer is held to (`yes`, `no` or `ask`; `ask` never counts as a yes) |
| `number_forms.json` | every way to say a number, and what the reader makes of each with perfect ears: `right`, `asks` or `nothing`, never `lost` or `wrong`. Made by `tools/madad-bench/number_forms.py write`, never by hand |
| `translation_cases.json` | a line and its translation, and the key facts that are not the same in both |
| `names.json` | a names list and cases for finding, writing and comparing names |
| `settle.json` | cases for the moment a line settles (ear 1 and ear 2), some with every fact and its place in the shown line, or with the words of the other ear for its button (`other`) |
| `listen_again.json` | cases for the listen-again loop |
| `caption_lines.json` | cases for a calm caption line |
| `hint_terms.json` | what of a word hint may go to a speech engine (read by `madad-engines` and by web) |
| `agreed_page.json` | cases for the page after a call: money, days, fingerprints, the lock of its link, and whole lives of a page from the first press to the last |
| `page_words.json` | words for that page: money, weekdays and months in each language, and what no page may say (`never_on_a_page`) |

The two tables of the page have their reference in PHP (`web/app/Services/Madad/Agreed`), and a page is the same in every
language only when its fingerprint is: `page_fingerprints` holds the known ones.

Rules: never change a word list by hand in another place. A word belongs in `number_words.json`, not in the code of one
reader. Every new mistake becomes a new case here first, then every reader is fixed until all cases pass: the Rust crate
first, PHP after it. All sentences are invented; never add words from a real call.

## Lists that need a word

In `number_words.json`:

| List | What it is for |
|---|---|
| `other_words` | everyday words that look like a number word when they are written without their marks (اسے is no 80). Compared as they are written, not folded |
| `numbers.<language>.like_no_number` | words that stand in front of a thousand and are no lost number (قیمت ہزار روپے is 1,000). A word that an engine could write for a number stays out: its thousand is unread, never 1,000 |
| `numbers.<language>.cut_not_first` | words that are no first piece of a number word that was cut in two (اکی آون ہزار is 51,000) |
| `numbers.<language>.cut_end` | the second piece of a number word that was cut in two (تری سٹھ is 63) |
| `numbers.<language>.before_scale` | read as a number only in front of a hundred or a thousand: خمست آلاف, ڈیر لاکھ |
| `numbers.<language>.scale_after` | a thousand only behind a number: أحد عشر ألفا. ألفا alone is a company, and پچیس زار is پچیس ہزار as an engine wrote it: زار alone is another word |
| `numbers.<language>.scale_plural` | آلاف, ہزاروں, "thousands": with no number in front nobody said how many |
| `numbers.ar.own_number` | room, package, floor, day, month, instalment: a number behind such a word belongs to it, so باقة 8، 40,000 is no 48,000. Open: ones before the thousands without a comma, "8 و60 ألف", stay two numbers in every line, because the 8 may be a day or a count |
| `hint_words` | what never goes to a speech engine as a name: days, months, prices, money and number words. `lists` and `numbers` take the lists above whole, so a new day or number word belongs there; `words` holds only what no list has, `ordinal_end` more endings for the ordinals of Urdu, which are built from their numbers, `stays` other words that look like one of them (مي is a name, مے the month), `no_name` units that are no name when nothing else is left ("kg"). `numbers` says which lists each language has. With one of all these lists missing or empty the server gives no engine a name (one line in its log says so), and the relay does not start |
| `as_heard` | English words as an engine writes them in Urdu or Arabic letters (ٹھرسڈے, ديرهمس), read as the usual word. `(a|b|)` stands for one of these letters or none. No spelling may be a word of its own |
| `units.late_money` | words that are money only behind a number ("750 reals"); `only_before` holds what must follow a word that also counts things ("8,200 real a year", not "8,200 real people") |
| `units.coin_on_screen` | how the coin stands on the screen when the engine wrote it in its own way |
| `when.month_link` | what may stand between a day and its month; `joined` is written into the month (7 ليونيو) |
| `units.whole_price` | words behind "a thousand riyals and five hundred riyals" that tell that it is one price |
| `units.three_decimals` | money with three digits after the point (Kuwait, Bahrain, Oman): 12.500 KWD is 12.5. "12.500 riyals" stays 12,500 |
| `units.three_decimals_maybe` | a dinar with no country: 750.000 is 750,000 or 750, both readings stay, and two ears that wrote it are a question |
| `meaning.limits` | "at most", "not more than", "at least", "not less than": which side the limit is on, and which words turn round with a "not" |
| `meaning.answer` | what a line answers. `not a no`: a "no" in it and none ("no objection", لا مانع), so "yes, no objection" is a yes; alone it is no answer |
| `meaning.answer_never_mind` | "no worries", کوئی بات نہیں: said to a yes and also when nothing comes of it, so never a yes; no vote when a line is heard again |
| `meaning.answer_but` | "yes, but", "yes, if": never a plain yes; `next` (پر) only right behind the yes or where a part of the line begins |
| `meaning.answer_short` | زين, خلاص, بالکل, "definitely", قبول ہے: a yes only as a part of the line for itself or right in front of a "but"; `question` words end it. A new yes belongs here. "Correct", صح, درست and "sahi hai" stay out: they also end a question |
| `meaning.except`, `meaning.nobody` | "except", "unless", إلا, سوائے, "no one", ولا ريال: these count as a "not" |
| `meaning.change_it` | غيّر is "change it" and no "not"; without its double letter only in front of a word of `what`, with a `please` or a word of `to`. With it only in front of a word of `what`, also behind a word of `for`: غيّر متأكد is "not sure" |
| `meaning.name_before_not` | علي ما بيجي is "Ali is not coming", على ما يبدو "as it seems": told by the letters of the name |
| `meaning.turned` | "before" and "after", "no later than": the same without a number |

In `names.json`: `common_names` are first names and places of the Gulf and Pakistan, only to see a "not" that was written into
the name beside it (موكراتشي is مو كراتشي, خالدما بيدفع is خالد ما بيدفع). `not_a_not` are everyday words that begin the same way
(موهبة), `ends_like_a_not` words that end the same way (الدينمو, مهما), `ends_in_m` verbs and nouns whose last letter is a م (كلمو,
"they called"). Behind a word of `a_not_behind` (هذا, لأنه) a مو at its end is a "not" too.
`urdu_names` are names as Urdu writes them: an engine that does not know a name writes it as it hears it, and تارک becomes طارق on
the screen. `urdu_words` are everyday words that sound like one of these names and stay as they are (اجرا), `rare_words` become the
name only when it is on the list of the call (سفیہ, صفیہ). `whole_words` are no short word with a name behind it (لدينا is "we have",
not "to Dina"). `names_and_words` are names and everyday words in one (جميل): without a list two of them are never two people.

In `key_facts.json`: `ordinary` are sentences without any number. No reader may find one there.
