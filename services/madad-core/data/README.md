# Shared tables for key facts, names and the listen-again loop

This folder is the one copy of the word lists and test tables. The Rust crate (`services/madad-core`), the PHP reader
(byte-identical copy in `web/resources/madad/data/`, checked by a test) and the Python reference all read these files.

| File | What it holds |
|---|---|
| `number_words.json` | number words, units, days, prayer times, "not" words, numbers that sound alike |
| `key_facts.json` | cases for reading facts, comparing two readings, yes/no answers, "kal", wrong script |
| `names.json` | a names list and cases for finding, writing and comparing names |
| `settle.json` | cases for the moment a line settles (ear 1 and ear 2) |
| `listen_again.json` | cases for the listen-again loop |
| `caption_lines.json` | cases for a calm caption line |
| `hint_terms.json` | what of a word hint may go to a speech engine (read by `madad-engines` and by web) |

Rules: never change a word list by hand in another place. Every new mistake becomes a new case here first, then every
reader is fixed until all cases pass. All sentences are invented; never add words from a real call.
