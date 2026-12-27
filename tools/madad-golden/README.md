# Golden calls

What a saved call has to show, second by second, and a list of the ways to break it. For the programs that will make such
calls: the checks that write the cards, the loop that settles the words, and every window that paints them.

```
node --test tools/madad-golden.test.mjs                                        everything
node tools/madad-golden/compare.mjs <golden.json> <call.jsonl> [--lang ar]     one call beside its golden file
node tools/madad-golden/breaks.mjs [word]                                      every wrong change, and who sees it
```

## The golden file

`golden/story.json` holds the website deal of the saved stories in `tools/madad-pretend-call/calls/`: the lines and their
translations, which facts are in them, which red line comes and goes, each card with its colour, values and proof, each
sentence to say, and the deal. It was written by hand from the pictures of the design, before there was a program that
makes such a call. So it says what is right, not what a program does today.

- A value that differs by language stands three times: `{"en": …, "ar": …, "ur": …}`, by the language of the other side. In
  `lines`, `text` and `translated` each text stands once in every language.
- A second may be off by 0.5. More than 5 seconds apart, two things are one missing and one too many.
- One card too many is as wrong as one card missing.
- **Nobody changes a golden file to make a test green.** When a picture changes, the file changes with it, and the text of
  the commit names the picture.

A difference is one sentence with its second:

```
4:14.8 the card check.price_changed comes at 4:16.8
8:52.0 percent 50 of me is missing
```

## The wrong changes

`breaks.mjs` takes a right call, makes one thing wrong that a person would hardly notice, and looks who sees it:

- `contract: <rule>` is the check in `tools/madad-pretend-call`. It knows the rules, but not what was really said.
- `golden: <kind>` is the comparer. It knows what this call has to show, and only for the calls that have a golden file.

A row that only the golden file sees is a mistake that no rule can find in a real call. Those rows are the reason for the
golden calls. A row with `open: true` is one that nobody sees yet (none today); the test tells when that has changed.

To add a row: say what a person would see, name the one check that has to turn red, and write the change with the small
helpers of `Call`. Then run `breaks.mjs` with a word of its text.
