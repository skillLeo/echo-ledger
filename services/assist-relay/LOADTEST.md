# Live Assist relay: load test

The plan's relay targets (docs/PLAN_V1_9.md, L2 and L9) checked against the relay binary with mocked models. The
models are the deterministic mocks (`RELAY_PROVIDERS=mock`) with each model's latency from `config/relay.toml`
(Haiku: first token after 350 ms, then a word every 12 ms; Sonnet: 700 ms, then 18 ms). There is no server and no
provider: nothing leaves the machine, and no key exists anywhere in the run.

## Running it

```
cd services/assist-relay
cargo build --release
target/release/assist-relay-loadtest                                   # the plan's 50 sessions
target/release/assist-relay-loadtest --relay-threads 2                 # the relay on 2 worker threads (about a 2-vCPU VPS)
target/release/assist-relay-loadtest --relay-threads 2 --sessions 500 --questions 4 --ramp-ms 10000
target/release/assist-relay-loadtest --launch --relay-threads 2                 # launch day: everything on
```

Options: `--sessions N` (50), `--questions N` (8), `--modes fast,balanced,deep`, `--think-ms N` (800, the pause after
my reply), `--ramp-ms N` (2000, the connects spread over this long), `--relay PATH` (default: the `assist-relay`
binary next to the load test), `--relay-threads N` (`TOKIO_WORKER_THREADS` for the relay only: an approximation of a
small VPS, not a CPU limit, see below). The exit code is 0
when every target passes. It needs a Unix system (`ps` for memory, `kill -TERM` for the shutdown).

What one session does, like an app in a short interview:

1. Opens `/v1/assist` with `Authorization: Bearer` (an Ultra token signed with a secret made for this run, kept in
   memory and in the relay's environment only), reads `ready`.
2. Sends `context_update`: an interview brief, a CV of about 6,000 characters, memory, a fact, and its mode. Sessions
   take Fast, Balanced and Deep in turn.
3. For each question: a `turn_partial` with half the words (40 ms of silence, so no speculative start), the
   `turn_final`, then reads up to `suggestion_end`. Then my reply as a `me` final, and a pause during which nothing
   may arrive. The questions are short, so Balanced sends no upgrade and every question gets exactly one suggestion.
4. Stays connected. When every session is done, the relay gets SIGTERM with all of them still open.

What it measures:

| Measure | How |
|---|---|
| First token | The app's clock: sending `turn_final` to receiving the first `token`. **Held models count full-answer time:** Sonnet 5.5 (Deep) and Opus 5.5 are held until complete (`hold_until_complete`, so a refusal is never shown), so their first word on the card comes with their last. Deep's first token is the mock's whole answer: 700 ms, then a word every 18 ms. |
| **Relay overhead** | **The app's first token minus the model's share**: Haiku's time to its first word (the mock's 350 ms) in Fast and Balanced, Sonnet's time to its last word in Deep. Everything the relay, both sockets, the timers and the app's own scheduling add. This is the figure held against the 30 ms target. |
| Relay overhead, relay's own measure | `suggestion_end.latency.relay_overhead_ms`: end of turn to the first token sent, minus the model's share as the relay saw it (to the first word, or the last for a held answer). Shown for comparison; it leaves out the sockets and the timer slack. |
| Memory per session | The relay's resident memory (`ps -o rss`), sampled every 100 ms: the peak with every session open, minus the idle relay, divided by the sessions. |
| Clean shutdown | SIGTERM with every session open: every app must get close `1012`, the relay must log `stopped` and exit 0 within 6 s (it waits up to 5 s for sessions). |
| Nothing unasked | Any `suggestion_start` that no question of the other person asked for (my own channel included). |
| Redaction | The relay's whole log (JSON lines on standard output) must hold none of the questions, my replies, the CV's marker word or the run's secret. |

## Machine

| | |
|---|---|
| Computer | MacBook Pro (MacBookPro18,1), Apple M1 Pro, 10 cores (8 performance, 2 efficiency), 32 GB |
| System | macOS 27.3, rustc 1.99.1, release build (`lto = "thin"`) |
| Load | Shared with other work: load average 40 to 52 during these runs |
| Network | Loopback (127.0.0.1); the apps and the relay on the same machine, competing for the same cores |

Run on 2026-11-17 at commit `49287a77` (Deep's Sonnet held until complete). The first runs, at `ebd2d790`, had Deep
streaming; their Fast and Balanced numbers were the same.

## Results

All four runs passed every target.

### The plan's 50 sessions, relay on one thread per core

50 sessions, 8 questions each (400 answers), think 800 ms, ramp 2 s.

| Mode | Answers | First token p50 / p95 ms | Relay overhead p50 / p95 ms (first token − model's share) | Relay's own measure p50 / p95 ms |
|---|---|---|---|---|
| Fast | 136 | 352.3 / 369.1 | 0.53 / 17.97 | 0.10 / 0.20 |
| Balanced (draft) | 136 | 352.2 / 367.6 | 0.50 / 16.14 | 0.10 / 0.20 |
| Deep (held: full-answer time) | 128 | 1318.8 / 1360.3 | 0.52 / 14.89 | 0.10 / 0.20 |

### Against the targets (50 sessions, relay on 2 threads, approximating a 2-vCPU VPS)

| Target | Plan | Result | Pass |
|---|---|---|---|
| Concurrent sessions | 50, every question answered, no errors | 50 ready, 400/400 answered, 0 errors | pass |
| End of turn to first word, Fast | p50 ≤ 1.5 s (mocked) | p50 352.0 ms, p95 360.4 ms | pass |
| End of turn to first word, Balanced draft | p50 ≤ 2.0 s (mocked) | p50 351.8 ms, p95 354.7 ms | pass |
| End of turn to first word, Deep (held: the full answer) | p50 ≤ 3.0 s (mocked) | p50 1314.9 ms, p95 1342.8 ms | pass |
| Relay overhead (first token − model's share), Fast | p95 ≤ 30 ms | p50 0.34 ms, p95 9.40 ms | pass |
| Relay overhead (first token − model's share), Balanced | p95 ≤ 30 ms | p50 0.34 ms, p95 2.74 ms | pass |
| Relay overhead (first token − model's share), Deep | p95 ≤ 30 ms | p50 0.44 ms, p95 11.13 ms | pass |
| Relay overhead, relay's own measure | p95 ≤ 30 ms | p95 0.20 ms | pass |
| Memory per session | no target in the plan | 7.7 MiB idle, 18.5 MiB peak with 50 open: about 222 KiB per session | reported |
| Clean shutdown | every app gets 1012, exit 0 | 50 × 1012, exit 0, 80 ms after SIGTERM, `stopped` logged | pass |
| Zero suggestions from my own channel | 0 | 0 | pass |
| No content in the relay's log | 0 lines | 0 lines (400 suggestion records checked) | pass |

### Headroom, relay on 2 threads (approximation, see above)

| Sessions × questions | Answers | Relay overhead p95 ms, first token − model's share (Fast · Balanced · Deep) | Relay's own measure p95 ms | Deep first word p50 ms (held) | Memory (open, per session) | Shutdown |
|---|---|---|---|---|---|---|
| 50 × 8 | 400/400 | 9.40 · 2.74 · 11.13 | 0.20 | 1314.9 | 18.5 MiB, 222 KiB | 50 × 1012, exit 0, 80 ms |
| 200 × 5 | 1000/1000 | 10.29 · 8.67 · 9.76 | 0.10 | 1313.7 | 46.0 MiB, 196 KiB | 200 × 1012, exit 0, 68 ms |
| 500 × 4 | 2000/2000 | 6.52 · 6.36 · 13.19 | 0.20 | 1318.4 | 100.5 MiB, 190 KiB | 500 × 1012, exit 0, 106 ms |

In Fast and Balanced the first word is the mock's first-token delay (350 ms) plus under a millisecond at p50 and under
about 10 ms at p95. In Deep it is Sonnet's whole answer (about 1.3 s with the mock's 700 ms and 18 ms a word) plus the
same small overhead: the price of never showing a refusal. Neither grows between 50 and 500 sessions. With a real
model, Deep's first word is its full-answer time, which the latency benchmark (docs/LATENCY_V1_9.md) measures as
"Answer p50" and holds against the 3 s target.

### What changed because of this test

The first run showed the app-side overhead at 21–33 ms p95 while the relay's own share was 0.2 ms. A suggestion is a
run of small frames (`suggestion_start`, then a `token` per word), and with Nagle's algorithm on, a frame written
right after another waited for the first one's acknowledgement. The relay now sets `TCP_NODELAY` on every connection
(`e2e90a38`); the gap fell to 3–12 ms p95, and the rest is scheduling on a busy machine. **The apps should set
`TCP_NODELAY` on their side too** (the load test's client does): a partial and a final sent back to back hit the same
delay in the other direction.

## Launch profile: everything on (2026-12-22)

`--launch` runs the sessions as launch day has them. Each token carries the claims the server mints for its plan (web
`RelayToken::claims` with web/config/assist.php, at the start of a month): the plan's modes and their models, the
month's minutes and money, the Light line at 10 % of the money, screen looks, tiers, features, Go deeper units and
grace. The plans take turns: **Free** (Fast; 15 minutes and 25 cents; tier `light` only, so no Go deeper and no Light
line; 5 looks), **Pro** (Balanced; 5 hours and 300 cents, the Light line at 30; tiers `light` and `standard`, 30 units;
60 looks), **Business** (the `ultra` claim; Deep; 3 hours and 300 cents, the Light line at 30; every tier, 100 units;
200 looks; the project folder) and **Pro past the month's Light line** (30 cents left: Fast, `notice budget_light`
after `ready`). The last session is a **Pro on its last Go deeper unit** (`deeper_left: 1.0`). Every app declares
`app_features: ["upgrade_hint"]`, and only Business sends a project memory (it comes with the project folder; a plan
without it is refused it with `tier_locked`, as the apps know). Every answer's `suggestion_start.mode` must be the mode
the plan gives (Pro past the line: Fast for the Balanced asked). After the last answer each session presses Go deeper:
Free must get `upgrade_hint` `tier_locked` (tier `standard`) and nothing started; the others must run on their tier's
model (Claude Sonnet 5.5, Claude Opus 5.5, or Light, Claude Haiku 5.5, past the line). The Pro on its last unit uses
it, then presses again past the 5 s gap: it must get `upgrade_hint` `deeper_used_up` (tier `standard`) and nothing
started. Every other session has the person's phone following it (Show on my phone, with the phone's own token
audience since contract 1.10.5): the desktop offers it, the phone joins with its companion token, and the phone's first
word of every answer, Go deeper's included, is held against the desktop's. At SIGTERM every phone must get `1012` too.
Speech-to-text capacity (CA-A9, the second captions provider when the first is busy) is the web server's alone: the
relay's part of a session is unchanged, so it is not in this run (the web suite covers it).

Since contract 1.10.0 every live answer runs on the answer route (Claude Haiku 5.5) whatever the mode, so every
plan's first word is Haiku's mocked 350 ms plus the relay; only Go deeper uses the heavier models.

Run on 2026-12-22 on `fix/relay-launch-check` (v1.1 with V23-33 merged, the review's fixes on top), release build,
relay on 2 worker threads, on an Apple M3 Pro (11 cores, 36 GB), macOS 27.2, rustc 1.99.1, shared with other work
(load average 24 to 26). All targets passed in all three runs.

### 50 sessions × 8 questions (400 answers, 26 phones)

| Plan (mode that runs) | Answers | First token p50 / p95 ms | Relay overhead, relay's measure p50 / p95 ms | App-side overhead p50 / p95 ms |
|---|---|---|---|---|
| Free (fast) | 104 | 352.6 / 364.7 | 0.30 / 0.50 | 0.76 / 12.00 |
| Pro (balanced) | 96 | 352.7 / 364.6 | 0.30 / 0.40 | 0.79 / 11.96 |
| Pro on its last unit (balanced) | 8 | 352.7 / 371.1 | 0.30 / 0.40 | 0.77 / 19.92 |
| Business (deep) | 96 | 352.7 / 357.0 | 0.30 / 0.40 | 0.68 / 3.54 |
| Pro past the Light line (fast) | 96 | 352.5 / 363.9 | 0.30 / 0.40 | 0.67 / 12.96 |

| Go deeper | Presses | Model | First token p50 / p95 ms (from the press) |
|---|---|---|---|
| Free | 13 | none: `upgrade_hint` `tier_locked`, nothing started | - |
| Pro | 12 | Claude Sonnet 5.5 (Standard) | 702.9 / 714.8 |
| Pro on its last unit | 1, then 1 | Claude Sonnet 5.5 (Standard); then `upgrade_hint` `deeper_used_up`, nothing started | 702.5 |
| Business | 12 | Claude Opus 5.5 (Best) | 1103.3 / 1128.4 |
| Pro past the Light line | 12 | Claude Haiku 5.5 (Light, quietly) | 353.3 / 374.6 |

| Target | Result | Pass |
|---|---|---|
| 50 sessions, every question answered in the plan's mode, no errors | 50 ready, 400/400, 0 errors (desktops and phones) | pass |
| First token p50 per plan (mocked: Fast 1.5 s, Balanced 2 s, Deep 3 s) | 352.5 to 352.7 ms; p95 357.0 to 371.1 ms | pass |
| Relay overhead p95 ≤ 30 ms | relay's measure 0.40 ms; app-side 11.68 ms | pass |
| Go deeper on the plan's tier, p50 ≤ 3 s (mocked) | 37/37 on the right model; p50 702.9 ms, p95 1110.0 ms | pass |
| Go deeper's upgrade line, nothing started | 13/13 `tier_locked` (Free), 1/1 `deeper_used_up` (the last unit, the second time); 0 other | pass |
| The Light line: `notice budget_light` once | 12/12 once; 0 elsewhere | pass |
| The phone's first word after the desktop's, p95 ≤ 30 ms, every answer | 26 phones, 227 answers, 0 missed; p50 0.00 ms, p95 0.12 ms | pass |
| Clean shutdown | 50 desktops and 26 phones × 1012, exit 0, 73 ms | pass |
| Nothing unasked; no content or secret in the log | 0; 0 lines (437 suggestion records) | pass |
| Memory (reported) | idle 8.7 MiB, peak 36.3 MiB: about 566 KiB per session with its phone and Go deeper | - |

### Headroom (relay on 2 threads)

| Sessions × questions | Answers | First token p95 ms, worst plan | App-side overhead p95 ms | Go deeper p50 / p95 ms | Phone after desktop p50 / p95 ms | Memory peak, per session | Shutdown |
|---|---|---|---|---|---|---|---|
| 50 × 8 | 400/400 | 371.1 | 11.68 | 702.9 / 1110.0 | 0.00 / 0.12 (227) | 36.3 MiB, 566 KiB | 76 × 1012, 73 ms |
| 200 × 5 (ramp 5 s) | 1000/1000 | 358.0 | 4.36 | 702.5 / 1104.8 | 0.01 / 0.20 (575) | 104.5 MiB, 491 KiB | 300 × 1012, 69 ms |
| 500 × 4 (ramp 10 s) | 2000/2000 | 357.0 | 3.79 | 702.6 / 1104.5 | 0.02 / 0.39 (1197) | 192.7 MiB, 377 KiB | 752 × 1012, 90 ms |

Every run had its one Pro on its last unit: one Go deeper on Sonnet, then `deeper_used_up` and nothing started.

The same build without `--launch` (the plan's 50 sessions, Ultra tokens): first token p50 352.6 to 353.0 ms, p95 361.7
to 365.2 ms, app-side overhead p95 11.98 ms, 449 KiB per session. The plan rules, Go deeper and the phones add nothing
measurable to the first word: the phone gets each word in the same moment as the desktop (the relay sends both from
the same step), well under a millisecond apart even at 500 sessions. Memory per session falls as sessions grow (the
relay's own buffers are shared); it stays far inside the unit's `MemoryMax=2G` at the 1000-connection ceiling.

Nothing in the relay needed fixing for launch. The tokens as the server mints them showed one thing about the run
itself: it sent a project memory on every plan, which a plan without the project folder is refused (`tier_locked`,
rightly); it now sends one only on Business, as the apps do. One finding, not a launch risk: the speakable-text filter
(src/spoken.rs) re-reads the current word on every character, so a single "word" thousands of characters long (no
space in it) costs time quadratic in its length. Live answers are capped at 120 to 350 tokens, so no answer comes near
it; a test that streamed 2,000-character words found it.

## The sound of captioned calls

Another test, `tests/hearing_load.rs`: many pretend calls send the sound of both sides to `/v1/call` as an app does, their
lines end and get their clips, and 20 live sessions ask for answers in the same relay. The relay is its own process (release
build) on mocked models. What must hold: memory under 80 % of the 2 GB of the service and at most 3 % more from the middle to
the end, beside the text of the lines that the checks keep; no call without its checks; at least 99 of 100 lines with a clip;
live answers at most 10 % slower than without calls.

```
cd services/assist-relay
cargo test --release --test hearing_load -- --ignored --nocapture                # 200 calls, four times as fast as speech
HEARING_SPEED=1 HEARING_SECS=600 HEARING_LINE_MS=5000 \
  cargo test --release --test hearing_load -- --ignored --nocapture              # 10 minutes at the speed of speech
```

Measured on 2026-12-25 on a GitHub machine that did nothing else (ubuntu-24.04, run 51783331745, the relay of commit
`f03c5b53d`), at the speed of speech, with two sizes of the ceiling (`calls.all_calls_bytes`):

| Calls | Minutes | Speak at once | Ceiling | Memory with every call full | At most | For each call | Middle to end | Processors | Live answer p95 before / during / after | Checks paused | Lines without a clip |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 1,000 | 10 | 1 | 1,144 MB | 1,148 MB | 1,218 MB | 1.21 MB | +1.2 % | 0.94 | 352 / 352 / 353 ms | 0 | 0 of 119,040 |
| 1,000 | 4 | 1 | 419 MB | 522 MB | 523 MB | 0.50 MB | +0.1 % | 0.46 | 352 / 352 / 352 ms | 594 | 0.84 % (no memory) |
| 400 | 3 | 1 | 419 MB | 467 MB | 483 MB | 1.16 MB | +2.3 % | 0.40 | 352 / 352 / 352 ms | 0 | 0 of 14,016 |
| 400 | 3 | 100 | 419 MB | 468 MB | 475 MB | 1.15 MB | +1.2 % | 0.43 | 352 / 352 / 353 ms | 5 | **1.02 %** (no memory) |

- The live answers do not feel the calls: the first word comes as fast with 1,000 of them as with none.
- The second row has more sound than the ceiling on purpose: some calls lose their checks for a while, nothing else changes.
- The last row missed its goal (at most 1 %, and no call paused): the sound alone filled 403 of the 419 MB. Because of it one
  relay now takes 200 calls (`max_calls`) and holds up to 530 MB, sound and lines together.

The settings of today (200 calls, 530 MB for sound and lines together), measured on 2026-12-26 in the same way (run
51969579427, the relay of commit `058b906ce`). The ceiling in the table is in MiB:

| Calls | Length | Speech | Speak at once | Ceiling | Memory with every call full | At most | For each call | Middle to end | Processors | Live answer p95 before / during / after | Checks paused | Lines without a clip |
|---|---|---|---|---|---|---|---|---|---|---|---|---|
| 200 | 10 minutes | as fast as people speak | 100 | 505 MB | 327 MB | 351 MB | 1.58 MB | -8.2 % beside the text of the lines | 0.35 | 353 / 352 / 353 ms | 0 | 0 of 23,900 |
| 200 | 50 seconds | four times as fast | 100 | 505 MB | 326 MB | 334 MB | 1.50 MB | +1.0 % beside the text of the lines | 0.72 | 353 / 353 / 353 ms | 0 | 0 of 3,804 |

- The text of the lines is the only thing that grows: 33 MB in 10 minutes for all calls together.
- No engine is there in this run, so a line ends with `no_ear` after its clip was cut. That is not counted as a line without a
  clip; every other reason is, from what the apps hear and from the relay's own log.

## What this does not measure

- **Real models.** The run uses the mocked models; the streaming clients for Anthropic, Groq, OpenAI and Gemini are
  tested separately against a local stand-in (tests/providers.rs) and are not part of these numbers. TLS to the providers, their stream parsing and
  their real first-token times are not in these numbers. The real first-token times come from the L9 latency
  benchmark run from Pakistan (docs/LATENCY_V1_9.md).
- **The network between the app and the relay**, and TLS at the reverse proxy: one round trip from Pakistan to the
  chosen region (see `tools/latency-check.sh`) is added to every first token.
- **Long calls.** Each session here lasts about 20 seconds. A session's transcript is capped (`max_transcript_tokens`,
  40,000 tokens, about 160 KB, plus at most about 100 recent turns), and the documents can reach their limit (about
  60,000 tokens, roughly 240 KB). The worst case is **estimated**, not measured, at about 1 MiB per session, still far
  inside 4 GB.
- **The server's internal API** (provider keys, usage and suggestion reports): no server in the run, so the report
  queue is off.
- **The speculative start and the Balanced upgrade under load**: covered by the session tests, not by this run.
