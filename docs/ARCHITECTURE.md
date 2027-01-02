# Architecture

EchoLedger has three applications: a Laravel server, a Tauri desktop app and a native Android app. They share
one data model and one REST API ([`API.md`](API.md)). The server is the system of record. The device apps
capture audio, show live captions and upload finished recordings. Every device reads the same library.

```mermaid
flowchart TB
    subgraph Server["Server (web/)"]
        API["REST API<br/>Sanctum device tokens"]
        ADM["Admin console<br/>Filament · passkeys · TOTP MFA"]
        PUB["Share pages<br/>/s/{token}"]
        Q["Database queue<br/>cron-driven"]
        STT["STT manager<br/>5 drivers"]
        ST[("Encrypted recordings<br/>secretstream")]
        DB[("MySQL / MariaDB / SQLite")]
    end
    D["Desktop app<br/>Rust core + React"] -->|HTTPS| API
    A["Android app<br/>Kotlin + Compose"] -->|HTTPS| API
    API --> DB
    API --> ST
    ADM --> DB
    PUB --> DB
    PUB --> ST
    Q --> STT
    STT -->|final jobs| P[("Speech providers")]
    P -->|signed webhooks| API
    D -.->|live audio, short-lived token| P
    A -.->|live audio, short-lived token| P
```

## Shared vocabulary

These values are identical in the database, the API, the Rust and Kotlin enums, and the UI labels.

| Concept | Values | Notes |
|---|---|---|
| `source_device` | `phone` · `desktop` · `web` | Derived on the server from the device platform. Clients never set it. Always shown with an icon and a text label. |
| `source_app` | `whatsapp` · `whatsapp_business` · `whatsapp_web` · `google_meet` · `zoom` · `microsoft_teams` · `voice_note` · `other` | Set by auto-detection (desktop classifier, Android call package) or by the user. Decided once when a recording starts and kept for the whole session. |
| Channel 1 | **Me** | The local microphone. The left channel of a stereo artifact. |
| Channel 2 | **Client** | The other party: system audio on desktop, far-end VoIP audio on Android. The right channel. |
| Mono | **Speaker** | Voice notes and microphone-only recordings. |

## Data model

All public identifiers are ULIDs (users and workspaces use integer ids). Capture sessions are soft-deleted, and the
soft-delete rows act as sync tombstones.

**People and places**

| Table | Purpose | Key constraints |
|---|---|---|
| `users` | Console accounts: `is_super_admin`, `current_workspace_id`, TOTP secret and recovery codes (encrypted). `spoken_to_as` is how Arabic and Urdu speak of the person (`her`, `him`; null: not said), as they said it themselves. | A user needs a workspace membership or `is_super_admin` to open the console. |
| `plans` | Limits: `monthly_minutes`, `storage_bytes`, `max_devices` (null = no limit). | Default plan "Personal". |
| `workspaces` | The unit that owns data: name, `plan_id`. | Every root table below has a `workspace_id`. |
| `workspace_user` | Membership with a `role` (`owner` or `member`). | Unique `(workspace, user)`; a workspace always keeps one owner. |
| `devices` | Paired desktop and phone installs: platform, versions, `last_seen_at`, `workspace_id`. The Sanctum tokenable. | Revoking a device deletes its tokens. |
| `device_pairing_codes` | One-time codes, stored as SHA-256 hashes, with the workspace they join. | Valid 10 minutes, single use. |
| `passkeys` | WebAuthn credentials for console sign-in. | Unique `credential_id`. |
| `audit_events` | Who did what: sign-ins, deletes, exports, share links, credential changes. Never stores secrets. | Kept 365 days; an erased account's entries stay without the person (no account, device, IP, browser or details). |
| `notifications` | The activity centre (Laravel database notifications). | Written synchronously. |

**Recordings and transcripts**

| Table | Purpose | Key constraints |
|---|---|---|
| `clients` | People or companies: name, colour, avatar, pinned, language, retention days, speaker names, text replacements. `spoken_to_as` is how a page after a call and the translation of a call speak to each person of it, by name (`her`, `him`, `both`; not there: not asked yet), as our user said it (`App\Services\Madad\SpeakTo`). `link_yes_at`: its share links may also open what comes in by itself (`App\Services\Sharing\LinkYes`). | Unique per user in the database; names are also unique per workspace by validation. |
| `client_keyterms` | Vocabulary hints per client. | Unique `(client_id, term)`, max 100 characters. |
| `capture_sessions` | One conversation: source labels, client, title, timing, `pauses`, status, final provider, `pinned`, `keep_forever`, `speaker_names`, `media_erased_at`, `link_waits` (it came into its project by itself: no share link of a project opens it before the yes). | Unique `(device_id, client_ref)` makes creation idempotent. Soft deletes are the tombstones and the undo bin. |
| `session_markers` | Bookmarks: `at_ms`, tag, note, source (`device` or `web`). | Indexed by session and time. |
| `session_labels` | Free labels on a recording. | Unique `(session, label)`. |
| `recordings` | 1–3 artifacts per session: `primary`, plus optional `channel_1` and `channel_2`. Holds the upload state and the encrypted file path. | Unique `(capture_session_id, role)`. |
| `transcripts` | At most one `live`, one `final` and one `alternate` (second engine) transcript per session: provider job ids, normalized segments, status, language, `error_code`, `edited_at`. | Unique `(capture_session_id, kind)`. FULLTEXT index on the text (MySQL / MariaDB). |
| `engine_runs` | Compare engines: runs that stand beside another version of the same engine, and versions that wait for their turn. A finished run moves here from `transcripts` with its id, so its cost stays its own in `usage_ledger`. | Unique `(capture_session_id, provider, version)`; has a `workspace_id`; cascades with the recording. Text, segments, details and error are encrypted; never searched, shared or synced. Finished runs are in the person's **Export my data**. |
| `transcript_revisions` | Every edit with its author: `original`, `edit`, `replace`, `restore`. | Cascades with the transcript. |
| `share_links` | A link's SHA-256 token hash, password hash, expiry, revocation, audio flag, view count. | Unique `token_hash`; the token itself is never stored. |
| `share_link_views` | Every opening: `viewed`, `wrong_password` or `audio`, with a keyed hash of the IP. | Cascades with the link. |

**Facts with proof (People & projects)**

A project (`clients`) can say what it is (`kind`: client, supplier, developer, team, project or interview; empty changes
nothing on its pages; the checks then do not know for whose good a change is) and holds what was really said and agreed. Every row carries the project, its workspace and its maker
(`App\Models\Concerns\BelongsToClient` fills them from the project and refuses a link to another project), and goes with any of
the three. Words, values and the text of an agreement are encrypted.

**One door.** Only `App\Services\Madad\ProjectFacts` reads and writes these tables. It opens with the project, its workspace and
its person together and throws when one is missing, when they do not belong together or when somebody else is signed in; every
query names the three again. It gives plain rows, never models. `tests/Feature/Facts/OneDoorTest.php` searches the application for
any other way in: a job, a page or an API call that needs facts asks this class. A page that anybody with a link can open
never gets the door: the page of an agreement calls `ProjectFacts::onPage` with the ids of its link's own row and gets the newest
sent version, its text and one answer to it (`App\Services\Madad\AgreementOnPage`), nothing else.

| Table | Purpose | Key constraints |
|---|---|---|
| `client_topics` | What facts are about (the website price, the first payment), named in English, Arabic and Urdu. `client_topic_covers` says which topics another one holds. | Unique `(client_id, slug)`. |
| `client_facts` | One fact, one row, one proof: the exact quote cut from our own transcript line or page, the value the number reader found in it, who said it, when, and where it stands. | Goes with the transcript or file it quotes. Used only while its proof opens (`withOpenProof`). A keyed fingerprint, unique per project, keeps a source read twice from adding a fact twice. What people say yes to in a call is `accepted`. It is `agreed` (or `cancelled`) once somebody closed it (`closed_by`): both sides in a read back, or the person who taps "Right". The database refuses both from a document, a voice note or a web page, and from a call without the other side's yes or without knowing who spoke. |
| `client_fact_sources` | Which calls, voice notes and files were read for facts: waiting, reading, read, failed or skipped, with counts of what was kept and thrown away, never words. | One row per recording and per file. |
| `client_rules` | The person's own rules ("not below 4,500"), private by default. | A table of their own, so no query of facts returns one. |
| `client_agreements` | A deal both sides said yes to: its exact text in all its languages, the read-back and both yes lines. A change is a new version. | Unique `(root_id, version)`. The text of a version never changes: `text_hash` is its SHA-256, a yes carries the hash it was said to (`yes_hash`), and the database refuses a yes under another text. A text exchanged past the application no longer fits its hash and is not given out. Stays when the call it was agreed in is deleted. |
| `client_places` | Where the person of a project is (country, and a city when it is in the list), as our user said it, for the days off and the clock on their side. Without a country they were asked and did not say. | One row per project. Read and written by `App\Services\Madad\Where` only. What a phone number suggests is never stored. |
| `client_sentences` | The questions our user can begin a call with, encrypted, with a mark of the facts they were made from. `writing` until the answer is there; `written` without any when none was good enough. | One row per project and mark, made under the lock of the project before the model is asked, so nobody asks twice. Rows of other facts go every night (`madad-forget-old-sentences`). Written by `App\Services\Madad\Pack\Sentences` only, through `ProjectFacts`. |
| `client_page_drafts` | A page after a call while it is prepared: its lines with the questions to its owner that are still open (a line with one stands on no page), what was left out and why, encrypted. Only its owner sees it, and nothing of it goes to the other side. `waiting`, `written` (one model wrote it, nobody checked it yet), `ready` or `failed`. | One row per recording. Goes with its recording and its project, and when the recording moves to another project. Read and written by `App\Services\Madad\PageDrafts` and `Agreed\Draft\PageMaker` only. |

One closed fact stands for each topic: the `agreed` or `cancelled` one that was said last, whatever order the calls are read in.
`ProjectFacts` marks the others as replaced when it saves one (`addFact`) and when the person taps "Right" (`confirm`), and
replaced stays replaced. What was only said, offered or accepted replaces nothing. The deal of a topic (`ProjectFacts::deal`) is the
one that stands, when it is `agreed`, not marked "Not important", and its proof opens. There is no deal while it is not sure:
while another value that was said later waits for the person, and while a later call was not read for facts, unless the person tapped
"Right" after that call (`ProjectFacts::reading`).

What the person answers about a fact goes through the same class. "Right" (`confirm`) makes a yes that waited a deal. "Fix" (`fix`)
saves what they typed as a fact of their own, of the same moment, in place of the old one, which stays readable. "Not important"
(`notImportant`) takes a fact out of every list and count, and nothing older comes back. Asked which of two values is right they pick
one (`choose`), and it stands whichever was said last. What they typed or picked belongs to the call or paper it is about and goes
with it, so a call that was in the wrong project leaves nothing behind. All of this holds when a call is read again, though its old
facts go with its old words: `client_topics.answered_at` keeps when the person answered. The same value heard once more keeps their
answer and is not asked again (the same words on another line of the call are another statement), another value waits for them, and
only a call that is read for the first time after their answer brings a newer deal by itself. Everything saved here locks the
project's row before it reads, so of two presses at the same moment the second sees the first; what decides is read with a lock,
because a transaction that began earlier still shows a plain read the old rows. The order is the one of all locks: the workspace, the
person, the transcript and the recording or file of a new fact, then the project.

**Money and housekeeping**

| Table | Purpose | Key constraints |
|---|---|---|
| `usage_ledger` | Minutes and cost: streamed minutes reported by devices (`source = device`) and final minutes written by the server (`source = server`). | Unique `(user_id, report_id)`; no foreign key to transcripts, so the history survives pruning. |
| `settings` | Non-secret JSON settings: retention, provider per use case, provider options, budget and prices, SPKI pins. | — |
| `credentials` | Provider secrets, encrypted with Laravel's `encrypted` cast. | Unique `(provider, key)`. Write-only in the UI. |
| `webhook_events` | Raw provider callbacks for idempotency and audit. | Unique `(provider, idempotency_key)`. |
| `provider_deletions` | Retry queue for erasing provider-side copies; a row stays until the company confirms. | Unique `(provider, provider_job_id)`. |
| `storage_deletions` | Retry queue for files a recordings bucket did not delete (`RECORDINGS_DRIVER=s3` only). | Unique `path`. |

Few tables carry `workspace_id`: the root tables `devices`, `device_pairing_codes`, `clients`, `capture_sessions` and
`usage_ledger`, `engine_runs` beside its recording, and the facts of a project above, which name it in every query. The rest are reached through one of them and cascade with it. Per-person data (`users`, `passkeys`,
`audit_events`, `notifications`) and server-wide data (`settings`, `credentials`, `webhook_events`) have none.

The status enums:

- **Session:** `recording → uploading → processing → completed | failed`. A recording that the user has not yet
  kept stays on the device and has no session state on the server.
- **Upload:** `pending → uploading → assembling → ready | failed`.
- **Transcript:** `pending → submitted → processing → completed | failed`, plus `awaiting_device` for on-device
  engines. A failed transcript carries an `error_code` (for example `budget_exceeded` or `no_audio`).
### Normalized transcript shape

Every provider response is normalized to one segment shape:

```json
{ "channel": 2, "speaker": "Client", "start_ms": 12840, "end_ms": 15210, "text": "…", "words": [] }
```

Normalization also removes acoustic bleed. A "Me" segment is dropped when its text closely matches an
overlapping "Client" segment. This happens when the far party's voice leaks from the speaker into the
microphone.

## Pairing and authentication

1. The admin clicks **Profile → Devices → Sign in a device**. The server creates a random code and stores only its hash. The
   code is shown as text and as a QR payload: `{"v":1,"url":…,"code":…,"pins":[…]}`.
2. The device calls `POST /api/devices/register` with the code. The server creates the `Device` and issues a
   Sanctum token:
   - prefix `eld_`;
   - expires after 365 days by default;
   - explicit abilities: `config:read`, `library:read`, `stt:token`, `sessions:write`, `recordings:upload`.

   The admin password and TOTP code are never typed on a device.
3. Where the token is stored:
   - **Desktop:** the OS keychain (Windows Credential Manager or macOS Keychain). The token never reaches the
     web view: all networking is in Rust, and the Content-Security-Policy allows IPC only.
   - **Android:** sealed with a Tink AEAD keyset wrapped by the Android Keystore, then stored in DataStore.
4. Every authenticated request updates `last_seen_at`. A `401` means the device was revoked: the app stops
   syncing and uploading, keeps queued recordings locally, and asks the user to pair again.
5. Signing out in an app clears the token there first, always and at once, also without internet. The app keeps the old
   token, in the same place, only until the server knows (`POST /api/devices/sign-out`): it is sent in the background,
   and again later until the server has answered. A recording that is going up at that moment goes to its end first.

The admin console uses Filament's built-in TOTP multi-factor authentication. It is optional (recommended) and
includes recovery codes. Passkeys are an alternative sign-in. A person can open the console as a super admin or as a
member of a workspace; Settings and API credentials stay with super admins. A device token is bound to the
workspace of the person who paired it.

## Recording lifecycle

```mermaid
sequenceDiagram
    participant Dev as Device
    participant API as Server API
    participant Q as Queue (cron)
    participant P as STT provider
    Dev->>API: POST /api/stt/token (live captions)
    API-->>Dev: per-channel grants (short-lived token URL + keyterms)
    Dev-)P: live audio over WebSocket, one session per channel
    Dev->>API: POST /api/sessions (client_ref, source_app, artifacts)
    API-->>Dev: session + recording upload slots
    loop each chunk (resumable)
        Dev->>API: POST /api/recordings/{id}/chunks (raw bytes + SHA-256)
    end
    Dev->>API: POST /api/recordings/{id}/complete
    Dev->>API: POST /api/sessions/{id}/transcripts (live transcript)
    Q->>Q: assemble, verify, encrypt
    Q->>P: submit final job (multichannel + keyterms + webhook)
    P->>API: signed webhook
    Q->>P: GET transcript, then DELETE the provider copy
    Q->>Q: normalize, de-bleed, store
    Dev->>API: GET /api/library?since=… (picks up the transcript)
```

**Artifacts.** `GET /api/config` tells each device which artifacts the final provider needs:

- **`primary`:** the stereo recording: lossless FLAC from the desktop, Ogg/Opus from Android. Voice notes keep
  their original format.
- **`channel_1` / `channel_2`:** mono 16 kHz WAV or FLAC. Requested only when the final provider cannot split
  stereo channels or decode Opus (Azure MAI-Transcribe and whisper.cpp).

**Chunked uploads.**

- Each chunk is a raw `application/octet-stream` body, not multipart, so PHP's `upload_max_filesize` does not
  apply.
- Headers: `Upload-Chunk-Index` and `Upload-Chunk-Sha256`.
- The server picks the chunk size: at most 5 MiB, and never more than `post_max_size` allows.
- Chunks can arrive out of order. Re-sending the same chunk is idempotent.
- `GET /api/recordings/{id}` returns the received indexes so a device can resume after a restart or network loss.
- `complete` returns `422` with `missing_chunks` if anything is missing.

**Assembly and encryption.** `AssembleRecordingJob`:

1. concatenates the chunks in order;
2. verifies the declared size and the whole-file SHA-256;
3. encrypts the result with libsodium secretstream (XChaCha20-Poly1305) under the dedicated
   `ECHOLEDGER_RECORDINGS_KEY`;
4. deletes the plaintext parts.

The decryptor requires the final tag, so a truncated file is detected. Once every required artifact of a session
is assembled, the job queues `TranscribeFinalJob`.

**Final transcription.** `TranscribeFinalJob` is idempotent: it skips work when a provider job id already exists.
It branches on the driver's completion mode:

| Mode | Drivers | Behaviour |
|---|---|---|
| `async_webhook` | AssemblyAI, ElevenLabs | Decrypt to a private temp file, upload, submit the job with a webhook URL, delete the temp file in `finally`. |
| `sync` | Azure MAI, whisper.cpp | Transcribe each channel within the job (whisper.cpp in about 10-minute windows with 2 s overlap) and store the result immediately. |
| `device` | Parakeet (on-device) | Mark the transcript `awaiting_device`. The device uploads its own final transcript through `POST /api/sessions/{id}/transcripts`. |

**Webhooks.**

- Every callback is verified before any processing:
  - **AssemblyAI:** a per-transcript HMAC token in the `X-EchoLedger-Webhook-Token` header.
  - **ElevenLabs:** `elevenlabs-signature: t=…,v0=…`, an HMAC-SHA256 over `t.body` with a 30-minute tolerance.
- A bad signature returns `401`.
- Events are de-duplicated through `webhook_events`.
- `ProcessSttWebhookJob` then:
  1. fetches the transcript;
  2. stores it in one transaction;
  3. deletes the provider-side copy, recording `provider_deleted_at`.

If a webhook never arrives, `stt:reconcile` runs every 5 minutes and polls stuck jobs. A job has failed when it has no
result after a time that grows with the recording (`config/engine_limits.php`: 50 minutes for ten minutes, 135 for three
hours, at most 6 hours), also because every read of it failed, and at once when the engine refuses the key or knows no such
job: then the next engine takes the recording over, or the person can try again. `stt:reconcile` also asks again for every
provider-side copy that could not be deleted (`provider_deletions`: after 5 minutes, then less often, at least once a day
until the company confirms it), for every engine whose driver says that the company keeps one (`SttProvider::keepsCopy`).
After three failed deletes the admin's Overview shows the company and the number of copies.

## Live captions

Devices never hold provider API keys. `POST /api/stt/token` returns one grant per channel. Each grant contains:

- a ready-to-use WebSocket URL with a short-lived token (AssemblyAI: 60-second token; Soniox: a single-use key in the
  first message). ElevenLabs is never used live: it keeps live sessions and has no call that deletes them;
- the audio format: 16 kHz s16le mono with a fixed frame size;
- the initial messages, which carry the client's keyterms.

The device streams each channel in its own session and shows the turns:

- **Desktop:** the overlay window.
- **Android:** the caption bubble.

When the session ends, the device uploads the caption turns as the `live` transcript. The library shows them until
the `final` transcript replaces them.

A streaming session is limited by the provider's maximum session length: 3 hours for AssemblyAI, set in the
token request. Captions stop at that limit, but the final transcript always covers the whole recording.

## After a call (Keep or Discard)

Since v1.5 one setting, `afterCall` (phone `AppSettings.afterCall`, desktop `afterCall`), decides what happens when a
call recording ends:

- `keep` (default; settings from before v1.5 load as keep): the recording is kept at once and a small "Saved · … ·
  Undo" chip shows for 6 s. The upload waits until the chip is gone, so **Undo** deletes the local files and nothing
  has left the device. Keep creates or finishes the server session, uploads the chunks and queues the final transcript.
- `ask`: the recording enters `PendingDecision` (desktop `pending.rs`, Android `RecordingStore` state
  `pending_decision`) and stays local; a small chip offers ✓ / ✕ and keeps it after 10 s. **Discard** deletes the local
  files and any open server session; nothing is uploaded and no transcript is requested.
- **Skipped** (automatic call recordings only): never answered (phone, see below), shorter than the "Skip calls shorter
  than" setting (10 s), or no speech on either side. Kept on the device for 24 h (state `skipped`, desktop
  `skipped.json`) so Activity's "Skipped N short calls" can restore one; then deleted.
- Leftover undecided items (from before v1.5, or Ask me) are listed under "Waiting for you" and kept automatically
  after 24 h by default.

**Answered, not ringing (phone, since v1.5):** an outgoing call turns the audio to call mode when it is dialled, so the
capture holds the audio in memory (`recording/ConnectGate.kt`, up to 90 s) until the call is answered and keeps it from
3 s before the answer (never before the last ringback tone). Answer signals: the call app's notification timer
(`core/CallNotices.kt`), the other side speaking rather than a ringback tone (a spectral two-peak share on the far
channel), this side speaking with no ringback for 6 s, or a SIM call's call-log talk time at the end.

Live captions are separate. A device opens a streaming socket only when the user started the recording or an
auto-record rule approved it, and closes it on Pause. `POST /api/stt/token` is refused unless the session is open,
owned by the calling device, in the `recording` state and younger than four hours.

## Bookmarks and pauses

A bookmark is a row in `session_markers` (`at_ms`, optional tag and note). Devices send them with the create or
finish call, and later ones through `POST /api/sessions/{id}/markers` (and remove them with `DELETE`); the console
shows them on the player.
A pause is a gap in recorded time stored in `capture_sessions.pauses`: paused time is not captured, streamed or
billed, and the timeline shows it. Bookmarks appear on the player timeline, in the transcript, and as search
filters.

## Transcript tools and exports

- **Editing.** `PATCH /api/transcripts/{id}` changes one line, `…/replace` runs find-and-replace, `…/restore` goes
  back to a revision. Every change writes a `transcript_revisions` row with its author, so "Restore original" always
  works. Speaker names are stored per session (`PUT /api/sessions/{id}/speakers`) and can be remembered per client.
- **Vocabulary.** Global and per-client keyterms are merged within each provider's limits (the client's first).
  Text replacements are applied when a transcript is stored and are reversible through the revisions.
- **Second engine.** `Retranscriber` submits the same audio to another provider as an `alternate` transcript. The
  console shows a word-level diff; "Use the second version" swaps it with the final one and keeps the old as the
  alternate; "Remove" erases the alternate and its provider copy.
- **Exports.** `TranscriptExporter` writes TXT, Markdown, DOCX, SRT, VTT, JSON and a print-ready HTML page (PDF is
  made by printing it, which keeps Urdu and Hindi shaping right). File names are built from the title and date and
  are safe on every file system. Bulk export is one zip with one file per finished transcript.

## Share links

`ShareLinks` makes a 256-bit random token, shows the URL once and stores only its SHA-256. A link expires after
1 hour, 1 day or 7 days, may carry a password (hashed) and the audio, can be revoked, and is limited to 20 active
links per recording. `PublicShareController` serves `/s/{token}`: view-only, `noindex`, no referrer, never cached,
and the same "no longer available" page for an unknown, expired, revoked or binned link. Every access is logged in
`share_link_views` with a keyed hash of the address. Throttles: 120 requests a minute per address, and 10 password
tries a minute per address and link.

## Search

`GET /api/search` and the console Search page look in transcript text and titles, with filters for client, app,
device, date, tag, bookmarks and status. On MySQL and MariaDB it uses a FULLTEXT index; elsewhere (SQLite, tests) it
falls back to `LIKE` with `%` and `_` treated literally. Quoted phrases stay together and every other word must
match. A result carries a highlighted snippet and the millisecond to jump to.

## Retention and the undo bin

`recordings:retention` runs hourly. A recording older than its retention (its client's days, else the global 7, 14,
30 or custom days) goes to the undo bin, unless it is marked Keep. Every delete (device, console or retention)
works the same way:

1. A tombstone is written at once and the provider-side copy is erased.
2. Our encrypted media stays 48 hours. During that time the recording can be restored, but it is never played,
   shared or accepted from a provider callback.
3. Then the audio and transcripts are erased (`media_erased_at`) and, later, `model:prune` drops the row.

A recording deleted while still recording or uploading is erased at once.

## Workspaces, roles and plan limits

Every root table has a `workspace_id`. `BelongsToWorkspace` adds a global scope (`WorkspaceScope`) that filters by
the current workspace, and every request path also filters explicitly, so the scope is a second layer.

- **Who is "current".** A console user: `users.current_workspace_id` (repaired to the first membership). A device
  token: its `devices.workspace_id`. Webhooks, share pages and signed audio URLs: the workspace of the row they
  name. Console commands and jobs work on explicit ids.
- **Roles.** A member records, pairs devices, views, searches, exports, shares, edits and organises everything in
  the workspace, and deletes their own recordings. An owner also deletes any recording, revokes any device, manages
  members and renames the workspace. A super admin (the server operator) also manages Settings, API credentials,
  plan limits and sees every workspace's name and totals, but never another workspace's content.
- **Plan limits.** One service, `PlanLimits`, enforces minutes (`403 budget_exceeded`, the code devices already
  handle), storage (`403 storage_limit_reached`) and devices (`403 device_limit_reached`).
- **Tests.** `WorkspaceIsolationTest` is generated from the route list and the Filament resources: every API route
  and every resource must be isolated or be on a short, justified list of deliberate bypasses.

### Workspaces in detail

As built in B20 (migrations `2026_11_01_000001` to `000003`).

- **New tables:** `plans` (key, name, `monthly_minutes`, `storage_bytes`, `max_devices`; null = no limit), `workspaces` (name, `plan_id`), `workspace_user` (workspace, user, `role` owner|member, unique pair); `users.current_workspace_id` (nullable, null on delete).
- **Get `workspace_id`:** the five root tables that own user data: `devices`, `device_pairing_codes`, `clients`, `capture_sessions`, `usage_ledger`. Their `user_id` stays (creator / device owner; notifications and per-user rules use it).
- **No `workspace_id` (reason):** children reached only through a scoped parent with cascade delete: `recordings`, `transcripts`, `transcript_revisions`, `session_markers`, `session_labels`, `share_links`, `share_link_views` (→ session), `client_keyterms` (→ client). Per person, not per workspace: `users`, `passkeys`, `audit_events`, `notifications`, `sessions`, `personal_access_tokens` (tokenable = device). Server-wide: `settings`, `credentials`, `webhook_events`, `provider_deletions`, cache/jobs tables.
- **Current workspace:** web user → `users.current_workspace_id` (must be a membership; `SetCurrentWorkspace` panel middleware repairs it to the first membership, a user with none is refused the panel); device token → `devices.workspace_id`; webhook → the transcript's session; public share → the share link's session; console commands and jobs → none: they work on explicit ids and pass `workspace_id` explicitly when they create rows.
- **Scoping:** `BelongsToWorkspace` trait = `WorkspaceScope` global scope + `creating` hook + `workspace()` relation. The scope filters by `CurrentWorkspace::id()` (explicit `WorkspaceContext::runAs()` id, else the already-authenticated user/device — `auth()->hasUser()` only, never resolving a guard); with no current workspace it adds nothing, so code paths without one must filter explicitly. Every request path also filters explicitly (`where('workspace_id', …)` replaces `where('user_id', …)`), so the scope is a second layer. The `creating` hook fills `workspace_id` from: given value → current workspace → the row's `user_id`'s current workspace; none → `LogicException` (writes fail closed).
- **Deliberate bypasses (no current workspace, explicit ids only):** pairing redeem (workspace from the pairing code), STT webhooks and `stt:reconcile` (by transcript id / provider job id), public share links (by token hash → session), signed audio URLs (signature), `recordings:retention` / `recordings:recover` / `sessions:sweep-open` / `model:prune` (all workspaces on purpose, per row), queued jobs (by model id). `WorkspaceContext::bypass()` exists for code that runs inside a request but must see every workspace (none needed today).
- **Roles:** member = record (pair devices), view / search / play / export / share / edit transcripts / organise all recordings of the workspace, delete and restore own recordings, revoke own devices, manage clients. Owner = member + delete / purge any recording, revoke any device, empty the bin, add / remove members and change roles, rename the workspace. A workspace always keeps ≥ 1 owner. Super admin (`is_super_admin`, server operator) = all console pages incl. Settings, API credentials, plan limits and the workspaces list (names, plan, usage — no content); content is still only that of their current workspace. Others reach the panel only with a membership.
- **Plan limits:** one `PlanLimits` service: `assertMinutes(ws)` (STT token mint + final transcript, next to the A5 `BudgetGuard`), `assertStorage(ws, bytes)` (upload slot + console voice-note upload), `assertDevices(ws)` (pairing code + redeem). Errors: `403 budget_exceeded` for minutes (same code devices already handle, so old builds behave), `403 storage_limit_reached`, `403 device_limit_reached`; message "Monthly limit reached — raise it in Settings" style. Default plan **Personal**: 30 000 min / month, 500 GB, 25 devices. Super admin edits the current workspace's plan in Settings → "Plan and limits".
- **Usage:** `UsageSummary` gains the workspace: `minutes` / `cost_usd` are the workspace's, `warn` / `limit_reached` = tightest of (server A5 cap on server totals, plan minutes on workspace totals); new field `plan_limit_minutes`. Alerts (80 % / 100 %) go to the workspace owners once a month. Usage page reads only `usage_ledger` (cost = stored `cost_usd`, priced from Settings when written).
- **Migrations:** (a) `2026_11_01_000001` create tables + nullable indexed `workspace_id` + `users.current_workspace_id`; (b) `…000002` backfill in chunks of 500 with the query builder (no model events): plan Personal, one workspace per user — the first super admin's is the default, named "Personal", owner role; every row → its `user_id`'s workspace (this keeps today's per-user isolation exactly); (c) `…000003` `workspace_id` NOT NULL + foreign keys (restrict on delete).
- **Rollback:** `migrate:rollback --step=3`: (c) drops the keys and makes the columns nullable, (b) nulls the columns and deletes memberships / workspaces / plans, (a) drops the columns and tables. No existing column is renamed or dropped, so the v1.1-B19 code runs on the rolled-back schema.

## Usage and budget

Devices report streamed minutes at the end of a session (`POST /api/usage`, idempotent by `report_id`). The server
writes the final minutes when a transcript completes, from the provider's response times the channels billed. Cost
is the minutes times the price table in Settings (US$ per audio hour per channel). The Usage page reads only
`usage_ledger`. A server cap (minutes or US$, `budget.*`) and the workspace plan limit both apply: the tighter one
decides. At 80 % and 100 % the workspace owners get one notification each per month. Over the limit a token request
is refused, and a final transcription is not sent to a paid provider: it fails with `budget_exceeded` and can be
retried from the console after the limit is raised.

## Sign-in, audit log and activity

- **Console sign-in.** Password with optional TOTP and recovery codes, or a passkey (WebAuthn through
  `web-auth/webauthn-lib`, tied to the host of `APP_URL`). A passkey with user verification skips the TOTP step.
  Sign-in is throttled. The Security page lists web sessions, devices and the audit log, and can sign any of them
  out.
- **Audit log.** `AuditLog` records `login`, `login_failed`, `logout`, `passkey_*`, `password_changed`,
  `device_paired`, `device_revoked`, `device_token_rotated`, `session_deleted`, `transcript_exported`,
  `sessions_exported`, `share_created`, `share_revoked`, `credentials_changed` and `web_session_revoked`. The actor
  is read only from a guard that has already authenticated. Summaries never contain secrets.
- **Activity centre.** Transcript ready, failed uploads, a new device, limit notices and similar events are stored
  as database notifications. The console bell shows them; the desktop polls every minute and the phone every 15
  minutes (WorkManager, no wake locks). Quiet hours hold OS notifications back; a locked app shows only "New
  activity".
## Library sync

`GET /api/library?since=<server_time>&cursor=…` returns every session changed since the last sync, from every
device.

- Each item carries:
  - its source labels;
  - transcript summary fields: final status, transcript ids, a preview;
  - `updated_at`.
- Deleted sessions come back as tombstones: `{"id": …, "deleted": true, "updated_at": …}`.
- Clients merge by id with last-write-wins on `updated_at`, remove tombstoned items, and store the response's
  `server_time` as the next `since`.

Each client caches the library:

- **Desktop:** in its app data directory.
- **Android:** in an encrypted file in no-backup storage.

Deleting a session from any device makes it disappear everywhere after the next sync. The server keeps the encrypted
files and transcripts 48 hours in the undo bin (restorable, never played or shared), then erases them; the tombstone
row is pruned later.

## Audio pipelines

### Desktop (Rust)

**Capture:**

| Platform | Me | Client |
|---|---|---|
| Windows 11 (build ≥ 20348) | WASAPI microphone capture | WASAPI **process loopback** that excludes EchoLedger's own process tree |
| Windows 10 | WASAPI microphone capture | Endpoint loopback of the default render device. EchoLedger stays silent while recording, so nothing of its own is captured. |
| macOS 14.4+ | Default input | Core Audio **process tap** that excludes EchoLedger, combined with the input in an aggregate device. An input that is itself an aggregate device (Audio MIDI Setup) is taken apart: macOS takes only its parts into ours |

**Processing:**

- **Alignment.** Both streams are resampled to a shared clock and placed on one timeline: gaps are filled with
  silence and both channels start at the same T0. They are then padded to equal length.
- **Encoding.** The aligned audio is encoded as lossless stereo FLAC (pure Rust, no native codec toolchain);
  providers resample internally, and lossy compression could cost accuracy. The per-channel `mic.wav` and
  `system.wav` files are kept locally until the upload is verified, then deleted.
- **Call detection.** A state machine watches which processes are using the microphone and classifies each one:
  WhatsApp, Zoom, or Google Meet in a browser. It is debounced and ignores EchoLedger's own process.

### Desktop app structure

| Module | Role |
|---|---|
| `audio/` | Capture (WASAPI / Core Audio), timeline alignment, FLAC writer, capture health and level meters. |
| `detect/` | Call detection: audio sessions, process trees, site rules for browsers, the decision explainer. |
| `stt/` | Live caption streams (AssemblyAI, ElevenLabs) with the short-lived grants from the server. |
| `net/` | HTTP client (pins the server's key when the server lists its keys), uploader (resumable, checksummed), library cache and sync, keychain token store. |
| `pending.rs` | Recordings waiting for a decision ("Ask me") that survive a restart; skipped calls (`skipped.json`, 24 h). |
| `dictation/` | Push-to-talk or toggle, text rules (clean-up, replacements, snippets), insertion at the cursor with clipboard restore. |
| `lock/` | App lock: PIN (PBKDF2-SHA256, 210 000 rounds) and Windows Hello / Touch ID. The hash and whether the lock is on stand in the OS keychain beside the device token: a file in the app's folder opens nothing. The lock belongs to the sign-in and ends with it, also when somebody signs in over their own. `app_lock_kept.json` says only that there is one: a sign-in that an older version wrote without it is ended. While it is on, the token stands in one piece with it, where versions before 2.4.1 do not look: whoever deletes or changes it there, or starts such a version, is signed out. |
| `overlay/`, `lifecycle.rs`, `material.rs`, `tray.rs` | Windows, tray and window material. |

**Windows are built on demand.** Nothing is created at start-up. The main window is built when it is opened and
destroyed when it is closed (the page, the open recording and the scroll position are kept in the core's memory for
that run). The caption overlay, the recording pill, the review card and the dictation bar are built on first use
and destroyed 30 seconds after they are hidden (on Windows the "Record?" prompt's window after 1 second, because it
stays on the screen, empty, until then); a rebuilt one reads its corner, size and content protection from
the settings, and events that arrive while it is still loading are replayed when its page reports ready. The
dictation bar is the one window kept built while a dictation shortcut is bound, because a cold build takes about
one second. Overlays are created with `focused(false)` and `focusable(false)` and are never `show()`n, so a call
window keeps the focus. Idle cost on the build PC: about 96 MB and 0.04 % CPU.

**Settings** are one JSON file; the device token is not in it but in the OS keychain. Exports leave out the pairing
(server address, pins, device id and name) and the consent tick; imports are validated key by key, never change the
pairing or the consent, and never turn on the app lock without a PIN.
### Android (Kotlin)

Android 14 and later lets the shell user capture voice-communication output, which is how EchoLedger records the
far side of WhatsApp calls.

```mermaid
flowchart LR
    subgraph Helper["Helper process (shell UID 2000)"]
        AP["AudioPolicy mix<br/>USAGE_VOICE_COMMUNICATION<br/>loop-back render"] --> IL["Interleave<br/>L = Me, R = Client"]
        MIC["Mic AudioRecord"] --> IL
        CD["Call detection<br/>MODE_IN_COMMUNICATION<br/>+ WhatsApp stream owner"]
    end
    IL -->|pipe ParcelFileDescriptor| SVC["RecordingService<br/>(app process)"]
    CD -->|ICallListener| SVC
    SVC --> ENC["MediaCodec Opus<br/>→ MediaMuxer Ogg"]
    ENC --> TINK["Tink streaming AEAD<br/>no-backup storage"]
    TINK --> WM["WorkManager<br/>resumable upload"]
```

**Starting the helper.** The helper is the app's own code, run as the shell user. It starts one of two ways:

- **Shizuku:** as a Shizuku user service. Shizuku performs the one-time Wireless-debugging pairing.
- **ADB:** from a printed `adb shell … app_process …` command. The helper then hands its binder to the app
  through `BinderHandoffProvider`, which accepts callers only with UID 2000, UID 0 or the app's own UID.

**Who opens the microphone.** The helper owns both audio sources. The app process never opens the microphone
in the background; Android forbids starting a microphone foreground service from the background. Instead, an
"armed" special-use foreground service waits for call events and reads interleaved PCM from a pipe.

**After a call.** The user is asked "Save this recording?" through a notification and an in-app list. The
question never appears before or during a call. Calls shorter than 3 seconds are discarded silently.

**Without the helper.** Manual recording falls back to a microphone-type foreground service. It can be started
from the app, a notification action, the home-screen widget or the Quick Settings tile.

**Voice notes.** They are never recorded automatically. They are imported only through the share sheet.

## Security design

| Area | Design |
|---|---|
| Provider keys | Stored only on the server, encrypted at rest (`credentials`). Write-only in the console. Devices receive short-lived, scoped streaming tokens. |
| Transport | HTTPS everywhere. Both device apps can pin the server's SPKI hashes too: they do when the server lists them (the current and a backup pin, delivered at pairing and in `GET /api/config`). Desktop uses a custom rustls verifier (WebPKI plus pins); Android uses OkHttp `CertificatePinner`. The Call Assistant relay is always pinned, to its own list (`relay_pins`): with none, an app does not connect to it. Provider WebSockets use standard WebPKI. |
| Encryption at rest | Server: secretstream with a dedicated key, kept separate from `APP_KEY` and backed up offline. Android: Tink streaming AEAD with the recording id as associated data, keysets wrapped by the Keystore. Desktop: local files exist only until the upload is verified. |
| API access | Sanctum tokens with per-route abilities, and every query scoped to the token's workspace. Named rate limiters: `pairing`, `device`, `uploads`, `stt-token`, `search`, `share`, `share-password`, `passkey`, `webhooks`. The only routes without a device token are pairing, signature-checked webhooks, signed audio URLs and the share pages, whose 256-bit token is the key. |
| Uploads | MIME allowlist, size cap (2 GiB by default), per-chunk and whole-file SHA-256. Files are stored under server-generated ULID paths. |
| Playback | The console streams decrypted audio over a session-authenticated route for workspace members, scoped to the current workspace, with HTTP Range support. Devices use temporary signed URLs. |
| Retention | Hourly `recordings:retention`: recordings past their retention (the client's own, else 7 / 14 / 30 / custom days) go to the 48-hour undo bin unless kept; the bin then erases audio and transcripts. Provider copies are deleted as soon as a transcript is stored or the recording is deleted. `Prunable` models remove webhook payloads and old tombstones. |
| Share links | 256-bit random token, only its SHA-256 stored; expiry, optional password, revocation and the audio switch re-checked on every request; every access logged; throttled; `noindex`, no referrer, never cached. |
| Sign-in and audit | Password, optional TOTP with recovery codes, or a passkey. Sign-in, deletes, exports, share links and credential changes are written to `audit_events` (no secrets). Web sessions and devices can be signed out from the Security page. |
| App lock | Desktop: Windows Hello / Touch ID or a PIN (PBKDF2-SHA256, 210 000 rounds, escalating waits); locking hides the app but recording carries on. Android: biometric or device credential, re-lock on leaving the app, `FLAG_SECURE` for Recents and screenshots. |
| Settings files | Exports contain no secrets, pairing, token, lock or consent. Imports are checked key by key and can never change a credential, the pairing, the consent or turn on a lock without a PIN. The console import never touches API credentials. |
| Dependencies | `composer audit`, `npm audit --omit=dev` and `cargo audit` are checked each release (see `docs/HANDOFF.md`). |
| Privacy | No analytics, telemetry or crash-reporting SDKs in any application. A visible indicator is shown whenever capture is active. |

## Background processing on shared hosting

The server needs no daemons, Redis or WebSocket server. A single cron entry runs Laravel's scheduler every
minute:

| Schedule | Task |
|---|---|
| Every minute | `queue:work --stop-when-empty --max-time=55` (database queue, `withoutOverlapping`) |
| Every 5 minutes | `stt:reconcile` (recovers jobs whose webhook was missed) and `recordings:recover` (finishes recordings left half-assembled) |
| Every 15 minutes | `sessions:sweep-open` (closes sessions that were opened and never finished) |
| Hourly | `recordings:retention` (retention and the undo bin) |
| Daily | `model:prune` and `sanctum:prune-expired` |

See [`web/DEPLOY.md`](../web/DEPLOY.md) for the cron line and PHP limits.
