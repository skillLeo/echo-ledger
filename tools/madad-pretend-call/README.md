# The pretend call

A saved phone call that plays as if two people were talking now. It sends the messages of
[docs/MADAD_CONTRACT.md](../../docs/MADAD_CONTRACT.md) at their real pace, with no speech engine and no internet, and
always in the same order. Build and test every window, phone screen and check against it.

You need Node 22 or newer. There is nothing to install. Run the commands from the main folder of the repository.

```
node tools/madad-pretend-call/cli.mjs check call.jsonl        is this call right?
node tools/madad-pretend-call/cli.mjs play  call.jsonl        print its messages, in real time
node tools/madad-pretend-call/cli.mjs serve call.jsonl        send them to every program that connects
node tools/madad-pretend-call/cli.mjs state call.jsonl        what a window knows at the end
```

`call.jsonl` is a file with one message in each row (section 10 of the contract). Write `-` to read it from standard
input.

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
node tools/madad-pretend-call/cli.mjs play call.jsonl --from 200 --speed max | head -1
```

## What a window has to know at the end

`state` follows the rules of section 3 the way every reader should, and prints the result: the state of the call, the
deal, the open card, the sentence and every line, one line on each row. Let your reader read the same call, write down the
same, and compare.

## The schema and the samples

- [docs/madad-contract.schema.json](../../docs/madad-contract.schema.json) says what one message looks like (JSON Schema,
  draft 2020-12). Any program that reads JSON Schema can use it.
- [docs/madad-samples/](../../docs/madad-samples/) has one small file for every message, every command, every kind of fact
  and every card. A reader must be able to read all of them.
- `docs/madad-samples/bad/` has one mistake in each file. `"wrong"` says where it is and why. A program that makes messages
  must never make one like these.

## Tests

```
node --test tools/madad-pretend-call.test.mjs
```

They also take the examples and the names in the tables out of the contract and compare them with the schema, so the two
cannot say different things.
