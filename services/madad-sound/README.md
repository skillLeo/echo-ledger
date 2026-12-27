# madad-sound

The sound of a call in memory, for the listen-again checks. The desktop app and the relay use the same code, so one
reads exactly what the other writes. Nothing here touches a file, a log, the network or a clock.

## The message

One binary message holds 100 ms of one side.

| Bytes | What |
|---|---|
| 0 | Version, which is also the format of the packets: 1 = Opus, 2 = plain 16-bit samples, little-endian |
| 1 | Side: 0 = me, 1 = them |
| 2 to 9 | Start of the first packet on the recording clock, in milliseconds, big-endian |
| 10 to the end | 1 to 5 packets, each with its length first (2 bytes, big-endian) |

- A packet is 20 ms, 16 kHz, one channel, 1 to 640 bytes. A message has five of them, fewer only before a pause or the
  end. The largest message is 3,220 bytes.
- **The start counts samples, not a wall clock.** 16 samples are one millisecond of the recording, silence that the
  recorder filled in included. So each message starts exactly where the one before it ended. Any other start means that
  a piece is missing.
- A message that is cut or broken is refused as a whole.
- **A line that is older than the 90 seconds** is handed over once more, for one job to listen again
  (services/assist-relay/PROTOCOL.md, "An older line"). Its messages are the same with 0x10 more in byte 0: 0x11 = Opus,
  0x12 = plain samples. `write_piece` and `read_piece` are for them. `read` refuses them and `read_piece` refuses all others,
  so an older relay can never take one for the sound that runs. data/piece-opus.hex is one of them.

Example, "them" from 61.9 s, two (much too small) Opus packets:

```
01 01 00 00 00 00 00 00 f1 cc 00 02 48 aa 00 03 48 bb cc
```

## From the microphone to an engine

```
Encoder::encode   20 ms of samples      -> one packet          one encoder for each side
frame::write      up to 5 packets       -> one message
Line              what an app records   -> its messages        does the two above, one for each side
frame::read       one message           -> the same, checked
Ring::push        keeps the last 90 seconds of both sides
Ring::cut         a line and its margins -> a clip, or the reason why there is none
```

- **The caller names the margins.** Nothing here has a default for them.
- **The cut is exact.** An Opus packet lags 6.5 ms behind the sound that went in. The cutter takes that out again, so
  the first and the last sample of a clip are the ones asked for. A clip near the start of the call begins at 0.
  Its decoder is a new one and runs in on the 320 ms before the clip, so the first word is as clean as the others.
- **Nothing is filled in, moved, cleaned or made louder**, and the two sides are never mixed.
- `Clip::heard` says how the line sounds: normal, too quiet, or clipped. Both limits are start values, to be set by
  measuring.
- `Measured` says the same of a line where no clip is cut: an app measures the sound on its way to the captions and keeps
  only numbers for each 100 ms, of the last three minutes. It also finds a piece that is missing: digital silence of 10 ms
  or more that breaks off a voice. A pause in which the voice has faded is none, and a jump without any silence between is
  not found.

### When there is no clip

| Code | Meaning | What the caller does |
|---|---|---|
| `not_yet` | This side's sound is there only up to `until_ms` | Asks again a little later |
| `gap` | A piece from `from_ms` to `to_ms` never came, or could not be read | Marks the line as not checked |
| `too_old` | The line starts more than 90 seconds ago | Marks the line as not checked |
| `empty` | The line ends before it starts | A mistake of the caller |

A side that is muted stays `not_yet`, because the ring cannot tell a pause from sound that is late. So the caller needs
a time limit of its own. A message that comes late still fills its own gap.

**The ring believes the start of a message.** One start far ahead moves the time of both sides on: all sound is gone, and
every real piece after it is `TooOld`. `clear` does not set the time back. So the caller compares the start with the time
of the call before it hands a message over.

`Ring::tick` moves the time on when no sound comes. Call it about once a second, or old sound stays longer than it
should.

## Rules the code keeps

- Sound is only ever in a `Sound`. It cannot be printed, cloned or serialized, and it is zero in memory once dropped.
- An error says what is wrong with a message, never what was in it.
- `Loudness` says how loud each packet is, one number for 20 ms, and keeps the samples to itself.
- The state of the Opus library lies in memory of this crate, which is zero once dropped. While the library packs or
  unpacks a packet it also makes working copies of those 20 ms and the 20 ms before, and frees them without zeros. The
  relay wipes every freed block for that reason (card MA-04b).
- `unsafe` is allowed in `src/opus.rs` only.

## Tests

```sh
cargo test --locked
cargo clippy --locked --all-targets -- -D warnings
cargo test --locked --release --test speed -- --ignored     # cuts 4 s of sound in under 10 ms
```
