# Live Assist relay: hardening checklist

The relay holds the apps' WebSockets during a call. It keeps provider keys and live transcripts in memory only, and
no files or database. This page lists what protects it and how to check each part on the VPS.

- **Who runs these steps:** Hassam or the release lead, on the VPS. The install steps are in
  `services/assist-relay/DEPLOY.md`. The machine scripts are in `deploy/vps/`. SSH is in `SSH_CHECKLIST.md`.
- **Files here:**
  - `assist-relay.service` is the systemd unit to install.
  - `tests/check-unit.sh` checks the unit (`bash deploy/relay/tests/check-unit.sh`).

## 1. What the relay enforces in its own code

These were checked on v1.1 at 705dddf4e. The relay must keep all of them. A change that weakens one needs a security
review first.

| Protection | Where | Value |
|---|---|---|
| Sign-in with a short-lived signed token (HMAC), checked before any other work | `src/auth.rs`, `src/server.rs` | Token at most 4096 bytes; the first message at most the token + 256 bytes |
| One connection per call session; a new one replaces the old (`superseded`) | `src/registry.rs` | One live session per person: the server refuses a second one (409 `session_active`) |
| Largest message, and largest frame | `config/relay.toml` `[limits]` | 2 MiB (room for documents) |
| Message rate: every data frame takes a token, binary frames too | `src/server.rs` | 40 a second, bursts of 80 |
| Connections for the whole relay | `max_connections` | 1000, then `503 relay_busy` |
| Ping, and closing a silent socket | `[session]` | Ping every 20 s; closed after 60 s of silence |
| No `unwrap()` or `expect()` on request paths | `src/` outside the tests | Checked: none |
| No unsafe code | `Cargo.toml` `[lints.rust]` | `unsafe_code = "forbid"` |
| Logs hold no transcript, token or key | `src/logging.rs` and its redaction test | Libraries log at `warn` only; tokens never travel in the URL |

## 2. Before every relay release

Run these in `services/assist-relay`. Each must be clean:

```
cargo test
cargo clippy --all-targets -- -D warnings
cargo audit
cargo deny check
```

- **No CI for the relay yet.** The GitHub workflows build the desktop apps and the website only, so these four steps
  run only by hand. Until a relay workflow exists, the release lead runs them and writes the result in the release
  notes.
- **`cargo audit` (23 Dec): clean.** The 4 advisories of 22 Dec (`serde_json` 1.0.154 and `url` 2.5.8) are gone: the
  lock has `serde_json` 1.0.157 and `url` 2.5.9.
- **`cargo deny` (23 Dec): clean.** `services/assist-relay/deny.toml` allows the licences the relay's crates use today,
  all permissive (MIT, Apache-2.0, BSD, ISC, Zlib, Unicode-3.0 and the like), so a crate under any other licence fails
  the check until someone looks at it. Crates in two versions are warnings, not failures.

## 3. The systemd unit

Install `assist-relay.service` from this folder: it is the only copy of the unit, which DEPLOY.md section 5 installs as
it is. Beside the relay's own settings it has these limits:

| Added | Why |
|---|---|
| `MemorySwapMax=0`, `LimitCORE=0` | Provider keys and live transcripts never go to swap or a crash file |
| `TasksMax=512` | Stops runaway threads long before the machine's own limit |
| `RemoveIPC=yes` | No shared-memory objects outlive the service |
| `SystemCallErrorNumber=EPERM` | A blocked system call fails, and the process (with every live call) is not killed |

The relay's own settings in it already include `NoNewPrivileges`, `ProtectSystem=strict`, `ProtectHome`, `PrivateTmp`,
`MemoryMax`, no capabilities, and the system call filter.

**Install:**

```
sudo install -m 0644 deploy/relay/assist-relay.service /etc/systemd/system/assist-relay.service
sudo systemctl daemon-reload
sudo systemctl restart assist-relay                 # in a quiet hour: live calls reconnect
```

**Check:**

```
systemctl show assist-relay -p TasksMax -p MemoryMax -p MemorySwapMax -p LimitCORE -p NoNewPrivileges
sudo systemd-analyze security assist-relay | tail -1        # expect "OK" or better (exposure 2.x or lower)
curl -fsS http://127.0.0.1:8787/healthz                     # {"status":"ok",…}
```

**Crash files machine-wide.** The unit already stops crash files for the relay. To stop them for every program on
the VPS:

```
sudo mkdir -p /etc/systemd/coredump.conf.d
printf '[Coredump]\nStorage=none\nProcessSizeMax=0\n' | sudo tee /etc/systemd/coredump.conf.d/no-dumps.conf
sudo systemctl daemon-reload
```

## 4. nginx in front

DEPLOY.md section 6 already sets these:
- TLS 1.2 and 1.3 only;
- HSTS;
- 20 open connections and 30 new ones a minute per address;
- 90 s proxy timeouts;
- 404 for every other path.

Add one line in the `http` block of `/etc/nginx/nginx.conf`, so the nginx version is not shown:

```
server_tokens off;
```

**Check:**

```
sudo nginx -t && sudo systemctl reload nginx
curl -sI https://<relay host>/healthz | grep -i '^server:'            # "server: nginx", with no version
curl -s -o /dev/null -w '%{http_code}\n' https://<relay host>/other   # 404
```

The relay listens on 127.0.0.1:8787 only. From another machine, `nc -vz <relay ip> 8787` must fail.

**Keep the relay on IPv4 only.** nginx counts its limits per address. One IPv6 user usually has a whole /64, which is
billions of addresses, so per-address limits would not hold them back. The site in DEPLOY.md listens with
`listen 443 ssl;`, which is IPv4 only. Keep it that way:
- add no `listen [::]:443`;
- add no AAAA record for the relay's name.

To add IPv6 later, first key the limits by /64 instead of by address, and test it.

**Check:**

```
dig +short AAAA <relay host>                   # empty
sudo ss -tlnp | grep ':443 '                   # 0.0.0.0:443 only, no [::]:443
```

## 5. Secrets

- **The relay's only secret is `assist_relay`.** It is kept as an encrypted systemd credential
  (`/etc/credstore.encrypted/relay_secret`), never in the unit, in `relay.env` or on a command line. Rotate it with
  DEPLOY.md section 2.
- **Provider keys are never on the VPS.** The relay fetches them from the server over the signed internal API and
  keeps them in memory only.
- **Check that no secret is in a file:**

  ```
  sudo grep -rIiE 'secret|key|token' /etc/assist-relay/   # setting names only, no values
  ```

- **Rotate `assist_relay` at once** if the VPS was reached by someone else, or if a backup of `/etc/credstore.encrypted`
  and `/var/lib/systemd/credential.secret` left the machine together.

## 6. Watching it

- **Uptime check:** `https://<relay host>/healthz` every minute, with alerts (DEPLOY.md section 8).
- **Ops checks:** `deploy/vps/harden.sh` installs the watchdog and resource checks.
- **In the journal, look into:**
  - many `auth_rejected`: tokens signed with another secret, or someone guessing;
  - `providers_refused`: the internal API refused the relay's signature;
  - frequent restarts: `systemctl show assist-relay -p NRestarts`.
