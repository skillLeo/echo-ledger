# Shared tables for key facts, names and the listen-again loop

This folder is the one copy of the word lists and test tables. The tables are the truth. The Rust crate
(`services/madad-core`) is the reference; the PHP reader follows it with a byte-identical copy in
`web/resources/madad/data/`, checked by a test. The first reader, in Python, is frozen: it is no reference any more.

| File | What it holds |
|---|---|
| `number_words.json` | number words, units, days, prayer times, "not" words, numbers that sound alike |
| `key_facts.json` | cases for reading facts, comparing two readings, readings that sound alike, yes/no answers, "kal", wrong script |
| `translation_cases.json` | a line and its translation, and the key facts that are not the same in both |
| `names.json` | a names list and cases for finding, writing and comparing names |
| `settle.json` | cases for the moment a line settles (ear 1 and ear 2), some with every fact and its place in the shown line |
| `listen_again.json` | cases for the listen-again loop |
| `caption_lines.json` | cases for a calm caption line |
| `hint_terms.json` | what of a word hint may go to a speech engine (read by `madad-engines` and by web) |

Rules: never change a word list by hand in another place. A word belongs in `number_words.json`, not in the code of one
reader. Every new mistake becomes a new case here first, then every reader is fixed until all cases pass: the Rust crate
first, PHP after it. All sentences are invented; never add words from a real call.
