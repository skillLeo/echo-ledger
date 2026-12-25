# Relay load test: 50 Call Assistant sessions at once (staging only)

The plan for proving, before launch, that the Call Assistant holds 50 live sessions at once. It never runs against the
relay that serves users, and it never uses production keys.

## What is already proven

services/assist-relay/LOADTEST.md: the relay binary with mocked models, 50 sessions × 8 questions on a Mac, relay on
2 worker threads, with the launch settings (22 December run). Every target passed (relay overhead p95 up to 19.9 ms
app-side against 30 ms, about 566 KiB a session with its phone and Go deeper, clean shutdown, no words in the log).
That leaves four questions open:

| Open question | Stage |
|---|---|
| Does the real relay server's CPU and memory hold 50 sessions? | 1 |
| How much do the network from Pakistan and nginx/TLS add? | 2 |
| Do our provider accounts allow 50 sessions' requests a minute? | 3 |
| Do the web server's token requests keep up when 50 calls start together? | 4 |

## Where "staging" is

There is no separate staging relay today. Two choices:

- **A. The relay server before the Call Assistant is on for users.** Free, and the exact hardware. Only with the owner's
  OK, and never once users are on it.
- **B. A temporary server of the same size** (2 vCPU, Ubuntu 24.04), set up as in services/assist-relay/DEPLOY.md
  with its own secret and `RELAY_PROVIDERS=mock`, deleted the same day. A few dollars; **the owner's OK** (it is a
  payment).

After launch only B is allowed.

## Stage 1: the server's own hardware (mocks, no keys)

The load test starts its own relay on a free loopback port with a secret made for the run, so it touches no other
relay and needs no key.

Build on the staging server itself (a build on the Mac gives a macOS binary, which does not run on Ubuntu; there is
no Linux build in CI). Rust from rustup, as in services/assist-relay/DEPLOY.md §4, in a checkout of the release commit:

```
cd services/assist-relay
export CARGO_TARGET_DIR=/tmp/lt-target
cargo build --release --locked --bin assist-relay --bin assist-relay-loadtest
$CARGO_TARGET_DIR/release/assist-relay-loadtest --relay-threads 2                          # 50 sessions × 8 questions
$CARGO_TARGET_DIR/release/assist-relay-loadtest --relay-threads 2 --launch                 # launch settings, everything on
$CARGO_TARGET_DIR/release/assist-relay-loadtest --relay-threads 2 --sessions 150 --questions 4 --ramp-ms 10000   # headroom
rm -rf /tmp/lt-target
```

In a second terminal, during each run: `top -b -d 2 -n 30 | grep assist-relay` (the relay's own CPU and memory, not
the whole box) and `vmstat 2 30` (the `si` and `so` columns stay 0: no swap).

**Pass:** every run exits 0 (all the targets in LOADTEST.md); CPU under 70 % at 50 sessions; no swap used. The run with
150 sessions says how far we can grow on this server. On option A the ops checks may send a "CPU over 80 %" alert
during the 150-session run: say so on the board first.

## Stage 2: the network from Pakistan

1. From the Mac, on the network people use (home broadband and a phone's mobile data):
   `sh services/assist-relay/tools/latency-check.sh` gives the round trip (TCP) and the TLS handshake to each
   provider region it lists (HEAD requests to their public test hosts only). Read the line for the relay's region; for
   the relay itself, `curl -so /dev/null -w '%{time_connect} %{time_appconnect}\n' https://<relay host>/healthz` a few
   times.
2. The time a person waits for the first word is: the model's first word + the relay overhead (stage 1) + one round
   trip. **Pass:** with a real model's first word, the total stays within the plan's target for Fast (p50 under 1.5 s),
   and the round trip p95 is under 300 ms.
3. Not covered: 50 sessions through nginx and TLS from outside. The load test can only start its own relay today; a
   `--url` option (connect to a running relay with a staging secret) is a small relay change, asked of the relay owner
   on the board. Until then, nginx's per-address limits (services/assist-relay/DEPLOY.md §6) are checked by reading
   them: one address may hold 20 relay connections, and a call with Show on my phone takes 2. Behind one office
   network or one carrier NAT address (common in Pakistan) that is about 10 such calls at once; more are refused.

## Stage 3: the providers' limits (live, tiny spend)

50 sessions do not cost much in the relay but they do at the model provider, and each account has requests-per-minute
and tokens-per-minute limits that depend on how much it has spent so far.

1. **Measure one session.** On staging with `RELAY_PROVIDERS=live` and a **staging key with a spend limit of a few
   dollars** (set in the provider's console; the owner creates the key and puts it on the staging server), run 5
   sessions of the smoke binary (DEPLOY.md §11) and note the input and output tokens per question that the relay
   reports. The smoke prompt is shorter than a real call's (no prep, no long transcript): add the context a real call
   carries before doing the sum.
2. **Do the sum, per model.** Since contract 1.10.0 every live answer runs on Claude Haiku whatever the mode
   (LOADTEST.md); only Go deeper uses the heavier models (Sonnet for Standard, Opus for Best), and screen help uses
   Sonnet. For 50 sessions in a busy minute:
   - Haiku: 50 × about 2 answers a minute, plus the facts and summary requests, plus a refresh every 270 s of quiet;
   - Sonnet and Opus: the Go deeper presses (say 1 in 10 answers) and the screen help looks;
   - Groq: the answers whose first word has not come after 1.2 s go there too (the hedge), so count part of the Haiku
     load again.
   Requests a minute and tokens a minute for each, against each model's limits.
3. **Compare** with the provider console's Limits page for the production account (Anthropic Console → Settings →
   Limits; the same for Groq and Gemini). **Pass:** the need is under 70 % of every limit. If not, ask the provider for
   a higher limit or pay into the next tier before launch: the owner's decision (money).

Never run 50 live sessions: stage 1 proves the relay and this sum proves the accounts, for a few cents.

## Stage 4: the web server

Each call asks the web server for a token (`POST /api/assist/sessions/{id}/token`). During and after each session the
relay also posts to the web server, signed, from its one address (`/api/internal/assist/*`): a usage record and the
text of every answer shown, the call's facts and its summary, and it fetches the providers every 10 minutes. With 50
sessions answering about twice a minute that is about 200 PHP requests a minute on the shared hosting, under the
internal limit of 3,000 a minute per address. **Not tested yet:** whether the hosting's PHP processes keep up with that
next to the website's own traffic. Until it is, watch three things during the first busy hour: hPanel's CPU and process
counts, the refused sessions under Admin → Settings → Storage → Monthly limit → **Live sessions given and refused**, and
the relay's journal for `report_dropped` and `report_queue_full` (services/assist-relay/DEPLOY.md §12, check 5).

## Results

| Date | Stage | Where | Result | Notes |
|---|---|---|---|---|
| 2026-12-23 | 1, 50 × 8, relay on 2 threads | local relay on the office Mac (mocks), load average about 100 from other work | pass: 400/400 answers; first word p50 352 ms in each mode; relay overhead p95 0.50 ms (relay's measure), 15.9 ms (app side); 366 KiB a session; shutdown 50 × 1012 in 84 ms | Not the server's hardware: CPU % not measured, latencies include the busy Mac |
| 2026-12-23 | 1, `--launch` (everything on) | same | pass: 400/400; overhead p95 1.10 ms / 22.1 ms; shutdown 184 ms | |
| 2026-12-23 | 1, 150 × 4, ramp 10 s | same | pass: 600/600; overhead p95 1.00 ms / 24.5 ms; 41.7 MiB peak, 224 KiB a session; shutdown 150 × 1012 in 202 ms | |
| 2026-12-23 | 2, regions | office broadband, Pakistan | round trip (TCP) 102 ms to UAE and Mumbai, 147 ms to Singapore, 165–225 ms to Europe: all under 300 ms | The relay host itself and mobile data still to measure |
