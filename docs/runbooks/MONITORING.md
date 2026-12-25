# Monitoring: uptime, errors and the status page

How we find out about a problem before users tell us. docs/ADMIN_GUIDE.md §7d has the owner steps for the pieces that
already exist; this page is the full list, the status page and the error-reporting plan.

## What already runs

| Piece | What it catches | Where it reports |
|---|---|---|
| `/healthz` on the server | database, cache, storage, the cron (scheduler), the queue, the nightly backup | an outside monitor (below) |
| `echoledger:heartbeat` → healthchecks.io (`HEALTHCHECK_PING_URL`) | the cron stopped | healthchecks.io → email, phone |
| Error alerts (`ERROR_ALERT_WEBHOOK_URL`, `ERROR_ALERT_EMAIL`) | a 500, a job that failed for good, a failed backup, the list of deletions not reaching the backup bucket for 10 minutes | ntfy on the phone, email |
| `echoledger:health --report` every 5 minutes | a PHP extension missing, the recordings cipher broken | admin banner, email |
| `assist:relay-check` every 5 minutes | the Live Assist relay does not answer | Admin → Usage → Call Assistant stats |
| The relay VPS's watchdog and resource checks (deploy/vps) | the relay hangs; CPU, memory or disk over 80 % | ntfy (`/etc/echoledger-ops/alert.env`) |

All of these stop when the server stops. Only an outside monitor sees that.

## Outside checks (UptimeRobot Free)

UptimeRobot's free plan: 50 monitors, a check every 5 minutes, keyword monitors and one status page; since September
2026 it may be used for a business. SSL-expiry and heartbeat monitors are paid, and not needed here: a broken
certificate makes the keyword checks fail, and healthchecks.io covers the cron.

| # | Name on the status page | Type | Address | Up when | Why |
|---|---|---|---|---|---|
| 1 | Website | Keyword | `https://<server>/` | the page contains `EchoLedger` | the public site loads |
| 2 | Recording and transcripts | Keyword | `https://<server>/healthz` | the page contains `"status":"ok"` | database, queue, cron, storage, backup |
| 3 | Console sign-in | HTTP(s) | `https://<server>/app/login` | 200 | people can sign in |
| 4 | Claude and ChatGPT connector | Keyword | `https://<server>/.well-known/oauth-protected-resource` | the page contains `authorization_servers` | the connector's first request works |
| 5 | Call Assistant | Keyword | `https://<relay host>/healthz` | the page contains `"status":"ok"` | the Live Assist relay |

Settings for each: interval 5 minutes; alert after 2 failed checks in a row (one slow answer is not an outage); alert
contacts: the owner's email and the UptimeRobot phone app. Don't use `/up`: the hosting answers it with 403.

Check #2 is the one that matters most: it fails when the cron stops, when jobs wait more than 15 minutes, or when the
last backup is more than 36 hours old. When it goes red, open `/healthz` in a browser: the word next to each check
says which one failed.

**Test once:** the server admin runs `php artisan down` for about 12 minutes (the monitors check every 5 minutes and
alert after 2 failures; a shorter test sends nothing). Monitors #1 to #4 go red (maintenance mode answers 503
everywhere), the phone gets a push, and they go green after `php artisan up`.

**Domain:** check when `<your-domain>` expires at the registrar (hPanel → Domains) and turn on **auto-renew**. A domain that lapses takes the website, the apps and the email down together.

## The status page

One page people can open when something seems wrong, so support is not flooded and they know we know.

1. UptimeRobot → **Status pages** → **+ New status page**: name **EchoLedger status**, monitors #1–#5 in that order,
   with the names in the table (no internal addresses shown).
2. Copy its address. A custom address such as `status.<your-domain>` is on paid plans; the free address is fine to
   start.
3. Link it from the website's footer and the console's Help ("Service status").
4. During an incident, post a short note on it (UptimeRobot → the status page → **Announcements**), as in
   docs/runbooks/INCIDENT.md.

Better Stack's free plan (10 monitors, 3-minute checks, a status page, alerts by email and Slack only) is the
alternative. Use one service, not two.

## Error reports (Sentry)

Built in, and off until a DSN is set. Error alerts above already reach the phone; Sentry adds grouping, counts and
history, so we see which error hits how many people after a release.

### Server (website and console)

- Package `sentry/sentry-laravel` 4.32.0; settings in `web/config/sentry.php`, the clean-up in
  `web/app/Support/SentryScrubber.php`, and one line in `web/bootstrap/app.php`.
- Sentry account: the owner creates the organization in the **EU region** (`de.sentry.io`; it cannot be changed later),
  one project "echoledger-server", and puts its DSN in the server's `.env` as `SENTRY_LARAVEL_DSN`. Never in a chat.
  Empty means off. The free plan has 5,000 errors a month and 1 user.
- Settings, so no personal data goes out:
  - `send_default_pii` false (no cookies, headers or IP address);
  - `max_request_body_size` `never` (nothing anyone typed or uploaded);
  - breadcrumbs: SQL statements without their values and queue job names only (no logs, cache, Livewire, commands,
    outside HTTP calls such as the ntfy topic or the heartbeat ping, or notifications);
  - no traces, profiles, logs or metrics (errors only);
  - `before_send`: the user is the account id only; the request is its method and route pattern (`/s/{token}`), never
    the address; no headers, cookies, body, function arguments, extra data or host name; messages go through the same
    clean-up as the error alerts (email addresses, links, long numbers and quoted names taken out);
  - `release` is the deployed commit, `environment` is `production`.
- The privacy policy names Sentry as a processor before the DSN is set: "Sentry (Functional Software, EU): error
  reports with the kind of error, the file and line, and the page's route; never recordings, transcripts, names or
  email addresses."

### Relay (Call Assistant)

- Crate `sentry` 0.49.6 (MIT licence), in `services/assist-relay/src/error_reports.rs`: panics and `error` log events
  only, DSN from `SENTRY_DSN` in the relay's environment file (empty means off).
- A report carries the kind of error, its stack, the log event's fixed label, the OS and the Rust version: never the
  text of a panic or an error (it can quote data), other log fields, breadcrumbs or the host name.

### Desktop app (Mac and Windows)

The owner's decision of 23 Dec (§7): Sentry for the apps too, as the free plan allows. The desktop has it at launch.

- Crate `sentry` 0.49.6, the relay's, with only `backtrace`, `contexts`, `panic` and `reqwest` (the app's own reqwest
  with rustls and ring: no second TLS stack, no OpenSSL), in `desktop/src-tauri/src/error_reports.rs`.
- What is reported: a panic in the core, and a window's uncaught error, an unhandled rejection with an Error, or a
  window that could not draw (`desktop/src/lib/errorReports.ts`, through the `error_report` command). A crash that is
  not a panic (the system ending the app) is not.
- A report carries the kind of error, its stack and places in the code (home folders as `~`, email addresses and IP
  addresses taken out), the window's name and a fixed label, the app's version, the OS, the Rust version and the
  computer's model and chip. Never the text of a panic or an error (it can quote a transcript, a name or a path), a
  user, a request, breadcrumbs, extra data, tags, the host name or the computer's name. A window's frames outside the
  app's own scripts are left out. Each kind of window error goes once per run, and at most 25 a run.
- Settings › Privacy › **Send error reports**, on by default, this computer only; off, nothing is sent. Never in the
  smoke test.
- The DSN: a repository **variable** (not a secret, never in the sources) `SENTRY_DSN_DESKTOP`, built in by the
  tauri-action steps of `desktop-mac.yml` and `desktop-windows.yml`. Unset or empty: the app sends nothing. A v* tag's
  build reports as `production`, any other CI build as `staging`. For a local test, a debug build reads
  `ECHOLEDGER_SENTRY_DSN` in its place (empty turns it off); a release build never does.
- In the Sentry project ("echoledger-desktop", EU region): turn on **Prevent Storing of IP Addresses** and keep the
  default data scrubbers on, so the server keeps no address of the computer that sent a report either.
- The privacy policy names Sentry for the apps: "error reports from the apps with the kind of error and where in the
  app it happened, which you can turn off in Settings; never recordings, transcripts, names, files or email addresses."

### Phone app: error reports

The owner decided on 23 Dec 2026 that the apps report errors too, with the same scrubbing as the server and relay.

- **Library:** `io.sentry:sentry-android-core` only, exact version in `mobile/gradle/libs.versions.toml`; no NDK,
  replay, performance or Gradle plugin. Its start-up provider is removed: the app starts it itself.
- **When:** only in a build made with the phone project's DSN (`SENTRY_DSN_PHONE`, a Gradle property or environment
  variable; empty means off) and while Settings › Privacy & data › **Send error reports** is on (on by default).
  Turned off, reports stop at once and reports waiting to be sent are deleted.
- **What a report carries:** the error's type and stack, the release and app version, the phone's maker and model, the
  Android version. Never the error's text (it can quote a transcript, a name or a number), a message, the user (not
  even an install id), a request, breadcrumbs, tags, extra data, the device's name or ids, the time zone or language,
  screenshots, the view hierarchy, thread dumps or native crash files (`mobile/app/src/main/java/com/echoledger/mobile/reports/`).
- **No sessions or performance:** no release-health sessions, traces, profiles or logs.
- **In Sentry (the project's settings):** Data Scrubber on, "Prevent Storing of IP Addresses" on.
- **Play:** Data safety's Crash logs and Diagnostics answers say collected, not shared, optional (docs/LAUNCH.md).

## Who reacts

| When | Who | First step |
|---|---|---|
| A monitor goes red | the server admin during working hours; the owner's phone at other times | open `/healthz` and the status page; start docs/runbooks/INCIDENT.md if it is still red after 10 minutes |
| A backup fails | the server admin | `php artisan echoledger:backup` by hand; the error says why |
| The relay is down | the server admin | the relay VPS: `systemctl status assist-relay`, `journalctl -u assist-relay -n 100` |
