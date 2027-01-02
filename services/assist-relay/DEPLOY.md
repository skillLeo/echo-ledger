# Deploying the Live Assist relay to a VPS

The relay holds the apps' WebSockets during a call, so it runs on a VPS. Shared hosting can't keep long connections
open. These notes are for **Ubuntu 24.04 LTS, 2 vCPU, 4–8 GB RAM**, with nginx in front for TLS. The relay is a single
binary with its settings and instruction pack built in. It keeps no files and no database: sessions live in memory.

```
app ──wss──▶ nginx :443 (TLS) ──ws──▶ assist-relay 127.0.0.1:8787 ──https──▶ server internal API (HMAC)
                                                                   ──https──▶ model providers
```

**Status.** With `RELAY_PROVIDERS=live` the relay streams from Anthropic, Groq, OpenAI and Gemini, using the keys
the server sends. A provider without a key in Admin -> API Credentials answers `provider_not_configured` ("Live Assist
is not set up on the server yet"). The clients are tested only against hand-written stand-ins of the providers' documented
formats, so the release gate below (section 11) must pass before live serves anyone. The mocked models
(`RELAY_PROVIDERS=mock`) serve canned answers for an end-to-end check without keys.

## Secrets and keys

- **Provider keys are never on the VPS.** They live only in the server's Admin → API Credentials. The relay fetches
  them over the signed internal API at start and every 10 minutes (`GET /api/internal/assist/providers`), keeps them
  in memory only, and never logs them (docs/API_ASSIST.md, "Internal").
- **The relay's only secret is the `assist_relay` secret.** It is generated in Admin → API Credentials and given to
  the relay at deploy time, as the contract says. It verifies the apps' assist tokens and signs the relay's requests
  to the server. On the VPS it is stored as an **encrypted systemd credential**, never as a plain file or an
  environment line. systemd decrypts it for the service at start into a private in-memory folder, and the relay reads
  it there (`$CREDENTIALS_DIRECTORY/relay_secret`).
- Nothing in this folder, the unit or the environment file holds a secret. Don't paste the secret into a shell
  command line, a ticket or a chat.

## 1. Prepare the VPS (once)

```
sudo apt update && sudo apt install -y nginx certbot python3-certbot-nginx python3 sqlite3
sudo useradd --system --no-create-home --shell /usr/sbin/nologin assist-relay
sudo mkdir -p /opt/assist-relay/releases /etc/assist-relay /etc/credstore.encrypted
sudo chmod 0700 /etc/credstore.encrypted
sudo ufw allow OpenSSH && sudo ufw allow 'Nginx Full' && sudo ufw enable   # 8787 stays closed: loopback only
```

`python3` and `sqlite3` are for screen help: it checks the Python and SQL in an answer by running them in a sandbox,
and skips the check for a language whose program is missing (`sqlite3 --version` should answer before
`ca_screen_help` goes on).

The relay's DNS name (`<relay host>`, for example `relay.<your domain>`) points at the VPS. Choose the region with
`tools/latency-check.sh` from Pakistan: each suggestion pays one round trip to it.

## 2. The secret, as an encrypted credential

In the console: Admin → API Credentials → `assist_relay` → generate (or copy the current one). On the VPS, type or
paste it at the hidden prompt. It goes from the prompt to `systemd-creds` and is never written in the clear:

```
read -rs RELAY_SECRET_INPUT && printf '%s' "$RELAY_SECRET_INPUT" \
  | sudo systemd-creds encrypt --name=relay_secret - /etc/credstore.encrypted/relay_secret; unset RELAY_SECRET_INPUT
```

The file is encrypted with this machine's credential key (`/var/lib/systemd/credential.secret`, or the TPM if the
VPS has one). A copy of it is useless on another machine. A new VPS gets the secret from the console again.

**Rotating the secret** (in a quiet hour: each relay restart reconnects the live calls). The relay goes first, the
server second:

> **More than one relay instance:** give EVERY instance the new secret as `relay_secret` and the old one as
> `relay_secret_previous` before the first instance restarts. The server switches to the new secret on the first
> request signed with it from any instance, so an instance still holding only the old secret would be refused.

1. In the console, make the new `assist_relay` secret **without switching the server to it yet**: the server keeps
   signing tokens and checking internal requests with the old one.
2. On the relay, encrypt the new secret as `relay_secret` and the old one as `relay_secret_previous`
   (`--name=relay_secret_previous`, file `/etc/credstore.encrypted/relay_secret_previous`), uncomment the second
   `LoadCredentialEncrypted=` line in the unit, `systemctl daemon-reload` and restart. The relay now accepts tokens
   signed with either secret.
3. Switch the server to the new secret in the console. New tokens are signed with it from now on.
4. Wait 15 minutes, the longest a token lives: tokens signed with the old secret before the switch stay valid until
   they expire, and the relay accepts them until step 5.
5. On the relay, delete `relay_secret_previous`, comment its line out again, reload and restart.

**Which secret signs the relay's internal requests during the overlap:** the one the server accepts. After step 2
the relay first signs with the new secret, gets `401` (the server still checks the old one), signs the same request
again with the old one and keeps using it. After step 3 the old one gets `401` once, and the relay moves to the new
one. Each move costs one refused request and nothing is lost; the journal shows `internal_secret_switched` with
`secret: previous`, then `secret: current`. The relay accepts tokens signed with either secret for as long as both are
installed, which is why step 5 must not be skipped.

## 3. Environment variables

`/etc/assist-relay/relay.env` (owner root, mode `0644`). It holds no secret, only these names:

| Name | Required | What it holds |
|---|---|---|
| `RELAY_BIND` | yes | The loopback address and port nginx proxies to (the default is the loopback on port 8787). Never a public address. |
| `RELAY_SERVER_URL` | yes | The server's `https://` address for the internal API. Without it the relay fetches no keys and reports no usage. |
| `RELAY_PROVIDERS` | yes | `live` in production (`mock` only for a smoke test). |
| `RELAY_LOG` | no | The relay's log level: `info` (default), `debug`, `warn`… Libraries stay at `warn` whatever it says. |
| `RELAY_TOKEN_ISSUER` | no | The tokens' `iss`; leave unset (the default matches the server). |
| `RELAY_CONFIG` | no | A settings file replacing the built-in `config/relay.toml` (same shape, no secrets). Normally unset: the server's catalog sets models and modes. The limits of the answers (`[answers]`, with `room` for a model's own thinking) come from this file only, never from the catalog; a file without `room` gets the built-in 1000. |
| `RELAY_PACK_DIR` | no | An instruction-pack folder replacing the built-in pack (2.2.0). Normally unset: leave the line out. Since contract 1.9.0-u it must hold a **2.x pack** (the same files as `web/resources/prompts/assist`, version 2.0.0 or later): a 1.x pack names other blocks and the relay refuses to start with it. A line with nothing after it (`RELAY_PACK_DIR=`), a folder that doesn't exist or one with no `manifest.json` also stop the relay at start (exit code 2, with a line naming the folder and the way back). Every live prompt carries the session's own random tag id; `s0` is only the default of tests and tools. |
| `RELAY_SECRET`, `RELAY_SECRET_PREVIOUS` | **not here** | Given as the encrypted credentials `relay_secret` and `relay_secret_previous` (step 2). The environment would win over a credential, so leave them out. |

## 4. Build and install a release

Build on a machine with the same system as the VPS (Ubuntu 24.04, the same CPU architecture), or on the VPS itself,
with Rust 1.90 or newer (rustup):

```
cd services/assist-relay
cargo test --locked && cargo clippy --locked --all-targets -- -D warnings
cargo build --release --locked
REL=$(git rev-parse --short HEAD)
scp target/release/assist-relay <vps>:/tmp/assist-relay-$REL
```

On the VPS, each release goes in its own folder, and `current` points at the one in use:

```
REL=<the short commit>
sudo install -D -o root -g root -m 0755 /tmp/assist-relay-$REL /opt/assist-relay/releases/$REL/assist-relay
sudo ln -sfn /opt/assist-relay/releases/$REL /opt/assist-relay/current
sudo systemctl restart assist-relay
```

Keep the last three releases and delete older folders.

## 5. The systemd unit

The unit is one file in the repository, `deploy/relay/assist-relay.service`: the settings the relay needs (the user,
the secret as an encrypted credential, restarts, a 15 s stop, `MemoryMax=2G`, the sandbox) and the limits
deploy/relay/HARDENING.md explains. Its comments say why each line is there. Copy it to the VPS as it is, and again
whenever it changes; the only edit made on the VPS is the rotation line of section 2, for the length of a rotation:

```
scp deploy/relay/assist-relay.service <vps>:/tmp/assist-relay.service
# on the VPS
sudo install -o root -g root -m 0644 /tmp/assist-relay.service /etc/systemd/system/assist-relay.service
```

```
sudo systemctl daemon-reload
sudo systemctl enable --now assist-relay
sudo systemd-analyze security assist-relay        # should rate it "OK" or better
journalctl -u assist-relay -n 20 -o cat           # "listening", then "providers_fetched"
```

Memory: the load test measured 0.35 to 0.55 MiB per session (with launch day's everything on: a phone on every other
session and a Go deeper each; less per session the more there are). The worst case is **estimated**, not measured, at
about 1 MiB per session (the longest turns, the transcript at its cap and the most documents). `MemoryMax=2G` leaves the
rest of a 4 GB VPS to nginx and the system. See LOADTEST.md.

## 6. nginx and TLS

`/etc/nginx/sites-available/assist-relay` (linked into `sites-enabled` once the certificate exists, below). If the console runs on the same VPS, keep
its `default_server` block from docs/DEPLOY_VPS.md, which refuses unknown host names.

```
map $http_upgrade $connection_upgrade {
    default upgrade;
    ''      close;
}

server_tokens off;    # nginx's version stays out of every header and error page

# Per address: open relay connections, and new connections a minute (a WebSocket is one request when it opens).
limit_conn_zone $binary_remote_addr zone=relay_conn:10m;
limit_req_zone  $binary_remote_addr zone=relay_open:10m rate=30r/m;
# "Try a sentence": all of them come from the one address of the web server, so they have zones of their own.
limit_conn_zone $binary_remote_addr zone=relay_try_conn:1m;
limit_req_zone  $binary_remote_addr zone=relay_try:1m rate=10r/s;

server {
    listen 80;
    server_name <relay host>;
    return 301 https://<relay host>$request_uri;
}

server {
    # HTTP/1.1 only: the apps' WebSockets upgrade over HTTP/1.1.
    listen 443 ssl;
    server_name <relay host>;
    ssl_certificate     /etc/letsencrypt/live/<relay host>/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/<relay host>/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    add_header Strict-Transport-Security "max-age=31536000" always;

    location = /v1/assist {
        limit_conn relay_conn 20;
        limit_req zone=relay_open burst=20 nodelay;
        limit_conn_status 429;
        limit_req_status 429;
        proxy_pass http://127.0.0.1:8787;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection $connection_upgrade;
        proxy_set_header Host $host;
        proxy_buffering off;
        # The relay pings every 20 s and closes a socket silent for 60 s; nginx must not close it first.
        proxy_read_timeout 90s;
        proxy_send_timeout 90s;
        # Assist tokens travel in the Authorization header or the first message, never in the URL,
        # so the access log holds no token.
    }

    # The app's line of a call (only with `[calls] enabled = true`). The same as above: the ticket is in the header.
    location = /v1/call {
        limit_conn relay_conn 20;
        limit_req zone=relay_open burst=20 nodelay;
        limit_conn_status 429;
        limit_req_status 429;
        proxy_pass http://127.0.0.1:8787;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection $connection_upgrade;
        proxy_set_header Host $host;
        proxy_buffering off;
        proxy_read_timeout 90s;
        proxy_send_timeout 90s;
    }

    # A page of the website that follows a call: an answer that goes on for the whole call. The relay writes a comment every
    # 15 s, and every message has to leave at once. Its ticket is in the header too, never in the address.
    location = /v1/call/view {
        limit_conn relay_conn 20;
        limit_req zone=relay_open burst=20 nodelay;
        limit_conn_status 429;
        limit_req_status 429;
        proxy_pass http://127.0.0.1:8787;
        proxy_http_version 1.1;
        proxy_set_header Connection "";
        proxy_set_header Host $host;
        proxy_buffering off;
        proxy_read_timeout 90s;
        proxy_send_timeout 90s;
    }

    # Only the web server asks here, and signs each request (docs/MADAD_API.md, "Try a sentence"). nginx takes the whole body
    # before it passes it on (proxy_request_buffering is on by default): keep that, a slow sender then takes no place at the relay.
    location = /v1/madad/try {
        limit_conn relay_try_conn 32;
        limit_req zone=relay_try burst=40 nodelay;
        client_max_body_size 288k;
        proxy_pass http://127.0.0.1:8787;
        proxy_http_version 1.1;
        proxy_set_header Connection "";
        proxy_set_header Host $host;
        proxy_read_timeout 15s;
    }

    location = /healthz {
        proxy_pass http://127.0.0.1:8787;
        access_log off;
    }

    location / {
        return 404;
    }
}
```

Get the certificate before enabling the site (the site names its files, so `nginx -t` fails without them):

```
sudo certbot certonly --nginx -d <relay host> --reuse-key
sudo ln -s /etc/nginx/sites-available/assist-relay /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
```

- **Limits per address.** One app holds one connection per call and reconnects now and then, so 20 open
  connections and 30 new ones a minute (bursts of 20) per address leave room for an office or a mobile network
  where many people share one public address (carrier NAT is common in Pakistan), while one address can't hold the
  relay's capacity. Beyond them nginx answers `429` before the relay sees anything. The relay has its own ceiling for
  everyone together, `max_connections` in `[limits]` (1000, phones included; `503 relay_busy` beyond it), and of
  those, `max_awaiting_auth` (100) for sockets opened without the header that haven't sent their `auth` yet, so
  sockets that never sign in can't fill it. Each session needs 0.35 to 0.55 MiB measured and, estimated, at most
  about 1 MiB, so 1000 fit in the unit's `MemoryMax=2G`. Raise both together, with the VPS's memory, if real traffic comes close.
- nginx sets `TCP_NODELAY` on WebSocket proxying by default (`tcp_nodelay on`). Keep it on. Without it, small frames
  wait for acknowledgements and add tens of milliseconds per suggestion (LOADTEST.md).
- `--reuse-key` keeps the TLS key across renewals, so a public-key pin stays valid. If the apps pin the relay's key as
  they pin the server's, add its pins the same way as in web/DEPLOY.md ("Certificate pins for the device apps"),
  including a backup key, *before* the apps first connect.
- Certbot's timer renews the certificate on its own (`systemctl list-timers | grep certbot`).

## 7. Point the server at the relay

The server's `assist/start` and token refresh return the relay's address (`relay.url`,
`wss://<relay host>/v1/assist`). Set it in the server's assist settings, and make sure the server and the relay use
the same `assist_relay` secret. Then start a practice session from the console or an app and watch the journal:
`attached`, then a `suggestion` record per answer.

## 8. Health check

- **On the VPS:** `curl -fsS http://127.0.0.1:8787/healthz` →
  `{"status":"ok","version":"…","contract":"1.10.5","features":["companion"]}`, or
  `/opt/assist-relay/current/assist-relay --check-health` (exit code 0 when healthy; it reads `RELAY_BIND`).
- **From outside:** an uptime check on `https://<relay host>/healthz` every minute (the same service as the
  console's `/up`), with alerts. The answer holds no session data and needs no token.
- **What to watch in the journal:** `providers_fetch_failed` or `providers_refused` (the server link or the secret),
  `report_dropped` or `report_queue_full` (usage not reaching the server), many `auth_rejected` (tokens signed with
  another secret, or clocks apart: keep `systemd-timesyncd` on).
- **`empty_answer`** (session, model, output tokens, cost, `free`): a model ended without a word, so the next one
  answered. With `free: true` no usage record has it, so the provider's bill is higher than the usage page by these costs:
  at most `[budget] free_empty_cents` (10 US cents) for a session. A few in a hundred answers are normal. Many in many
  sessions mean that the model thinks longer than `[answers] room` allows; many in one session, a client that provokes them.

## 9. Logs and rotation

The relay writes one JSON line per event to standard output, and journald keeps it. The lines hold ids, numbers and
fixed labels only: no words anyone said, no model text, no tokens, no keys (the load test checks this). Cap the journal
so it can't fill the disk. `/etc/systemd/journald.conf.d/relay.conf`:

```
[Journal]
SystemMaxUse=1G
MaxRetentionSec=14day
```

`sudo systemctl restart systemd-journald`. At full load (50 sessions answering all day), the relay writes about
150 MB a day, so the 14 days fit unless the load is steady for days at a time. Then the 1 GB cap wins.
nginx's own logs rotate with the stock `/etc/logrotate.d/nginx` (daily, 14 kept).

Reading the logs: `journalctl -u assist-relay --since "1 hour ago" -o cat | jq -cR 'fromjson? | select(.event=="suggestion")'`
(`-R` with `fromjson?` skips systemd's own lines, which are not JSON).

## 10. Rollback

Every release stays in `/opt/assist-relay/releases/<commit>`. To go back:

```
ls -t /opt/assist-relay/releases                       # newest first
sudo ln -sfn /opt/assist-relay/releases/<previous commit> /opt/assist-relay/current
sudo systemctl restart assist-relay
curl -fsS http://127.0.0.1:8787/healthz && journalctl -u assist-relay -n 5 -o cat
```

- A restart, forward or back, closes every live connection with `1012`. The apps reconnect with their token. The
  sessions live in memory, so they start fresh (`ready.resumed: false`) and the app sends its `context_update` again.
  Restart outside busy hours when you can.
- If `/etc/assist-relay/relay.env` or a `RELAY_CONFIG` file changed with the release, put the previous one back too.
  Keep a dated copy next to it before every change.
- A release that exits with code 2 (a settings error) is not restarted by systemd: `systemctl status assist-relay`
  and the journal's `startup_failed` line say which setting is wrong (a release before contract 1.10.5 writes a
  wrong environment setting as a plain `assist-relay: …` line instead).

### Answer controls (contract 1.9.0-s): order and the one rollback you must not do

This release adds the thinking levels, the natural style and the Detailed and Humanize rewrites. Ship it in this
order, each one healthy before the next:

1. **The relay.** It reads settings leniently, tells apps `ready.thinking`, and still serves the apps and the server
   already out there.
2. **The web server.** Its providers answer now gives each model's `thinking` options and `usage_kinds`.
3. **The desktop app.** It sends the new settings and rewrites only to a relay that said `ready.thinking`, so an
   older relay still gets what it understands.

**Once the web server is live, do not roll the relay back to a release older than this one.** The older relay reads
the server's models strictly, refuses the new `thinking` key, and so fails to load the catalog: no model answers.
If the relay must go back, roll the web server back first, then the relay.

**Before rolling the web server back,** turn the natural style back into full answers. The older web server knows
only `keywords`, `outline` and `full`: its preps page fails on any prep saved as `natural`. In the web folder:

```
php artisan tinker --execute="echo App\Models\AssistPrep::withTrashed()->where('hint_level', 'natural')->update(['hint_level' => 'full']);"
```

It prints how many preps changed. The older web server refuses `natural` when a prep is saved (from the site or
an app), so none come back after the rollback.

## 11. Release gate: before `RELAY_PROVIDERS=live` serves anyone

The provider clients have been tested only against hand-written stand-ins of the providers' documented streaming
formats. Before the relay serves a real person on live providers, once the keys are in Admin -> API Credentials, run
the smoke binary once for **every enabled model** in the settings (today `claude-haiku-5-5`, `claude-sonnet-5-5`,
`claude-opus-5-5`, `openai/gpt-oss-120b`; add any model the server's catalog enables), from any machine with the
release build, with that provider's key set for the one command and never written to a file:

```
read -rs ANTHROPIC_API_KEY && export ANTHROPIC_API_KEY
target/release/assist-relay-smoke --model claude-haiku-5-5 --warm --yes --record tests/fixtures/sse/anthropic_answer.sse
target/release/assist-relay-smoke --model claude-sonnet-5-5 --yes --record /tmp/sonnet.sse
target/release/assist-relay-smoke --model claude-opus-5-5 --yes --record /tmp/opus.sse
unset ANTHROPIC_API_KEY
read -rs GROQ_API_KEY && export GROQ_API_KEY
target/release/assist-relay-smoke --model openai/gpt-oss-120b --yes --record tests/fixtures/sse/groq_answer.sse
unset GROQ_API_KEY
```

The gate passes when every run prints a first token, a text in the output contract's shape, token counts and a cost,
and exits 0; with `--warm`, the second request reads most of its input from the cache. Then read each recorded file
(it holds the model's text and no key), replace the hand-written fixtures with the recordings, run `cargo test`, and
commit them. If a run fails, the relay stays on `RELAY_PROVIDERS=mock` (or off) until the client is fixed. Repeat the
gate when a model id, the `anthropic-version`, or a provider's API changes.

## 12. Launch day: the relay's part of the deploy

The launch ships the relay, the web server and the apps together, in this order. Each step is healthy before the
next one starts. The relay goes first because it serves the apps and the server already out there unchanged: everything
it adds waits for someone to ask for it.

| Step | What | Why in this order |
|---|---|---|
| 1 | **The relay** (this page): build the release tag, install it into `releases/<commit>`, switch `current`, restart, then the checks below. | It reads the server's new token claims when they come (`budget.light_at_cents`, `tiers`, `deeper_left`, a phone's token with its own audience), and it only answers the apps' new messages (`app_features: ["upgrade_hint"]`, `go_deeper`, `companion_offer`). An older server or app sends none of them and sees no change. |
| 2 | **The web server** (the shared hosting, below): the code, then the migrations and caches, then preflight and one token mint. | It mints the tokens with the plan rules, gives the relay its routes and keys, and runs speech-to-text capacity (the second captions provider when the first is busy). The relay is already there to take the new tokens. |
| 3 | **The apps and their flags**: the app builds that declare `upgrade_hint`, then seven flags in Admin › Interface flags to everyone, each after a check on one account: `ca_card_v2`, `ca_prep_v2`, `ca_names` and `ca_tiers`, and, once their conditions are met, `ca_screen_help`, `ca_mic_prompt_v2` and `ca_privacy_v2`. The other two, `ca_phone_view` and `ca_project_folder`, stay off (Step 3 below). | An app that declares `upgrade_hint` to a relay that doesn't know it gets that relay's older Free behaviour, not the hint. A flag is the quick way back for its feature, so it goes last. |

### Before the restart

- Pick a quiet hour: a restart closes every live call's connection with `1012`. The apps reconnect with their token and
  the session starts fresh (`ready.resumed: false`).
- Note what runs now, for the way back: `readlink /opt/assist-relay/current` (the commit), the pack it reports
  (`journalctl -u assist-relay -o cat | jq -cR 'fromjson? | select(.event=="listening") | .pack' | tail -1`), and a
  dated copy of `/etc/assist-relay/relay.env` (and of the `RELAY_CONFIG` file, if one is set). No `listening` line
  left in the journal (it keeps 14 days or 1 GB): read the pack's version from that commit on the build machine,
  `git show <commit>:services/assist-relay/pack/manifest.json | jq -r .version`.
- `RELAY_PACK_DIR` stays out of `relay.env`: the relay carries the instruction pack (2.2.0, the same files as the web
  server's `resources/prompts/assist`). A line `RELAY_PACK_DIR=` with nothing after it stops the relay at start
  (exit 2, "RELAY_PACK_DIR is not valid: it is set but empty…"); delete the line.
- On the build machine: `cargo test --locked`, `cargo clippy --locked --all-targets -- -D warnings`, both evals
  (`assist-relay-eval --ci`, `assist-relay-screen-eval --ci`) and the load test (LOADTEST.md) pass on the release
  commit.

### Health checks after the restart

Run them in this order; stop at the first one that fails and roll back (below). The journal also holds systemd's
own lines, which are not JSON: `jq -R 'fromjson?'` skips them instead of stopping at the first one.

```
systemctl is-active assist-relay                                    # active
curl -fsS http://127.0.0.1:8787/healthz                             # {"status":"ok",…,"contract":"1.10.5","features":["companion"]}
curl -fsS https://<relay host>/healthz                              # the same, through nginx and TLS
journalctl -u assist-relay --since "5 min ago" -o cat | jq -cR 'fromjson? | select(.event=="listening" or .event=="providers_fetched" or .event=="startup_failed")'
```

1. **`listening`** once, with `"providers":"live"`, `"server":true` and **`"pack":"2.2.0"`**. Another pack version
   means a `RELAY_PACK_DIR` is set: take it out.
2. **`providers_fetched`** within about 10 seconds, and every 10 minutes after. `providers_fetch_failed` or
   `providers_refused` instead: the server's address or the `assist_relay` secret is wrong (section 2).
3. No **`startup_failed`**. A relay that exits with code 2 is not restarted by systemd: `systemctl status
   assist-relay` and the `startup_failed` line name the setting (a missing or wrong environment setting, the config
   file, or the pack folder). A release before this one writes a wrong environment setting as a plain line instead,
   `assist-relay: <the setting and what is wrong>`: `journalctl -u assist-relay -n 20 -o cat | grep '^assist-relay:'`.
4. **A practice session** from the console or an app: the journal shows `attached`, then a `suggestion` record per
   answer. In the app, the card shows the first words.
5. **The first 15 minutes of calls:**
   `journalctl -u assist-relay --since "15 min ago" -o cat | jq -rR 'fromjson? | .event // empty' | sort | uniq -c`.
   A handful of `auth_rejected` is normal (tokens from before the restart); many mean tokens signed with another
   secret or clocks apart. Any `report_dropped` or `report_queue_full` means usage isn't reaching the server.
   `companion` lines (`what`: `joined`, `replaced`, `closed`, `too_slow`, `stopped`, `session_ended`) appear once
   phones follow calls; many `too_slow` mean phones on networks that can't keep up (they reconnect by themselves).

### Step 2: the web server on the shared hosting

In the app folder (the `~/domains/*/public_html` that holds `artisan`), with the hosting's PHP 8.4:

```
PHP=/opt/alt/php84/usr/bin/php
# 1. A database backup first: hPanel › Backups › Databases, or (asks for the password; .env has the names)
mkdir -p ~/backups
set -o pipefail                                                     # a failed mysqldump fails the whole line
BACKUP=~/backups/echoledger-$(date +%F-%H%M).sql.gz
mysqldump --single-transaction -u <DB_USERNAME> -p <DB_DATABASE> | gzip > "$BACKUP" \
  && gzip -t "$BACKUP" && ls -lh "$BACKUP" || { rm -f "$BACKUP"; echo "NO BACKUP: stop here"; }
# 2. While the site is up: upload the release beside the live code, with its public/build, and vendor/ if composer.lock
#    changed (docs/runbooks/LAUNCH_DAY.md, step 2)
# 3. Maintenance mode while the code and the migrations change; go on when pgrep prints nothing (no queue worker left)
$PHP artisan down
pgrep -u "$(id -u)" -f "artisan queue:work"
# 4. Swap the new code in (.env, public/.htaccess and storage/ stay as they are), then
$PHP artisan migrate:status --pending                               # the new migrations, by name
$PHP artisan migrate:status | grep -c Pending                       # write it down: a rollback undoes exactly this many
$PHP artisan migrate --force && $PHP artisan optimize:clear && $PHP artisan optimize && $PHP artisan up
# 5. Wait 2 minutes: optimize:clear also empties the scheduler's and the workers' heartbeats, which preflight reads
$PHP artisan echoledger:preflight                                   # "Ready: every check passed."
bash <release folder>/check-php.sh --php $PHP --url https://<server>   # the script is in the repository's deploy/
```

The backup goes outside `public_html` (`~/backups`). Go on only when the last line lists the file with a size; `NO
BACKUP` means the dump failed (a wrong password or database name) and nothing was kept: fix it and run the backup lines
again, never `artisan down` without a backup. A failed migration stops the line there: the site stays in
maintenance mode; fix it (or put the backup and the previous code back) before `up`. While the site is down the
relay's calls to the server fail (`providers_fetch_failed` in its journal); it keeps the keys it has and fetches
again after `up` (step 3 below).

1. **Preflight all OK.** Anything else: stop there, fix it and run it again. No flag changes before it passes.
2. **One token mint, as the web check, before any flag.** On a test account that `live_assist` is already on for,
   start one session (an app's Live now, or `POST /api/assist/sessions`): `201` with `relay.url` and `relay.token`.
   The app connects with it and the relay's journal shows `attached` for it (check 4). End the session.
3. **The relay takes the new routes and keys** at its next `providers_fetched`, at most 10 minutes after the upload.
   Wait for it, or restart the relay to fetch at once (`sudo systemctl restart assist-relay`, in a quiet minute: it
   closes live calls with `1012`). Then repeat checks 2 and 4, with a `providers_fetched` from after the upload.

### Step 3: the apps and the launch flags

Once the app builds that declare `upgrade_hint` are out, set the flags in Admin › Interface flags exactly so:

| Flag | What it turns on | At launch |
|---|---|---|
| `ca_card_v2` | The card v2 on the desktop and the phone | **Everyone** |
| `ca_prep_v2` | The desktop Assistant page's three choices and Get ready's new result | **Everyone** |
| `ca_names` | The name "Call Assistant" in the apps, the console and the website | **Everyone** |
| `ca_tiers` | The Call Assistant rows in the plan comparisons (Pricing once it is on for everyone) | **Everyone** |
| `ca_screen_help` | Screen help, and its looks on the meter | **Everyone**, once the new privacy page is live |
| `ca_phone_view` | Show on my phone | Off: the phone app's side comes after launch |
| `ca_project_folder` | Screen help reading the call's project folder | Off for the first week, then **Everyone**, with the plans set to Business only first |
| `ca_mic_prompt_v2` | The "Record?" prompt's second look | **Everyone**, after a check in a call on a Mac |
| `ca_privacy_v2` | Every window private in calls, each with its own Show in screen shares switch | **Everyone**, after a check in a call on a Mac and one on Windows |

Turn each flag on for one test account first (its list), check the feature in an app there, then set it to Everyone.
docs/runbooks/LAUNCH_DAY.md, step 4, says what to check for each condition. The pricing rows for screen help (the screen
looks) and the project folder follow their flags: they show only while `ca_screen_help` or `ca_project_folder` is on for
everyone, so at launch Pricing shows the screen looks once `ca_screen_help` is on, and not the project folder yet.

**Turning on the other two later:** the same way, one test account's list first, then Everyone. The apps pick a change
up the next time they read their settings, and turning the flag back off is the quick way back. `ca_phone_view` also
needs this relay's `/healthz` to list `companion` (1.10.5 on); the server mints no phone token otherwise.

After step 3, a short live session on a Free test account in an app that declares `upgrade_hint`: Go deeper shows the
upgrade line and starts nothing, and fast answers go on.

### Rolling the relay back

```
ls -t /opt/assist-relay/releases                                    # newest first
sudo ln -sfn /opt/assist-relay/releases/<previous commit> /opt/assist-relay/current
sudo systemctl restart assist-relay
curl -fsS http://127.0.0.1:8787/healthz && journalctl -u assist-relay -n 5 -o cat
```

Then the same health checks, with the rolled-back release's own pack in check 1 (the one noted before the restart),
not 2.2.0, and check 3's plain `assist-relay:` line for a wrong setting. Put the noted `relay.env` (and
`RELAY_CONFIG` file) back if they changed with the release.

**The phone's view needs no wait.** Since contract 1.10.5 a phone's token has its own audience,
`assist-relay-companion`, always with `role: "companion"`. Every relay before it checks the audience against
`assist-relay` alone, so it refuses a phone's token at auth (`401 token_invalid` to the phone, `auth_rejected` with
reason `audience` in the journal) and can never take a phone for the desktop: the desktop's call goes on. Belt and
braces, still: turn `ca_phone_view` off first, then roll back, and turn it on again once the relay is forward again.
An older relay's `/healthz` lists no `companion` feature either, and the server mints no phone token for a relay
whose `/healthz` doesn't list it.

Going back past 1.10.1 costs only the upgrade line: an older relay ignores `app_features` and the Light line, so a
Free Go deeper gets a Light answer instead of the hint, and the month's 90 % line no longer switches Go deeper to
Light. Never go back past 1.9.0-s while the web server is live (section 10, "Answer controls").

## Checklist for a release

1. `cargo test --locked` and `cargo clippy --locked --all-targets -- -D warnings` green; the load test passes
   (LOADTEST.md); for the first live release, and after any provider change, the release gate (section 11).
2. Build, copy, install into `releases/<commit>`, switch `current`, restart.
3. `/healthz` answers. The journal shows `listening` and `providers_fetched`, and no `startup_failed`.
4. A practice session gets a suggestion.
5. If anything is wrong, roll back (step 10).
