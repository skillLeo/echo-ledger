# Live Assist contract — revision 1.10.TBD (frozen 2026-11-17 for the sprint; 1.9.0-t 2026-12-19; 1.9.0-u 2026-12-20; 1.9.0-v 2026-12-21; 1.9.0-w 2026-12-22; 1.10.0 2026-12-22; 1.10.1 2026-12-22; 1.10.2 2026-12-22; 1.10.3 2026-12-22; 1.10.4 2026-12-22; 1.10.5 2026-12-22; 1.10.6 2026-12-22; 1.10.7 2026-12-22; 1.10.8 2026-12-22; 1.10.9 2026-12-23; 1.10.10 2026-12-23; 1.10.11 2026-12-23; 1.10.12 2026-12-27; 1.10.13 2027-01-01; 1.10.14 2027-01-01; 1.10.15 2027-01-01; 1.10.16 2027-01-01; 1.10.TBD 2027-01-01)

1.10.TBD (the last speech of a practice; built on 1.10.16; docs/API.md 2.0.0-TBD): the app reports a practice's speech some
seconds after its end. While that report is missing, for at most 5 minutes, the token of the person's next practice leaves
out of `budget.cents_left` what it may still cost: the time of the practice and a minute, at dictation's price. So that
speech is paid from Practice's budget, and paid once. The next token has the exact rest. No field changes; the apps need
no change.

1.10.16 (held is not used up; built on 1.10.15): the token of a running session holds what is left of the month's
money, and the report of the session before it comes due half a minute after that one's end. When the next session had
begun by then, the report had `ai.reason` `budget`, and nothing made it again. Now it has `ai.status` `skipped` with
`ai.reason` `held` for as long, and the AI's part comes by itself when the running session is over, once, for what
a report costs (asked for at that session's end, and every 15 minutes in case its app went away). `budget` means used up.
A session that begins while a report has waited for the one before already leaves room for it: its first token grants
that report's worst case less, at most half of what is left, and its next token everything. So a person with one call
after the other gets each report while the call after the next one runs, at the latest.
What waits, `held` and `resting`, waits until the call is 14 days old; then it has `failed` with `unavailable`.
`POST /api/assist/sessions/{id}/ask` answers `402 budget_exhausted` with `reason: "held"` while only a running
session holds the money ("A call is running now. Try again when it is over.", "A practice is running now. …"). The
console's report page has Try again for an AI part that does not come by itself. Additions only; the apps need no change.

1.10.15 (a call over the change of the month; built on 1.10.14): each second of a session counts in the month it falls
in, by the console's clock. So `plan.seconds_left`, the relay token's `budget.seconds_left` and `grace_left_secs`, and
`limits.assist_seconds` in `GET /api/me/entitlements` count a session that runs over the 1st from 00:00 on; until now the
new month had nothing of it. A relay token asked for shortly before the month changes may end earlier than after 15
minutes: about a minute after the change, but never within 3 minutes. So an app that refreshes 2 minutes before
`expires_at` has the new month's minutes soon after midnight. No field changes; the apps need no change.

1.10.14 (a long call is read whole, and what is left out is said; built on 1.10.13; docs/API.md 2.0.0-di): a report
reads all lines of a call as long as its reading stays within its price (about two hours in Urdu, two and a half in
Arabic, more than three in English), and `POST /api/assist/sessions/{id}/ask` up to 600,000 letters. With little left of
the month's allowance both read the start and the end. The AI's part of a report about more than an hour may be longer
(up to 12,000 tokens in place of 6,000) as far as its price allows, else it is asked for in a shorter form: then fewer
`better_answer`. What was left out stands in the additional field `not_read`, in the report and in the answer, and at
the end of `answer` in words. A report whose AI part stopped at its own limit has the additional `ai.cut` `true` beside
`status` `failed`; an Ask that did answers `502 provider_error` ("The answer was too long to finish. Ask a narrower
question."). Additions only; the apps need no change.

1.10.13 (a report's action items stay in the report; built on 1.10.12; docs/API.md 2.0.0-dh): `action_items` are what the
model proposes to do next, so a report writes nothing into a project's memory, and `memory_added` is `0` in reports made
since this revision. The field stays. Deleting a session takes every line of its report out of the project's memory, a
pinned one too. No field and no code changes; the apps need no change.

1.10.12 (the AI answers nothing for now; built on 1.10.11; docs/API.md 2.0.0-cz): while the AI provider takes no request
of our account (no credit, or its spend limit), one request finds out, then nothing is sent for 5 minutes, then one
request tries again. `POST /api/assist/sessions/{id}/ask` and Get ready answer `403 turned_off` with `reason: "resting"`
("AI is paused for now. …", "Get ready is paused for now. …"); a build or a bubble on its way fails with `error`
`turned_off`. `POST /api/assist/sessions` starts a session as always, since the second provider may answer; a suggestion or
a Practice question that no provider answers ends with a stream `error` `turned_off` (`retry: false`, not counted as a try
of `practice_next`: "Suggestions are paused for now. Your recording and captions go on.", "Practice is paused for now. …"); the report has `ai.status` `skipped` with
`ai.reason` `resting`, and is made again by itself, each hour for at most 14 days, until the AI's part is there. New
`POST /api/internal/assist/refused`. Additions only; captions, turns and the recording go on.

1.10.11 (no captions key of the session's own; built on 1.10.10; docs/API.md 2.0.0-by): `stt` in `POST
/api/assist/sessions` and `POST /api/assist/sessions/{id}/token` is always `null`. It held a Soniox key that no app
read and that opened any number of streams nothing counted. A session's captions come from `POST /api/stt/token`
(the recording's beside it, or a practice's speech). Practice and a live session without a recording still need the
captions provider set up (`503 provider_not_configured`). Nothing changes for the apps.

1.10.10 (one answer for one question; built on 1.10.9; docs/API.md 2.0.0-bg): `POST /api/assist/sessions/{id}/ask`
takes an optional `Idempotency-Key` header. The same key and question from the same person about the same session
within 60 seconds gets the first answer again (billed once); without it the same question within 10 seconds does.
While the first is still being answered the second is `409 ask_in_progress`. A failed request is not kept. Additions
only; the apps send one key per question, the same on a retry.

1.10.9 (the server's AI pause; built on 1.10.8; docs/API.md 2.0.0-bf): once the month's spend reaches the AI share
of the server's monthly US$ limit (Admin › Settings › Storage › Monthly limit › AI stops at, 90% by default), nothing new is
spent on AI while captions go on: `POST /api/assist/sessions` and `POST /api/assist/sessions/{id}/ask` answer `402
budget_exhausted` with `reason: "ai_paused"` ("Live Assist is paused for now: this month's AI limit is reached. Try
again later.", "Practice is paused for now: …"; `fallback` as for a spent allowance), Get ready answers `402
budget_exhausted` with the same `reason` ("Get ready is paused for now: …"), a suggestion asked for in HTTP mode gets
`budget_exhausted` ("Suggestions are paused for now: this month's AI limit is reached. Captions continue.") and an
automatic one none, Practice's questions get `budget_exhausted`, background calls and the call's report wait, and a
relay token minted or refreshed meanwhile has `budget.cents_left: 0`, `screen_looks_left: 0` and no
`light_at_cents`, so the relay starts no new answer and takes no picture. An answer on its way finishes. The app
reads it as a spent allowance; `reason` lets it say why. Additions only.
1.10.8 (each AssemblyAI model's own turn silence; built on 1.10.7): `captions.assemblyai` gains `turn_silence`, each
streaming model's own `min_turn_silence` while the Call Assistant listens (`update`) and after (`restore`), keyed by
the `speech_model` in an AssemblyAI grant's `ws_url`: `{"universal-3-6-pro": {"update": 128, "restore": 80},
"assemblyai-stt-3-7-realtime": {"update": 320, "restore": 320}}` with the server's default settings. An app sends
`update` and `restore` with `min_turn_silence` from its stream's model there, so a Fast English stream and a
Universal-3.6 Pro stream each get back exactly what their grant had; a model not listed keeps the messages' own.
Additions only: an app that ignores `turn_silence` sends the messages as before.

1.10.7 (CA-A10 in Admin › Plans; built on 1.10.6): each plan's **Standard model** and **Best model** are switches in
Admin › Plans (default: the plan's live modes, as before), and the token's `tiers` and its Go deeper `models` follow
them; the live modes (`modes`, `plan`) don't. The Light line is a setting too (Admin › Plans › Light line, 50 to 100%;
default `assist.light_from`, 0.9), and so `budget.light_at_cents`. No message changes.

1.10.6 (names only where they can be taken back; built on 1.10.5): a running Call Assistant session's prep names and
terms go only into captions tokens on AssemblyAI (`POST /api/stt/token` for the recording beside it), whose open stream
takes them back with `captions.assemblyai.restore` when the session ends. An ElevenLabs captions token (its terms are
in the stream's address) and a Soniox one that takes over from a busy AssemblyAI (its terms are in its first message)
carry the project's and the server's key terms only, as plain captions do: neither stream can take them back while the
recording goes on. `captions` gains no field, but `captions.assemblyai` is now there for every live session beside a
recording, whatever engine the recording's stored language picks: each device's stream follows the language it
streams in now (the chip), so a stream moved to an AssemblyAI language mid-call takes `update`, and `restore` at the
end. The apps still send the messages only to streams that run on AssemblyAI. The session's own `stt` block (its own
stream, which ends with the session) keeps the prep's terms.

1.10.5 (V23-33, Show on my phone: the phone's own token audience, and the server's part; built on 1.10.4): a companion
token carries `aud` "assist-relay-companion" with `role: "companion"`; the session's own token keeps `aud`
"assist-relay" and no `role`. The relay accepts the companion audience only with that role, and the role only with that
audience (else 401 `token_invalid`), so 1.10.4's phone token (`aud` "assist-relay" with the role) never joins. A relay
before 1.10.5 (1.10.4 included) checks `aud` "assist-relay" alone and refuses every phone token at auth, so after a
relay rollback no phone token can run a session as the desktop's, with no wait for tokens to run out. The server mints
the phone's tokens with the new `aud`; the desktop's token, the phone's messages and everything else are unchanged.
`/healthz` names its contract and features: `{"status": "ok", "version": "…", "contract": "1.10.5", "features":
["companion"]}`. The server's part: `POST /api/assist/companion` (see "Sessions") mints the phone's companion token for
the person's own running session, only while the interface flag `ca_phone_view` is on for the person (off by default;
docs/API.md 2.0.0-bb) and only when the relay's `/healthz` lists `companion` (and, when it names a `contract`, 1.10.5
or later; an older relay lists neither), else `409 companion_not_offered`. Minting reads the session and writes
nothing: no `claimed_cents`, no refresh time, no usage row. Refreshing a phone token is the same call, so turning the
flag off stops refreshes too. A phone refused `401 token_invalid` on a fresh token backs off instead of looping and
shows its view as unavailable. Additions only.

1.10.4 (V23-33, Show on my phone, the relay part; built on 1.10.3): the person's signed-in phone follows their running
session read-only, as a calm second screen with larger text. The desktop offers it with `companion_offer` (relay
`ready.features` lists `companion`) and hears `companion` when the phone joins or leaves. The phone connects to the
same relay address with a companion token: the relay token's claims for the session, the same user and workspace,
and `role: "companion"` (since 1.10.5 with its own `aud`; see "Relay token"). It gets `companion_ready`, then the card's answers, chips' results and
hints at the same moment as the desktop, and `companion_end` when the session ends or the desktop stops it. It may
press Help me now and the chips while the desktop allows it (`allow_companion_actions`, on by default), never send
audio, context or screen pictures; one phone at a time; no model cost and no usage of its own. Details:
services/assist-relay/PROTOCOL.md "The phone's view". The server mints the companion token (a server item of its
own); the phone and desktop builds follow. Additions only: a relay token without `role` and an app that never sends
`companion_offer` see no change.

1.10.3 (CA-A9, speech-to-text capacity on launch day; built on 1.10.2): the recording's captions a Call Assistant
session listens to, and a practice's speech, come from `POST /api/stt/token` (docs/API.md 2.0.0-ba). Past AssemblyAI's
new live sessions a minute (5 on its Free plan) an app that sends `protocols: ["soniox_rt"]` gets a Soniox grant in the
same shape (`provider: "soniox"`, `protocol: "soniox_rt"`; since docs/API.md 2.0.0-ck `soniox_rt_header`, with the key in
the connection's header, and from 15 January 2027 only that) instead of waiting, and `fallback: "soniox"` after AssemblyAI
refused its stream as busy (close 1008); an older app waits its turn (`429 streaming_busy`, `Retry-After`,
`retry_after_ms`). The card says "Starting…" while it waits and never "Failed". The hint counts only within 2 minutes
of that device's own AssemblyAI start, once; a Soniox key goes only to a device held back or refused in the last minute,
opens its stream within 60 seconds, and Soniox has its own starts a minute per device, person, workspace and site, past
which the start waits too. A Soniox captions stream takes no `captions.assemblyai` update (it is for AssemblyAI streams
only); its key terms come with its grant. The session's own `stt` block was Soniox already and is unchanged. Additions
only.

1.10.2 (Get ready, built on 1.10.1): the microphone that puts spoken words into a field (a box of the composer, or
the answer to one of Get ready's quick questions). `POST /api/assist/preps/{id}/voice-words` multipart `{audio}` →
`200 {"text"}`: heard as a voice note is, with its refusals and one of the person's `voice_notes_month`, but nothing is
added to the prep (no bubble, none of its `voice_notes`, no `stale` preparation) and nothing is kept. Voice notes
(`…/items/voice`) are unaffected. The apps show this microphone only when the prep's `limits.voice_words` is `true`:
the server can hear it now, with ffmpeg and an engine set up (also in `GET /api/me/entitlements` as
`limits.prep.voice_words`, beside `call_assistant.server_features: ["prep_voice_words"]`). A prep also sends
`voice_notes_added`. `GET /api/assist/preps` with no `status` lists only what is coming up and has something in it,
armed first, then scheduled soonest first, then drafts last changed first, then scheduled meetings that are over, the
latest first; empty drafts are never listed, so they never push a prep out of the 200. See "Get ready". Additions
only, but for the list's rows and order.

1.10.1 (V23-21, the plan rules on the relay; built on 1.10.0): the relay token gains `budget.light_at_cents`, the
month's Light line (see "Relay token"). Past it the relay runs the card's Go deeper and screen help's on Light, quietly,
and sends `notice budget_light` once; a session that starts past the line gets it right after `ready` (whose mode is
`fast` already), with no `mode_changed`. A plan with no Go deeper (Free): Go deeper answers `upgrade_hint`
(`tier_locked`); an app that declares `context_update.settings.app_features: ["upgrade_hint"]` then starts nothing, an
older app still gets its Light answer. Screen help's Go deeper on Free: `upgrade_hint`, then `error tier_locked`. HTTP
mode switches at the same point (1.10.0) and has no Light answer for older apps. `ready.rewrites` lists `deeper` only
when the plan has Go deeper and the session isn't Practice, on the relay and in HTTP mode's `http.ready` alike. Deploy
the relay before the apps that declare `upgrade_hint`. Additions, and two changes: on Free, screen help's Go deeper
gives `upgrade_hint` and `error tier_locked` in place of `error screen_help_unavailable`; on Free and in Practice,
`deeper` leaves `ready.rewrites`.

1.10.0: routes, not modes (the relay since V23-06, HTTP mode and the server's route catalog since V23-07). Every live
answer and rewrite runs on the answer route (Claude Haiku 5.5, `openai/gpt-oss-120b` its fallback) whatever the mode,
streamed, with the whole transcript; a refusal after words were shown is replaced by the fallback's answer as before.
The mode still sets the budget ladder and caps Go deeper's tier. `GET /api/internal/assist/providers` adds `routes`:
`answer`, `deeper_standard` and `deeper_best` (each its `model`, `fallback`, null for Go deeper, pinned scalar
`options`, `max_output_tokens`, `first_token_timeout_ms`, `stream` and `thinking_tokens`) and the timing
(`hedge_after_ms`, `deeper_gap_ms`, `idle_refresh_secs`, `deeper_refresh_secs`). The relay takes them in place of its
own, so a route changes without an app update; the beta header of Go deeper's server-side fallback is the relay's own
and fixed, never sent. The relay token's `models` are those of the plan's tiers. New messages, the same on the relay and in HTTP mode:
- **`go_deeper`** (with an optional `turn_id`; the `deeper` rewrite names a `suggestion_id`): the card's answer made
  fuller on the plan's heavier model, **streamed** as a replacement (`kind: "deeper"`, `replaces` the card's answer):
  Standard (Claude Sonnet 5.5, plans with `balanced`) or Best (Claude Opus 5.5, plans with `deep`), chosen by
  `context_update.settings.deeper` (`light` | `standard` default | `best`), with adaptive thinking (never shown), the
  provider's server-side fallback for refusals and an hour-long cache. A plan with no Go deeper (Free) gets
  **`upgrade_hint`** `{"code": "tier_locked", "tier": "standard"}` and nothing starts (answers go on), for `go_deeper`
  and the `deeper` rewrite alike. Past the month's Light line (CA-A10: 90% of the live budget spent,
  `assist.light_from`; none on Free, in Practice or for the super admin) Go deeper runs on Light quietly and counts
  nothing, whatever tier was asked for: no `tier_locked` then. Otherwise a plan without the tier asked for gets the one
  it has and `upgrade_hint` `{"code": "tier_locked", "tier": "best"}`, and a budget that stepped the mode down lowers
  the tier quietly. The month's Go deeper units (Pro 30, Business 100,
  the plan's own in Admin › Plans; Standard 1, Best 2.5): Best steps to Standard when fewer than 2.5 are left, and
  with fewer than the tier's, `upgrade_hint` `{"code": "deeper_used_up", "tier"}` and nothing starts. A Go deeper
  holds its units from its start, taken in one step per person with its budget reservation, so two calls of the same
  person never both take the last ones (`deeperLeft` and the relay token's `deeper_left` count them while it runs);
  one that fails or is cancelled before its first words gives them back, and one whose request was killed keeps them
  (the sweep settles its record as `lost`). Heavier
  Go deepers per session: Free 0, Pro 10, Business 20; past it, `deeper_used_up` too. One at a time (held for as long
  as its model may stay silent, renewed while it streams) and at least 5 s from the last start, else
  `error rate_limited` (`retry: true`); while one is being written a rewrite (Shorter,
  Formal, …) answers `rate_limited` "One change at a time: try again in a moment." too, so nothing cuts it short; no
  finished answer: `error nothing_to_rewrite`; with no `suggestion_id` while a newer answer is still being written:
  `nothing_to_rewrite` with `retry: true`. An answer only offered as `better_ready` is never its target. A refusal with
  no fallback left ends it `superseded` and the card keeps the answer it replaces. Usage kind `deeper`,
  `route: "go_deeper"`, `deeper_units` 1 (Standard) or 2.5 (Best) once its first words were shown, whatever the
  outcome (0 on Light, and 0 when none were shown); action `deepened` for a used one.
- **`notice`** `{"code": "budget_light"}` (HTTP mode too): once while the deep jobs run on Light, past the month's
  Light line or because the budget stepped the mode down to Fast; past the line the mode asked for steps down to Fast
  (`mode_changed` reason `budget`). It may come again once the money is back.
- **`me_speaking`** `{"on": true | false}` (refreshed every 2 s or so; lapses 4 s after the last): while on, nothing
  carries `replaces`. A new question's answer is announced with **`new_question`** `{"suggestion_id", "turn_id"}` and
  starts with `replaces: null`, and the answer on the card is let finish; Go deeper and rewrites start with
  `replaces: null`; a fallback's answer after a broken one is written unseen and comes as **`better_ready`**
  `{"suggestion_id", "for_suggestion", "text"}` for the broken one.
- The automatic upgrade (a hard Balanced question also asked of the upgrade model) is **off by default**; when on, its
  answer comes complete as `better_ready` for the draft, never in its place.
- `ready.features` lists what a relay does beyond protocol 1 (`go_deeper`, `me_speaking`, `task_lines_v2`,
  `plan_limits`, `prep`, `prepared`, `opening`, `practice_feedback`); an app sends `go_deeper` and `me_speaking` only
  where they are listed. HTTP mode's `http.ready` has `features` (all but `plan_limits`) and `rewrites` too, `deeper`
  among them only on a plan with Go deeper's Standard or Best tier and never in Practice.
- Costs: a cancelled answer is charged the input side the provider counted when the stream opened, plus the words so
  far as an estimate, and on Go deeper's heavier tiers the route's whole thinking room (never seen, so billed as used);
  with server-side fallback every attempt the provider opened is billed at its own model's price (one the catalog
  doesn't know, or a handoff that names none, at the dearest it knows), also when the answer is cut short after a
  handoff or the last attempt refuses too; counts with no attempts after a handoff are billed at the dearest of the
  models that wrote, and a refusal on the way is kept as the usage record's `refusal` category.
  A mode is priced from its routes as the relay prices it: an answer on the answer route and a share of one on the
  mode's Go deeper model (the automatic upgrade's share only while it is on), and at worst an answer with its
  fallback and a Go deeper with its thinking room. A tech check's instant reply is kept for neither the report nor
  the rewrites.

The card's sequences for these are `deeper_sequences` in docs/v2/assist-card-sequences.json. An app that knows none of
this loses nothing: it gets answers as before, and no `new_question` or `better_ready` unless it sends `me_speaking`
(or the upgrade is turned on).

1.9.0-w (V23-32, names heard right; built on 1.9.0-v): the session's start and token refresh gain `captions` (see
"Captions that hear the prep's names"), and the session's own `stt` block gains `keyterms`: the prep's names and terms,
merged with its project's and the server's own key terms, at most 100. `POST /api/stt/token` for the recording a
running Call Assistant session sits beside carries them too, and on AssemblyAI ends a line after at least 128 ms of
silence instead of 80. Additions only: an app that ignores them loses nothing.

1.9.0-v (V23-15, plans and tiers): the relay token gains the plan claims of services/assist-relay/PROTOCOL.md "Plan
claims": `tiers`, `features`, `deeper_left` and `grace_left_secs` (see "Relay token"). The relay's usage records may
carry `deeper`, `deeper_units`, `grace`, `route`, `error` and `refusal`; the server keeps `deeper_units`, `grace` and
`route` and counts Go deeper from them. New `POST /api/internal/assist/uncharged`. Each plan has, per person a month, Go
deeper units, Get ready builds and preparing's money, the 7-day trial its own counts; `GET /api/me/entitlements` gains
`limits.go_deeper`, `limits.get_ready` and `call_assistant` (see "Plans"). Get ready past the month's builds answers `403
limit_reached` (`limit: prep_builds`, `lowest_plan`). The super admin may view Call Assistant as a plan on offer
(`call_assistant.view_as`). Additions only: older apps and relays are unaffected.

1.9.0-u: spoken answers (pack 2.2.0: V23-05's pack 2.0 with V23-19's preparation of pack 2.1; Me's preparation
sits in its own tag too). The rules are plain sentences in XML tags; every piece of the
meeting's material (brief, documents, memory, transcript, facts, summary, last turns, question, a rewrite's previous
answer) sits in a tag carrying a random per-session id, so nothing in the call can pose as an instruction; the closed
transcript blocks come before the facts and the summary, so they stay cached; the settings, a question-type hint and
one task line per action come last (on Claude as a mid-conversation system message). The relay and HTTP mode build the
same prompt byte for byte (services/assist-relay/tests/fixtures/prompt_vectors.json). New optional fields:
`context_update.brief.me_name` (Me's name, for the opening update's hello), `brief.client_expects` (what the client
asked for) and `documents[].kind` (`job_description` | `cv` | `client_requirements` | `work_status` | `other`,
default; an unknown kind is `other`); an app that sends none loses nothing. Help now before Them said anything asks for
the opening update in a client or boss meeting (a hello, Me's name when it helps, what is done, what is left only when
something is, one ask, a hand-over), a short hello in an interview. A question outside a loaded job description opens
"That's a bit outside this role, but here's how I'd approach it." (in Roman Urdu "Yeh is role ki list se thora bahar hai,
lekin main bataata hoon."). Every live answer and rewrite in the natural style
is also made speakable before any `token`: a label ("Answer:"), quotes around the answer, a thinking sound or a
praise opener go; dashes used as punctuation, semicolons, brackets, `&`, `%`, `~`, `5+` ("5 or more"), a range before a
unit ("3-4 weeks"), "e.g.", "etc.", markdown links, emojis and stage directions become what can be said, in an Urdu or
Arabic answer in its own words ("30 فیصد", "3 سے 4 ہفتے"); words, numbers and names never change. The interview reminder
and `reminder_kind` in the manifest are unchanged; the prompt never repeats it.

1.9.0-t also brings Get ready to the call (pack 2.1.0): `context_update.prep` (`pack`, `questions`, `opening`, `intro`)
fills a Your preparation block between the brief and the documents; the relay shows a prepared answer at once
(`kind: "prepared"`), the client opening at the start (`kind: "opening"`), and practice asks the prepared questions
with `practice_answered` → `practice_feedback`, `practice_retry` and `practice_in_english` (services/assist-relay/
PROTOCOL.md; HTTP mode the same, below). Usage kinds `practice_feedback` and `practice_english`.

1.9.0-t: natural answers (pack 1.2.0). `natural` is every meeting type's default hint level: what Me can say out loud,
the point first, 2 to 4 short sentences, at most 45 words, 2 to 4 key words marked `⟦like this⟧`, no question back
(one to clarify, or to agree a date or a yes with a client or boss), no scripted filler, nothing the brief, the
documents or the call don't say; missing experience is bridged honestly and a question outside a loaded job
description opens "That's a bit outside what this role lists, but". New `context_update.settings`:
`answer_language` (`english` default | `roman_urdu` | `urdu` | `arabic`) for the whole answer and its rewrites, and
`key_words` (`plain` default | `marked`): only an app that sends `marked` gets the marks in `token` text; every other
app, and the server's report, gets the words without them. New rewrites `deeper` (Go deeper: at most 160 words from the
prep's context, code after a `Code:` line, on a stronger model where the token allows it) and `simpler` (Simple
English); `shorter` (1 or 2 sentences, at most 20 words) and `detailed` (4 to 6 spoken sentences, at most 90 words) are
spoken at the natural level; the classic levels keep their shapes. `ready.rewrites` lists the rewrites a relay takes
and `ready.key_words: true` says it marks key words; an app sends `deeper` and `simpler` only when listed. A
`suggestion_end` with status `done` carries `text` (the answer without marks; Go deeper's spoken part), `key_words` and,
for Go deeper with code, `code`. Live answers never think: `settings.thinking` is still taken and told back, but every
level runs the model's plain options with one cap per kind of answer (an answer 120 tokens, More detail 350, Go deeper
900, more for the language line and for Roman Urdu, Urdu or Arabic). Tech checks ("Can you hear me?", "Can you see my
screen?") get an instant reply with no model call (`model: "instant"`, zero usage); small talk ("hello", "one second",
"let me share my screen") starts nothing; the same question again within 20 s keeps the answer on the card. Usage kinds
`deeper` and `simpler` are billed as `regenerate` until the server's `usage_kinds` list them.

1.9.0-s: answer controls on the card. Hint level `natural` ("Humanize answers": one short spoken paragraph); the
messages `detailed` and `humanize` rewrite the card like `shorter` (actions `detailed`, `humanized`);
`settings.thinking` (`less` | `medium` | `more`, default `less`) sets how long the model thinks, from the next answer;
`ready.thinking` and the `thinking` message tell the level, the model and each level's expected time to the first words
(`first_words_ms`, the relay's median once measured). Every style is short: at most 35 words, the first line at most 20.
The apps keep the last style and thinking level and send them at the next call (a prep's own style wins). Pack 1.1.3:
the natural style is asked for first, in the output contract and in Now, and a natural answer (and every Humanize
rewrite) reaches the card as plain sentences: when a model still writes a list, bold, a heading or "Say next:", the
relay and HTTP mode turn them into one paragraph as the words stream (the language line stays last). The "Urdu:"
line is in Urdu script and the "Roman Urdu:" line in English letters (an example of each in the pack); a shown answer
whose language line is in the wrong letters is logged as a metric (`language_line_script`), never its words. The
messages don't change.
Compatibility: an app sends `natural`, `thinking`, `detailed` and `humanize` only once `ready.thinking` shows the relay
takes them (before, `natural` goes as `full`); the relay reads each setting on its own and leaves out a value it doesn't
know, so the rest of a `context_update` applies. Rewrites go one at a time, at least 1.5 s apart, else `rate_limited`
with `retry`. Medium and More get more time to the first token and more output tokens (`[thinking] room`), and a
first-token timeout counts in the median at its timeout. `GET /api/internal/assist/providers` lists `usage_kinds`; until
a server lists `detailed` and `humanize`, the relay reports them as `regenerate`, so any deploy order bills them.

1.9.0-r: Free has live Live Assist too: one 15-minute session a month in `fast`, $0.25 of AI budget. A live start that
asks for `balanced` (also the default) runs the plan's best mode below it, so on Free it runs `fast`. The `plan` block
adds `seconds_total` (the month's allowance) and comes with every token refresh too, so the card can show the minutes
left; apps that read only `modes` and `seconds_left` are unaffected.

1.9.0-q: two transports for the live messages, chosen by the server per session: the relay's WebSocket, or HTTP mode
(each app message POSTed to the server, the answer streamed back as server-sent events, with the same messages). The
start lists the transports the app knows and answers `transport`; an app that knows only the relay is refused with
`426 app_update_required` when the server runs HTTP mode.

1.9.0-p: a report that could not be made shows `"report": "failed"` on the session; prep routes one per line.

1.9.0-o: Ask over a session; usage kind `ask`; a prep's mode, hint level and language help default to the person's
Live Assist settings.

1.9.0-n: what the apps must handle as the relay behaves (ends of a suggestion, every error code, context replaces,
limits, reconnect, slow readers, practice ends, aliases), one relay connection per session, the "shown" report.

1.9.0-m: `GET /api/assist/preps/{id}` returns its documents' extracted text, which the app sends in `context_update`.

1.9.0-l: `POST …/end` works on the person's own session in any of their workspaces; the report's shape; the
server-side usage kind `report`.

1.9.0-k: `409 session_active` names the active session; a start from the same device may end it first.

1.9.0-j: `practice_question` numbers questions with `index`; the apps send the relay's `turn_id` as each `other`
turn's `client_ref`; a token refresh never fails because captions are down.

1.9.0-i: one active assist session per person; `stt` may be `null` only when a recording is running.

1.9.0-h: practice messages over the relay, the facts ledger and running summary from the relay, and the usage kinds.

1.9.0-g: the relay host's pins are `relay_pins` in `GET /api/config`.

1.9.0-f: the suggestion fields follow the relay as built: `kind` names the request, a fallback is recognised by
`replaces`, `status` is `done` / `cancelled` / `superseded`, a failure ends with an `error` carrying the
`suggestion_id`, `mode_changed` adds `requested`, and the rule for a refusal after words were shown.

1.9.0-e: the fields of `suggestion_start` and `suggestion_end` that carry fallbacks and upgrades, and the
`mode_changed` reasons.

1.9.0-d: the connection messages (`ready`, `auth`, `token_refresh` / `token_refreshed`), the full `error` shape,
`seq`, the refusals before the upgrade (incl. `503 relay_busy`), the close codes, the token rules on refresh and
resume, `relay.url`, and pinning of the relay host.

The contract for Live Assist (v1.9 Phase L): text-only help on screen while the other person talks. It is frozen for
the sprint: only its owner changes it, always with a bump. Its HTTP part moves into [API.md](API.md) when the L1 server
work merges, and the API documentation test covers it from then on. Everything here is invisible to users until v1.9 ships, and nothing of it ships before
Phase S is verified on real devices.

Conventions are those of [API.md](API.md): JSON, a device token with abilities, ids from the token and never from the
body, another workspace's ids answer `404`, errors as `{"message", "code"}`.

## Who talks to whom

```
 app (desktop / phone) ──REST──▶ server (Laravel)          preps, start, token refresh, turns, end, reports
 app ──WebSocket──▶ assist relay (services/assist-relay)    live turns in, suggestions out (transport "relay")
 app ──HTTPS + SSE──▶ server (Laravel)                     the same, one POST per message (transport "http")
 app ──WebSocket──▶ STT provider                            audio, with the short-lived STT token from the server
 relay ──HMAC REST──▶ server (internal)                     provider config, usage, suggestions, facts, summary
```

- The server is the only place provider keys live (Admin → API Credentials). The relay fetches the provider
  configuration from the server over the internal API at start and every 10 minutes, keeps it in memory only, and
  never writes it to disk or logs.
- Text is user data: it is encrypted at rest on the server, never logged by the relay, never used for training, and
  deleted with the session or the account.

## Plans (decided 2026-11-16, D5; revised 2026-11-17 and 2026-12-16; per-plan values, editable in Admin › Plans)

| Plan | Live modes | Practice | Monthly allowance |
|---|---|---|---|
| Free | `fast` | yes | 15 live minutes, AI budget $0.25; 30 minutes of Practice, AI budget $1 |
| Pro (Rs 2,999) | `fast`, `balanced` | yes | 5 assist-hours, AI budget $3; Practice AI budget $1 |
| Business (Rs 12,499) | `fast`, `balanced`, `deep`, `max` | yes | 10 assist-hours, AI budget $60 |

Every LLM and STT call goes through the per-user budget and usage ledger (feature `live_assist`). An assist-hour is
wall-clock session time while the session is on, whichever transport carries it, less the seconds the relay reports as
lost to our own failures (`POST /api/internal/assist/uncharged`, at most 30 minutes a session). Each second counts in the
month it falls in, by the console's clock (since 1.10.15): a session that runs over the 1st takes only its seconds since
then from the new month.

### Tiers and counts per person (since 1.9.0-v, V23-15)

Go deeper answers on a tier the plan gives: Light (the fast model) on every plan, Standard (Sonnet) with `balanced`,
Best (Opus) with `deep`, unless Admin › Plans switches Standard or Best on or off for the plan (since 1.10.7; its live
modes stay). The super admin has every tier and no counts (their usage is still recorded). The counts are a
month's, per person (two people on one Business team each have their own), editable in Admin › Plans (empty: the
default), and the 7-day Pro trial has its own (Admin › Plans › Trial) in place of Pro's while it runs, counted from
its start. After it, the plan's month counts from the later of the 1st and the trial's end (or, for a plan bought
during the trial, when that plan was switched on), so a trial that turns into a plan starts it fresh:

| | Free | Pro | Business | Personal | Trial |
|---|---|---|---|---|---|
| Go deeper (units; a Best answer 2.5; screen help's Go deeper shares it) | 0 | 30 | 100 | 100 | 5 |
| Get ready (builds; a Best build 2.5) | 3 (Light) | 30 | 100 | 100 | 5 |
| Screen help looks | 5 | 60 | 200 | 200 | 10 |
| Preparing's money (prep_usd) | $0.15 | $1.50 | $2.00 | $5.00 | Pro's |
| Grace after the live minutes, during a call | 10 min | 10 min | 10 min | 10 min | Pro's |
| Features | screen help | screen help | screen help, project folder | screen help, project folder | Pro's |

The features are switches per plan in Admin › Plans (the Call Assistant section; a plan that never set one has the
default above). A plan without screen help has no looks (`screen_looks_left` 0, `limits.screen_looks.limit` 0).

A Go deeper counts the `deeper_units` of the relay's usage record, whatever its `outcome`: the relay sends them once
the answer's words were shown (1 on Standard, 2.5 on Best, none on Light), and a card has no partial outcome, so one
cancelled after its first words counts. A Get ready
build counts when it is written (`prep_build`, outcome `done`); at the month's builds a new one answers `403
limit_reached` (`limit: prep_builds`, `value`, `lowest_plan`), and a Best one takes Standard when only that fits. The
grace is the live time past the month's minutes in a month the relay answered in it (`grace: true`), at most the plan's.

`GET /api/me/entitlements` carries `limits.go_deeper` and `limits.get_ready` (`{"limit", "used", "resets_at"}`, `used`
in units, never above `limit`; `limit: null` for the super admin) and `call_assistant` `{"tiers", "features",
"trial", "view_as"}`. The apps and the console show the counts in their plan comparisons while the `ca_tiers` interface
flag is on for the person (contract 2.0.0-aw); the website's Pricing once it is on for everyone. The counts apply
either way.

**View as.** To test a plan, the super admin chooses one under Settings › Plan › View as (the console only; kept in
their `console_preferences`). Until they set it back, every Call Assistant answer for them is that plan's: the modes a
session may run, the minutes and budgets, the counts, the grace, the tiers and features in the relay token and in
`GET /api/me/entitlements` (`call_assistant.view_as` names the plan; null otherwise), and the session's `plan`. Their
usage is recorded and counted as anyone's, but kept out of the plans' numbers in the admin's Call Assistant stats (a
`super_admin` row and column of its own) and of the 80% budget alert; each switch is in the activity log
(`assist_view_as_changed`). Nobody else can choose it.

### Budgets per usage kind (since 1.9.0-v)

Each usage kind draws from one budget (config/assist.php `budgets`; a test keeps every kind in exactly one):

| Budget | Kinds |
|---|---|
| Live (the plan's live AI budget) | `suggestion`, `answer`, `help_now`, `regenerate`, `shorter`, `formal`, `detailed`, `humanize`, `deeper`, `simpler`, `translate`, `upgrade`, `facts`, `summary`, `screen_help`, and the grace's answers |
| Practice (its own budget; a Practice session's every kind) | `practice_question`, `practice_feedback`, `practice_english` |
| Preparing (prep_usd) | `prep_read`, `prep_build`, `prep_update` |
| The session's (live or Practice, as before) | `report`, `ask` |

Voice notes for Get ready count against the plan's transcription minutes. At 90% of a month's money the relay steps
deep jobs down to Light and the app gets the code `budget_light` (the apps hold the sentence): the line is the relay
token's `budget.light_at_cents`, from `assist.light_from` (see "Relay token").

### Worst case per person (estimates)

A live minute about US$0.0023 (after V23-25), a screen look about US$0.0008, a Go deeper unit up to US$0.035 (a
Standard answer; a Best one is 2.5 units, up to US$0.075), a Get ready build US$0.017 on Light and US$0.045 on Standard.
The counts (owner plan CA-A10) may cost more than a month's money at these costs. The 90% switch is the safety net:
until 90% of a budget is spent, everything runs at full strength; after it, Go deeper and Get ready run on Light; at
the budget, Get ready answers `402 budget_exhausted` and live help keeps the captions. A test checks that each plan's
live minutes, grace and looks fit in 90% of its live budget, and how many Go deeper and Get ready run at full strength
before the switch:

| Plan | Live budget | Worst live month (before the switch) | Preparing budget | Worst preparing month (before the switch) |
|---|---|---|---|---|
| Free | $0.25 | 15 min 0.035 + grace 0.023 + 5 looks 0.004 = about $0.06 | $0.15 | 3 on Light 0.05 |
| Pro | $3.00 | 300 min 0.69 + grace 0.023 + 60 looks 0.05 + 30 Go deeper 1.05 = about $1.81 | $1.50 | 30 on Standard 1.35 |
| Business | $3.00 | 180 min 0.41 + grace 0.023 + 200 looks 0.16 = $0.60, then 60 of the 100 Go deeper (2.10) before Light | $2.00 | 40 of the 100 on Standard (1.80), then Light |
| Personal | $60.00 | 2,400 min 5.52 + 100 units 3.50 + looks 0.16 = about $9.20 | $5.00 | 100 on Standard 4.50 |
| Trial | Pro's | Pro's live + 5 Go deeper 0.18 + 10 looks 0.01 | Pro's | 5 builds 0.23 |

## REST (server)

Abilities: reads `library:read`; writes `sessions:write`; starting a session and refreshing its tokens `stt:token`.
Errors added by Live Assist:

| Status | `code` | When |
|---|---|---|
| 403 | `feature_not_in_plan` | `feature: "live_assist"` (a live session on a plan with no live modes) or `feature: "assist_mode"` with `mode` and `lowest_plan` |
| 402 | `budget_exhausted` | The month's allowance is used; `fallback`: `"captions_only"` (live) or `"none"` (Practice). Since 1.10.9 also while the server's AI is paused, with `reason: "ai_paused"`; since 1.10.16 a question also while a running session of the person holds the rest, with `reason: "held"` |
| 409 | `session_ended` | Turns, refresh or end on a session that has ended |
| 409 | `session_active` | A second live session from the same person while one runs |

### Preps
- `GET /api/assist/preps?status=` · `POST /api/assist/preps`. The list (at most 200, never an item's text):
  - Since 1.10.2, with no `status`, what is coming up: armed preps still waiting, scheduled ones, and drafts with
    something in them (a bubble, a project file, a preparation or a field typed). Armed first, then scheduled ones
    still to come, each soonest `scheduled_at` first (one with no time after those with one), then drafts with the
    latest `updated_at` first, then scheduled ones whose meeting is over (more than 10 minutes, the wait of an armed
    prep, past `scheduled_at`), the latest first: last week's meeting never sits on top. Done and cancelled preps and
    empty drafts are left out.
  - With a `status`, that status's preps: `draft` (never an empty one), `scheduled` and `armed` (one past its wait
    is `cancelled`) in the same order; `done` and `cancelled` with the latest `scheduled_at`, then `created_at`, first.
  - Before 1.10.2 the list had every prep, latest `scheduled_at` first, and the 200 were counted before a `status`
    was applied.
- `GET /api/assist/preps/{id}`
- `PATCH /api/assist/preps/{id}`
- `DELETE /api/assist/preps/{id}`
  ```json
  {"meeting_type": "interview", "title": "Interview at Acme", "counterpart": "Sara Khan", "company": "Acme",
   "project_id": "01JB…", "goals": "…", "done": "…", "not_done": "…", "to_discuss": "…", "instructions": "…",
   "hint_level": "outline", "mode": "balanced", "language_help": "roman_urdu",
   "scheduled_at": "2026-12-01T10:00:00Z", "status": "draft"}
  ```
  `meeting_type`: `interview` | `boss` | `existing_client` | `new_client` | `general`; `hint_level`: `keywords` |
  `outline` | `full` | `natural` (`natural` by default for every meeting type since pack 1.2.0); `mode`: `fast` | `balanced` | `deep` | `max` (refused per
  plan at start, not at save); `language_help`: `off` | `urdu` | `roman_urdu` | `arabic`; `status`: `draft` |
  `scheduled` | `armed` | `done` | `cancelled`. Text fields at most 4,000 characters each. Soft deleted. A prep created without `mode`, `hint_level` or
  `language_help` takes the person's Live Assist settings for that meeting type (Live Assist → Settings).
- `POST /api/assist/preps/{id}/documents` `{"file_ids": ["…"]}` attaches project files (the server extracts text and
  counts tokens); `GET /api/assist/preps/{id}` returns `documents: [{"file_id", "name", "tokens", "text"}]` (the
  text only on this single read, never in lists), and the app sends them in its first `context_update`; `DELETE /api/assist/preps/{id}/documents/{fileId}`.
- `POST /api/assist/preps/{id}/arm` → `200 {"armed_until": "…"}`: a scheduled prep is armed 2 minutes early and waits
  up to 10 minutes for the meeting; then it is cancelled.

#### Get ready (since 1.9.0-t)

The person gives raw material in any language (typed text, files, photos, voice notes, the saved CV), in the composer's
sections, and the server prepares the assistant from it. Writes need `sessions:write`, reads `library:read`; another
person's prep, bubble or saved CV answers 404. Limits and errors are **codes** (the apps word them), never sentences.

- A prep also has `my_name` (how Me introduces themself), `use_project` (a client meeting reads its project's brief
  and memory, default true), `keep` (holds it past retention), `delete_after`, `items` and `prep`, and `limits` (below):
  ```json
  {"my_name": "Ayesha", "use_project": true, "keep": false, "delete_after": "2027-06-30T10:00:00+00:00",
   "items": [{"id": "01J…", "section": "cv", "kind": "file", "name": "cv.pdf", "mime": "application/pdf",
              "size_bytes": 81234, "pages": 2, "duration_ms": null, "library_file_id": null, "language": "en",
              "status": "ready", "error": null, "edited": false, "position": 0, "text": "…"}],
   "prep": {"status": "ready", "tier": "standard", "model": "claude-sonnet-5-5", "built_at": "…", "error": null,
            "notice": null, "corrections_used": 1, "corrections_left": 4, "result": {…}, "pack": "## Your preparation…"},
   "limits": {"files": 10, "pages": 30, "voice_notes": 10, "saved_cvs": 3, "voice_notes_month": 100, "corrections": 5, "file_mb": 20,
              "photo_mb": 10, "voice_seconds": 180, "item_chars": 20000, "tiers": ["light", "standard"],
              "default_tier": "standard", "voice_words": true},
   "voice_notes_added": 2, "created_at": "…", "updated_at": "…"}
  ```
  Since 1.10.2: `voice_notes_added` is how many of `limits.voice_notes` this prep has used (deleting a note gives none
  back), `updated_at` when the prep or one of its bubbles last changed, and `limits.voice_words` whether the server
  can put spoken words into a field now (below: ffmpeg and an engine that hears a clip are set up; absent from an
  older server, which the apps read as `false`).
  Item `text`, `prep.result` and `prep.pack` are on the single read (and an item's own answers) only, never in lists.
  `section`: `job` | `cv` | `extra` (interview) | `client_asked` | `my_work` | `notes` (client or boss); `kind`: `text` |
  `file` | `voice` | `saved_cv` | `project`; item `status`: `ready` | `reading` (a PDF or photo waiting for the prep
  queue) | `failed` (`error`: `file_unreadable`, `pdf_pages_unknown`, `limit_reached`, `budget_exhausted`, since
  1.10.12 `turned_off`); `language`:
  `en` | `ur` | `roman_ur` | `mixed`. `prep.status`: `none` | `building` | `ready` | `stale` (a bubble, or `my_name`,
  changed since it was built) | `failed` (`error`: `prep_unavailable`, `prep_not_set_up`, `budget_exhausted`,
  since 1.10.12 `turned_off`);
  `prep.notice`: `prep_light_to_save` when Get ready ran on Light to save the month's budget. The apps poll `GET` every
  2 s while a bubble is `reading` or the prep is `building`.
- At most one Get ready is built per person at a time and three files wait to be read (`429 prep_busy`, `limit`:
  `queued_builds` or `queued_reads`); Get ready and corrections are limited to 12 a minute per person, file, voice,
  voice-words and saved-CV uploads to 30 together (`429`). Every model call (each read, digest, build and correction) checks the month's prep
  budget just before it is made.
- `POST /api/assist/preps/{id}/items` `{"section", "text"}` (at most 20,000 characters) → `201` item.
- `POST /api/assist/preps/{id}/items/file` multipart `{section, file}` → `201` item. PDF, Word (.docx), text,
  Markdown, or a photo (JPEG, PNG, WebP), at most 5 files per section. The file's first bytes must fit its type
  (`%PDF-`, a Word zip, a picture, UTF-8 text). Word and text are read before anything is stored; a PDF (its pages as
  images plus text, so scanned and Urdu PDFs work; read 10 pages at a time, one queued job per part) or a photo (on
  white, scaled to a 1,568 px long edge) is `reading` until the prep queue read it. A PDF's pages are counted by the
  server (qpdf), never by the model. A long document also gets a short digest on the prep queue, which Get ready reads
  instead. The original is encrypted on disk and counts toward storage. `422 file_type_not_supported` (also a file
  that isn't what its name says), `422 file_too_large` (`limit`, `value` in MB), `422 file_unreadable` (a Word or text
  file with no words to read), `422 pdf_pages_unknown` (a PDF whose pages can't be counted, such as an encrypted one:
  the count is never guessed), `503 pdf_not_set_up` (the server can't count PDF pages yet), `422 photo_too_large`
  (more than 25 MP, from its header), `403 limit_reached` (`limit`: `files`, `files_per_box` or `pages`, checked
  against the real page count), `402 budget_exhausted` (the reading would cross the month's prep budget, checked
  before any model call), `429 prep_busy`, `507 storage_full`.
- `POST /api/assist/preps/{id}/items/voice` multipart `{section, audio}` (at most 3 minutes) → `201` item with its words,
  in the request. The audio is deleted when the request ends; its minutes count as transcription minutes.
  The audio must be an audio file (m4a, mp3, AAC, ogg or opus, webm, wav, flac, AMR). Voice notes are counted as they
  are added: one of `voice_notes` per prep and one of `voice_notes_month` per person in all preps are taken together,
  atomically, after the note is decoded and just before the engine is asked; deleting a note or a prep gives none back.
  `422 voice_type_not_supported`, `422 voice_too_long`, `422 voice_unreadable`, `403 limit_reached` (`voice_notes`,
  `voice_notes_month`), `403 budget_exceeded` (the plan's minutes), `503 voice_not_set_up`.
- `POST /api/assist/preps/{id}/voice-words` multipart `{audio}` (since 1.10.2, when `limits.voice_words` is `true`)
  → `200 {"text": "…"}`: the microphone that puts spoken words into a field, for the person to read and change: a box
  of the composer (then sent as a bubble, `POST …/items`) or the answer to one of Get ready's quick questions. Voice
  notes (`…/items/voice`) are unaffected: they still add a bubble and take one of the prep's `voice_notes`. The audio is heard as a voice note's is (the same types, at most 3 minutes, the same engine) and
  deleted when the request ends; the words are not kept, and nothing is added to the prep: no bubble, none of its
  `voice_notes`, no change to `items_version`, `updated_at` or the preparation. It takes one of the person's
  `voice_notes_month`, atomically, just before the engine is asked (nothing given back), and its minutes count as
  transcription minutes (usage `voice_note`). `text` may be empty when nothing was heard. The same refusals as a voice
  note: `422 voice_type_not_supported`, `422 voice_too_long`, `422 voice_unreadable`, `403 limit_reached`
  (`voice_notes_month` only), `403 budget_exceeded` (the plan's minutes), `503 voice_not_set_up`, `429` (the uploads'
  30 a minute); another person's or another workspace's prep, `404`.
- `POST /api/assist/preps/{id}/items/saved` `{"section": "cv", "library_file_id"}` → `201` item: a copy of the saved CV's
  words (replacing the CV later never changes an old prep).
- `PATCH /api/assist/preps/{id}/items/{item}` `{"text"}` (fix a transcript; the item becomes `edited`) | `{"section"}` |
  `{"position"}`; `DELETE /api/assist/preps/{id}/items/{item}` (with its original).
- `POST /api/assist/preps/{id}/prepare` `{"tier"?: "light" | "standard" | "best"}` → `202` prep: Get ready, on the server's
  own `assist-prep` queue. Tiers per plan (`limits.tiers`, `limits.default_tier`): Free Light only (any tier asked runs
  Light), Pro Light or Standard (default Standard), Business and Personal also Best; a tier above the plan answers
  `403 feature_not_in_plan` (`feature`: `prep_best` or `prep_standard`, `lowest_plan`). From 90 % of the month's prep
  budget it runs on Light (`notice: prep_light_to_save`); past it, `402 budget_exhausted`. A new Get ready starts the
  corrections again. The result: an interview's role, scope and out_of_scope, strengths with evidence, gaps, about 10
  likely questions with first-person spoken answers (one out-of-scope bridge), stories, a 60-second intro, questions to
  ask and at most 3 `missing_info` questions; a client or boss call's asked, done, not_done (status, and reason and date
  only when given), an opening of at most 60 words (no "left" part when nothing is left), likely questions and what to
  ask. Contact details are left out; anything with a number or a name the person never gave is dropped (a field left
  empty, a prepared answer or row removed), the opening cut at a sentence end. A Best Get ready costs the budget
  what its model costs. `409 prep_building` while this prep is being built. It also fills
  the empty brief fields (title, counterpart, company, goals, done, not done, to discuss), so today's apps use it.
  `prep.pack` (at most 20,000 characters) is what the live assistant reads.
- `POST /api/assist/preps/{id}/correct` `{"text"}` ("Something wrong? Tell me") → `202`: on Light, from the prep
  budget, 5 per Get ready; the sixth answers `429 corrections_used` (the apps say "Press Get ready again");
  `409 prep_not_ready` before the first Get ready, `409 prep_building` while one is being built.
- `POST /api/assist/preps/{id}/answers/{n}` `{"text"}` → `200` prep: answer `n` in the person's own words, kept as
  "Your words" (`own: true`) through later builds.
- `POST /api/assist/preps/{id}/copy` → `201` the new prep with the read bubbles' words (not their originals, nor
  bubbles still being read or failed), not prepared ("Use again for the next round").
- `GET /api/assist/library` · `POST /api/assist/library` multipart `{file}` → `201` · `DELETE /api/assist/library/{id}`:
  the saved CVs ("My documents"), `{"id", "kind": "cv", "name", "mime", "size_bytes", "pages", "language", "status",
  "error", "created_at"}`; `403 limit_reached` (`saved_cvs`). A saved CV is the person's: deleting the workspace it was
  saved in keeps it.
- Usage kinds `prep_read`, `prep_build`, `prep_update`, with `assist_prep_id` and no session.
- Retention: a prep, its bubbles, their originals and its preparation are deleted 180 days after its meeting (after its
  last change without one) unless `keep`; `DELETE /api/assist/preps/{id}` deletes the bubbles and originals at once.
- The same `limits` are in `GET /api/me/entitlements` as `limits.prep`; the apps read them from there or the prep.
  Since 1.10.2 the entitlements' `call_assistant.server_features` lists what this server's Get ready does beyond
  1.9.0-t, whatever the plan: `prep_voice_words` (`…/voice-words`).

### Sessions
- `POST /api/assist/sessions` — start (also "Start now" from a prep):
  ```json
  {"prep_id": "01JB…", "mode": "balanced", "platform": "desktop", "recording_session_id": "01JB…",
   "practice": false, "transports": ["relay", "http"]}
  ```
  → `201`
  ```json
  {"session": {"id": "01JC…", "auto_saved": true, "mode": "balanced", "practice": false},
   "transport": "relay",
   "relay": {"url": "wss://relay.example/v1/assist", "token": "…", "expires_at": "…"},
   "http": null,
   "stt": null,
   "captions": null,
   "plan": {"modes": ["fast", "balanced"], "seconds_left": 31200, "seconds_total": 36000}}
  ```
  `plan`: the session's modes and its allowance, live or Practice's: `seconds_left` this month (this session's time in
  this month so far counted) and, since 1.9.0-r, `seconds_total`, the month's whole allowance. A live start asking for
  `balanced` on a plan whose live modes stop below it runs the best mode it has (`session.mode` says which).
  **Transport (since 1.9.0-q).** `transports` lists what the app can use (`relay`, `http`); absent means
  `["relay"]` (apps before 1.9.0-q). The server picks one for the whole session from Admin › Settings › Live Assist
  connection: **Dedicated relay** (the default: always the relay on the VPS; `503 relay_unavailable` while it is
  down or not set up), **Automatic** (the relay whenever its address and secret are set, with the same `503` while it is
  down, never HTTP mode instead; HTTP mode only while no relay is set up at all) or **Shared hosting** (always HTTP mode;
  an emergency choice the admin makes by hand, never picked on its own: live answers may be slower or cut off). `transport`
  says which: `"relay"` with the `relay` block and `"http": null`, or `"http"` with `"relay": null` and
  ```json
  "http": {"live_url": "https://<server>/api/assist/sessions/01JC…/live",
           "ready": {"protocol": 1, "session_id": "01JC…", "mode": "balanced", "requested_mode": "balanced",
                     "allowed_modes": ["balanced", "fast"], "resumed": false, "practice": false,
                     "limits": {"max_message_bytes": 2097152, "max_turn_chars": 4000, "messages_per_second": 10}}}
  ```
  Refusals: `426 app_update_required` ("Live Assist needs the latest version of the app.") when the server's
  transport is not in `transports`; `503 relay_unavailable` ("Live Assist can't connect right now. Try again in a few
  minutes.") under Dedicated relay while the relay is down.
  One active session (live or practice) per person, across all their workspaces: a second start answers
  `409 session_active` with `{"session_id": "…", "practice": true|false, "device_id": "…"}`; the app may end it
  (`POST …/end`) and start again. `stt` is `null` (since 1.10.11 always: the app's captions come from `POST
  /api/stt/token`). Without the captions provider set up a start is allowed only with a running recording; otherwise it
  is refused with `503 provider_not_configured`.
  `auto_saved` is true when the session started from a prep: that call gets no after-call card. `recording_session_id`
  links the recording made at the same time (a session in status `recording` of this device). Practice:
  `"practice": true` without `recording_session_id`; the AI asks the questions.
  **Captions that hear the prep's names (since 1.9.0-w, V23-32).** Names, company names and tool words are the words
  most often misheard. The server takes up to 100 key terms from the prep: its names first (the company, the
  interviewer or client, how the person introduces themself; only the people are split on "and", "&", "or", a company
  stays whole), then its project's and the server's own key terms, then the names and terms its typed fields,
  preparation and files use most (Laravel, React, AWS, Node.js, Karachi), each once (case aside), each at most 50
  characters and 5 words. Never a sentence or any other words of the person's files: from the files only tool words
  and the words alone on a line or in a list (a skills list, "Karachi, Pakistan"); any other name there, of one word
  or several (a referee or a colleague on a CV, "I worked with Bilal"), only when the person typed it in the prep too.
  In the files' text no word with a digit but a short tool form of at most 2 digits (S3, EC2, Vue3, Java17), and no
  word over 20 characters. No number is ever among the terms, also not in a typed name: "Studio 54" goes as "Studio",
  and "10Pearls", one word with a digit, not at all. `stt.keyterms`
  carries them for the session's own captions (pass them to the provider's key terms where it takes them; without a
  prep, the server's own key terms only). A live session beside a recording gets `captions` (else `null`; Practice is
  always `null`):
  ```json
  "captions": {"keyterms": ["Mehran Foods", "Sara Khan", "Acme Holdings", "Laravel"],
               "assemblyai": {"update": {"type": "UpdateConfiguration", "keyterms_prompt": ["Mehran Foods", "…"], "min_turn_silence": 128},
                              "restore": {"type": "UpdateConfiguration", "keyterms_prompt": ["Acme Holdings"], "min_turn_silence": 80},
                              "turn_silence": {"universal-3-6-pro": {"update": 128, "restore": 80},
                                               "assemblyai-stt-3-7-realtime": {"update": 320, "restore": 320}}}}
  ```
  Send `update` as a text frame on the recording's open AssemblyAI captions streams when the session starts, and
  `restore` when it ends (the project's and the server's terms and the server's own turn silence again); send them
  only to streams that run on AssemblyAI (never to an ElevenLabs stream or a Soniox fallback stream). Since 1.10.6
  `assemblyai` is there whatever engine the recording's stored language picks (it was `null` for another engine): the
  device's own stream follows the language it streams in now, so one moved to an AssemblyAI language mid-call takes
  `update`, and `restore` at the end. Its `min_turn_silence` is for the model of the recording's language (else the
  server's default); since 1.10.8 `turn_silence` has each streaming model's own (`update`, `restore`), keyed by the
  `speech_model` in the stream's `ws_url`: send the messages with that model's value, so each stream gets back exactly
  what its grant had (a model not listed keeps the messages' own). A captions token
  refreshed while the session runs (`POST /api/stt/token` with the recording's `session_id`) takes the device's
  language as before; on AssemblyAI it already carries the terms and the 128 ms. Since 1.10.6 only an AssemblyAI token
  carries the prep's terms: an ElevenLabs token, or a Soniox one in a busy AssemblyAI's place, carries the project's
  and the server's terms only (neither stream can take them back).
- Final turns: for the `other` channel the apps send the relay's `turn_id` as the turn's `client_ref`, so the report
  pairs each hint with its question; `me` turns use the app's own ref.
- `POST /api/assist/sessions/{id}/token` → `200` with new `relay` and `stt` blocks, (since 1.9.0-w) `captions` and (since 1.9.0-r) `plan`, as at the
  start with what is left now (`stt` is `null`, since 1.10.11 always) (tokens last at most 15 minutes;
  since 1.10.15 one may end earlier, about a minute after the month changes, but never within 3 minutes;
  apps refresh 2 minutes early and on a relay `error.code = "token_expired"`). In HTTP mode it answers `transport`,
  `"relay": null`, a fresh `http` block (its `ready` holds the mode as it is now) and `stt`; the app still refreshes
  every 13 minutes, which keeps the session on (a session not refreshed for 20 minutes is ended).
- `POST /api/assist/companion` (since 1.10.5, V23-33) — `stt:token`, 30 a minute per person (all their devices
  together), from the person's signed-in phone for Show on my phone. `{"session_id": "01JC…"}` (optional; without it,
  the person's newest running session in the device's workspace) →
  ```json
  {"session_id": "01JC…",
   "relay": {"url": "wss://relay.example/v1/assist", "token": "…", "expires_at": "…"}}
  ```
  The token is the phone's companion token (see "Relay token"): the session's `sid`, `sub` and `ws`, `aud`
  `"assist-relay-companion"`, `role: "companion"`, at most 15 minutes, no modes, models or budget. Asking writes
  nothing: the session's money, refresh time and usage stay as they are, so a phone never keeps a session running. The
  phone asks again about 2 minutes before `expires_at` (and on `token_expired`) and sends the new token as
  `token_refresh`. `Cache-Control: no-store`. `404` while `ca_phone_view` (or `live_assist`) is off for the person, for
  minting and refreshing alike; `403 wrong_session` for a session that isn't the person's own in the device's
  workspace (an unknown id answers the same); `409 session_not_live` when there's no running session, it ended, or its
  app stopped refreshing; `409 companion_not_offered` for a session in HTTP mode or while the relay's `GET /healthz`
  doesn't say it takes a phone's token (`companion` in `features` and, when it names a `contract`, 1.10.5 or later)
  or failed its last check (the server asks it at most once a minute, one request at a time); `503
  provider_not_configured` while the relay isn't set up; `429 rate_limited` with `Retry-After`; `422` for a malformed
  `session_id`.
- `POST /api/assist/sessions/{id}/turns` — final turns in batches (every 5 s or 10 turns):
  `{"turns": [{"client_ref": "…", "channel": "other", "start_ms": 81200, "end_ms": 86400, "text": "…",
  "language": "en", "is_question": true}]}` → `200 {"accepted": 3}`; a repeated `client_ref` is ignored.
- `POST /api/assist/sessions/{id}/end` → `200 {"report": "queued"}`. It ends the person's own session in any of their
  workspaces (so the app can act on a `409 session_active`); anyone else's answers `404`.
- `GET /api/assist/sessions?limit=` · `GET /api/assist/sessions/{id}` · `GET /api/assist/sessions/{id}/report`
  (`404 report_not_ready` until the first report exists; a remade report replaces it; a session whose report could
  not be made shows `"report": "failed"`, and the report itself still answers `404 report_not_ready`). The report:
  `{"version", "mode", "practice", "meeting_type", "title", "started_at", "ended_at", "seconds", "turns",
  "ai": {"status", "reason", "model", "runs"}, "summary", "summary_translation", "qa": [{question, answer, hint,
  verdict, better_answer, missed}], "mistakes": [], "promises": [], "coaching": {"words_per_minute", "fillers",
  "talk_ratio", "pauses", "grammar": []}, "action_items": [], "memory_added", "follow_up_email", "facts",
  "follow_up", "practice_again", "prep_id", "prep_coverage", "running_summary", "suggestions", "used"}`; without the
  model (`ai.status` not `ready`) the Q&A table, coaching, running summary and facts are still there (`ai.reason`
  `resting`, since 1.10.12, and `held`, since 1.10.16, while another session of the person is running: the AI's
  part comes later by itself) ·
  `DELETE /api/assist/sessions/{id}`.
  `action_items` are what the model proposes to do next. Nobody agreed to them, so they stay in the report: nothing of a
  report goes into a project's memory. `memory_added` is `0` in reports made since 1.10.13; a report stored before keeps
  the number it had.
  **What was not read (since 1.10.14, additive):** `not_read` is there only when the AI's part was written without some
  minutes of the call: `{"ms", "of_ms", "parts": [{"from_ms", "to_ms"}]}`, as in docs/API.md. Show it: what was said in those
  minutes can be missing from `summary`, `promises`, `action_items` and the follow-ups. `ai.cut` (`true`, only with `ai.status`
  `failed`): the AI's part did not come to its end, so none of it is given.
  **What nobody said (additive):** a sentence with a number, a price, a date, a day or a code that nobody said in the call ends
  with "(verify)" (in Urdu letters "(تصدیق کریں)") in `summary`, `summary_translation`, `better_answer`, `mistakes`, `promises`,
  `action_items`, `facts` and `running_summary`. The email goes to somebody else, so there it is left out:
  - `follow_up_email.left_out`: the sentences left out, as the model wrote them; missing when there are none.
  - `email_left_out`: the same list when nothing of the email was left and `follow_up_email` is `null`; missing otherwise.
  **After the call (since V23-30, additive; the apps show these in their report views):**
  - `follow_up`: a client or boss call's (`meeting_type` `boss`, `existing_client` or `new_client`; never Practice)
    follow-up message draft, `{"message", "shown": [], "agreed": [], "next_date", "needed": []}`, or `null`. `message`
    is plain text of at most 800 characters (line breaks kept), from the person to the other side, for Copy, Open
    WhatsApp (`https://wa.me/?text=…`) and Open email (`mailto:?subject=…&body=…`). It holds only what the call said:
    a sentence with a number or a name that is not in the transcript, the facts, the summary or the prep's own fields
    (title, counterpart, company, `my_name`) is left out, as is such a line of `shown`, `agreed` or `needed` and such a
    `next_date` (then `""`); with nothing grounded left it is `null`. A name is also a capitalised first word that is not
    a usual opener (Hi, Thanks, We, I, Please, Could…); amounts count in digits or in words ("two", "teen", and a scale
    word such as "thousand" or "lakh" only as said); a day, a month or a relative date ("tomorrow", "next week", "end of
    the month", "kal", "agle hafte") must have been said; every word of `next_date` must be in the transcript. Written in the same report call (no extra charge
    beyond its tokens, from the session's report budget).
  - `practice_again`: an interview's or Practice's questions to practice again, at most 3, `[{"index", "question"}]`
    (`index` as in `qa`): missed first, then weak, then those with no verdict; a good answer never; `[]` otherwise.
  - `prep_id`: the session's prep while it exists (for `POST /api/assist/preps/{id}/copy`, "Use again for the next
    round"), else `null`.
  - `prep_coverage`: `{"came_up", "total", "questions": ["…"]}`, how many of the prep's prepared questions came up in a
    live call (a `prepared` suggestion showed its answer, or a question asked in the call shares three quarters of its
    meaning words with it and a Dice score of 0.6), or `null` (Practice, no prep, or a prep with no prepared questions).
  The web console's Preps page opens each prep on its Get ready page (the composer's boxes, Get ready, "Here's what I
  understood") with the same items, limits and codes as above.
- `POST /api/assist/sessions/{id}/ask` — `sessions:write`, 20 a minute per person. `{"question": "…"}` (at most 500
  characters) → `200 {"answer": "…", "citations": [{"at_ms", "channel", "text"}]}`: the answer comes only from the
  session's own lines, summary and facts; citations are the session's own lines, never the model's words; nothing is
  stored. Since 1.10.14 the whole call is read up to 600,000 letters; what was left out of a longer one stands in `not_read`
  (docs/API.md) and at the end of `answer` in words, both only then. Billed as usage kind `ask` to the session's allowance (reserved at the worst case before the call). `402
  budget_exhausted` (since 1.10.16 with `reason: "held"` while a running session holds the rest: free again when that one is
  over), `503 provider_not_configured`, `502` when the call fails or the answer stopped at its own limit, `422` for a question over the limit or a
  session with nothing said. Since 1.10.10 a question is answered once: the same `Idempotency-Key` and question within
  60 seconds, or the same question within 10 seconds without one, gets the first answer; `409 ask_in_progress` while
  the first is still being answered.
- `POST /api/assist/sessions/{id}/suggestions/{suggestionId}/action` `{"action": "shown" | "used" | "dismissed" |
  "regenerated" | "shorter" | "formal" | "detailed" | "humanized" | "translated"}` → `204` (`shown` with `render_ms` and
  `e2e_ms`, below).

### Internal (relay → server)
Signed with HMAC-SHA256 over `timestamp + "\n" + method + "\n" + path + "\n" + body` in `X-Assist-Signature`, with
`X-Assist-Timestamp` (±60 s); the secret is generated in Admin → API Credentials (`assist_relay`) and given to the relay
at deploy time. Never reachable with a device token. A request with a query string is refused (401): the signature
does not cover it.
- `GET /api/internal/assist/providers` → models, mode → model map, prices, provider keys (memory only on the relay; no
  key of a company that may not hear customers: Google Gemini while `gemini.hears_customers` is off),
  and since 1.10.0 `routes`, which the relay takes in place of its own: `answer`, `deeper_standard` and `deeper_best`,
  each `{"model", "fallback", "options", "max_output_tokens", "first_token_timeout_ms", "stream", "thinking_tokens"}`
  (`fallback` null for Go deeper, `options` the pinned scalar ones), and `hedge_after_ms`, `deeper_gap_ms`,
  `idle_refresh_secs` and `deeper_refresh_secs`. Rewrites run on the answer route and screen help on the relay's own
  lists (relay.toml); the beta header of server-side fallback is fixed in the relay, never sent.
- `POST /api/internal/assist/usage` — per suggestion: session, model, tokens (input / cached / written / output),
  cost, latency stages; idempotent per `suggestion_id`. Since V23-31 also `route`, `error`, `refusal` (codes: lower
  case letters, digits, `_`, `-`, `.`; at most 24, 40 and 32 characters) and `deeper_units` (0 to 10), stored for the
  admin page's speed and cost per route (services/assist-relay/PROTOCOL.md "Speed and cost per route"); a malformed one
  is left out and the record (its cost) is kept.
- `POST /api/internal/assist/suggestions` — the final text of each suggestion (for the report).
- `POST /api/internal/assist/facts` · `POST /api/internal/assist/summary` — the facts ledger and the running summary.
- `POST /api/internal/assist/uncharged` (since 1.9.0-v) `{"id", "session_id", "seconds", "reason", "at"}` — seconds of
  a session lost to our own failures (`reason` `provider_outage` | `relay_restart`), which the month's assist time
  leaves out; once per `id` (`{"stored": false}` for a repeat), at most 1,800 s a session in all; `404` for a session
  the server does not know, `422` for another reason or more than 1,800 s.
- `POST /api/internal/assist/refused` (since 1.10.12) `{"kind": "no_credit" | "limit"}` — the AI provider takes no request
  of our account for now: the server pauses its own requests too and the admin console says it → `200 {"stored": true}`;
  `422` for another kind. Once for each pause of the relay, whatever the number of sessions.

## Relay token (claims)

A compact signed token (HS256, the `assist_relay` secret): `iss` "echoledger", `aud` "assist-relay", `sub` user id,
`ws` workspace id, `sid` assist session id, `plan`, `modes` (allowed), `models` (allowed ids), `budget`
(`seconds_left`, `cents_left`), `practice`, `iat`, `exp` (≤ 15 minutes, earlier when the month
changes), `jti`. The relay rejects a bad signature, a wrong `aud`, an expired token, or a token whose `sid` does not match
the socket's session.

Since CA-A10 `screen_looks_left`; since 1.9.0-v the plan claims (services/assist-relay/PROTOCOL.md "Plan claims"):
`tiers` (of `light`, `standard`, `best`), `features` (of `screen_help`, `project_folder`), `deeper_left` (the month's
Go deeper units left, a number such as 28.5) and `grace_left_secs` (the month's grace left after the live minutes; 0
once used, and always 0 in Practice: then the relay answers no more past the minutes and captions go on). The super
admin's token has every tier and feature, a large `screen_looks_left`, and no `deeper_left` or `grace_left_secs`.
Since 1.10.1 `budget.light_at_cents`: the month's Light line in US cents left (Admin › Plans › Light line since
1.10.7, else config/assist.php `light_from`, 0.9, of the live budget spent), at or below which the relay runs the deep jobs on Light and sends `budget_light`; HTTP mode
switches at the same point (1.10.0). None in Practice, on a plan with no tier above Light (Free), or for the super admin.
Since 1.10.9, while the server's AI is paused (Admin › Settings › Storage › Monthly limit › AI stops at), `budget.cents_left` is 0,
`screen_looks_left` 0 and `light_at_cents` absent, whoever the person is.
Since 1.10.16 the first token of a session leaves out of `budget.cents_left` what reports that have waited for a session
before it may cost (`ai.reason` `held`), at most half of what is left; the next token has it again.
Since 1.10.TBD a practice's token leaves out what the last speech of the practice before may still cost, while its report
is missing and would still count (`POST /api/usage`, 5 minutes after that practice's end).
Since 1.10.4 `role`: `"companion"` for the phone's view of a running session (below); absent for the session's own
token; any other value is refused. A companion token carries the session's `sid`, `sub` and `ws`; the relay reads
none of its plan or budget claims and never lets it run or take over the session. Since 1.10.5 its `aud` is
"assist-relay-companion", always with `role: "companion"` (the relay refuses the one without the other); a relay
before 1.10.5 refuses that audience at auth. The server mints it only with `POST /api/assist/companion`: its `modes`
and `models` are `[]`, its `budget` is 0 and 0, and it has no `tiers`, `features`, `deeper_left`, `grace_left_secs`,
`screen_looks_left` or `light_at_cents`.

## WebSocket (relay)

`wss://<relay>/v1/assist`, the relay token as `Authorization: Bearer` (or the first message for clients that can't
set headers). Every message is a JSON object with `type` and a per-direction `seq`.

Client → relay: `context_update` (brief, documents, memory deltas) · `turn_partial` · `turn_final` (channel `me` or
`other`, text, language, `silence_ms`) · `help_now` · `regenerate` · `shorter` · `formal` · `detailed` · `humanize` ·
`translate` · `cancel`.

Relay → client: `suggestion_start` (`suggestion_id`, `mode`, `model`, `draft`) · `token` (`suggestion_id`, `text`) ·
`suggestion_end` (`suggestion_id`, latency stages, usage) · `skip` (no reply needed) · `mode_changed` (budget
downgrade: `max → deep → balanced → fast → captions_only`, with `reason`) · `error` (`code`, `message`, `retry`).

### Connecting (since 1.9.0-d)

- `seq` counts per direction and per connection, from 1.
- The first relay message on every connection is `ready`:
  `{"type":"ready","seq":1,"protocol":1,"session_id":"…","mode":"fast|balanced|deep|max|captions_only",
  "requested_mode":"fast|balanced|deep|max","allowed_modes":["balanced","fast"],"expires_at":"…+00:00",
  "resumed":false,"practice":false,"limits":{"max_message_bytes":2097152,"max_turn_chars":4000,
  "messages_per_second":40}}`. `allowed_modes` lists the most capable first; `requested_mode` is `balanced` until
  `context_update.settings.mode` says otherwise.
- `auth` (client → relay), only when the client can't send the header: `{"type":"auth","seq":1,"token":"…"}` within
  5 s of connecting. After sign-in it is answered with `error bad_message`.
- `token_refresh` (client → relay): `{"type":"token_refresh","seq":n,"token":"…"}` before `expires_at`. Success:
  `{"type":"token_refreshed","seq":m,"expires_at":"…"}`, possibly followed by `mode_changed`. Failure: `error`
  `token_refresh_rejected` (`retry: false`, `fatal: false`, `in_reply_to: n`); the old token stays valid until it
  expires. A token older (`iat`) than the newest one this session has used is refused, on refresh and on reconnect;
  going back to a token seen before continues its spend, never restores it.
- `error` always carries every field: `code`, `message`, `retry`, `suggestion_id` (or `null`), `in_reply_to` (or
  `null`), `fatal`. A sign-in failure is an `error` with `fatal: true` (`token_missing`, `token_invalid`,
  `token_expired`, `wrong_session`), then a close.
- Refused before the upgrade (HTTP): `401` `token_missing` / `token_invalid` / `token_expired`, `403`
  `wrong_session`, `400` `websocket_required`, `503 relay_busy` (connection ceiling; retry with backoff), `429` from
  the per-address limits in front of the relay.
- Close codes: `1009` a message above `max_message_bytes`; `1012` the relay is restarting (reconnect and resume);
  `4401` token expired or failed first-message `auth`; `4403` the session belongs to someone else; `4408` nothing
  received for 60 s; `4409` replaced by a newer connection for the same session (don't reconnect). The relay never
  sends `1000` itself.
- Resume: a reconnect with a valid token for the same `sid` gets `ready` with `resumed: true`. A relay restart loses
  live sessions; the client then sends its `context_update` again.
- `relay.url` (in the session start answer) is exactly `wss://<relay host>/v1/assist`: from one server setting, never
  from the request's host; no port, query or trailing slash; the same for the whole session.
- The apps pin the relay host's public key (plus a backup key) like the server's. Since 1.9.0-g `GET /api/config`
  carries them as `"relay_pins": ["sha256/…", "sha256/…"]` (present while `live_assist` is on for the person; an empty
  or missing list means Live Assist can't connect yet), read before the first connection. A pin mismatch refuses the connection with a clear message; recording is
  unaffected.
- Clients set `TCP_NODELAY` on the socket.
- `GET https://<relay>/healthz` (no token, no session data): `200 {"status": "ok", "version": "…"}`; since 1.10.5 it
  names its contract and features too, `"contract": "1.10.5"` and `"features": ["companion"]`. The server mints a
  phone's token only for a relay whose `features` lists `companion`.

### Suggestions, fallbacks and upgrades (since 1.9.0-e, revised in 1.9.0-f)

- `suggestion_start` also carries `turn_id` (the `other` turn it answers), `kind` (what asked for it: `answer`,
  `help_now`, `regenerate`, `shorter`, `formal`, `translate`, `upgrade`), `speculative` (started on a partial; it may be
  cancelled) and `replaces` (the `suggestion_id` it replaces on the card, or `null`). A fallback after a provider
  failure keeps the original `kind` and is recognised by `replaces`.
- `suggestion_end` also carries `status`: `done`, `cancelled` (the person kept talking, or `cancel`) or `superseded`
  (replaced: by the suggestion whose `replaces` names it, or by the next question's suggestion taking the card, which
  has `replaces: null`). A suggestion that fails ends with an `error` carrying its `suggestion_id`, with no
  `suggestion_end`.
- `mode_changed.reason`: `budget`, `budget_restored`, `plan`, `assist_time`, `requested` (the app asked for the mode).
- Refusals: a model whose answers are held until complete (`hold_until_complete` in the model catalog or the route)
  never shows refused text; the fallback answers. For a streamed model (Haiku, Groq), a refusal after words were shown
  ends that suggestion at once with `status: superseded`, and the app clears its text from the card at that moment,
  before the fallback's first token. Since 1.10.0 answers and rewrites stream on the answer route, and Go deeper
  streams with the provider's server-side fallback (nothing shown is taken back); the upgrade comes as `better_ready`
  (above).

### Practice, facts and summary (since 1.9.0-h)

- Practice (a session started with `practice: true`): the client sends `practice_next` to get the next question. The
  relay plays Them for the meeting type and answers `practice_question` (`question_id`, `turn_id` `q-N`, `index`,
  `total`, `text`); the question counts as Them's turn, so a hint follows unless suggestions are paused, and the
  person answers by voice. After the last question (8) the relay sends `practice_done`. Errors: `not_practice`,
  `practice_busy` (retry), `budget_exhausted`. The app posts each question in its batched turns: channel `other`,
  `client_ref` = `question_id`, `is_question: true`, so the report pairs each question with the answers after it.
- The relay keeps the facts ledger (after every 3 final lines) and the running summary (at most every 5 minutes) on
  the Fast model in the background, within the budget; a call that could cross the budget is skipped.
  `POST /api/internal/assist/facts` `{session_id, facts: [...], at}` and `POST /api/internal/assist/summary`
  `{session_id, summary, at}` replace what the server stored.
- Usage kinds posted by the relay: `suggestion`, `practice_question`, `facts`, `summary`; idempotent per id. The
  server's own calls are usage kinds `report` and `ask`, charged to the session's allowance. Practice
  usage is billed to the plan's Practice allowance.

### What the apps must handle (since 1.9.0-n)

- Every `suggestion_start` ends with exactly one of `suggestion_end`, `skip` (`suggestion_id`, `turn_id`, `latency`,
  `usage`; no tokens) or an `error` naming it. On `ready` with `resumed: true`, clear any card still streaming: a
  suggestion running when the connection dropped gets no end.
- Error codes besides those above: `provider_not_configured` (retry false; show the relay's fixed message, which
  names no vendor), `provider_unavailable` and `provider_timeout` (retry true), `model_declined` (retry false),
  `turned_off` (retry false; since 1.10.12: suggestions are paused for now, the recording and captions go on),
  `nothing_to_rewrite`, `documents_too_large` (the old documents stay), `rate_limited`, `bad_message` (an unknown
  `type` or a binary frame; the connection stays open). Apps show their own plain sentence per code.
- `budget_exhausted`: with `retry: false` (help now or a rewrite in `captions_only`) say suggestions are off; with
  `retry: true` (the budget gate refused it for now) say "try again in a moment". An automatic question the gate holds
  gets no message and may start up to 5 s later.
- `context_update` replaces: a field that is present replaces what the relay had, an empty value clears it. Fields:
  `brief`, `documents`, `memory`, `facts`, `summary`, `settings` (`mode`, `hint_level`, `language_help`,
  `assist`: `on` | `paused`, `thinking`: `less` | `medium` | `more`). Limits: 20 documents, 400,000 characters each, about 60,000 tokens in all, 200 facts.
- Upgrades arrive as one `token` with the whole text; `replaces` may name a draft that already ended `done`. A
  speculative answer whose final changed ends `superseded` (still streaming; the new start has `replaces: null`) or is
  named by the new start's `replaces` (already finished).
- `token_expired` mid-session: an `error` with `fatal: true`, `retry: true`, then close `4401`; the session waits 120 s
  for a reconnect with a new token. A reader too slow for the relay is dropped without a close frame (the app sees
  1006): reconnect and resume.
- Practice: a question that can't be written fails twice with `retry: true`, the third time with `retry: false`; the
  next `practice_next` gets `practice_done` (`asked`). A practice hint is an ordinary suggestion with `turn_id` `q-N`;
  with `assist: paused` there is no hint, but help now and rewrites still work.
- Optional fields: `help_now.turn_id`, `cancel.suggestion_id` (absent: every shown suggestion), `translate.language`;
  `mode_changed` carries `from` and `to`. Refusals before the upgrade answer `{"code", "message"}`.
- One relay connection per session: a second connection for the same session replaces the first (`4409`). There is
  no viewer role; a phone shows Live Assist only for its own sessions.
- The app reports when a suggestion was first drawn with `POST /api/assist/sessions/{id}/suggestions/{suggestionId}/action`
  `{"action": "shown", "render_ms": 412, "e2e_ms": 1480}`: `render_ms` from the relay's `suggestion_start` to the first
  text on screen, `e2e_ms` (since V23-25 / V23-31) from the other side's last voiced sound to the first word painted;
  whole ms, 0 to 600,000, each optional. The desktop app (V23-25) adds `e2e_ms` when it knows it: from the other side's
  last voiced moment (their audio above about -36 dBFS) to the first word painted, numbers only. It sends `e2e_ms` only
  for automatic answers (`suggestion_start.kind` `answer`, which the relay starts on the other side's question,
  including its fallback). It leaves it out for suggestions started by a press, whose timing would skew the speed
  numbers: Help me now, Regenerate, the chips' rewrites (Shorter, More detail, Go deeper), screen looks, a Balanced
  draft's `upgrade` and every answer in a practice. `render_ms` goes for all of them. It is also left out when either
  moment is unknown or the gap is over a minute; a server that does not read it ignores it (unknown fields are
  dropped). The first ones sent stay, and `shown` never changes what the person did with the suggestion (before V23-31
  the server answered `shown` with 422).

Rules: a suggestion is never triggered from the `me` channel; a speculative start on an `other` partial that looks
like a question (≥ 128 ms of silence) is cancelled and restarted if they keep talking within 700 ms; a balanced draft
is replaced by its upgrade only if the person has not started speaking; captions never stop when the budget runs out.
The relay's own draft of these messages is `services/assist-relay/PROTOCOL.md`; this file wins where they differ.

### Show on my phone (since 1.10.4, V23-33)

- **Desktop:** `companion_offer` `{"on": true, "allow_companion_actions": true}` (both default `true`) once the person
  chooses Show on my phone, only to a relay whose `ready.features` lists `companion`. Answer and updates: `companion`
  `{"offered", "connected"}`, also when the phone joins or leaves and after `ready` on a reconnect. `on: false`
  closes the phone's view. The offer lasts the session.
- **Server (since 1.10.5):** the phone gets its companion token, and each refresh, from `POST /api/assist/companion`
  (see "Sessions"), only while `ca_phone_view` is on for the person, and only from a relay whose `GET /healthz` lists
  `companion` in `features` and, when it names a `contract`, 1.10.5 or later (1.10.4 knows the phone's view but
  refuses its audience); otherwise `409 companion_not_offered`.
- **Phone:** connects to `relay.url` with its companion token (`aud` "assist-relay-companion", `role: "companion"`;
  `Authorization: Bearer`, or the first-message `auth`).
  Refused: `409 session_not_live` (close `4404`) when the session isn't running, `403 wrong_session` (close `4403`)
  for another person's or another workspace's session, `error companion_not_offered` (`fatal`, `retry: true`, close
  `4404`) before the desktop offers it. `401 token_invalid` on a token just minted (a relay that doesn't take phone
  tokens, such as one rolled back before 1.10.5): no loop; the phone shows the view as unavailable and tries again
  only after a back-off (30 s at the earliest, doubling up to 5 minutes) or when Live now is opened again. Then
  `companion_ready` (`session_id`, `mode`, `practice`, `actions`,
  `rewrites`, `key_words`, `expires_at`), the card as it is when it joins mid-call (the latest answer's start, its
  words or screen help's Say sentences and answer so far, its end, and a `better_ready` offered for it; nothing after
  a SKIP or an error), and from then on `suggestion_start`, `token`, `suggestion_end`, `skip`, `better_ready`,
  `new_question`, `upgrade_hint`, `notice`, `mode_changed`, `say_delta`, `screen_answer` (never its `edits`: they
  come from the person's own files and only the desktop applies them), the practice messages, and a failed
  suggestion's `error`, in the same moment as the desktop. A phone 512 messages behind is let go (`companion`
  `connected: false` to the desktop, its socket closed within about 2 s); it reconnects.
- **The phone sends** `token_refresh` with its next companion token; while `actions` is on `help_now`, the rewrites
  and `go_deeper` (as the desktop's, charged the same; errors about them go to the phone); nothing else
  (`companion_read_only`). `companion_actions {"allowed"}` when the desktop changes it; `companion_actions_off`,
  `companion_desktop_away` (`retry: true`) when a press can't run.
- **Closing:** `companion_end` (`session_ended`, or `stopped` by the desktop), then close `4410` (don't reconnect);
  a newer phone replaces an older one (`4409`); an expired companion token closes `4401` (join again with a new
  one); a relay restart `1012`.
- **Cost:** none of its own: no model call, no usage row, no assist time.

### Screen help (since 1.9.0-t)

One picture of one window the person picked, and a question about it; only when the person turns screen help on.
The full shape is `services/assist-relay/PROTOCOL.md`, sections `screen_help`, `say_delta` and `screen_answer`.

- Client → relay: `screen_help` {`question?`, `turn_id?`, `intent` auto | explain | change | write, `trigger` tap,
  `deeper?`, `project?` {`connected`, `files` [{`path`, `text`}], 8 files and 48 KB at most}, `frame?` {`media_type`
  image/jpeg | image/png, `data` base64, `width`, `height`, `source` (200 characters at most), `screen_of` me | other}}.
  JPEG at about quality 80, 1,280 px wide or less (Look closer: 1,920 px), 1.4 MB decoded and 8,000 px a side at
  most. One picture per press: `trigger: auto` is refused on every plan.
- Relay → client: `suggestion_start` (`kind: screen_help`), `say_delta` (`text`, `reset`) sentence by sentence, one
  `screen_answer` {`intent`, `say`, `where`, `plan`, `code` (6 blocks at most), `open_next`, `scroll_down`,
  `estimate` {`min_minutes`, `max_minutes`}, `truncated`, `looks_left`, `edits?` (only when `project.connected`)},
  `suggestion_end`. `say` marks 2–4 key words with ⟦ ⟧ (U+27E6/U+27E7): apps tint them, Copy and read-aloud drop
  them; the marks are never in `where`, `plan`, `code` or `edits`.
- Routing (the owner's plan, CA-C2): plain looks on Claude Sonnet 5.5 on Standard and Best, Claude Haiku 5.5 on
  Light; `deeper: true` (or project files) runs on the plan's Go deeper model (Sonnet; Opus when the person chose Best
  and the plan has it) and counts as one Go deeper once shown (Best counts 2.5); at most `deeper_per_session` (Free
  0, Pro 10, Business 20) per session.
- Every change answer's `say` ends with "The logic is right. To make it exact and tested, I'd need about <time> after
  the call.": 20 changed lines or fewer "15 to 30 minutes", 100 or fewer "30 to 60 minutes", more "1 to 2 hours";
  `estimate` carries the same minutes. The apps show it as sent.
- Edits: the app refuses an empty-`find` edit for a file that exists and never writes outside the connected folder.
- Claims: `screen_looks_left` (the month's looks left; without it no picture is taken) and `deeper_left`. Usage
  records: `trigger` `screen_look` | `screen_repeat` | `screen_text`, `deeper: true` for a Go deeper; a look is a
  `screen_look` with `outcome` `done` or `partial`, and a Go deeper counts the `deeper_units` its record carries
  (sent once shown), whatever the `outcome`.
- Errors (codes; the apps hold the sentences): `frame_invalid`, `frame_skipped`, `screen_help_limit`,
  `screen_help_unavailable`, `nothing_to_answer`, `project_too_large`, `deeper_used_up`.
- Pictures, project files, questions and `screen_answer` text are never stored, logged or posted to the server.

## HTTP mode (since 1.9.0-q)

The same messages as the WebSocket, without a long-lived connection: for servers that can't hold one (shared
hosting). Everything under "WebSocket (relay)" holds unless this section says otherwise.

- **One POST per app message:** `POST {http.live_url}` — `sessions:write`, the device token (no relay token),
  `Accept: text/event-stream`, the body one app message exactly as on the WebSocket (`context_update`, `turn_final`,
  `turn_partial`, `help_now`, `regenerate`, `shorter`, `formal`, `detailed`, `humanize`, `simpler`, `translate`,
  `cancel`, `practice_next`, since 1.9.0-t `practice_answered`, `practice_retry`, `practice_in_english`, since 1.10.0
  `go_deeper`, `deeper` and `me_speaking` (it answers just `end`); `screen_help` answers `error`
  `screen_http_unavailable` with no message (the apps hold the words; screen help needs the relay); no `auth`,
  `token_refresh` or `seq` needed). Before the stream starts the usual REST errors apply (`401`, `404`,
  `409 session_ended`, `422`, `429`, `426 app_update_required` on a session whose transport is `relay`).
- **The answer is a stream** of server-sent events, `200 text/event-stream`, one relay message per event:
  `event: <type>` and `data: <the message as JSON>`, the same JSON as on the WebSocket (`suggestion_start`, `token`,
  `suggestion_end`, `skip`, `mode_changed`, `practice_question`, `practice_done`, `error`, since 1.10.0
  `new_question`, `better_ready` and `upgrade_hint`); `seq` counts per stream
  from 1. The stream ends when the work for that message is done (`event: end`, `data: {}`, then the response closes).
  A message with nothing to say (a `me` turn, `context_update`) answers just `end`. Lines starting with `:` are
  keep-alives. A stream lasts at most 60 s.
- **Card semantics are those of the WebSocket:** the app feeds the events of every open stream into one card, in
  arrival order. Whoever ends a suggestion sends its end: a new question's stream sends `suggestion_end` `superseded`
  for the suggestion on the card before its own `suggestion_start`; a `cancel` stream sends `suggestion_end`
  `cancelled`; the stream that was writing that suggestion then stops without another event about it. An upgrade and
  a fallback (`replaces`) come in the stream of the question they answer. In such an end sent by another stream,
  `usage` is the estimate at that moment (`estimated: true`).
- **Routes and Go deeper (since 1.10.0), as on the relay:** answers and rewrites on the answer route; `go_deeper` and
  `deeper` in their own stream, streamed on the tier's model with its `upgrade_hint`, limits and refusals as in 1.10.0
  above. `me_speaking` is kept by the server for 4 s per refresh: while on, a new question's stream starts with
  `new_question` and the answer on the card goes on in its own stream to its end; a fallback's answer after a broken
  one comes as `better_ready` in the broken one's stream. Tech checks answer at once (`model: "instant"`), small talk
  answers just `end`. On Claude the Now block (settings and task) is a mid-conversation system message after the
  question, as on the relay.
- **Turns:** send every `turn_final` (both channels; `client_ref` is not needed: the server stores the turns of HTTP
  mode itself, and `POST …/turns` is not needed either). Send `turn_partial` only for `me`, once per turn, as soon as
  Me starts speaking (it tells an upgrade or a held question that the moment has passed); `other` partials are not
  sent: HTTP mode has no speculative starts (`speculative` is always false).
- **Held questions:** a question the budget gate can't take yet keeps its stream open, quiet except for keep-alives,
  for at most 5 s; it starts when calls in flight finish, or the stream ends with nothing when Me speaks, the other
  side sends another final, or the 5 s pass.
- **Not in HTTP mode:** `ready` (it is `http.ready` in the start and refresh answers), `auth`, `token_refresh` /
  `token_refreshed`, close codes, resume, `relay_pins` (the server's own pins apply), `rate_limited` for the message
  rate (HTTP `429` instead; a rewrite or Go deeper pressed too soon still answers `error rate_limited` in its stream).
  At most 4 streams open per session; a fifth answers `429`.
- **Practice:** `practice_next` answers `practice_question` and then, in the same stream, the hint for it
  (unless paused), or `practice_done`. Since 1.9.0-t as on the relay: with a preparation, Me's prepared questions in
  order with no model call, by `settings.practice_level`, and no hint for a prepared question; `practice_answered` →
  `practice_feedback` (with `prepared_answer` for a prepared question), `practice_retry` → the same `practice_question`
  with `attempt` 2…, `practice_in_english` → `practice_english`.
- **Get ready on the call (since 1.9.0-t, pack 2.1):** `context_update.prep` as on the relay (the quick answers read
  Your preparation instead of the documents). A final `other` turn that matches a prepared question answers, in its
  stream, Me's prepared answer first (`kind: "prepared"`, `draft: true`, no model call), then the fitted answer: a
  `suggestion_start` with `replaces` when the prepared one has been on the card for 1.5 s or less and Me hasn't spoken
  since the question, otherwise `better_ready` (`for_suggestion`: the prepared one) at its end; a `cancel` keeps the
  prepared answer and drops the fitted one. The matches are the relay's (the same vectors,
  services/assist-relay/eval/prep/match.json). The client opening comes in the stream of the first `context_update`
  that has one (`kind: "opening"`, once a session); `help_now` before the other side spoke in an interview answers the
  prepared `intro`.
- **Apps:** use the HTTP/2 connection the platform keeps alive (no new TLS handshake per message); keep the card logic
  shared with the relay transport; on a dropped stream, the suggestion it was writing gets no end: clear it as after a
  resumed `ready`.

## Output contract (prompt pack)

First line at most 25 words in simple English; at most 3 bullets with the key words in bold; an optional "Say next";
an optional Urdu / Roman Urdu line explaining the question; exactly `SKIP` when no reply is needed; never ask for
something already said; consistent with the facts ledger; never invent experience, numbers or promises.

Since 1.9.0-u (pack 2.2.0) the natural style is every meeting type's default and the shape above applies to the
older styles only (keywords, outline, full); a natural answer is one spoken paragraph with 2 to 4 key words marked, at
most 45 words (Shorter 20, More detail 90, Go deeper 160).

The pack (web/resources/prompts/assist/, version 2.2.0) fixes two things the apps rely on: the language line starts
with "Urdu:", "Roman Urdu:" or "Arabic:" (apps may style it apart), and the consent line for boss, client and general
meetings is "Just so you know: I record this call and use an AI assistant that takes notes and suggests points to me.
Is that okay with you?" (the honest version: it also suggests answers; Hassam reviews the wording before launch, N7).
