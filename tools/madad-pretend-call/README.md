# The pretend call

A phone call that plays as if two people were talking now. It sends the messages of
[docs/MADAD_CONTRACT.md](../../docs/MADAD_CONTRACT.md) at their real pace, with no speech engine and no internet, and
always in the same order. Build and test every window, phone screen and check against it.

You need Node 22 or newer. There is nothing to install. Run the commands from the main folder of the repository.

```
node tools/madad-pretend-call/cli.mjs play  story-en        print its messages, in real time
node tools/madad-pretend-call/cli.mjs serve story-en        send them to every program that connects
node tools/madad-pretend-call/cli.mjs state story-en        what a window knows at the end
node tools/madad-pretend-call/cli.mjs check call.jsonl      is this call right?
node tools/madad-pretend-call/cli.mjs make  all-wrong       write a made call, to save it in a file
```

Each command takes the name of a call from the next table, a file with one message in each row (section 10 of the
contract), or `-` to read one from standard input.

## The calls

| Name | What happens in it |
|---|---|
| `story-en`, `story-ar`, `story-ur` | Ten minutes about a website, the same story in three languages: a price that changed, a question, a day off, and a deal both sides say yes to |
| `all-wrong` | Five minutes in which everything goes wrong, one thing after the other. The table below says what |
| `three-hours` | Three hours of talk, with a pause of ten minutes and a lost connection |
| `fast-speaker` | Two people who speak very fast, often at the same time, with ten messages a second for each of them |

- All people, firms and prices are invented.
- The stories are saved in `calls/`. Beside each stands `<name>.end.json`, what a window has to know at the end.
- The other three are made anew each time, always with the same bytes. `--seed 2` makes another call of the same kind.
- `check all-wrong` proves that what looks wrong in it is still a good call: a real one can go like that.

What happens in `all-wrong`, in this order. `trouble.mjs` is its script; read it to see what a window should do.

| Trouble | What comes of it |
|---|---|
| A noise that is no word | the line is taken back (`line.gone`, `empty`) |
| The first ear heard another price | it is heard again and changes; a card, a sentence, then a private card from a rule |
| The microphone hears the loudspeaker | a short word is marked `echo`; a whole line goes, and the card made from it goes first |
| A "not" is lost, and one is there that nobody said | the fact comes at `line.settled`; the other one ends with the value `null` |
| The second ear is late, hears something else, or never comes | clear later, a doubt, `not_checked`. Our user taps Listen again: each message of that round names his command, and nobody hears more |
| Nobody can hear a line again | what one ear is enough for is clear, and a name is `not_checked` at once |
| The translation says another number, or a "yes" nobody said | it stands there with a `doubt` |
| No translation comes | after six seconds the line has none (`settled`, and empty) |
| Nobody can tell what was said | a question, answered by the other side, by a tap, or never; an ordinary word is only marked |
| The connection is lost in the middle of a line | `reconnecting`, facts are not checked, half a translation has to do until the whole one comes |
| Our user asks about a price, and then he wants another sentence | each answer names its command (`command_id`), and the first one stays only in the side panel |
| A late ear doubts this price, which is already used | the card, the sentence, the earlier answer and the offer go first; the right price brings a new card |
| A day on which the other office is closed | a card; our user takes another day of the week on it, so the same card comes again, and then another sentence |
| Our user looked away and asks what was said | three points, each with its line; then a late ear doubts one of these lines, and the points go first |
| The file of the wrong person was open | the card, the sentence, the answers from that file and the deal go, then another file is read |
| A pause while a line is still being finished | its last messages come while the recording stands still (`wait_ms`) |
| Nobody can write a sentence for a while | `sentences` is `off`: a window sends no question then, and its button says why |
| One microphone hears everybody | lines of `both`: a price and a "yes" that nobody may use |
| The read back is stopped | its points are only proposed again, and nothing is agreed |
| "Yes, but", and the echo of a "yes" | neither is a yes; then a real one makes the deal |
| The second ear cannot be asked while they say yes | nobody uses that "yes"; our user says by hand that it was heard, and the deal says so |
| The recording ends too early | the last results still come, then the call is over |

## Check a call

`check` says `good`, or it names each mistake with its row, its rule and its value, and then the rules in one sentence
each. The exit code is 0 for a good call, 1 for a refused one and 2 for a command it does not understand.

- It looks at the schema, and at what a schema cannot see: the order of the messages, both clocks, the time limits, every
  place in every text, the way a fact goes from state to state, and that no card, sentence or agreed point uses something
  that is not settled and clear.
- `--strict` also refuses fields the contract does not know, so a wrong name is found. Without it they are only counted,
  because every reader has to ignore them.
- A note is no mistake. It says, for example, that more lines were late than the contract wants.
- What people said never stands in a mistake: only ids, states, counts and times.

## Play a call

`play` prints one message on each line. `serve` prints two addresses and waits for readers:

```
ws://127.0.0.1:52901/        a web socket: one message in each text frame, code 1000 when the call is over
http://127.0.0.1:52901/      an event stream (server-sent events): one message in each event
```

| Add | What it does |
|---|---|
| `--speed 10` | ten times faster. `--speed max` does not wait at all: good for tests |
| `--port 8790` | `serve`: always the same address. Without it, any free port |
| `--from 200` | the call has already come to message 200, so a new reader is late |
| `--lines 20` | `play`: a late reader gets at most the newest 20 lines |

- Only this computer can reach the server.
- Every reader gets its own run of the call, from the first message on. So a test sees the same messages in the same order
  each time, however many readers there are.
- `wait_ms` stands only in the file. The player waits that long and takes it out.

**Late readers** (section 8) ask in the address: `?from=200` for the messages from 200 on, `?lines=20` for at most the
newest 20 lines. They get the messages again when these are less than two minutes old, and otherwise a `call.snapshot` in
parts of at most 64 KiB, and then the call goes on. An event stream that loses the connection asks by itself for what it
missed. To see it:

```
node tools/madad-pretend-call/cli.mjs play story-en --from 200 --speed max | head -1
```

## What a window has to know at the end

`state` follows the rules of section 3 the way every reader should, and prints the result: the state of the call, the
deal, the open card, the sentence and every line, one line on each row. Let your reader read the same call, write down the
same, and compare. When a story in `calls/` changes, its end is written again:

```
node tools/madad-pretend-call/cli.mjs state story-en > tools/madad-pretend-call/calls/story-en.end.json
```

## The schema and the samples

- [docs/madad-contract.schema.json](../../docs/madad-contract.schema.json) says what one message looks like (JSON Schema,
  draft 2020-12). Any program that reads JSON Schema can use it.
- [docs/madad-samples/](../../docs/madad-samples/) has one small file for every message, every command, every kind of fact
  and every card. A reader must be able to read all of them.
- `docs/madad-samples/bad/` has one mistake in each file. `"wrong"` says where it is and why. A program that makes messages
  must never make one like these. The schema refuses all of them but `more-ears-than-the-line`: no schema can compare two
  numbers, so only `check` sees that one.

## Tests

```
node --test tools/madad-pretend-call.test.mjs
```

They take the examples and the names in the tables out of the contract and compare them with the schema, so the two cannot
say different things. Every rule of `check` has a call that breaks it and no other rule.
