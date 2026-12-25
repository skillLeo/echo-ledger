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

Example, "them" from 61.9 s, two (much too small) Opus packets:

```
01 01 00 00 00 00 00 00 f1 cc 00 02 48 aa 00 03 48 bb cc
```

## Rules the code keeps

- Sound is only ever in a `Sound`. It cannot be printed, cloned or serialized, and it is zero in memory once dropped.
- An error says what is wrong with a message, never what was in it.
- `Loudness` says how loud each packet is, one number for 20 ms, and keeps the samples to itself.

## Tests

```sh
cargo test --locked
cargo clippy --locked --all-targets -- -D warnings
```
