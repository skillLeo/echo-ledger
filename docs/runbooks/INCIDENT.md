# Incident runbook

What to do when something is badly wrong: the website is down, data may have leaked or been lost, a key has leaked,
or costs jump. Simple steps, in order. Keep calm, one step at a time.

## How bad is it

| Level | Examples | React |
|---|---|---|
| **S0** | the website or the apps are down for everyone; someone may see another person's data; data lost; a key leaked; a big cost jump | now, any hour; the owner is told at once |
| **S1** | a main feature is broken for many: sign-in, uploads, transcription, the Call Assistant, payments | within the hour |
| **S2** | one feature broken for some people, with a way around it | the same day |

## Rules during an incident

- **One person leads** and is the only one who changes the server. Others look and report to them.
- **Write a log as you go**: time, what you saw, what you did. Local only: `~/EchoLedgerTeam/incidents/<date>.md`.
- **Never paste a key, password or token** into the log, a chat or an email.
- **Don't delete logs or data** to "clean up": they show what happened.
- **The owner decides** anything about telling users, payments, keys, deleting real data and new releases.

## The first hour

**Minutes 0–5: is it real?**
1. Open the status page and UptimeRobot (docs/runbooks/MONITORING.md). Which checks are red?
2. Open `https://<server>/healthz` from a phone on mobile data (not the office Wi-Fi). The word next to
   each check says what is broken.
3. Name one person in charge, start the log, set the level (S0/S1/S2).

**Minutes 5–15: tell people, stop the harm**
1. Status page note (UptimeRobot → the status page → Announcements):
   > We are looking into a problem with *[the website / uploads / the Call Assistant]*. Recordings on your phone or
   > computer are kept and upload when it is fixed. Next update within 30 minutes.
2. Stop the harm, by what happened:

| What | First step |
|---|---|
| Website down | Hostinger's status page and hPanel. `/healthz` says which part. Cloudflare error 521/522: the hosting does not answer; 526: the hosting's certificate. |
| Just after a deploy | Roll back as docs/runbooks/ROLLBACK.md says: the web first, then the relay; the code and its migrations first, the database only if the owner decides. |
| Someone may see another person's data | Turn the feature off (Admin → Interface flags) or put the site in maintenance: `php artisan down`. Keep the logs. Start the user notice below (72 hours). |
| A key or password leaked | Change it now (table below). Then look for misuse in the provider's dashboard. |
| AI or speech costs jump | Admin → Settings → Storage → Monthly limit → **Turn off now**: tick the feature, Save (docs/runbooks/AI_SPEND_SWITCHES.md, "The fastest stops"). Then find the account causing it in Admin → Server usage. The provider's key comes last: turning it off in the provider's dashboard, or deleting it in Admin → API Credentials, stops everything that uses it. |
| Data lost or damaged | Stop writing to it (maintenance mode). Don't restore over the live database: docs/runbooks/BACKUP_RESTORE.md. |
| The Call Assistant relay down | `systemctl status assist-relay` and `journalctl -u assist-relay -n 100` on the relay server; the watchdog restarts it after 3 failed checks. |

**Minutes 15–60: fix or work around**
- Fix the cause, or find a way around it and say so on the status page.
- Update the status page every 30 minutes, even if nothing changed ("still working on it").
- When it is fixed: watch the monitors for 30 minutes, then post "Resolved" with one line on what happened.

**Within 2 days: the write-up** (local, `~/EchoLedgerTeam/incidents/`): what happened, who was affected and for how
long, the timeline, the cause, what fixed it, and what stops it happening again. No blame.

## Changing keys

Change a key at once if it was seen by anyone who should not have it: pasted in a chat, committed, in a screenshot, on
a lost laptop. Make the new one, put it in place, check, then delete the old one. Update the password manager.

| Key | Where it lives | How to change it | What people notice |
|---|---|---|---|
| Provider API keys (AssemblyAI, Soniox, Anthropic, Gemini, Groq, OpenAI, ElevenLabs, Azure) | Admin → API Credentials | New key in the provider's dashboard → paste → test a short recording or a Call Assistant answer → delete the old key at the provider | Live captions or a Call Assistant answer running at that moment may stop once |
| AssemblyAI and ElevenLabs webhook secrets | Admin → API Credentials | Generate (AssemblyAI) or copy the new secret from ElevenLabs | Nothing: a transcript whose webhook was missed is fetched by `stt:reconcile` within 15 minutes |
| Turnstile secret | Admin → API Credentials → Turnstile | Cloudflare → Turnstile → the widget → rotate the secret → paste | Nothing |
| Email password (the From address in Admin → Settings → Email) | `.env` `MAIL_PASSWORD` (or Admin → Settings → Email) | hPanel → Emails → change password → paste → `php artisan optimize` → send a test email | Nothing |
| Database password | `.env` `DB_PASSWORD` | hPanel → Databases → change → paste → `php artisan optimize` straight away | A minute of errors between the two steps |
| Backup bucket token | `.env` `BACKUP_S3_KEY`, `BACKUP_S3_SECRET` | Cloudflare R2 → API tokens → new token for that bucket → paste → `php artisan optimize` → `php artisan echoledger:backup --check` → delete the old token | Nothing |
| `BACKUP_ENCRYPTION_KEY` | `.env` | `openssl rand -base64 32` → password manager first → `.env` → `php artisan optimize` | Nothing. **Keep the old key 30 days**: older backups open only with it. The list of deletions needs only the new key: within a minute all of it is encrypted again and sent (`php artisan echoledger:send-deletions` then says "Nothing new to send") |
| Connector keys (`storage/oauth-*.key`) | the server's `storage/` | `php artisan passport:keys --force` → `chmod 600` → password manager | Everyone connects Claude or ChatGPT again |
| Relay secret | the relay server and Admin | services/assist-relay/DEPLOY.md §2 "Rotating the secret" (relay first, then the server) | Live calls reconnect once |
| `APP_KEY` | `.env` | **S0, the owner's yes first; the server admin runs it.** 1. `php artisan key:generate --show` → the password manager first. 2. `.env`: the new key in `APP_KEY`, the old one in `APP_PREVIOUS_KEYS` → `php artisan optimize` → `php artisan queue:restart` (a worker started before that goes on sealing with the old key). 3. `php artisan echoledger:sign-out-everyone` (counts only), then the same with `--apply` (asks). 4. `php artisan echoledger:reseal-secrets` (counts only), then with `--apply`; run it again until it says 0 old key and 0 unreadable. 5. Wait 3 hours after the last run of step 4, even though the command says the old key can go: a call or practice still running keeps text sealed with the old key for up to 3 hours. Then run step 4 once more; it must say 0 old key again. Then remove `APP_PREVIOUS_KEYS` → `php artisan optimize`. Until step 5 is done the old key still opens the stored fields and signs links | Everyone signs in again on every browser, device and connected Claude or ChatGPT app |
| `ECHOLEDGER_RECORDINGS_KEY` | `.env` | **Never changed while recordings exist** (they open only with it). If it leaked, the files are still safe unless the server's disk or the backup bucket also leaked: treat that as S0 and ask the server admin | — |
| A person's device token | the server | Settings → Devices → remove the device; or "Sign out everywhere" | That device signs in again |
| Everyone's sign-ins (a leaked copy of the database or of sessions) | the server | **The owner's yes first.** `php artisan echoledger:sign-out-everyone` shows what it would end; with `--apply` (it asks) it ends every browser session, remember-me token, device token, unused sign-in code and connector token, and writes one audit line | Everyone signs in again; recordings and settings are not touched |
| App signing keys (Windows, Mac, Android, updates) | The Mac certificate: GitHub Actions secrets. The updater key and the Android release key: the release owner's Keychain and an offline copy | **S0: stop all releases** and follow docs/SIGNING.md with the release owner | People may need a fresh install |
| ntfy topic | `.env` `ERROR_ALERT_WEBHOOK_URL`, the relay server's `alert.env` | A new long random topic → subscribe on the phone → both places → `php artisan optimize` on the web server → `curl -d test <new topic URL>` from each server and see it arrive | Nothing |
| Accounts (Hostinger, Cloudflare, Google, Play, Apple, Microsoft, GitHub, Sentry, UptimeRobot) | — | Change the password, check two-factor is on, sign out other sessions, look at the account's activity log | Nothing |

## Telling users: the 72-hour notice

When personal data may have been seen, changed or lost by someone who should not have it, the people affected are
told **within 72 hours** of us knowing, even if not everything is known yet. The owner approves the text and sends it.
Send it in English and Urdu, by email to each affected account, and put a short version on the status page.

> **Subject: About your EchoLedger account: a security problem on [date]**
>
> Hello,
>
> On **[date]** we found a problem in EchoLedger that **[may have let another person see / changed / lost]** some of
> your data.
>
> **What happened:** [one or two plain sentences, no technical words].
>
> **What data:** [for example: the titles of your recordings and the date they were made. Not your password, and not
> the recordings themselves]. **[Or: we do not know yet; we will write again by [date].]**
>
> **What we have done:** we fixed the problem on **[date, time]**, [changed the keys involved / signed every device
> out / restored the data from the backup of [date]].
>
> **What you can do:** [for example: sign in again; check Settings → Devices and remove any device you do not know;
> change your password if you use it on other websites]. You do not need to do anything else.
>
> We are sorry. Keeping what you record private is the most important thing we do. If you have a question, reply to
> this email or write to **[support address]**.
>
> [name]
> EchoLedger, [company]

Keep a list of who was told and when (local, with the incident log). If the data of people in the European Union is
involved, the same 72 hours apply to the data protection authority: ask a lawyer before sending.
