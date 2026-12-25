# madad-phone · the rules of a call, for the phone

The phone app is Kotlin; the rules of a call are in Rust and shared with the computer and the relay (`madad-record`, `madad-core`,
`madad-sound`). This crate makes one library out of them, `libmadad_phone.so`, and gives Kotlin a few names to call. **No rule stands
here**: a wrong card or a wrong number is mended in the crate it comes from.

```
Kotlin                                  this crate                          the rules
KeptCall ─► Keeper ─► KeeperLibrary ──► java.rs ─► call.rs ───────────────► madad-record::Keeper
(one thread per call)  (names only)     (names)    (JSON in, lines out)
```

| File | What it is |
|---|---|
| `src/call.rs` | One call: what goes in, and the lines that come out (the table at its top) |
| `src/fault.rs` | What happens when a rule breaks: the place in the code comes back, never the words |
| `src/java.rs` | The names Kotlin calls. The Kotlin side is `mobile/app/src/main/java/com/echoledger/mobile/madad/keeper/` |
| `src/sound.rs`, `src/way.rs` | The packer of the sound, and the way to the relay |

## Building it

```
./build.sh            the release's two processors (arm64-v8a, armeabi-v7a)   → out/release, out/release.sha256
./build.sh --debug    the virtual phone's (x86_64), for debug builds only     → out/debug
./build.sh --here     this computer's, for the phone's unit tests             → out/here
```

It needs `rustup` and the Android SDK, and fetches the pinned Rust and the pinned NDK itself. Nothing in `out/` is ever committed. The
same source gives the same bytes in the same folder on one kind of machine; GitHub builds it twice and compares. In another folder
the bytes differ: cargo makes the place of a crate that lies outside of this one a part of its names.

A new crate in here also goes into the paths of `android-release.yml`, `android-tests.yml` and `madad-phone.yml`.

**Without the library the app still builds, records and shows captions.** The call then says that its checks are paused. Only a
release may not be without it: `mobile/scripts/check-release-apk.sh` refuses one that lacks it, one with the library for tests, and
one whose library is not the one that run built.

| Where | Which library |
|---|---|
| A release (`android-release.yml`) | Built from source in that run, never a kept one |
| Tests on GitHub | Kept until something that goes in changes: `build.sh --inputs` is the key. Without a library they are red, not skipped |
| Tests on your computer | `out/here` when you built it. Otherwise the tests that need it are skipped |

## When something breaks

- **A rule breaks (a panic).** It is caught here. Kotlin gets `b<file>:<line>` and begins a new record under a new call id. A panic's
  own text can hold what was said in the call, so it goes nowhere: not to the log, not to Kotlin (`fault.rs`).
- **Something nobody can catch** (no memory, a full stack, a fault in the packer) ends the app. `LibraryMark.kt` sees that at the next
  call: that one runs without the library, and after a second time it stays off until the app is updated.

## Tests

`tests/call.jsonl` is an invented call in three languages, about 200 steps. The crate's own answers to it are the measure:

1. `tests/answers.rs`: `call.rs` gives the same lines as `madad-record` by itself.
2. `KeeperLibraryTest.kt`: Kotlin gets the same bytes.
3. On a virtual Android 15 with 16 KB pages: the same again through the app as R8 leaves it (`mobile/app/src/trial`).

```
cargo +1.99.1 test --features trial
cargo +1.99.1 run --release --example hours                                 how long a call of hours takes, and its memory
cargo +1.99.1 run --release --example hours -- --write tests/call.jsonl     writes the invented call anew
```
