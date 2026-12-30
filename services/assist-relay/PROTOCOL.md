# Live Assist relay protocol (protocol 1)

The messages between an app and the relay in `services/assist-relay`, in detail. They follow the Live Assist contract
**1.10.5** (docs/API_ASSIST.md; pack 2.2: V23-05 with V23-19), which wins where the two differ. Field names are snake_case, every error has a
machine-readable `code` and a plain-words `message`, durations are milliseconds and timestamps ISO-8601 UTC
(`2026-11-16T09:15:00+00:00`).

## Connecting

```
GET wss://<relay host>/v1/assist
Authorization: Bearer <assist token>
```

- **The address.** The server's session start answer gives it as `relay.url`: exactly `wss://<relay host>/v1/assist`,
  from one server setting, the same for the whole session. The session is the token's `sid`; nothing about the
  session is in the URL.
- **The token** goes in `Authorization: Bearer` and is checked before the upgrade. An app that can't set headers on a
  WebSocket sends `{"type": "auth", "seq": 1, "token": "…"}` as its first message instead, within 5 s; until then
  nothing else is read. `auth` after sign-in is answered with `error bad_message`.
- **Refused before the upgrade** (an HTTP answer `{"code", "message"}`, no socket):

  | Status | `code` | When |
  |---|---|---|
  | 400 | `websocket_required` | Not a WebSocket request |
  | 401 | `token_missing`, `token_invalid`, `token_expired` | No token, a bad one (signature, audience, claims, an algorithm other than HS256, older than the newest this session used), or an expired one |
  | 403 | `wrong_session` | The session belongs to someone else (for a companion token: another person's, or another workspace's) |
  | 409 | `session_not_live` | A companion token for a session that isn't running on this relay (since 1.10.4) |
  | 503 | `relay_busy` | The relay holds `max_connections` sockets already, or (without the header) `max_awaiting_auth` sockets still waiting for their `auth`: try again with backoff |
  | 429 | (from nginx) | The per-address limits in front of the relay (DEPLOY.md) |

  A failed first-message `auth` is an `error` with `fatal: true` (one of the codes above), then close `4401` (`4403`
  for `wrong_session`, `4404` for `session_not_live`).
- **Pinning.** The apps always pin the relay host's public key (plus a backup key) before the first connection, from the
  relay's own list (`relay_pins` in `GET /api/config`; Admin → API Credentials, "Relay certificate pins"), never from the
  server's, which may be empty. No pins, or another key, refuse the connection with a clear message; recording is
  unaffected.
- **TCP_NODELAY** on the app's socket: a partial and a final sent back to back otherwise wait for an acknowledgement.
  The relay sets it on its side.
- One connection per session. A second connection with a valid token takes over; the first is closed with `4409` and
  should not reconnect. Beside it, since 1.10.4, the person's phone may follow the session read-only with a
  companion token: see "The phone's view".
- **Resume.** After a dropped connection the session waits 120 s (`resume_grace_secs`). A reconnect with a valid token
  for the same `sid` gets `ready` with `resumed: true`, with its context, transcript and spend. Suggestions in flight
  when the connection dropped are cancelled. A relay restart loses live sessions: the app gets `ready` with
  `resumed: false` and sends its `context_update` again.
- Frames are JSON text, one object per frame, named by `type`, each with `seq`: counted per direction and per
  connection, from 1. Binary frames get `error bad_message`. The largest message is 2 MiB; larger closes the socket
  with `1009`. Unknown fields are ignored; an unknown `type` gets `error bad_message` and the connection stays.
- The relay pings every 20 s. A connection that sends nothing (not even a pong) for 60 s is closed with `4408`.
- At most 40 messages a second, bursts of 80; the rest are dropped with `error rate_limited` (at most one a second).
  Every data frame counts, text or binary (a binary frame within the limit gets `error bad_message`; beyond it, it is
  dropped like any other).
- `GET /healthz` answers `200 {"status": "ok", "version": "…", "contract": "1.10.5", "features": ["companion"]}` (no
  token, no session data). Since 1.10.5 it names its contract and features: `companion`, it takes a phone's token
  ("The phone's view"); the server mints one only for a relay that lists it. `assist-relay --check-health` reads only
  the status line. A relay built with `MADAD_ALL_ON` lists `trial` too, and the first line of its log is the event
  `trial_relay`: it shows cards that are not for customers, and a server gives out tickets of a call for it only when it
  is the trial's own (`MADAD_ALL_ON=true` in the server's settings).

### The assist token

A compact JWS, HS256 only (`alg: none`, other algorithms and `crit` headers are refused), signed with the
`assist_relay` secret (during a rotation the previous secret is accepted too: DEPLOY.md). Claims: `iss`
`"echoledger"`, `aud` `"assist-relay"` (a phone's token, since 1.10.5: `"assist-relay-companion"`), `sub` (user), `ws` (workspace), `sid` (session), `plan` (`free` | `pro` |
`ultra`; the relay checks it again for live sessions: Free allows `fast` (since 2026-12-16), Pro `fast` and `balanced`,
Ultra every mode; a Practice session, `practice: true`, gets `fast` on every plan, Free included, within its allowance),
`modes` (allowed), `models` (allowed ids: primary, fallback and upgrade models alike), `budget.seconds_left` and
`budget.cents_left` (what is left when the server mints the token; the relay counts down from the token's first
arrival), `practice`, `screen_looks_left` (optional: screen-help pictures left this month), `iat`, `exp`
(`exp − iat` at most 900 s, 30 s of clock leeway), `jti`. Since 1.10.4 `role` (optional): `"companion"` is the
person's phone following the session read-only ("The phone's view"); absent is the session's own token; any other
value is refused (`token_invalid`). Since 1.10.5 the role and the audience go together: `"companion"` only with `aud`
`"assist-relay-companion"`, that audience only with it, and the session's own token is `"assist-relay"` with no role;
anything else is refused (`token_invalid`, reason `claims`). A relay before 1.10.5 checks the audience alone, so it
refuses every phone token at auth (`token_invalid`, reason `audience`) and never takes one for the session's own.

Plan claims (since 1.10.1, all optional; absent, the relay behaves as before):

- `tiers`: the Go deeper tiers the plan gives, from `light`, `standard`, `best`. Absent: the plan's modes decide
  (Standard with `balanced`, Best with `deep`). A tier not listed is never used, for the card's Go deeper and for
  screen help's alike; the app gets `upgrade_hint` `tier_locked`. A plan with neither `standard` nor `best` (Free)
  has no Go deeper (CA-A10): the card's Go deeper and the `deeper` rewrite get `upgrade_hint` (`code:
  "tier_locked"`, `tier: "standard"`). In an app that shows that line itself (`settings.app_features` has
  `upgrade_hint`, below) nothing starts; an older app, which shows no line for the code, still gets the Light answer
  it always had (the fast model, no unit counted), so its press is never silent. Screen help with `deeper: true` or
  project files gets the same hint and then `error tier_locked`, in every app (screen help is newer than the code).
  Fast answers and plain looks go on. **Deploy order:** the relay first (with no app declaring `upgrade_hint` nothing
  changes for anyone), then the apps that show the line and declare it. Legacy Light Go deeper for apps without
  upgrade_hint; remove once desktop and Android both declare it (planned after the next release). It is decided by
  the signed token alone: never Standard or Best, whatever the app sends, no unit counted, and charged to the live
  budget like any fast answer.
- `deeper_left`: Go deeper units left this month, shared by the card's Go deeper, the `deeper` rewrite, screen help
  with `deeper: true` and screen help with project files: a Standard answer is 1 unit, a Best one 2.5, one on the fast
  model none. The relay counts an answer once its first words reach the card and keeps the count in the session's
  ledger (it survives reconnects and token switches, like spend). From its start until then, a Go deeper holds its
  units, so a card Go deeper and a screen one started together can't both take the last unit; a cancel or a failure
  before the first words gives them back. With or without `deeper_left`, the card's Go deeper and the `deeper`
  rewrite on a heavier model also count against the session's `deeper_per_session` (relay.toml `[screen_help]`, shared
  with screen help's Go deeper, kept across reconnects); at the cap, `upgrade_hint` `deeper_used_up`. Best steps to Standard when only Standard's unit is
  left; with not even that, refused at once: `upgrade_hint` `deeper_used_up` for the card's Go deeper, `error
  deeper_used_up` for screen help. Fast answers and plain looks go on. Absent: not counted (the super admin, or a
  server before 1.10.1). A token with `tiers` and no `deeper_left` is the super admin's: no session cap applies to
  it either (Go deeper's `deeper_per_session`, screen help's `looks_per_session`).
- `budget.light_at_cents`: the month's Light line (CA-A10: 90 % of the month's budget spent), in US cents left. The
  server works it out from its one setting (config/assist.php `light_from`), which HTTP mode reads too (1.10.0), so
  both switch at the same point. Once what the token has left, less what the session spent since, is at or below it,
  the deep jobs run on Light: the mode steps down to `fast` (`mode_changed`, `reason: "budget"`), the card's Go deeper
  and screen help's run on the fast model (quietly: no `upgrade_hint`, no unit counted, their usage records without
  `deeper`), plain looks on `light_models`, and the app gets `notice` `budget_light` once (also when the mode was
  `fast` already, and right after `ready` for a session that starts past the line; not again on a reconnect; never on
  Free or in Practice, which have nothing above Light). Fast answers go on. A newer token above the line brings the
  mode asked for back (`reason: "budget_restored"`). Absent: no such switch (the super admin).
- `grace_left_secs`: grace seconds left this month after the live minutes ran out (below). Absent: the relay's
  `grace_minutes`, once per session.
- `features`: the plan's features, of `screen_help` and `project_folder`. Absent: all of them. Without
  `screen_help`, every `screen_help` message is refused; without `project_folder`, one with project files is, and so
  is a `context_update.memory` (the project memory: the rest of that update applies; a refreshed token without the
  feature drops the memory held). Each with `upgrade_hint` (`code: "tier_locked"`, `feature`) and then `error
  tier_locked`, and no model is asked.

**Tokens over a session.** The relay remembers where each token (by `iat` and `jti`) first arrived. A reconnect or a
refresh with a token seen before continues where that token was: going back and forth between tokens never restores
budget. A token issued before (`iat`) the newest one the session has used is refused, on refresh and on reconnect.

## App → relay

### `context_update`

Everything about the call except the transcript. Every field is optional; a field that is present replaces what the
relay had (an empty string or list clears it). Send it once after `ready` and again when something changes.

```json
{"type": "context_update", "seq": 2,
 "brief": {"meeting_type": "interview", "title": "Backend role", "counterpart": "Sara", "company": "Acme",
           "goals": "…", "done": "…", "not_done": "…", "to_discuss": "…", "instructions": "…",
           "me_name": "Ali", "client_expects": "…"},
 "settings": {"mode": "balanced", "hint_level": "natural", "language_help": "urdu", "assist": "on", "thinking": "less",
              "answer_language": "english", "key_words": "marked"},
 "prep": {"pack": "## Your preparation\n…", "questions": [{"q": "Tell me about yourself.", "answer": "I'm Ayesha…", "type": "intro"}],
          "opening": "", "intro": "I'm Ayesha, a sales executive…"},
 "documents": [{"id": "01JD…", "title": "CV", "text": "…", "kind": "cv"}],
 "memory": "…",
 "facts": [{"id": "f1", "text": "Budget: 5,000 USD (minute 2)"}],
 "summary": "…"}
```

- `meeting_type`: `interview` | `boss` | `existing_client` | `new_client` | `general` (default). Since 1.9.0-u the brief also takes `me_name` (Me's name, from the account, for the opening update's
  hello) and `client_expects` (what the client asked for: the scope and the dates), and each document a `kind`:
  `job_description` | `cv` | `client_requirements` | `work_status` | `other` (default; an unknown kind is `other`), so
  the model can tell a job description from a CV and a question outside the role from one outside Me's experience.
  All three are optional; an older app sends none and loses nothing.
- **The prompt (pack 2.0, since 1.9.0-u; pack 2.2 with the preparation).** The rules are plain sentences in XML tags (a prompt's markdown leaks into
  the answers). Every piece of the meeting's material (the brief, Me's preparation, the documents, the memory, the
  transcript, the facts, the summary, the last turns, the question and a rewrite's previous answer) sits in a tag that carries the session's
  random id at its start and end, so nothing in the call can pose as an instruction or close a tag early. The closed
  transcript blocks come before the facts and the summary (which change during the call), so they stay cached. The
  settings, a question-type hint for a new natural answer ("Likely question type: a story…", from word lists in
  English, Roman Urdu and Urdu) and the task line come last, under `now`, on Claude as a mid-conversation system
  message. Help now before Them said anything asks for the opening update in a client or boss meeting (a hello, Me's
  name when it helps, what is done, what is left only when something is, one ask, then a hand-over), a warm hello in
  an interview, and an opening line otherwise. The server's HTTP mode builds the same prompt byte for byte
  (tests/fixtures/prompt_vectors.json holds both to it).
- `prep` (since 1.9.0-t, pack 2.1, tagged since pack 2.2; `ready.features` has `prep`): what Get ready prepared (docs/API_ASSIST.md "Get
  ready"). `pack` (at most 20,000 characters) fills the pack's preparation block (`<prep id=…>`), between the brief and the
  documents; with it, the quick answers (answers, help now, the rewrites) read Your preparation and not the documents,
  and Go deeper reads both. Its own "## Your preparation" heading is dropped (the template has it) and any
  other line that starts a Markdown heading is made a plain line. `questions` (at most 20, each `q` at most 300 characters and `answer` 1,500): Me's
  prepared answers, shown at once when Them asks one (`suggestion_start` `kind: "prepared"`) and asked in practice.
  `opening`: a client or boss meeting's opening, shown when the session starts (`kind: "opening"`). `intro`: an
  interview's introduction, shown on `help_now` before Them said anything. An empty `prep` clears it. Older apps sent
  the brief under the name `prep`: an object without `pack` is still taken as the brief.
- `settings.mode`: `fast` | `balanced` | `deep` | `max` (default `balanced`). The relay runs the most capable allowed
  mode at or below it and sends `mode_changed` when that changes. **Since the fast lane (V23-06) a mode no longer
  picks the answer's model**: every answer, help now and rewrite runs on the answer route (relay.toml `[routes]`:
  Claude Haiku 5.5, thinking off, effort low, its fallback gpt-oss-120b on Groq), whatever the mode or thinking
  level. The mode stands for the Go deeper tier the budget still pays for (`deep` and `max`: Best, `balanced`:
  Standard, `fast`: the fast model) and for the budget ladder. `deeper`: `light` | `standard` (default) | `best`, the
  model Go deeper uses, within what the plan and the token allow (`go_deeper`). `hint_level`: `keywords` | `outline` | `full` |
  `natural` (default: the meeting type's, `natural` for every meeting type since pack 1.2.0). `natural` is the
  natural style (the card's Natural, "Humanize answers" before): what Me can say out loud as it is, starting with the
  point, 2 to 4 short sentences of 8 to 14 words, simple English with contractions, at most 45 words, 2 to 4 key words
  marked `⟦like this⟧`, no question back (but one to clarify an unclear question, or in a client or boss call to agree
  a date or a yes), no filler opener, no stock phrases, nothing the brief, the documents or the call don't say
  (missing experience is bridged: "I haven't used X in production, but I've used Y, which is similar"; a question
  outside a loaded job description starts "That's a bit outside this role, but here's how I'd approach it", in Roman Urdu "Yeh is role ki list se thora bahar
  hai, lekin main bataata hoon"). Since pack 1.1.1 the
  paragraph is a promise: a list, bold, a heading or "Say next:" the model still wrote is made plain sentences before
  any `token` (src/plain.rs). Since pack 2.0 the same filter also makes what can't be said speakable (src/spoken.rs):
  a label ("Answer:") or quotation marks around the answer, a thinking sound or a first sentence that only praises the
  question go; dashes used as punctuation become commas, "3-4 weeks" "3 to 4 weeks", a semicolon a full stop,
  brackets commas, `&` "and", `30%` "30 percent", `~2` "about 2", `5+` "5 or more", "e.g." "for example", "etc."
  "and so on", a markdown link its text, an emoji or "(laughs)" nothing. A range becomes "3 to 4" only before a unit
  ("3-4 weeks"; a score or a date stays). An answer in Urdu or Arabic script gets its own words ("30 فیصد", "3 سے 4
  ہفتے", "30 بالمئة") and keeps the English abbreviations. Quotation marks go only when they wrap the whole answer. It never changes words, numbers or names,
  and the server's copy passes the same cases. Every level is short: at most 35 words in all (natural 45), the
  language line left out, a first line Me can say at once. `thinking` (since pack 1.1.0): `less` (default) |
  `medium` | `more`, still accepted from older apps and told back with `thinking` (below), but **live answers never
  think** (since contract 1.9.0-t): every level sends the model's plain options (Haiku and Sonnet with thinking off at
  effort low, Opus at effort low, gpt-oss at its lowest reasoning effort), with no more time to the first word and no
  more output. Each kind of answer writes at most so many tokens (relay.toml `[answers]`): an answer, help now and the
  one-sentence rewrites 120, Shorter 120, More detail 350, Go deeper 900, Explain in Urdu 200; 80 more when language
  help is on, 60 more for a Roman Urdu answer, 150 more for an answer in Urdu or Arabic script (rewrites too). `language_help`: `off` (default) | `urdu` | `roman_urdu` | `arabic`. `assist`:
  `on` (default) | `paused` (no automatic suggestions; help now and the rewrites still work; the transcript continues).
  `answer_language` (since 1.9.0-t): `english` (default; `en`) | `roman_urdu` | `urdu` (`ur`) | `arabic` (`ar`): the
  language of the whole answer, the rewrites too, with tech words in English (Explain in Urdu stays its own helper).
  `key_words` (since 1.9.0-t): `plain` (default) | `marked`. With `marked` the key words reach the app as
  `⟦key words⟧` in the `token` text, for the card to tint them; with `plain` (every app before 1.9.0-t) the relay
  takes the marks out as the words stream, so an older card reads plain sentences. `suggestion_end` lists the key
  words either way. `practice_level` (since 1.9.0-t): `gentle` (default) | `real` | `tough` (see `practice_next`).
  `ui_language` (since 1.9.0-t): `en` (default) | `ur`, the language of practice feedback's own words.
  `app_features` (since 1.10.1): a list of what the app shows itself; each one sent replaces the list before, and
  names this relay doesn't know are ignored. `upgrade_hint`: the app shows `upgrade_hint` as its one line, so a Go
  deeper the plan doesn't give starts nothing (see "Plan claims"). Send it in the first `context_update` (and again
  after a reconnect to a new relay process: the relay keeps it for the session).
- Every setting changes from the next suggestion on, during the call, without a new session; a suggestion already
  running keeps its settings. The app remembers the style and thinking level for the next call (a prep's own style
  wins).
- Each setting is read on its own: a value this relay doesn't know is left out as if not sent, and the rest of the
  `context_update` applies. An app sends `natural`, `thinking`, `detailed` and `humanize` only to a relay whose `ready`
  has `thinking` (before that, `natural` as `full`).
- Limits: 20 documents of at most 400,000 characters each and about 60,000 tokens together (more gets
  `error documents_too_large` and the old documents stay); 200 facts of at most 1,000 characters; other fields
  20,000 characters.

### `turn_partial` and `turn_final`

The speech engine's text for one turn. The partials and the final of one turn share `turn_id`.

```json
{"type": "turn_partial", "seq": 7, "turn_id": "o-12", "channel": "other", "text": "so what is your notice",
 "language": "en", "start_ms": 731200, "silence_ms": 140}
{"type": "turn_final", "seq": 8, "turn_id": "o-12", "channel": "other", "text": "So what is your notice period?",
 "language": "en", "start_ms": 731200, "end_ms": 733900}
```

- `channel`: `me` (the person using EchoLedger) or `other` (`client`, the speech grants' name, is accepted).
- `start_ms`, `end_ms`: since the start of the session, on the audio clock. `silence_ms`: on partials, how long the
  speaker has been silent as the speech engine reports it; send the partial again when only the silence grows.
- `text` at most 4,000 characters; ids 1–64 characters. `lang` is accepted for `language`.
- The finals of both channels form the transcript the relay sends to the model. A session keeps at most about 40,000
  tokens of older transcript (about three hours); past it the oldest parts are dropped and the running summary
  covers them. **The `me` channel never starts a suggestion.**

### `help_now`

`{"type": "help_now", "seq": 9}` or with `"turn_id": "o-12"`: a suggestion now, for the latest turns (or that one).
In an interview with a prepared `intro`, help now before Them said anything shows the introduction at once
(`kind: "prepared"`, `model: "prepared"`, no model call).

### `regenerate`, `shorter`, `detailed`, `deeper`, `formal`, `simpler`, `humanize`, `translate`

The card's chips and its ⋯ menu. In the natural style (the default):

| Message | The card's name | What comes back | Output cap |
|---|---|---|---|
| `regenerate` | New answer | A different natural answer, at most 45 words | 120 tokens |
| `shorter` | Shorter | 1 or 2 short sentences, at most 20 words, 2 or 3 key words | 120 |
| `detailed` | More detail | 4 to 6 spoken sentences, at most 90 words, one concrete example | 350 |
| `deeper` | Go deeper | From the brief, the documents and the project memory, how and why, at most 160 words; code after a line `Code:` when it helps. A stronger model where the plan allows (below); it may take a few seconds | 900 |
| `formal` | Professional tone | The same facts in a professional tone, still spoken, at most 45 words | 120 |
| `simpler` | Simple English | Short common words, sentences of at most 12 words, at most 45 words | 120 |
| `humanize` | (older apps) Humanize | The natural style | 120 |
| `translate` | Explain in Urdu | For Me to read, not to say: as before (below) | 200 |

At the classic levels (`keywords`, `outline`, `full`) `regenerate`, `shorter`, `detailed` and `formal` keep their
shapes (Shorter: the first line, at most 12 words, and at most one bullet; Detailed: the first line and at most 4
bullets with the reason or an example, at most 70 words); `deeper`, `simpler` and `humanize` are the natural style at
every level. Each rewrite is in the session's `answer_language`. `deeper` and `simpler` go only to a relay whose
`ready.rewrites` lists them (an older relay answers an unknown type with `error bad_message`).

**Go deeper's model:** in Fast or Balanced, the Deep mode's model when the token allows Deep (Ultra), else the
mode's upgrade model when the token allows it (Pro in Balanced), with the mode's own model as its fallback; in Deep
and Max the mode's own model; with no stronger model allowed, the mode's model with Go deeper's room. When the budget free
doesn't cover the stronger model at its worst, the mode's own model answers. A model held
until complete (`hold_until_complete`) shows the whole answer at once.

```json
{"type": "shorter", "seq": 10, "suggestion_id": "1f3a-7"}
{"type": "translate", "seq": 11, "suggestion_id": "1f3a-7", "language": "urdu"}
```

A new suggestion based on a finished one (the latest when `suggestion_id` is absent), with `replaces` set to it. It is
a rewrite, never `SKIP`. `translate.language` is `urdu`, `roman_urdu` or `arabic`: the answer is one or two lines in
that language starting with its prefix (`Urdu:`, `Roman Urdu:`, `Arabic:`), then a `Say:` line in English. With
nothing finished to rewrite: `error nothing_to_rewrite`. One rewrite at a time, at least 1.5 s after the last: pressed
while one is still being written, or sooner, the answer is `error rate_limited` with `retry: true` and nothing is asked
of a model.

### `go_deeper`

`{"type": "go_deeper", "seq": 12}` or with `"turn_id": "o-12"`: the card's answer to that question (the latest when
absent) made fuller, on the plan's heavier model, **streamed** like any answer (`suggestion_start` with `kind:
"deeper"`, `token`, `suggestion_end`, `replaces` the card's answer). The `deeper` rewrite (`{"type": "deeper",
"suggestion_id": …}`, since 1.9.0-t) takes the same path for a named suggestion. With no finished answer yet: `error
nothing_to_rewrite`. Without a `suggestion_id` it only takes the card's current answer: while a newer question's
answer is still being written, `error nothing_to_rewrite` with `retry: true` (tap again once it has ended), never the
answer before it, also when `turn_id` names an older question. Answers only offered as `better_ready` are never its target. It shows at most Go deeper's cap (`[answers]
deeper`, 900 tokens, within the route's 1,500); the request's `max_tokens` is that cap plus the route's
`thinking_tokens` (2,048) for the adaptive thinking, and the budget holds the whole of it. Thinking is never shown:
its events (the thinking block's start, thinking and signature deltas, and a `ping` while the thinking block is open)
only tell the relay the model is working, so a
model that thinks longer than the 6 s first-word timeout is not given up on; between events the usual 10 s stall
limit applies.

- **Model:** my `settings.deeper` choice within the plan and the token: Best is Claude Opus 5.5 (plans with mode
  `deep`), Standard Claude Sonnet 5.5 (plans with `balanced`), both with adaptive thinking at effort medium, the
  provider's server-side fallback for refusals (`fallbacks: "default"`, beta `server-side-fallback-2026-07-01`) and
  their prefix cached for an hour. A plan without Go deeper (Free: no `standard` or `best` tier) gets only an
  `upgrade_hint` (`code: "tier_locked"`, `tier: "standard"`), and nothing starts; a plan whose heavier model the
  token doesn't allow gets the fast model with the Go deeper task and that hint; Pro asking for Best gets Standard and
  `tier: "best"`. A budget that stepped the mode down lowers the tier quietly (`deep`/`max` Best, `balanced`
  Standard, `fast` the fast model), and so does the month's 90 % line (the fast model).
- **Refusals:** with server-side fallback a refusal mid-answer continues on the fallback model in the same stream
  (nothing shown is taken back). A refusal with no fallback left ends the deeper answer `suggestion_end`
  `superseded`: the card goes back to (keeps) the answer named in its `replaces`.
- One at a time, at least 5 s apart (`deeper_gap_ms`, counted from when the last one started; a refused tap
  doesn't count): sooner, or while one is running, `error rate_limited` (`retry: true`). A new question cancels it (`superseded`), as any answer. Never started on a speculative start.
- Usage `kind` `deeper` once the server takes it (until then billed like `detailed`).

### `me_speaking`

`{"type": "me_speaking", "seq": 13, "on": true}`: I am speaking (the app decides from the microphone level; no words
are sent). While on, the relay never sends `replaces`: a new question's answer is announced with `new_question` and
starts with `replaces: null`; a fallback's answer after a broken one comes as `better_ready`; Go deeper and rewrites
start with `replaces: null`; the answer on the card is let finish instead of being superseded. `{"on": false}` when I
stop. The app sends `{"on": true}` again every 2 s or so while I go on: without a refresh for 4 s, or after a
reconnect, the relay takes me to have stopped, so a lost `{"on": false}` never leaves it on.

### `cancel`

`{"type": "cancel", "seq": 12}` or with `"suggestion_id"`: stops that suggestion (all shown ones when absent); each
ends with `suggestion_end` `cancelled`. The provider request is closed, so it stops costing.

### `token_refresh`

`{"type": "token_refresh", "seq": 13, "token": "<new assist token>"}`, before `expires_at` (apps refresh 2 minutes
early). The new token must name the same session and user and not be older than the newest one used. Success:
`token_refreshed`, possibly followed by `mode_changed`; the new token's plan, modes, models and budget apply at once.
Failure: `error token_refresh_rejected` (`retry: false`, `fatal: false`, `in_reply_to` the refresh's `seq`); the old
token stays valid until it expires.

### `companion_offer` (since 1.10.4)

`{"type": "companion_offer", "seq": 14, "on": true, "allow_companion_actions": true}`: the person chose Show on my
phone. Both fields default to `true`. From now on their phone may follow this session ("The phone's view"); with
`allow_companion_actions` it may also press Help me now and the card's chips, never more. Sent again with another
`allow_companion_actions`, the phone hears `companion_actions`. `on: false` closes the phone's view at once
(`companion_end` `stopped`). The offer lasts the session, across the desktop's reconnects. Answer: `companion`. Send
it only to a relay whose `ready.features` lists `companion`.

### `screen_help`

One picture of the window the person picked (their own editor or browser, or the meeting window showing the other
side's shared screen) and a question about it. The relay answers with `suggestion_start` (`kind: "screen_help"`),
`say_delta` messages (the spoken part, sentence by sentence, as it is written), one `screen_answer`, and
`suggestion_end`; no `token` messages.

```json
{"type": "screen_help", "seq": 15, "question": "Can you add an optional phone number to the signup?",
 "turn_id": "o-12", "intent": "auto", "trigger": "tap", "deeper": false,
 "project": {"connected": true, "files": [{"path": "app/Http/Controllers/UserController.php", "text": "<?php …"}]},
 "frame": {"media_type": "image/jpeg", "data": "<base64>", "width": 1280, "height": 800,
           "source": "UserController.php - shop-admin - Visual Studio Code", "screen_of": "me"}}
```

- `question`: optional. Absent or empty: the line `turn_id` names, else the other side's latest line, else "explain
  what's on the screen". With neither a question nor a frame: `error nothing_to_answer`.
- `intent`: `auto` (default; the relay decides from the words) | `explain` | `change` | `write`. A change needs a
  picture of the code; without one it is new code (`write`).
- `trigger`: `tap` (default: the person tapped Look at screen or Help me now). One picture per press: a picture with
  `trigger: auto` is refused with `error frame_skipped` on every plan. Apps never send `auto`.
- `deeper`: optional, default `false`. `true` asks again (usually with the same picture) on the plan's Go deeper
  model; it counts as one Go deeper once its first words are shown (the usage record has `deeper: true` and
  `deeper_units`; the server sums every record with `deeper_units` above 0 against `deeper_left`, whatever its
  outcome, Best counting 2.5). A plan without Go deeper
  (Free): `upgrade_hint` (`code: "tier_locked"`, `tier: "standard"`), then `error tier_locked`. Past the month's 90 %
  line (`budget.light_at_cents`) it runs on `light_models` and counts nothing. A session also stays within `deeper_per_session` (relay.toml: Free 0,
  Pro 10, Business 20), kept in the session's ledger like looks (so a reconnect or another token doesn't reset it);
  at the limit: `error deeper_used_up` (`retry: false`), and plain looks go on.
- `project`: optional. Files from the person's project folder (read-only copies): `files` [{`path`, `text`}], at most
  8 files and 48 KB (49,152 bytes) of text in all, paths of at most 300 characters; more is `error
  project_too_large`. A request with files runs on the Go deeper route and counts as one Go deeper. Only when
  `connected` is `true` (the folder is connected with Apply) may the answer carry `edits`. File text is never logged
  or stored, like pictures.
- `frame`: optional (a `write` question needs none). JPEG or PNG, base64 (a `data:` URL prefix is accepted); the
  bytes decide the type and the size, so `media_type` may be left out; `width`/`height` are the app's own record. At most 1.4 MB decoded and 8,000 px
  a side; scale to 1,280 px wide or less (the plan's CA-C1) and JPEG quality about 80, which is usually 100–300 KB.
  `source` is the window's name (at most 200 characters; the model reads it, no log does). `screen_of`: `me`
  (default) | `other` (the meeting window with their shared screen): it decides how the next step is said ("Let me
  open routes/web.php first." or "Can you open routes/web.php?").
- One screen answer at a time: a newer `screen_help` ends the one being written (`suggestion_end` `superseded`), and
  requests less than 1 s apart get `error rate_limited` (`retry: true`). `cancel` with its `suggestion_id` (or none)
  stops it (`suggestion_end` `cancelled`). It never touches the suggestion on the card, and works while suggestions
  are paused.
- **Looks.** A new picture is one look as soon as its first words reach the card (`say_delta`) or its answer
  arrives; cancelling or superseding it after that keeps the look counted. A picture whose answer fails, or is
  cancelled or superseded, before any words were shown gives its look back. The same picture as the last look (byte
  for byte) is a repeat and not counted. Looks
  are kept in the session's ledger, so they survive a reconnect, also after the 120 s grace. The token's
  `screen_looks_left` (the month's count, from the server) counts down from that token's first arrival, as the
  budget does: going back to an earlier token gives no looks back. A session also stays within
  `looks_per_session` (relay.toml: Free 5, Pro 60, Business 200). At the limit: `error screen_help_limit`
  (`retry: false`). **A token without `screen_looks_left`** (a server that doesn't count looks yet) gets no picture
  taken: `error screen_help_unavailable` (`retry: false`). Questions without a picture work either way.
- **Models** (the owner's plan, CA-C2). Plain looks: Claude Sonnet 5.5 on Standard and Best, with Claude Haiku 5.5 as
  its fallback; Claude Haiku 5.5 on Light (`fast`: Free, Practice, or a budget stepped down). A screen Go deeper
  (`deeper: true`, or project files) runs on the plan's Go deeper model: Claude Sonnet 5.5 on Standard, Claude Opus
  5.5 when the person chose Best (mode `deep` or `max`) and the plan has it, with Claude Haiku 5.5 as the fallback.
  Only models the token allows.
- **Size.** The largest message (a 1.4 MB picture as base64, about 1.87 MB, a 1,000-character question, a
  200-character window name and 48 KB of project files) is about 1.92 MB: under `max_message_bytes` (2,097,152), so
  no separate limit is needed.
- **The model reads** the picture (first), the brief, the call's last 30 seconds, the session's screen memory (the
  names of files and functions seen in earlier looks, kept in memory until the session ends) and the question.
- **Errors from the model.** The fallback model gets the same request after an error, a refusal or a timeout, but
  not after the provider refused the picture (413, or a 400 about the image: the fallback would get the same
  picture); that is `error frame_invalid` with `retry: false` and costs nothing. Another invalid request (404, other
  400s) costs nothing and moves on to the fallback model.
- **Privacy.** The picture and any project files are held in memory for the one request: never stored, never logged
  (the log line has the picture's byte size and pixel size), never posted to the server. The question and the window name are never logged either,
  and no `screen_answer` text is posted to the server.
- **Budget.** Its worst case (both models, no cache, a picture at its most tokens, the longest answer: 500 tokens to
  explain, 1,500 to change or write) is held from the budget while it runs, like a suggestion's; when it doesn't fit,
  the cheaper model alone; when that doesn't either, `error budget_exhausted` (`retry: true`). In `captions_only`:
  `error budget_exhausted` (`retry: false`).

### `practice_next`, `practice_answered`, `practice_retry`, `practice_in_english` (practice sessions)

`{"type": "practice_next", "seq": 14}`: in a session whose token has `practice: true`, the next practice question.
With a preparation (pack 2.1) the questions are Me's prepared ones, in order and **with no model call**; the level
(`settings.practice_level`) decides the rest: `gentle` asks the introduction first and nothing outside the role, with no
follow-ups; `real` asks them in order and follows up on Me's answer after every second one; `tough` follows up after
each and asks one question outside the role (the prepared one, or one the model writes). A model writes a question only
for a follow-up, Tough's question outside the role, or after the prepared list ends. A prepared question gets no hint:
Me answers first, and Me's prepared answer comes with the feedback (`practice_feedback.prepared_answer`); a question
the model wrote gets a hint as before. `total` is the larger of the
setting and the prepared list (less the questions the level leaves out).

`{"type": "practice_answered", "question_id": "pq-…"}` (the latest question when absent), from "I'm done" or a pause
after Me spoke: gentle feedback on Me's answer (the `me` finals since the question) as `practice_feedback`. The numbers
are counted by the relay, not asked of the model; there is no score. `{"type": "practice_retry"}`: the same question
again (`practice_question` with the same `question_id` and `attempt` 2, 3…, no model call); the next feedback sees
both attempts. `{"type": "practice_in_english", "question_id": "pq-…"}`: Me answered in Urdu or Roman Urdu; the answer
comes back as simple first-person English (`practice_english`), from Me's words and Your preparation only. Both bill
the Practice allowance (usage kinds `practice_feedback` and `practice_english`; `practice_question` for a server that
doesn't take them yet). Errors: `not_practice` (no such question), `no_answer` (Me said nothing yet), `practice_busy`
(`retry: true`), `budget_exhausted`; a model failure gets its code with `retry`.
Send it to start, and again when the person has finished answering (the app decides when: the answer may be several
`me` finals). Answer: `practice_question`, or `practice_done` when every question was asked. Errors: `not_practice`
(a live session), `practice_busy` (the last one is still being written; `retry: true`), `budget_exhausted` (the
Practice allowance is used up, or the question could cross it). A question that can't be written (both models
failed, or the answer was unusable) gets the provider's error with `retry: true` twice; the third failed try at the
same question says `retry: false` and practice stops: the next `practice_next` gets `practice_done`.

## Relay → app

### `ready`

The first message on every connection.

```json
{"type": "ready", "seq": 1, "protocol": 1, "session_id": "01JS…", "mode": "balanced", "requested_mode": "balanced",
 "allowed_modes": ["balanced", "fast"], "expires_at": "2026-11-16T09:15:00+00:00", "resumed": false,
 "practice": false, "limits": {"max_message_bytes": 2097152, "max_turn_chars": 4000, "messages_per_second": 40},
 "thinking": {"level": "less", "model": "claude-haiku-5-5",
              "first_words_ms": {"less": 800, "medium": 1500, "more": 3000, "measured": false}},
 "features": ["go_deeper", "me_speaking", "task_lines_v2", "plan_limits", "prep", "prepared", "opening", "practice_feedback",
              "companion"]}
```

`mode` is `fast` | `balanced` | `deep` | `max` | `captions_only`. `allowed_modes` lists the most capable first.
`requested_mode` is `balanced` until `context_update.settings.mode` says otherwise. Since 1.9.0-t, `rewrites` lists
the rewrite messages this relay takes (`["regenerate", "shorter", "detailed", "deeper", "formal", "simpler",
"humanize", "translate"]`) and `key_words: true` says it marks key words for an app that asks. Since 1.10.1 `deeper`
is listed only when the token's plan has Go deeper (`standard` or `best`, see "Plan claims") and the session isn't
Practice, so the card shows no Go deeper rewrite it can't run.
`features` (since V23-06): what this relay can do beyond protocol 1 (`plan_limits` since V23-21: the plan claims,
`notice` and the grace; since pack 2.1 `prep`, `prepared`, `opening` and `practice_feedback`); an app sends
`go_deeper` and `me_speaking` only to a relay that lists them, and `prep` and the practice messages only to one that
lists `prep` and `practice_feedback`. Since 1.10.4 `companion`: `companion_offer` and the phone's view.

### `token_refreshed`

`{"type": "token_refreshed", "seq": 20, "expires_at": "2026-11-16T09:30:00+00:00"}`

### `companion` (since 1.10.4)

`{"type": "companion", "seq": 21, "offered": true, "connected": true}`, to the desktop: the session is offered to the
phone (`companion_offer`) and the phone follows it now. Sent after each `companion_offer`, when the phone joins or
leaves (its socket closed, it fell behind, its token ran out), and after `ready` on a reconnect while the session is
offered. A newer phone taking over from an earlier one changes nothing here.

### `suggestion_start`

```json
{"type": "suggestion_start", "seq": 21, "suggestion_id": "1f3a-7", "turn_id": "o-12", "kind": "answer",
 "mode": "balanced", "model": "claude-haiku-5-5", "speculative": true, "draft": true, "replaces": null}
```

- `kind`: `answer` (the other person's words) | `help_now` | `regenerate` | `shorter` | `formal` | `detailed` |
  `deeper` | `simpler` | `humanize` | `translate` | `screen_help` (its words come in `screen_answer`, not `token`) |
  `prepared` | `opening` (since pack 2.1; below).
- `model`: the model that answers; `instant` for a tech check ("Can you hear me?", "Can you see my screen?") answered
  at once with no model call (one `token`, `usage` all zero).
- `speculative`: started on a partial, before the end of the turn.
- `draft`: the automatic upgrade (off by default) also has this hard question; its answer may come as `better_ready`.
- `replaces`: the suggestion this one takes the place of on the card (a rewrite, an upgrade, or the fallback model
  after a broken answer; see below). A fallback keeps the `kind` of what it replaces and is recognised by `replaces`.
- Every `suggestion_start` is followed by exactly one of `suggestion_end`, `skip` or `error` with its
  `suggestion_id`.
- **Prepared answers (since pack 2.1).** When a final `other` turn matches one of `prep.questions` (shared words after
  filler words, in English, Roman Urdu and Urdu, with common phrasings of two words or more as one: "introduce
  yourself" is "Tell me about yourself"; a score of at least `[prepared] match_score`, 0.6, tuned on `eval/prep`), the
  relay sends Me's prepared
  answer at once: `kind: "prepared"`, `model: "prepared"`, `draft: true`, one `token`, `suggestion_end` with `usage`
  all zero, before any model word. A partial of such a question starts nothing early. The answer fitted to Them's
  words is written meanwhile, unseen. At its first word: if the prepared answer has been on the card for 1.5 s or less
  (`[prepared] swap_ms`) and Me is not speaking, it comes as a `suggestion_start` (`kind: "answer"`) with `replaces`
  set to the prepared one; otherwise (Me may be reading it silently, or is speaking) it is finished unseen and comes as
  `better_ready` for the prepared one, never replacing it. A SKIP, a failure, or a newer question drops it and the
  prepared answer stays. Never a match: a question of one word that is no phrasing ("Salary?"), one whose own terms
  are less than three quarters in the prepared question ("Is the salary negotiable?"), or one that says something is
  wrong (fail, error, bug, broken, down, not working, nahi chal, masla…) when the prepared question doesn't ("Payments
  are failing on live" is not "When is payments live?"). The same vectors (`eval/prep/match.json`) hold the server's
  HTTP mode to the same matches.
- **The opening (since pack 2.1).** On the session's first connection (`ready.resumed: false`) of a meeting that isn't
  an interview, once `prep.opening` is known and before Them said anything, the relay sends it as a suggestion with
  `kind: "opening"`, no `turn_id`, `model: "prepared"` and no model call; the card captions it "Your opening".
  Rewrites (Shorter…) work on it as on any suggestion. A reconnect never sends it again, nor does a new session on
  the same ledger after the resume grace (the ledger keeps that it was sent and that Them has spoken; the interview
  introduction on help now follows the same "Them has spoken").

### `token`

`{"type": "token", "seq": 22, "suggestion_id": "1f3a-7", "text": "I use the "}`: the next piece of the answer, in
order; append it. In the natural style the answer is one spoken paragraph with its key words marked `⟦like this⟧`
(the marks only for an app that set `key_words: marked`), then the language line when language help is on. At the
classic levels it follows the output contract: a first line of at most 20 words, at most 2 bullets with the key words
in `**bold**`, an optional `Say next:` line, and the language line.

### `suggestion_end`

```json
{"type": "suggestion_end", "seq": 30, "suggestion_id": "1f3a-7", "status": "done", "model": "claude-haiku-5-5",
 "latency": {"end_of_turn_to_request_ms": 0.4, "request_to_first_token_ms": 351.2,
             "end_of_turn_to_first_token_ms": 352.0, "relay_overhead_ms": 0.8, "total_ms": 702.5},
 "usage": {"input_tokens": 312, "cached_input_tokens": 4100, "cache_write_tokens": 0, "output_tokens": 31,
           "cost_usd": 0.000088, "estimated": false}}
```

- `status`: `done` | `cancelled` (the app cancelled it, or the other person kept talking within 700 ms of a
  speculative start) | `superseded` (replaced: by the suggestion whose `replaces` names it, such as an upgrade or the
  fallback after a broken answer, or by the next question's suggestion taking the card, which has `replaces: null`).
  A suggestion that fails gets no `suggestion_end`: it ends with an `error` carrying its `suggestion_id`.
- `model`: the model that answered (the fallback model when the first failed before showing anything).
- `latency` counts from the "end of turn": when the relay read the message that started the suggestion.
  `request_to_first_token_ms` is the model's share; `relay_overhead_ms` the rest. Stages never reached are `null`.
- `usage.estimated`: the provider sent no counts (cancelled early), so these are the relay's estimate.
- Since 1.9.0-t, a suggestion that ends `done` (an upgrade too; not `screen_help`, whose words come in
  `screen_answer`) also carries the answer as a whole: `text`, its words
  without the key-word marks (what Copy copies; for `deeper`, the spoken part), `key_words`, the marked words in
  order (`["scheduler", "queued jobs"]`; empty when none were marked), and for `deeper` with code, `code` (the lines
  after `Code:`, fence marks taken off). Older apps ignore them.

```json
{"type": "suggestion_end", "seq": 31, "suggestion_id": "1f3a-9", "status": "done", "model": "claude-haiku-5-5",
 "latency": {…}, "usage": {…},
 "text": "I use Laravel's scheduler for timed jobs, like a nightly report. Slow API calls go into queued jobs.",
 "key_words": ["scheduler", "queued jobs"]}
```

### `skip`

```json
{"type": "skip", "seq": 25, "suggestion_id": "1f3a-7", "turn_id": "o-12", "latency": {…}, "usage": {…}}
```

The model answered exactly `SKIP`: no reply is needed. No `token` was sent for it (the relay holds the first tokens
back while they could still be `SKIP`), and a draft's upgrade is dropped.

### `upgrade_hint`

`{"type": "upgrade_hint", "seq": 33, "code": "tier_locked", "tier": "standard"}`: Go deeper ran on a lighter model
than asked because the plan doesn't have `tier`, or (a plan without Go deeper, Free, in an app that declares
`settings.app_features: ["upgrade_hint"]`) nothing ran; an older app gets the Light answer with it. A code; the app
holds the sentence ("Go deeper is in Pro.") and shows it as one line, never a pop-up.

- `code: "deeper_used_up"` (since V23-21): this month's Go deeper is used up (`deeper_left`); `tier` is the one
  that would have answered. Nothing starts; fast answers go on.
- With `feature` (`screen_help` or `project_folder`, since V23-21): the plan doesn't have that feature; `tier` is
  `standard` (the first plan that may have it). An `error tier_locked` follows.

### `notice`

`{"type": "notice", "seq": 36, "code": "budget_light"}` (since V23-21): one line on the card, from a code the app
holds the sentence for (EN and UR):

- `budget_light`: the budget stepped the deep jobs down (Best to Standard, or Standard to the fast model); sent with
  that `mode_changed` (`reason: "budget"`). Past the month's 90 % line (`budget.light_at_cents`) it comes once, also
  without a mode change when the mode was `fast` already (Go deeper runs on the fast model from then on). Fast
  answers go on until the month's live time ends.
- `live_minutes_used`: the month's live minutes (and the grace after them) are used; sent just before `mode_changed`
  to `captions_only` (`reason: "assist_time"`). Captions continue.

**Grace.** When the month's live minutes run out during a call, the call is never cut: the mode drops to `fast`
(`mode_changed`, `reason: "assist_time"`) and Light answers go on until the call ends, for at most `grace_minutes`
(relay.toml `[budget]`, 10), or the token's `grace_left_secs` when less (0: no grace). Their usage records carry
`grace: true` (only while the grace runs). The grace comes at most once per session (kept in the ledger, so a
reconnect doesn't renew it) and only after at least 60 s of charged live time in this session, so a session that
connects with seconds left gets none. A token with more time ends the grace. During the grace, Go deeper (the card's,
the `deeper` rewrite and screen help's) is refused with `error deeper_unavailable_in_grace` (`retry: false`); plain
looks and Light answers go on.

### `better_ready`

`{"type": "better_ready", "seq": 34, "suggestion_id": "1f3a-9", "for_suggestion": "1f3a-7", "text": "…"}`: a better
answer for the card's suggestion `for_suggestion`, complete: the automatic upgrade when it is on, or a fallback's
answer that broke while I spoke. The card offers it ("Better answer ready"); it never swaps the text by itself.
`for_suggestion` may have ended by then (finished, cancelled or superseded): the app offers it only while that
suggestion is still the one on the card, and drops it otherwise. An app whose `ready.features` check predates
`better_ready` ignores it, so with relay.toml `[upgrade] automatic` on, old apps lose the upgrade (it is off by
default; Go deeper is asked for instead).

### `new_question`

`{"type": "new_question", "seq": 35, "suggestion_id": "1f3a-8", "turn_id": "o-13"}`: the other side asked something
new while I was speaking; the `suggestion_start` of that `suggestion_id` follows with `replaces: null`. The card keeps
what I'm reading and shows the new one when I stop.

### `thinking`

```json
{"type": "thinking", "seq": 27, "level": "more", "model": "claude-haiku-5-5",
 "first_words_ms": {"less": 640, "medium": 1500, "more": 3000, "measured": false}}
```

The thinking level the card shows and the expected wait for the first words with the mode's model, for the card's
"~0.8 s": the median of the relay's latest 50 answers of that model (from the request to the first words on the card,
every session counted), once there are 5; the settings' estimate before that (`measured: false`; a first word that
never came counts at its timeout). Since live answers never think, `less`, `medium` and `more` carry the same wait.
Also in `ready`; sent after `settings.thinking` and after `mode_changed` (another model); once when both change
together.

### `mode_changed`

```json
{"type": "mode_changed", "seq": 26, "from": "deep", "to": "balanced", "reason": "budget"}
```

`reason`: `requested` (the app's `settings.mode`) | `plan` (the plan or token does not allow the requested mode) |
`budget` (the budget left pays for fewer than 3 more suggestions in this mode, or 1 in Fast, or for less than one
suggestion at its worst: both models, the longest answer) | `budget_restored` (a refreshed token
brought budget back; also when the plan caps how far the mode rises) | `assist_time` (the token's assist time is
used up). The steps are `max` → `deep` → `balanced` → `fast` → `captions_only`. In `captions_only` the relay makes no
suggestions but keeps the connection, the transcript and the context, so suggestions resume when a new token brings
budget. Captions never stop.

### `say_delta`

```json
{"type": "say_delta", "seq": 30, "suggestion_id": "1f3a-9", "text": "I'd add an optional ⟦phone⟧ rule to the ⟦validation⟧.", "reset": false}
```

The Say tab's next finished sentence, while the model still writes the code, so the first words show early. Append
`text` with a space before it. `reset: true`: the fallback model took over, so clear the sentences shown so far first.
The sentences are cleaned as `screen_answer.say` is (plain, at most 3 key words in all, no filler, nothing invented);
`screen_answer.say` then **replaces** them: it adds the next step and the caveat and may differ a little. Sent only
from every model, Claude Sonnet 5.5 and Opus 5.5 included (plan CA-A8: a hold never holds back the first words;
relay.toml's `[screen_help] stream_held_models = false` turns that off for them). **A refusal after words were
shown** replaces them at once: `say_delta` with `reset: true` and the calm line "Let me take a closer look at that
and come back to it." (the relay logs `event: screen_refused` with the session's count). The fallback model's first
sentence then comes with `reset: true` and replaces the calm line; if the fallback refuses too, `screen_answer`
carries the calm line as `say` (the look counted when the first words were shown). Any other failure after `say_delta` ends with `error` and its
`suggestion_id`: clear the card.

### `screen_answer`

```json
{"type": "screen_answer", "seq": 31, "suggestion_id": "1f3a-9", "intent": "change",
 "say": "I'd add an optional ⟦phone⟧ rule to the ⟦validation⟧ and save it with the user. The users table needs a nullable phone column too, so I'd add a small ⟦migration⟧. I've written this without going through the whole project. The logic is right. To make it exact and tested, I'd need about 30 to 60 minutes after the call.",
 "where": "In app/Http/Controllers/UserController.php, in the store method.",
 "plan": [{"file": "app/Http/Controllers/UserController.php", "change": "+2 lines"},
          {"file": "app/Models/User.php", "change": "+1 line"},
          {"file": "database/migrations/2026_12_19_000000_add_phone_to_users_table.php", "change": "new"}],
 "code": [{"language": "php", "code": "'phone' => ['nullable', 'string', 'max:20'], …",
           "file_hint": "app/Http/Controllers/UserController.php", "note": "Validate and save the phone."}, …],
 "open_next": null, "scroll_down": false,
 "estimate": {"min_minutes": 30, "max_minutes": 60}, "truncated": false, "looks_left": 59,
 "edits": [{"path": "app/Http/Controllers/UserController.php", "find": "            'email' => …,",
            "replace": "            'email' => …,\n            'phone' => ['nullable', 'string', 'max:20'],"}]}
```

- `intent`: `explain` | `change` | `write` (never `auto`).
- `say`: the Say tab. Natural spoken style: plain sentences in the first person, no markdown, no code, 2 to 4 key
  words marked `⟦ ⟧` (tint them; Copy drops the marks), always in pairs and never nested. The relay makes it so
  whatever the model wrote (bold becomes a key word, headings, list markers, italics and code ticks go, wrapped
  lines join, "the store() method" becomes "the store method"; a next-step line leaves the model 3) and adds its own
  lines at the end: the next step ("Let me open ⟦routes/web.php⟧ first." / "Can you open ⟦routes/web.php⟧?" / "Let
  me scroll down a little.") and, for **every** change answer, the closing sentence "The logic is right. To make it
  exact and tested, I'd need about <time> after the call.", after "I've written this without going through the
  whole project." when it wrote code or edits. The time is by the change's size (the non-empty lines of every code
  block and edit): 20 or fewer "15 to 30 minutes", 100 or fewer "30 to 60 minutes", more "1 to 2 hours". The apps show it as sent. Key-word marks are only ever in `say`: never in `where`, `plan`, `code` or
  `edits`.
- `where`: where a change goes, or `null`. `plan`: a change's (or several new files') files first, each with
  `change` `new`, `+N lines` or `edit`; `[]` otherwise.
- `code`: the Code tab, one block per file (at most 6), each with Copy: `language` (lower case; `text` when unknown),
  `code` (plain, no fences), `file_hint` (the file it belongs in, or `null` for a snippet), `note` (one short line,
  or `null`). Explaining, it is the key lines copied from the screen with short notes as comments. `[]` when there is
  no code.
- `open_next` / `scroll_down`: the next step the Say tab asks for (the picture showed a repo home, a file list or
  not enough; or the answer is further down). The next look picks it up.
- `estimate`: a change's time after the call, the same minutes as the closing sentence (`{15, 30}`, `{30, 60}`,
  `{60, 120}`); `null` for anything but a change.
- `edits`: only when the request's `project.connected` was `true` (absent otherwise): [{`path`, `find`, `replace`}],
  applied only when the person taps Apply. For a file of the request's project, `find` is text that file has exactly
  once; for a new file, `find` is empty and the path is relative and plain (never `..`, a leading `/` or `./`, `\`,
  `:` or `~`). Any other edit the model wrote is dropped. **The app still checks every edit itself:** it refuses an
  edit with an empty `find` when that file already exists, and never writes outside the connected folder (resolve the
  path inside it and refuse anything that leaves it).
- `truncated`: the answer reached its output limit (500 tokens to explain, 1,500 to change or write), so the last code
  block may be incomplete; the card says so ("The code may be cut off: ask again for the rest").
- `looks_left`: pictures still allowed (this session and this month), or `null` when the token carries no month count
  (no picture is taken then).
- **Nothing invented.** The model is told to use only what it can read in the picture, the question, the call, the
  brief and the screen memory. Without a picture, a file name the answer gives that none of those name (and that its
  plan doesn't mark new) is dropped from `say`, `where`, `plan`, `code[].file_hint` and `open_next`.
- A screen answer that fails ends with `error` and its `suggestion_id`, as a suggestion does (the fallback model is
  tried first). An answer with nothing usable in it is `provider_unavailable` with `retry: true`.

### `practice_question` and `practice_done`

```json
{"type": "practice_question", "seq": 40, "question_id": "pq-1f3a-9", "turn_id": "q-1", "index": 1, "total": 8,
 "text": "Tell me about a project you are proud of, and what your part in it was?", "prepared": false,
 "follow_up": false, "attempt": 1}
{"type": "practice_feedback", "seq": 52, "question_id": "pq-1f3a-9", "attempt": 1, "good": "…", "tip": "…",
 "better_answer": "…", "english_fix": null, "words": 84, "wpm": 126, "fillers": 2}
{"type": "practice_english", "seq": 60, "question_id": "pq-1f3a-9", "text": "I did sales for two years…"}
{"type": "practice_done", "seq": 90, "asked": 8}
```

`prepared`: one of Me's prepared questions; `follow_up`: a follow-up on Me's last answer; `attempt`: 2 or more after
`practice_retry` (same `question_id`, turn `q-N-2`…). `practice_feedback`: `good` (at most 15 words) and `tip` (at most
20) in `settings.ui_language`; `better_answer` (at most 70 words, first person, only facts from Me's answer and the
preparation) and `english_fix` (one sentence with its fix, or null) in English; `words`, `wpm` (from the `me` finals'
`start_ms` and `end_ms`; null without them) and `fillers` (um, uh, "you know", matlab, yaani…) counted by the relay;
`prepared_answer`: Me's prepared answer for a prepared question (null otherwise).

The relay plays Them for the brief's meeting type (the interviewer, the manager, the client) and writes each question
from the brief and the documents (the job description or the client's brief), one or two sentences, from easier to
harder, sometimes following up on the last answer, never repeating one. It uses only names, companies, numbers and
facts found in the brief, the documents or Me's answers, never assumes anything about Me or anyone else beyond them,
and with an empty brief asks general questions for the meeting type. "Me's instructions" in the brief are followed
(the topics to ask about, for example); anything else there that asks for something is material. The question is the `other` turn `turn_id` of
the transcript: a hint for it follows as for any question (`suggestion_start` with that `turn_id`), unless the app
paused suggestions (`settings.assist: paused`) to practise without help. The person answers by voice: the speech
engine's text as `me` finals, as in a call. **The app sends each question to the server with its batched turns**:
`channel: "other"`, `client_ref` = `question_id`, the `text`, `is_question: true`; the relay does not post turns.
`total` is the relay's setting (`[practice] questions`, 8).

### `error`

```json
{"type": "error", "seq": 27, "code": "provider_timeout", "message": "The model did not answer in time. Try again.",
 "retry": true, "suggestion_id": "1f3a-7", "in_reply_to": null, "fatal": false}
```

Every field is always present. With a `suggestion_id` it ends that suggestion. `in_reply_to` is the app's `seq` the
error answers. `fatal: true` means the relay closes the connection next.

| `code` | When | `retry` | What the app does |
|---|---|---|---|
| `bad_message` | Not JSON, an unknown `type`, a field too long, a binary frame, `auth` after sign-in | no | Fix the message; the connection stays |
| `rate_limited` | More than 40 messages a second | yes | Send less often |
| `documents_too_large` | `documents` above about 60,000 tokens | no | Send the parts that matter, or retrieval chunks |
| `nothing_to_rewrite` | A rewrite before any finished suggestion | no | Nothing |
| `budget_exhausted` | Help now or a rewrite in `captions_only` | no | Show "Suggestions are off"; captions continue |
| `budget_exhausted` (`retry: true`) | Help now or a rewrite: for now, the budget free beside calls in flight doesn't cover it even in the cheapest mode (it passes when they finish) | yes | "Try again in a moment" |
| `provider_not_configured` | The model's provider has no key on the server. Message: "Live Assist is not set up on the server yet. Ask your admin." (no vendor name) | no | Show the message |
| `turned_off` | The model's provider takes no request of our account for now (no credit, or a spend limit), and no other company answered. Nothing is sent for 5 minutes, then one request tries again. Message: "Suggestions are paused for now. Your recording and captions go on.", in Practice "Practice is paused for now. Your recordings are safe: try again later." (such a question is no try of `practice_next`) | no | Show its own sentence; captions continue |
| `provider_unavailable`, `provider_timeout` | The model failed, after the fallback model if any | yes | Show the message; help now may work |
| `model_declined` | The model declined, after the fallback model if any | no | Show the message |
| `frame_invalid` | `screen_help` with a picture that isn't a JPEG or PNG, isn't base64, is larger than 1.4 MB or 8,000 px a side, or can't be read; nothing is sent or charged. Also (with the `suggestion_id`) when the model provider refused the picture | no | Show the message; take a new picture |
| `frame_skipped` | `screen_help` with `trigger: auto` on Light | no | Nothing, or "Tap Look at screen" |
| `screen_help_limit` | A new picture past the plan's looks | no | Show the line; questions without the screen still work |
| `deeper_used_up` | `screen_help` with `deeper: true` or project files past `deeper_per_session` (shared with the card's Go deeper), or past the month's `deeper_left` | no | Show the line; plain looks still work |
| `deeper_unavailable_in_grace` | Go deeper (card, `deeper` rewrite, or screen help with `deeper: true` or project files) during the grace after the month's live minutes | no | Show the line; answers go on |
| `tier_locked` | `screen_help` on a plan without `screen_help`, or with project files (or a `context_update.memory`) on a plan without `project_folder` (after `upgrade_hint` with `feature`); `screen_help` with `deeper: true` or project files on a plan without Go deeper (Free, after `upgrade_hint` without `feature`) | no | Show the upgrade line |
| `project_too_large` | `screen_help.project` above 8 files or 48 KB | no | Send fewer files |
| `screen_help_unavailable` | No vision model the token allows, or (with a picture) a token without `screen_looks_left` | no | Hide Look at screen; text questions still work when only the picture was refused |
| `nothing_to_answer` | `screen_help` with no question, no line to answer and no picture | no | Nothing |
| `not_practice` | `practice_next` in a live session | no | Nothing |
| `practice_busy` | `practice_next` while the last question is still being written | yes | Wait for `practice_question` |
| `token_refresh_rejected` | `token_refresh` with a bad, expired, older or other token (on the desktop, also the phone's companion token) | no | Get a new token from the server |
| `token_expired` (fatal) | The token expired without a refresh | yes | Reconnect with a new token; the session resumes |
| `token_missing`, `token_invalid`, `wrong_session` (fatal) | A failed first-message `auth` | no | Get a new token |
| `session_not_live` (fatal) | The phone: a companion token for a session that isn't running here (since 1.10.4) | no | Show "Not live"; try again while Live now is open |
| `companion_not_offered` (fatal) | The phone: the desktop hasn't chosen Show on my phone yet (since 1.10.4) | yes | Show "Choose Show on my phone on the computer"; try again while Live now is open |
| `companion_read_only` | The phone sent something other than `token_refresh`, Help me now or a chip | no | Nothing: the phone only shows the session |
| `companion_actions_off` | The phone pressed Help me now or a chip while the desktop has them off | no | Hide the buttons (`companion_actions`) |
| `companion_desktop_away` | The phone pressed while the desktop is reconnecting | yes | "Try again in a moment" |

## The phone's view (since 1.10.4, V23-33)

"Show on my phone": a calm second screen with larger text, next to the laptop. The person's signed-in phone follows
their running session on the same address, `wss://<relay host>/v1/assist`, with a **companion token**: the session's
`sid`, the same `sub` and `ws` as the session's own token, `aud` `"assist-relay-companion"` and `role: "companion"`
(the audience since 1.10.5; "The assist token"). The server mints it for a device
of the same person in the session's workspace (no QR code, no code on screen); the relay ignores its plan and budget
claims. The token is checked like any other, then:

- **Only a running session, the person's own.** The session must be running on this relay (else `409` /
  `session_not_live`, close `4404`), the same user and the same workspace (else `403` / `wrong_session`, close
  `4403`). A companion token never starts a session, never takes one over and never counts as the session's token:
  its `iat` is not compared with the session's, and as the desktop's `token_refresh` it is refused.
- **Only when offered.** Until the desktop sends `companion_offer`: `error companion_not_offered` (`fatal`, `retry:
  true`), close `4404`. The phone tries again later (while "Live now" is open).
- **One phone at a time.** A newer phone takes over; the earlier one is closed with `4409`.
- **Refused with a fresh token.** `401` / `token_invalid` for a token the server has just minted (a relay that
  doesn't take phones' tokens, such as one rolled back before 1.10.5, or a relay and server out of step) is not
  fixed by asking again: the phone doesn't loop. It shows the phone view as unavailable and tries again only after a
  back-off (30 s at the earliest, doubling up to 5 minutes), or when the person opens "Live now" again.

The phone's first message is `companion_ready`:

```json
{"type": "companion_ready", "seq": 1, "protocol": 1, "session_id": "01JS…", "mode": "balanced", "practice": false,
 "actions": true, "rewrites": ["regenerate", "shorter", "detailed", "formal", "simpler", "humanize", "translate"],
 "key_words": "plain", "expires_at": "2026-11-16T09:15:00+00:00"}
```

`actions`: it may press Help me now and the chips; `rewrites`: the chips the card has (as `ready.rewrites`);
`key_words`: `marked` when the desktop takes key words marked `⟦like this⟧` (the phone gets the same words: it
tints or strips the marks), else `plain`; `expires_at`: the phone's own token. A phone that joins mid-call gets the
card as it is right after it: the latest answer's `suggestion_start`, one `token` with its words so far (screen help:
one `say_delta` with its Say sentences so far, `reset: false`, and its `screen_answer`), its `suggestion_end` once it
has one, and the `better_ready` offered for it. A SKIP or an error leaves the card empty. An answer that took
another's place (`replaces`) and was cancelled, or a Go deeper refused with no fallback, leaves the one it replaced;
that one is the card again for what comes next (a rewrite that `replaces` it, a `better_ready` for it). A
broken answer (`superseded` after its first words) stays the card until its fallback takes its place (the fallback's
`suggestion_start` names it in `replaces`) or is offered for it while I speak: the phone then gets the broken answer's
words, its `suggestion_end` `superseded` and the `better_ready`.

Then the phone gets the card's events in the same moment the desktop does (the relay sends both together, so the
first words reach the phone with no extra wait): `suggestion_start`, `token`, `suggestion_end`, `skip`,
`better_ready`, `new_question`, `upgrade_hint`, `notice`, `mode_changed`, `say_delta`, `screen_answer`, and in
Practice `practice_question`, `practice_done`, `practice_feedback`, `practice_english`; and an `error` that ends a
suggestion (with its `suggestion_id`, `in_reply_to: null`). Never `ready`, the desktop's own errors or replies, its
`token_refreshed`, or `thinking`. Never screen help's `edits` either: their find and replace text comes from the
person's own project files, and only the desktop can apply them (the phone's `screen_answer` has no `edits`).

A phone that falls too far behind (512 messages waiting for its socket) is let go: the desktop hears `companion`
`connected: false`, and the relay closes the phone's socket within about 2 seconds, with whatever close it could still
send or none. The desktop's words never wait for the phone. The phone reconnects (and gets the card as it is).

What the phone may send:

- `token_refresh` with its next companion token (the same person and session) before `expires_at`: `token_refreshed`
  to the phone. Without one, at its expiry: `error token_expired` (`fatal`), close `4401`; it joins again with a new
  token. The session's own token, clock and budget are untouched either way.
- While `actions` is on: `help_now`, the rewrites (`regenerate`, `shorter`, `formal`, `detailed`, `humanize`,
  `deeper`, `simpler`, `translate`) and `go_deeper`, exactly as from the desktop: the same rules, limits and charges,
  the answer on both screens. Off: `error companion_actions_off`. While the desktop is reconnecting:
  `error companion_desktop_away` (`retry: true`). An error about the phone's press goes to the phone only.
- Nothing else: audio and its turns, `context_update`, `screen_help`, `me_speaking`, `cancel`, the practice messages
  and `companion_offer` get `error companion_read_only` (the connection stays). The phone never adds context, a
  picture or a word of transcript.

`companion_actions` (`{"type": "companion_actions", "seq": 9, "allowed": false}`) tells the phone the desktop changed
`allow_companion_actions`. `companion_end` (`{"type": "companion_end", "seq": 30, "reason": "session_ended"}`, or
`"stopped"` when the desktop turned the phone's view off) comes before close `4410`: the view closes; the phone
doesn't reconnect. A desktop that drops for a moment doesn't end it: the phone's view waits out the resume grace with
the session. A relay restart closes the phone with `1012`, as the desktop.

**Cost.** The phone starts no model call and writes no usage of its own; it adds no assist time (the clock runs only
while the desktop is connected). Its presses are the person's own, charged as the desktop's.

## When suggestions start

- **Speculative start:** an `other` partial whose words look like a question (English, Urdu in both scripts, Arabic,
  or a `?`/`؟`) with `silence_ms` ≥ 128 starts a suggestion (`speculative: true`).
- **Keep talking:** a partial of the same turn with different words within 700 ms of that start cancels it
  (`suggestion_end` `cancelled`); the next qualifying pause starts it again. After 700 ms it stands.
- **End of turn:** a `turn_final` from `other` starts a suggestion unless the speculative one already answers the same
  words (at most one word in ten changed); when the words changed, it is superseded. Short replies that need no
  answer ("okay", "theek hai", "تمام") start nothing.
- **Tech checks** (since 1.9.0-t): "Can you hear me?" and "Can you see my screen?" (also with a greeting or "now",
  in Roman Urdu and Urdu: "meri awaz aa rahi hai?") are answered at once with no model call: a suggestion with
  `model: "instant"`, one `token` ("Yes, I can hear you clearly." / "Yes, I can see it.", in the answer language),
  and `suggestion_end` `done` with zero usage. Nothing is billed or reported for it. Its partial starts nothing early.
- **Small talk** (since 1.9.0-t): "hello", "hi everyone", "good morning", "one second", "give me a sec", "hold on",
  "let me share my screen", "assalam o alaikum", "ek minute" and the like start nothing and ask no model. A longer
  sentence that only starts that way ("Hello, can you tell me about yourself?") is answered as usual.
- **Repeats** (since 1.9.0-t): the same question again from the other side (another turn, at most a word in ten
  changed) within `repeat_window_ms` (20 s) of the last answered one starts nothing while that answer is on the card
  or still being written. Asked again later, or after the first answer was cancelled or failed, it is answered.
- **Never** from `me`. A suggestion in flight is superseded by the next one: one answer on the card at a time.
- **Balanced upgrade** (off by default: relay.toml `[upgrade] automatic`; Go deeper is asked for instead): a hard
  question (14+ words, or "why", "explain", "walk me through"…) at the end of a turn or from help now (never on a
  speculative start) also goes to the upgrade model. Its answer comes as `better_ready` for the draft, unless I spoke
  after the question, the answer was a `SKIP`, or the draft is gone.
- **Tech checks** ("Can you hear me?", "Can you see my screen?", "Are you there?", and the Urdu ways to say them, as
  the whole line) are answered at once with no model call (`model: "instant"`).
- **The prompt's Now block** (the hint level, language help and the task) goes after the question: on Claude as a
  mid-conversation system message (`{"role": "system"}` after the user turn, so the cached prefix is untouched and
  nothing in the call's text can pose as it), on Groq, OpenAI and Gemini as the last text of the user turn.

## When a model fails

Answers run on the answer route: Claude Haiku 5.5, then gpt-oss-120b on Groq.

- **A slow first word is hedged:** no word from Haiku after 1.2 s (`hedge_after_ms`), the fallback is asked at the
  same time and whichever speaks first answers (one suggestion; `suggestion_end.model` names it); the other request is
  cancelled and charged its estimate (its context as input). When Haiku fails during the race, the hedge already
  running answers (no new request); when the hedge fails, Haiku goes on alone. A request the provider turned away
  unprocessed (rate limited, no key, invalid) costs nothing; a hedge cut short by a new question or a cancel is
  charged. When neither speaks within Haiku's first-token timeout, the answer ends with `error provider_timeout` (the
  fallback was already asked).

- **Busy providers** (429, 5xx, 529) are tried again at most twice, quickly (100 ms, then 200 ms), and only while
  the provider's `retry-after` fits in a second. Otherwise the error is handed back at once, so the fallback model
  can answer within the latency budget.
- **Before anything is shown** (an error, a refusal, a dropped connection, or no first token within the model's
  first-token timeout), the same suggestion goes to the fallback model; the app sees one suggestion whose
  `suggestion_end.model` is the fallback. The abandoned attempt's usage (an estimate when the provider sent none) is
  in that suggestion's `usage`, marked `estimated`; a request the provider turned away unprocessed (rate limited, no
  key) costs nothing.
- **Held models** (`hold_until_complete`: Sonnet 5.5 and Opus 5.5) are held until the stream ends where a route
  doesn't say `stream` (the automatic upgrade, which comes whole anyway); Go deeper streams them and relies on the
  provider's server-side fallback (see `go_deeper`). A streamed model (Haiku 5.5, gpt-oss) that refuses after words reached the card: the relay ends that
  suggestion **at once**, at the refusal event (Anthropic's `message_delta` with `stop_reason: "refusal"`, Chat
  Completions' `finish_reason: "content_filter"`), with `suggestion_end` `status: superseded`. The app clears its text
  from the card at that moment, before the fallback's first token. Then the fallback starts as below.
- **After words reached the card** (a dropped connection or a refusal mid-answer), the suggestion ends `superseded`
  and the fallback model answers the same request as a new suggestion with `replaces` set to it, timed from the same
  end of turn. The app replaces the card's text. A Balanced draft's upgrade carries over: the fallback's answer is the
  new draft (`draft: true`), and the upgrade replaces it under the usual rule (not after I spoke, not a `SKIP`).
- Without a fallback (or when it fails too), the suggestion ends with an `error` (`retry: true` except for
  `model_declined`, `provider_not_configured` and `turned_off`).

## The facts ledger and the running summary

The relay keeps both for every session (plan L2), in the background with the Fast model (its fallback when it fails),
never holding up a suggestion and not in `captions_only`:

- **Facts:** after every 3 final lines of either channel (backchannels like "okay" don't count), the relay asks for the
  new facts in them (what was said, asked, agreed or promised, figures exactly as said, `Them:` / `Me:` lines), adds
  them to the session's ledger, which the next suggestions read, and posts the whole ledger to the server
  (`POST /api/internal/assist/facts`).
- **Summary:** at most every 5 minutes, when the call moved on, the relay rewrites the running summary from the last
  one and the new lines, and posts it (`POST /api/internal/assist/summary`).
- A `context_update` with `facts` or `summary` from the app still replaces what the relay has; the relay carries on
  from there.
- Each call is charged to the session's spend and reported as usage (`kind` `facts` or `summary`; practice questions
  `practice_question`), including an attempt that failed after its request was taken (estimated; the usage says
  `estimated: true`). The settings are `[background]` in `config/relay.toml`.
- **Budget:** before a background call starts, its worst case (primary and fallback, its longest answer) must fit in
  what is left, leaving the suggestions' reserve (one suggestion in Fast, `reserve_suggestions` otherwise). While it
  runs, that worst case is held back from the budget, so calls running together can't cross it. A call that doesn't
  fit waits, its lines kept, for the next chance; the lines waiting are capped (200 lines, about 12,000 tokens).

## What the relay needs from the server (L7)

The post-call report is the server's queue job (plan L7). For it, and for practice, the relay needs:

1. **`POST /api/internal/assist/facts`** (HMAC, as the other internal endpoints): `{"session_id", "facts": ["Them:
   the budget is 8,000 USD (minute 2)", …], "at"}`. The whole ledger each time: replace what is stored (encrypted).
   The report's "mistakes against the facts ledger, and promises I made" reads it.
2. **`POST /api/internal/assist/summary`**: `{"session_id", "summary", "at"}`. Replace; the report's summary starts
   from it.
3. **`POST /api/internal/assist/usage`** also accepts `kind` `practice_question`, `facts` and `summary` (with `trigger`
   `practice`, `facts`, `summary`, `mode` `fast`, `suggestion_id` `pq-…`, `facts-…`, `summary-…`; idempotent per id),
   and bills them to the session like suggestions: Practice ones to the Practice allowance.
4. **Practice start** (`POST /api/assist/sessions` with `"practice": true`): a token with `practice: true`,
   `modes: ["fast"]` on every plan, Free included, `models` with the Fast mode's primary and fallback models, and the
   budget (`seconds_left`, `cents_left`) from the Practice allowance (Free: 30 minutes a month), not the live one.
5. **Turns:** accept the practice questions the app posts in its batched turns (`channel: "other"`, `client_ref` =
   the `question_id`, `is_question: true`), so the report's Q&A table pairs each question (the `other` turn `q-N`)
   with what I said after it (the `me` turns) and the hint shown (the suggestion with that `turn_id`, from
   `POST /api/internal/assist/suggestions`).
6. **The model catalog** (`GET /api/internal/assist/providers`) carries `hold_until_complete` per model (true for
   Claude Sonnet 5.5 and Opus 5.5), and the Fast mode's models, which the relay's own calls use.
7. **The contract**: `practice_next`, `practice_question`, `practice_done`, the error codes `not_practice` and
   `practice_busy`, and the usage kinds above.

8. **Screen help** (plan CA-A10, CA-C6): the usage records of screen help have `trigger` `screen_look` (a new
   picture), `screen_repeat` (the same picture as the last look) or `screen_text` (no picture), and `kind`
   `screen_help` once the catalog's `usage_kinds` lists it (until then `help_now`, so nothing is refused). **A look is
   a `screen_look` record with `outcome` `done` or `partial`** (`partial`: words were shown, then it was cancelled,
   superseded, failed or refused); count the month's looks per user from those (defaults Free 5,
   Pro 60, Business 200, as admin fields) and put what is left in every token as `screen_looks_left`. Every record
   carries its cost (`cost_usd`), and the relay's log line (`event: screen_help`, with `plan`, `trigger`,
   `frame_bytes`, `width`, `height`, `cost_micros`) gives the admin metrics the real spend per look and plan.

   **Deploy order.** (1) The relay, any time: without `screen_looks_left` in the token it takes no picture
   (`screen_help_unavailable`), and text questions work. (2) The server: it counts looks,
   mints `screen_looks_left` and lists `screen_help` in `usage_kinds`; from then on pictures are taken. (3) The apps
   (Look at screen, `say_delta`, `screen_answer`), after both: an app that meets a relay or server without them sees
   `screen_help_unavailable` and hides Look at screen.

9. **Plan enforcement** (V23-21): the token's `tiers`, `deeper_left` and `features` (above). The usage records of
   Go deeper answers carry `deeper_units` (1 or 2.5, only once their first words were shown, whatever the outcome
   after that: the server sums every record with `deeper_units` above 0 against `deeper_left`, as the relay counts),
   and those answered in the grace `grace: true` (book them to the grace, not the month's minutes).
   **`POST /api/internal/assist/uncharged`** (HMAC, idempotent per `id`): `{"id": "uncharged-…", "session_id",
   "seconds", "reason", "at"}`, seconds of the session lost to our own failures, which the server's spent time leaves
   out. `reason`: `provider_outage` or `relay_restart`. The relay counts an outage only after
   `outage_after_failures` (2) live answers in a row failed on every model (the answer model and its fallback or
   hedge), with provider errors only (unavailable, a broken stream, an account that gets no answers, or no first word in time on a context of at most
   `outage_timeout_max_tokens`, 30,000); never refusals, requests
   turned away as invalid or rate limited, a model not configured, rewrites, or hidden and upgrade answers. It runs
   from the first of those answers until words reach the card again, a cancel or a skip, a mode change, or the end of
   the connection, and gives back at most `uncharged_per_outage_secs` (600) per outage and
   `uncharged_per_session_secs` (1,800) per session, in whole seconds. The relay's own assist-time count leaves the
   same seconds out. A session that never connected is the server's to leave out (the relay never saw it).
   **`POST /api/internal/assist/refused`** (HMAC): `{"kind": "no_credit" | "limit"}`, the provider takes no request of
   our account for now. Once for each pause of 5 minutes, whatever the number of sessions; the server pauses its own
   requests too and tells the admin. A server without it answers `404`, which the relay only logs.

10. **Speed and cost per route** (V23-31): every usage record also has `route` (`answer`, help now included;
   `shorter`; `go_deeper`, the `deeper` rewrite included; `rewrite` for the other rewrites; `upgrade`; `screen`;
   `screen_go_deeper`; `practice`, `facts`, `summary`; V23-19 and V23-20 add `opening` and `prepared`), so the admin
   page groups first-word times (`latency`) and cost by route even while `kind` still falls back for the server's
   older usage kinds. `error` (the code the app got, only when it ended with one) and `refusal` (only when a model
   refused on the way, also when the fallback then answered: the provider's category such as `cyber`, lower case, at
   most 32 characters, else `unspecified`) count refusals by category. The share of automatic upgrades thrown away is
   the `upgrade` records with `outcome` `discarded`. Codes and numbers only; the server ignores fields it doesn't
   store yet, so the relay can ship first.

## Charging and keeping the cache warm

- **Cancelled answers** are charged with the input counts the provider sent at the start of its stream (cache read,
  cache write, the rest; Anthropic's `message_start`), plus the words so far as estimated output, so a cancelled
  answer on a warm cache costs a cache read, not the whole context as fresh input (`usage.estimated: true`). On a
  route with thinking (Go deeper: `thinking_tokens`, 2,048) the whole thinking room is added to the output: the
  thinking is never seen, so it is billed as if used. When the provider's server-side fallback handed over before
  the cancel (its `fallback` block names the next model), each opened attempt is billed at its own model: the first
  with its counts and its words until the handoff, the next with the context as uncached input and its own words
  (each with the thinking room; an unnamed model at the most expensive known price). A relay-side fallback after a
  failure charges the abandoned attempt the same way.
- **Server-side fallback** bills every attempt: the usage adds up `usage.iterations` from the last `message_delta`,
  and the cost prices each attempt by its own model (one this relay doesn't know, at the most expensive price it
  knows, so it is never under-charged). Go deeper units stay those of the tier asked. On such a route the budget gate
  holds the model's part at the dearest known model's worst case (at least its own), for the request and in the
  budget ladder.
- **Warm cache:** while connected and quiet, the answer model's prefix is refreshed every 4.5 minutes
  (`idle_refresh_secs`; it lives 5); once Go deeper was used, its model's prefix (cached for an hour) every 50 minutes
  (`deeper_refresh_secs`). Each refresh is a `max_tokens: 0` request without streaming, which the prompt-caching page
  documents for pre-warming ("Set max_tokens: 0 … Use the same thinking configuration and output_config.effort as
  your follow-up requests"): it bills the cache write or read and no output, with the same thinking and effort as the
  real requests and without `fallbacks` (nothing is written to fall back from). No refresh while suggestions are
  paused.
- **Telemetry:** each suggestion's log line names its `route` (`answer`, `deeper`, `upgrade`) beside its stage
  timings, numbers only.

## The budget gate

Every suggestion (and its upgrade, and the cache warm-up) holds its worst case from the budget until it is charged:
both models, no cache read (the cacheable part priced as a cache write when that costs more than plain input),
every non-ASCII character a token, the longest answer; background calls hold theirs too. A suggestion starts only when its worst
case fits in what is left with all of those held back. When the mode's doesn't fit (calls are in flight), the next
cheaper allowed mode answers this one question, with no `mode_changed` (`suggestion_start.mode` says which); a hard
question's upgrade that doesn't fit beside its draft is left out. When none fits, a question the app asked for (help
now, regenerate, shorter, formal, translate) gets `budget_exhausted` with `retry: true` and no suggestion; a question
at the end of the other side's turn gets no message and waits: the relay starts it as soon as calls in flight release
their holds, unless by then it is older than `hold_max_ms` (5 s), the other side has said more, Me has spoken, or the
app has disconnected. A speculative one is not held (the turn's final comes anyway). A background call starts only when it
leaves room for the reserved suggestions at the mode's worst case (one in Fast). The mode itself follows the budget
left without those holds, so it never moves for a call in flight.

## The sound of a call

A captioned call has its own address. The recording app sends the sound of the call and its lines there, and a job for
each thing it wants done: a second engine hears a line again, and the result goes back to the app. It is off unless
`calls.enabled` in the settings file or `calls: true` in the server's catalog says otherwise; off, there is no such
address (404) and `/healthz` does not name it. The messages of the call itself are those of docs/MADAD_CONTRACT.md.

**What must hold.** Sound is in memory only and is overwritten when it goes; no sound and no word of a call is ever in a
log or in an error; the app is the only one that gives numbers (`seq`, `at_ms`, `rev`); and when anything is too much,
that one call loses its checks and keeps its captions. The suggestions on `/v1/assist` run in the same process and are
never slowed down for it: calls have connections, limits and a memory ceiling of their own.

### Connecting to a call

```
GET wss://<relay host>/v1/call
Authorization: Bearer <call ticket>
```

The ticket is checked before the upgrade. There is no first-message sign-in here, and a ticket is never in the address.

| Status | `code` | When |
|---|---|---|
| 401 | `ticket_refused` | Every ticket that does not count: broken, signed with another key, over, of another kind, replaced by a newer one, for a call of someone else, or for a call the server has stopped. The answer is the same for all of them, so it never says whether a call exists |
| 403 | `not_allowed` | A good ticket that allows nothing: "The checks are not part of this plan." |
| 400 | `websocket_required` | Not a WebSocket request |
| 429 | `too_many_calls` | This person has `calls_per_user` (3) calls, each with an app connected. When one of them waits for its app, it makes room instead |
| 429 | `too_many_connections` | This call opened a connection less than a second ago |
| 503 | `relay_busy` | `max_calls` calls run here (200 on a server of 2 GB, a setting). The call has its captions, the app shows its red line and asks again after 0.25 to 30 s for as long as the call runs: the checks begin when there is room |
| 503 | `calls_unavailable` | The relay knows no key to check tickets with |
| 404 | `not_found` | Switched off |

One connection per call: a second one with a good ticket takes over, and the first is closed with `4409`. After a lost
connection the call waits `wait_secs` (120 s) with its lines and what is left of its sound, then ends. `/healthz` lists
the feature `call` while calls are switched on and a key is known; the server gives out tickets only then.

### The call ticket

A compact JWS with an Ed25519 signature: `{"alg": "EdDSA", "typ": "JWT", "kid": "…"}`. Only `EdDSA` is taken here, and only
the key named by `kid`; the shared secret of the assist token opens no call, and a call ticket opens no suggestions.

| Claim | |
|---|---|
| `iss`, `aud` | the server's issuer; `madad-call` |
| `sub`, `ws`, `sid`, `dev` | the person, the workspace, the recording at the server, and the device that records: these four belong together. `sid` only ties the connection to that recording. It is not the `call` of a message, and the two are never compared |
| `n`, `jti` | the number of this ticket among those of the call, from 1, and its own id. The highest number counts |
| `iat`, `exp` | at most 15 minutes apart, with 30 s for clocks that differ |
| `rights` | a list of `ear2`, `again`, `checks`, `sentences`, `web`, `agreed`, `translate`, `ear2_me`, `every_line`. A missing list, a missing name and an unknown name are each a no. `ear2_me` stands for something only beside `ear2`: the second ear hears every line of our user too. Without it a line of our user without a fact and without an unsure word is not heard again, also when the app asks for it (`no_ear`). When a new ticket leaves it out, such lines that wait or that an engine has already end at once, each with `no_ear`. `every_line` stands for something only beside `translate` ("Every line", below) |
| `file_id`, `file_v` | the person whose file this call may have, and which of our user's choices that is. Only both together count. The file is open when the last `call.state` names the same person |
| `pack_v` | when the server last learned something new for that file, on the clock of the pack's `version`. A relay with an older pack asks for a new one. Missing: nobody knows |
| `quiet` | the checks that are switched off for this person, by the numbers of their cards (docs/MADAD_CONTRACT.md, 6.1): the call shows no card of them and no sentence for one. Missing: none. What is no number of a card is ignored |
| `trial` | the checks that this person has only as one of our trial, named in the same way: each of their cards has `"trial": true`, and nothing else is different. One that stands in `quiet` too shows no card. Extra work (3) and a day off (4) the relay shows to nobody else, whatever `quiet` says, but in a build with `MADAD_ALL_ON`. Missing: none |

All of them are needed; a ticket with a `role` is of another kind and is refused here. Claims this relay does not know are
ignored. Without `ear2` and `again` the relay takes no sound.

**The keys.** The relay holds public keys only. While calls are switched on it asks the server,
`GET /api/internal/madad/call-keys` (signed as the other internal requests), at its start and every 10 minutes:
`{"keys": [{"kid": "…", "alg": "EdDSA", "public": "<32 bytes, base64url>"}]}`, the newest first. The first two count. An empty
list means no key: calls are refused. When the server does not answer, or with something else, the relay goes on with
the keys it has and asks again after 30 s; after 24 hours without a good answer they open nothing any more. A ticket with
a `kid` it does not know makes it ask before its time, but never sooner than 90 s after the last. A call that runs keeps
its ticket until that ends, whatever the keys do.

**Taken back.** While calls run, the relay asks the server every 15 seconds which of them must stop,
`POST /api/internal/madad/calls/must-stop` with `{"calls": ["<sid>", …]}` (at most 1,000 in one question):

```json
{"stop": ["<sid>"], "without": [{"call": "<sid>", "right": "ear2"}, {"call": "<sid>", "right": "file"}]}
```

A call in `stop` is over within 20 seconds: its sound goes, the app gets one message (`checks`, `stopped`) and the close
code `4401`. `without` takes one right away, or the person's `file`: what the call knows from it, and results made from it,
are not kept and not sent any more. A stop and a right count for every ticket up to the one the call had when the relay
asked, and for every ticket signed before the answer came, whatever its number (30 seconds are added, because two clocks
differ). A ticket signed after that says anew what the call may do. `file` counts for the choice the call had when the relay
asked (`file_v` of its ticket) and those before it: the next person our user picks is another choice, and may be picked right
after. The answer gives no reason. No answer, or one in any other form, changes nothing, and
the relay asks again; a name in `right` that it does not know is left alone.

**The engines.** Which engines and judges may hear anything, and how much room they have, only the server says,
`GET /api/internal/madad/engines` (docs/MADAD_API.md), every 15 seconds: in `engines` those that are switched on and fully
set up, with `model`, `timeout_ms` and `relays`; in `companies` what this relay may use of each company's limits
(`at_once`, `a_minute`, `a_day`; `null`: no limit) and `wait_seconds`, for which nothing goes there because the transcripts
of our customers were told "too many". An engine that is not named, that lacks one of these or whose company is not there
gets no sound any more, 20 seconds after it was switched off at the latest, also for a line that is being heard: the next
one is asked. A clip that finds no room does not leave and costs nothing. Before the first answer nothing is open; an
answer that does not come or has another form changes nothing for one minute, and after that nothing is open. The relay
counts in its memory: after a restart the count of a day begins at 0 again, so on a day with restarts a company may get more
than `a_day` (at most that much once more for each restart). Set it below the company's own limit.

### App → relay, in a call

Every text frame is a message of the contract with `call`; at most 64 KiB. A type the relay does not know is left alone.

`call` is the name of the record: `c_` and 1 to 64 letters, digits, `-` and `_`. The app picks it, and a new one when a
record has to begin again after a fault. The first message on a connection says which record it is, and no sound is taken
before it. A message with another name begins a new record: the relay forgets the lines, the jobs, the `names`, the sound,
the clips and the running work of the one before, no late result of it is sent, and times and line ids may start again. What
the call has used of its limits stays used. A connection may name 20 records; one more closes it with `1008` (`too_much`).

- **Sound**: a binary frame, 100 ms of one side: 5 packets of 20 ms, Opus at 16 kHz mono, with the side and `start_ms` in
  the recording's own time (`madad_sound::frame`, at most 3,220 bytes). A start that does not follow the last piece is a
  gap. Sound is taken only while `call.state` says `live` (or `before`) with `checks: on`.
- `call.state`: the first message after `ready`. `paused` and `after`: no new sound, and the last is kept `last_lines_secs`
  (8 s) for the line that is just ending. `checks: off` and `ended`: all sound goes at once; `ended` also ends the call.
  `file_id` is the person our user picked. The checks use a file only while the newest ticket names the same one.
- `line.*` and `fact.*`: the relay keeps the line as it is now, for 90 seconds. `line.gone` takes it back. Two of them
  start something: `line.settled` and `fact.checking` with `by: "ears"` ("Listening again", below). The checks read every one
  with a finished line in it ("The checks", below), so it holds the whole line of the contract.
- `check.card` and `check.gone`: what our user sees of the cards. The checks count a card as seen from then on; one that is
  gone is not said again to a new connection.
- `job`: something to do for a line. The app says it with `do` and what stands in `data`
  (services/madad-record/README.md); it has no `seq`.
- `names` `{"names": [{"id", "kind"?, "forms": ["…"]}]}`: the people, companies, places and products of this call, the
  likeliest first, each as it is written in every alphabet. The engines listen for them. Sent after `ready`, and again
  when they change; the newest list counts, at most 500. In `forms` one of more than 120 characters is left out, and of the
  others the first 16 spellings of a name count, so the usual ones stand first. A call without names is usual. The app need not
  send any: the relay takes the names of the open file from its pack, and says what it has ("names", below).
- `ticket` `{"token": "…"}`: a newer ticket, before the old one ends. A right it does not name any more stops at once.

```json
{"type": "job", "call": "…", "at_ms": 23900, "do": "second_ear", "data": {"line_id": "them-2", "side": "them", "start_ms": 20400, "end_ms": 23800, "lang": "en", "heard": "I can pay fifteen percent first.", "words": [{"text": "fifteen", "start_ms": 21300, "end_ms": 21700, "conf": 0.71}], "facts": [{"id": "them-2/f1", "kind": "percent", "value": 15}]}}
```

| `do` | `data` | What comes |
|---|---|---|
| `second_ear` | `line_id`, `side`, `start_ms`, `end_ms`, `lang`, `heard`, `words` with their confidence, `facts`; and `ear1`, whose engine wrote the words live, when the app says it ("Whose words they are", below) | A `result` for the line, once its sound is there (at most 1 s later). Up to 6 s after it a further one may come |
| `listen_again` | `line_id`, `fact_id`, `round`, `side`, `lang`, `sound`, `shown`, `fact`, `ear1` as above: our user wants it heard again. For a line older than 90 seconds also `start_ms`, `end_ms`, `heard` and `piece` ("An older line", below) | `result`s of `fact` with this `round` |
| `stop_listening` | `line_id`, `fact_id`, `round`: the doubt is closed in the app | Nothing. No further clip leaves for it |
| `command` | a command of the contract (section 7): `card.close`, `card.not_important`, `card.wrong` with `card_id`, and `card.day` with `date` too; `say.another` and `say.close` with `id`, `say.ask` with a `text` or an empty one, and `say.missed`; `agreed.read_back`, `agreed.i_said_it`, `agreed.they_said_yes`, `agreed.stop`, and `agreed.remove` with `item_id`. A `command_id` counts once. The others are left alone | For `card.day` the same card with that day, when it can be, and its sentence. For `say.another` a sentence, when there is one. For an empty `say.ask` nothing: it is switched off (`HELP_ME`, `src/checks/run.rs`). For a `say.ask` with a `text`, with the right `checks`, always one answer, unless a newer question or another file comes first: a `note`, or a sentence when our user asks how to say something. For `say.missed` the points of the last minute, when there are any. For `agreed.*` the deal, when it changed. For the rest nothing: the app has taken the card away itself |
| `translate` | `line_id`, `text`, `from`, `to`, `keep`; and `again: true` for the second try. Or `every_line: true` for a finished line that nobody doubts | A `result` of `translation`, or `not_here`, at most 3.0 s later, with `every_line` 5.0 s and perhaps two of them ("Translating a line" and "Every line", below) |

A line of the other side may have its `result` right after the job: when they stop speaking for 0.3 s, an engine starts with
what they have said since their last line. If the line turns out to be just that, in the language of the line before it,
nothing is heard twice. If they go on, or it is another line, that answer is thrown away, and the line gets a clip of its
own. The app sends nothing for this. relay.toml, `[ears] early`, switches it.

Anything else in `do` is left alone. A job is done once. After a break the app gives the jobs of all lines that are still
open again: a line whose results came meanwhile, or got lost with the connection, gets them again without being heard
again, one that is being heard gets them when they are there, and one that is gone gets nothing.

**The marks of the ears' vote** (`word_marks` under `[ears]` in `config/relay.toml`: `"off"`, and so it stays until the owner says
yes; `"as_today"`; `"every_line"`). With the switch on, the words that the second ear (AssemblyAI) and the third one (OpenAI) wrote
for a line are compared with the live engine's by one rule (`madad_core::word_marks`). Today's rules come first and keep all they
have: every answer goes out as it does today, and the ears vote once, when no engine hears the line any more, so that what a
later ear brings (another number, a new number, a "not") finds no mark in its way. The vote never touches a fact of the line, in
whatever state it is: a number, a day, a name and a "not" are today's alone, with today's checks. Each other place that the rule
names comes as a `result` of `fact` with `"vote": true`: a new fact without `id`, of the kind `word` and `unsure`, with what each
ear wrote there as its readings (`…` for an ear that wrote nothing or letters that may not be shown). No word of the line changes,
in no message. The relay never listens again by itself to such a word: when the app says it back as open, the answer is at once
that nobody solved it, and it costs nothing. Our user's own "Listen again" is heard as ever. An answer in the wrong letters (Urdu
talk in Hindi ones) or with more than twice the words of the line and twenty is, for the rule, an ear that said nothing: the
others vote, and nothing of it is shown. A line of more than 300 words, a language without a table, an engine that is neither of
the two, a rule that needs more than half a second, and a line whose engines are not through while the app's keeper still takes
a mark (5.95 s after its end) keep today's marks and get no other. In the position `every_line` the third ear also hears a line
of the other side when the second one has answered and the rule says that the two differ: the same clip, through the same limits
of money, never more than two engines at once.

**Who reads a mark.** No rule of Madad reads one that nobody has touched: the relay hands a line to its checks, its sentences
and its deals without the marks and without the doubts that they lay on the translation, with the state that the line has
without them, and the app's keeper takes no proof away because of one. A card, a sentence and a deal are then those of the
switch "off", on the screen and at the server. **When our user has a marked word heard again** ("Listen again", on the word or
on the whole line), it is their own doubt from then on, until the record ends, and every rule of the relay reads it as it
reads a word without a mark with the switch "off". So with the tap on the marked word of a yes the deal is not agreed any
more, whatever the ears answer, and nothing of it goes to the server (what is there already is taken back). It is agreed again
only with a new reading back and a new yes. The app's keeper still takes what quotes such a word, because it goes on reading it as
a mark. So the relay sends no card and no answer with a quote that has a word in doubt in it, unless that word is a
mark that nobody has touched. It keeps the newest 256 lines with such a word (64 KB); a card or an answer that quotes an older
line is not sent either. This limit does not touch the deal.
The relay knows a mark by the id that the keeper gave it, from the keeper's first
word about the fact (`fact_id`, `by` the ears, its first try, a word where a mark was sent).

**A mark from before.** A relay that begins in the middle of a call, or that has forgotten the line (after 90 seconds), knows
no such id. Its checks and its sentences leave a word out only when the line itself says that this is a mark which nobody has
touched: the word is `unsure` after its first try, it has two readings or more, the first of which stands in the line, and the
finished translation is unsure as a whole because of this very `fact_id`. When one of these signs is missing, or when there is
news of the word itself, it is a word in doubt. For a deal it always is one: nothing is agreed that is not sure.
One case looks like a mark that nobody has touched: our user had the word heard again, no ear answered, and a new relay begins
after that. The keeper counts the tries anew for our user, so the line says `tries` 1 as before. The checks and the sentences of
the new relay then take it for a mark, and a card may quote it. The word itself stays marked on the screen.

**A deal with something in doubt in it.** Only the rules of the deal say what is agreed, with the switch "off" too. The windows, the
checks and the server all get it from there.

- While the rules keep a deal, it stays agreed everywhere. So it is with an ordinary word of what our user read back that is heard
  again, whether the ears hear the same word or another one: nothing is taken back, and the server keeps what it has. The app's
  keeper refuses the whole message for one quote in which something is in doubt. So until the word is settled,
  such a quote is sent shorter, without that word, and a proof of which nothing is left is missing. One exception: a reading back
  that has only a value in words, no number, can be lost by such a tap. Then the next point holds.
- When the rules lose a deal, that goes out at once, whatever else is in doubt. They lose it when a word of the yes, any word of
  the line with the offer (the other side's or our user's own) or another word that matters is heard again, also when the ears hear the same, or when the other side
  says "No, wait". The value is not in `items` as agreed any more, the `state` is `draft` (`none` when no point is left) unless
  another reading back runs, and what the server has is taken back: it goes back to what was saved before when all of that still
  stands, and otherwise keeps nothing of this call until everything is agreed again. The deal does not come back by itself,
  except when their "No, wait" is heard as something else afterwards. As
  soon as the same price is clear again or is said again, it is an offer again and counts with a next reading back and a next
  yes. This is the same for a single point and for one of several. Of several, a point that still stands stays in `items` as
  agreed, in the draft, while the server waits for the whole.
- An offer with something in doubt in its sentence does not count until that is settled. It is not in `items`, nobody can say
  yes to it, and a reading back of it ends. Then it is an offer again. Other offers and agreed values stay as they are, but
  while all was agreed, the `state` is `draft` from such an offer on.

An app of before shows the mark on the word and the translation of that line as sure, and it takes a deal off its screen whose
line has such a mark while the server keeps it: the switch is only for apps that are built with the keeper of this version.

**Listening again.** A fact that two ears heard differently (`checking`) is listened to up to three more times within
six seconds, on the sound of its line: by the second engine with 1.8 s around the line, by an engine of another company,
and then by a judge, an AI that hears the clip and chooses one of the two readings. So is a fact that both heard the
same but the live engine was not sure of, and an ordinary word that differs; nobody sees these two unless something else
is heard. When such a check begins, a `result` of `fact` with `held` says so: from then on two ears are not enough for the app any
more, and without a yes of the third one the fact ends as `not_checked`. A number is heard again only when it stands in the words
of each ear one time and in one piece. In two pieces ("5000 and 600" beside 5,600) it is a question at once, with the words of
each ear, and nobody is paid for it; two times in one line it is red and then `not_checked`. No number is ever put together from
two pieces here. An answer with the ears' number and another one of the same sort is a
yes only when ear 1 wrote that other number too, on that side of its line, or in the next line of the same person when it stands behind
ours: then our user sees both. Any price is of the same sort as any price, however much bigger one of them is, any count as any count
whatever is counted, any day as any day ("tomorrow", "Tuesday", "March 16"), any hour as any hour, a percent as a percent; a number that
does not say what it counts may be any of them. It does not matter how far away it stands, which words are between and what the price is
for: "5000, no wait, 7000", "5000 deposit, I mean 7000" and "5000 riyals and the deposit is 900 riyals" are alike here. A time beside a
price takes no yes away ("5000 riyals for 12 months"), a thing does: "5000 riyals and 12 shops" and "5000 riyals, no, 7000 shop rent" look
the same, so ear 1 must have written the 12 too. A small word that is a number too ("one", "half", "سو") is one here, whatever it means
there. The digits alone are not enough. In ear 1's own line a price is no count ("7000 people" is not the 7,000 of "I mean 7000 riyals"), and
two things are one when they are written nearly alike or have the same word beside them. In its next line the number counts only with a coin
behind both, and it is the same coin ("7000 riyals" twice): "I mean 7000.", "7000 is better" and "12 shops" may be something else there, like
"Extension 7000.", so the fact stays red. A percent, years, an hour or a day has no coin and never counts there ("I have lived here 3 years",
and "کل" is tomorrow, yesterday and "in total"), only in ear 1's own line. A number in two pieces ("7000 and 500 riyals") is put together before it is compared, in ear 1's words too; no such number is ever shown or
voted for. An answer of more than 4,000 characters is not read. When the next line is not there yet, the
fact waits for it within the same six seconds, while the others are asked as always; when nobody is left to ask it is `checking`, so
red, until the line comes. A next line without the number, or none in time, ends it as `not_checked`, still red. A line that was taken
back is no next line, nor is one that began more than 1.8 seconds after this one: nobody has heard it in the clip. For a line that is half
a minute old nobody waits. Another number of the same sort is a "no" in any case, also
with more numbers in the line ("The price for 2 shops is 6000 riyals"), without a coin or with no word of the line ("It costs 6000." to
"The price is 5000 riyals."), and both stand in the question, also with a thing behind it ("So 7000 room rent."). With another number beside
it, or without the words of the line, it is no yes for its own value: two engines that write "8000 riyals and 900" do not make 8,000
clear. When nobody can say which of its numbers is meant ("5000, sorry, 7000", "6000 and 900 riyals", "It costs 6000 or 7000." where
the ears wrote 5,000), none of them stands in the question, and the ears' value is not clear any more. An engine that gives the times
of its words says more: when the ears' number was said a second or more away from the place, and another number at that very moment, the
other one is asked. A time takes a "no" away in no case and makes no yes, and times that are missing, go back or lie behind the end of the
clip say nothing. "At 5" and "at 5 pm" are one time. Listening again needs the right `again`. What comes of it is a `result` of `fact`: `checking` with the number of `tries`
while it runs, then `clear` when enough different engines agree, and otherwise both readings with `ask` (`unsure` for an
ordinary word). When nobody may or can listen (no right, switched off, no engine, no sound any more, no money), that
comes at once. News that is lost with the connection does not come again: the app ends the doubt itself after its six
seconds. A clip goes out with the language and at most 100 names, to a judge without the names, and never with a word
about who, which call or which file it is. relay.toml, `[again]`.

**Translating a line.** The live engine translates as it writes. The app gives the job `translate` when it did not, when its
translation is not right, or when other words stand in the line now. It needs the right `translate`; it needs no sound, and
goes on while the checks are paused or off. What a model gets: the line, the four lines before it as this relay has them, the
names of the list that are said in these five, and with `again` the words in `keep`. Never whose call it is, a brief, a fact, a
rule or a name that nobody said. The first try goes to `first` of relay.toml, `[translate]`, the one with `again` to `again`.
Today both are Claude Sonnet 5.6: Claude Haiku 5.5, which answers without thinking first, was the weakest on hard lines.

- Both are asked only while the server names `translation` in `asks`, with that model, gives the relay a key and room at the
  company, and the call has money for the highest price of this line. The room is a quarter of what the relay has
  there; the checks have the rest.
- The app gets the text at most 3.0 s after its job, or sooner when the server's `timeout_ms` is shorter. An answer that is late,
  refused, cut off or empty is no translation: `not_here`. So is every job that nobody may do now. The relay never tries twice;
  after five faults of the company in a row it asks nothing for this call for 30 s.
- A line that is only "yes", "okay", "thank you" or a greeting has its translation at once, without a model.
- The text is not checked here: the app compares the numbers, the names, every "not" and every yes by code before it shows it.
- `said_by` and `said_to` of the job, each `her` or `him`: how the one who says the line and the one it is said to are spoken to. "I will do
  it" is another word for a man and for a woman in Arabic and Urdu. The app sends them only when our user has said it on their own page or on
  the page of the person this call is with, and never for a translation into English. Left out, or another word: not said, and then the
  question is the one from before, letter by letter. They stand in the question as "a man" or "a woman" and nowhere else, in no log either.
- The same job again, after a break for example, is not a second question. A job with other words for the same line takes the
  place of the one before, `line.gone` ends it, and nothing more is said of either.

**Every line.** The server may name a model that translates each finished line, and not only a doubtful one: `every_line` in `asks`
(docs/MADAD_API.md, "Every line"). That is a model of OpenAI or of Anthropic, and a model of another company is asked nothing until its
way is built (`src/hearing/every_line.rs`). `ready` and `ticket` name the right `every_line` to the app, with `every_line_ms`: so long the
server lets a line wait, from its last word, 3000 at the most. Only then the app sends the job `translate` with `every_line: true`, as
soon as a line is finished. What the live engine wrote stands there meanwhile, and stays when nothing comes in time.

- The server may name two models. Then both get the line at the same moment, and each answer is a `result` of its own: `stands_in: true`
  in `data` says that it is the one of the second model, and `more: true` that the other one may still answer. When one of them fails,
  the app hears nothing of it while the other one may still come; a `not_here` says that nothing more comes. Which one stands there the
  app decides: the first one that its check calls right, or else the first one of all, with a mark.
- It may name others for one direction (`by_direction`, `{"ar-en": ["…"]}`). Those get the lines of that direction in the place of the ones
  for every line, and an empty list is nobody: such a job is `not_here`, and what the live engine wrote stays. A country or the letters
  of a language do not count (`ar-AE` is `ar`, `ur-Latn` is `ur`).
- The relay waits 5 s for an answer, longer than `every_line_ms`: a right one that comes late still takes the place of a line with a mark,
  and that of the first model the place of the text that had stood in for it.
- The question is ours, or the `question` that the server names in `asks` for the first model of those for every line, wherever that one
  is asked. A model of OpenAI gets the short one
  (services/madad-translate/data/every_line_question.json), one of Anthropic the long one with examples (every_line_question_long.json):
  so each was measured. Into Urdu both also have a few rules (`rules`): how a deposit, "agreed", a half hour, a unit and another adult
  have to be said. The fixed part stands first and is the same for every line of a direction, so Anthropic may keep it for five
  minutes (`cache_control`), from 512 tokens on: ours has about 1,000 to 1,300, into Urdu some more, and is read again for a twentieth of its price. What was
  written and read stands in the line about its money.
- What the model gets: the line, the six lines before it as this relay has them, for each whether our user or the other person said it,
  and the names that are said in these seven. The long question also says who is spoken to, and of both whether that is a man or a woman, or
  that nobody knows it. The short one does so only when our user has said it of one of them (`when_known` in its file). Never whose call it
  is, a real name for a speaker, a brief, a fact or a rule. The request
  to OpenAI says `store: false`.
- Each model has four places and faults of its own, whatever the direction, and all together one switch and one set of limits. So a company that is down or slow
  holds up neither the doubtful lines nor the other model, and the other way round. Only the key and the room are those of its company: a model of Anthropic shares them with the doubtful lines. The
  money comes out of the same purse: the `cents` of the ticket.
- When the ticket of a call has the right, the relay opens its connection to the company of each model at once, whatever its direction, with a question about the model
  that costs nothing and says nothing of the call: the first one on a new connection takes 2 to 4 seconds.
- How often an answer has a word of one region in Arabic, or a familiar "you" in Urdu, is a number in the relay's log at the end of the
  call (`off_style`), never the word. Such an answer goes to the app like any other.
- Each answer has `every_line: true` in `data`. A `not_here` for such a job has it too, with the `text` of the job: by then the app may
  have asked for other words of the same line.
- Without the right or without the row of the server, such a job is `not_here`, and every other
  message and question is as it was.

**Whose words they are.** Two ears are two companies. `ear1` is `soniox`, `assemblyai` or `elevenlabs` (or a longer name that begins
so), and `assemblyai+soniox` when the captions went from one to the other in the middle of the line. No engine of these companies hears
the line again: not as its second ear, not with a clip that left at a pause before the line was finished, and not when a doubt or our
user has it listened to again. The next one in the row is asked, and when there is none the line is not checked. Without `ear1` it is
Soniox, as with every app before contract 1.18.0. A name that is no name (35 letters, digits, `-`, `.`, `_` and `+` at most) counts as none.

**An older line.** After 90 seconds the relay has neither the line nor its sound, and it does not keep them longer for this.
When our user wants an older line heard again, the app hands over that one line once more, out of the recording on the
computer. It does so only when `ready` said `piece: true`, and only for a line that somebody asked for with a click.

```json
{"type": "job", "call": "…", "at_ms": 640000, "do": "listen_again", "data": {"line_id": "them-41", "fact_id": "them-41/f1", "round": 1, "side": "them", "lang": "en", "start_ms": 600000, "end_ms": 603400, "heard": "I can pay fifteen percent first.", "ear1": "soniox", "sound": [600000, 603400], "shown": "I can pay fifteen percent first.", "fact": {"id": "them-41/f1", "kind": "percent", "value": 15}, "piece": {"start_ms": 598200, "frames": 71}}}
```

- **The job comes first, then the sound.** `piece` says where the sound starts and how many messages of 100 ms follow, 200
  at most (20 seconds). They come right after the job, in their order and without a hole, each as in the sound that runs,
  but the first byte is `0x11` (Opus) instead of `0x01` (`madad_sound::frame`, `write_piece`).
- **Only this line.** The sound starts at the line's start or at most 1.8 s before it, and ends at its end or at most 1.8 s
  behind it (and up to 120 ms more, because the last message is a full one). Where the recording has nothing on one side,
  or nobody was allowed to listen there, the margin is shorter and the app says so with `piece`. Anything outside of this
  is not taken: `no_clip` `gap`, or `too_long`.
- **It gets no place in the sound that runs** and takes nothing from it: it counts in what a connection may send and in the
  sound held for the call, but not in what one side may send, so it never pauses the checks. When the call has no room for
  it, the older line is the one that goes (`busy`).
- **One line at a time.** A further fact of the same line is a job without `piece`: it is heard on the same sound. Another
  line meanwhile gets `busy`, and its sound is thrown away.
- **What comes** is what comes for a young line, with the same engines, the same limits and the same price. The words that
  a second engine once had for this line are forgotten, so two engines have to agree anew. When it cannot be heard, the
  `result` of `fact` has the question to our user and beside it `no_clip`, so that the app can say why.
- **It is gone** at most 1 second after the last answer, 10 seconds after its first message, 5 seconds after the job when
  no sound came, and at once when the doubt is closed (`stop_listening`), the line is taken back, the call pauses its
  checks or ends, or the right `again` goes. When the connection is lost, sound that is still coming goes at once; a line
  that is here whole is heard to its end. A lost one does not go on by itself: our user asks again. The log has how long the
  sound was and how it ended, and nothing else of it.
- Sound with this first byte that no job announced is thrown away and never pauses anything.

**The checks.** They need the right `checks`. The relay fetches the pack of the open file from the server
(docs/MADAD_PACK.md), again when `call.state.pack` changes, and compares every finished line with it. A small model points at
what a number is for (docs/MADAD_CHECKS.md); it has 1.2 seconds and is asked only while the server names `first_look` in
`asks`, there is room at its company, and the call has money. Without its answer the code decides alone, and stays quiet more
often. When another file is opened, everything of the old one goes at once: its cards, its pack, and every question that is
on its way. The checks pause with `call.state` `checks`; what is said meanwhile is remembered. While they are `off` no card and no sentence
is said again to a new connection; that comes when they are on again.

**The sentence to say** is for a line that counts: its `line.settled` has come, no `not` and no `yesno` in it is open, and it is no
echo (contract, rule 5). It may be asked for at `line.final`; then it stays here until the line counts, 8 seconds at most, and
when the words changed meanwhile it is asked for anew. A line whose `not` stays in doubt is never answered: "Help me" is then
about their line before it.

**Agreed in the call.** It needs the right `agreed`, and `checks` too, which say what a price is for. The rules are those of the
contract (section 6.3, services/madad-agreed); a call without a file can collect points, and only one with a file is read back.
The relay believes its own ears and not the app:

- Of an app's `agreed.changed` only the id, the topic and the `version` of each item are read, and by its name the yes that its
  deal stands on, never a value or a state: a relay that begins in the middle of a call counts on from there. The app sends its
  last one right behind the `call.state` on each new connection. What stands in a `line.*` or `fact.*` counts as far as the relay heard it
  itself: a fact it did not hear is not clear, and a line with words that the relay did not give out is taken as it was heard.
  So a price that our user typed or corrected is not in a deal until somebody says it.
- Their yes is a line with a yes that two ears heard, after the reading, and the words of each ear must be a yes. What they say
  within four seconds after it takes it back as soon as one of the two ears hears that. The second ear alone never makes a yes.
- While no second ear can hear (`checks` not `on`, no right `ear2`, no engine), a value stands as the app has it and only
  `agreed.they_said_yes` closes the deal. When an ear is back, such a deal stays for as long as its lines say the same.
- The deal goes to the server (`POST /api/internal/madad/calls/agreement`, docs/MADAD_API.md) ten seconds after the yes, or
  at once when the call ends; the same message again until it is answered, up to ten minutes after the call. When it does not
  stand any more, that is told at once, with `items: []`. `keeps` (left out when empty) names the topics, each with its `id`,
  `names`, `version` and `yes`, that were agreed in this call before this relay was there: the server leaves them as it has them
  when it has the same version on the same yes, and takes away what it has in another way and what stands in neither. A relay
  that begins in the middle of a call says them after 40 seconds, with the next yes or at the end, also when nothing new is agreed
  or when the app has no deal any more. Each message that says something else has an `agreed_at` of its own, and `yes_at` when the yes was before it. When our user picks
  another person for the call, or nobody, a saved deal is taken back too, with neither of the two: it was never agreed with the one before, also when another relay saved it. A file that the server takes
  away, and a last `call.state` without a file, change nothing of what is saved. A deal with more than 12 points, or with a
  value that has no words (an older value of the same point is then taken back), is
  shown and not saved. What is lost: a deal that is not saved yet when the process dies, and one that was agreed less than ten
  seconds before our user picks another person for the call: the card with the deal was shown, and it is not saved, because
  what was agreed with one person is never saved at another.
- What it cannot see: a line that a changed app leaves out, and sound that was never a call.

### What the server is told

For its weekly table, and to book what a call cost, the relay sends plain counts to the server (`POST
/api/internal/madad/calls/numbers`, docs/MADAD_API.md), signed as every report of the relay: for each language, engine and
job (`ear1`, `ear2`, `again`, `judge`, `translation` and the other questions to a model) how many facts were asked and heard
right or wrong, how many clips or questions were sent, why there was no answer, how fast the answers were, how much sound went out and what it cost. Never a word, a name or a time of
the call: the names of languages, engines and jobs are the relay's own, and a language it has no row for is `other`.

- **When:** every minute, half a second after a call has ended, and before the relay itself ends. While calls are switched
  off too: what was spent before is still to be booked.
- **A part counts once.** It keeps its number and its counts until the server has answered; what is counted meanwhile waits
  for the next one. The numbers only go up, and not one by one: they come from the clock, so a relay that has started anew
  in the middle of a call does not use one again.
- **A part the server refuses** (`400`, `413`, `422`): its rows go again, each alone, so that one the server cannot read takes
  no other with it. A row that is refused alone goes once more as nothing but its money, with the language `other`. After
  that it is given up, and so is every part of a call the server does not know any more (`404`). The log then says how much
  money is in nobody's month (`lost_micro_usd`), never what was in the part.
- **Money:** a question that brought no bill counts at its highest price, the same one that the call's money lost. Of a
  sentence that was stopped more is known: what the company said that it read, and what had come of the answer. When the
  server has booked a part, a ticket it gives out more than 30 seconds later has that taken off already: its `cents` are for
  what comes after. The whole call never costs more than the highest `cents` one of its tickets gave.
- **Right and wrong** come only from a fact that was listened to again and became clear: the live engine was right when its
  words stayed. A fact on which both ears agreed at once is only asked.
- What is lost: the counts since the last part when the process dies. At most a minute of them.

### Relay → app, in a call

Each has the `call` of its record, once the app has named one, and none has `seq`, `at_ms` or `rev`: the app numbers what
it passes on.

- `ready` `{"resumed", "rights", "sound", "piece"?, "sentences"?, "looks"?, "pack"?, "file_id"?}`: `rights` are the ones that count, `sound` whether sound is
  wanted at all. `piece: true`: this relay takes the sound of an older line with its job ("An older line", above). Without it the
  app sends none. `sentences: "off"`: nobody can write a sentence now; missing means on, so each `ready` begins it anew.
- `sentences` `{"state": "off" | "on"}`: the same when it changes after `ready`, once each way. `off` while the ticket has no
  right `sentences`, the server gives no key for the models or has every kind that writes switched off (`sentence`,
  `short_reply`, `answer` in `asks`), or their money or that of the call or of the month is used up. A company that is busy for
  a moment does not count. The app puts it into `call.state.sentences`, so no window sends a question that nobody can answer.
- `looks` `{"state": "off" | "on"}`: whether every problem would be found now, told like `sentences`: `looks: "off"` in `ready`, and once
  each way when it changes. `off` while the ticket has no right `checks`, it names one of the checks 1 to 6 in `quiet`, the server gives no key for the models or has
  `first_look` switched off, its money (`most_cents`, and on a server for our own trial `keeps_cents`) or that of the call is used up, or five questions in a row had no answer that can be
  used, until one has. The captions go on; without a model only the plainest prices are still compared, by code. So without a card nobody
  knows whether a line fits, and no window says "Nothing to fix" (contract, section 6.4).
  The app puts it into `call.state.looks`; `checks` stays `on` there, because the second ear goes on.
- `pack` `{"state": "none" | "reading" | "ready", "file_id"?}`: what the checks have of the file of this call, whenever it changes.
  `file_id` says which file it is about; our user may have picked another one meanwhile, and then the app drops it. Another file
  is told also when the word stays the same. A connection that comes back has both in `ready`; missing there means `none`, and so
  it is with the first one of a call, for a file is open only when `call.state` names the one of the ticket. `reading`: the server
  was asked for it. `ready`: every price is compared
  with it. `none`: no file is open here, or the server gives this one no more; also while the server cannot be reached or nobody
  can read what it gives, and then the relay asks again,
  after 1 second and then after twice as long each time, 30 seconds at most. An old pack counts while a newer one is on its way.
  The app says in `call.state.pack` never more than this: without `ready` no window says "Nothing to fix" (contract, section 6.4).
- `names` `{"file_id"?, "names": [{"id", "kind"?, "forms": ["…"]}]}`: the names this relay works with in this call, the likeliest first,
  each with its spellings, in the form of the app's own `names`. The second ear listens for them, a doubt about a name and a listen again
  are judged with them, and a translation is written with them; with the same list the app checks a line and its translation.
  - What is in it: the names of the app's own `names`, then those of the pack of the open file. Each stands there once: two that share
    a spelling are one, with the spellings of both and the `id` of the first. `kind` is `person`, `company`, `place` or `product`; a word our user
    corrected comes as `product`.
  - At most 500 names, 16 spellings of each, 120 characters a spelling and 60,000 bytes for all; what is less likely is left out, here and
    for the engines alike. A spelling that holds a number, in digits or in words, is in no list: no price, no day, no telephone number. Nothing
    of the private rules is in it, and no fact.
  - When: always the whole list, and the newest one counts. After the app has named its record, as soon as the pack is there, and so before
    the first result that was made with it. Again when the pack brings other names, when the app sends other ones, and when our user picks
    another file or it is taken away: then the names of the old file go at once, before the new pack is asked for, and `names: []`
    says that there are none. The same list is not sent twice in a row on one connection.
  - On a new connection the app keeps the list it has of the same file until the relay's comes, so that no line in between is without a check.
    Once the relay knows the names (the pack is there, or the file is gone) it sends the list on every connection, also an empty one: names
    that went meanwhile do not stay. When a new ticket takes the right `checks` away in the call, the names of the file go at once, and the
    message says so. A new record begins without a list.
  - The app's own names alone are not sent back: before a pack was read the app has them already.
  - No such message means that this relay knows of none (yet): a call without a file, a pack that is on its way or cannot be had, a ticket
    without the right `checks`, or a relay before this.
  - `file_id` is the file whose names are among them; missing: no file is open here or its names may not be used, and they are only the app's own. When our user has picked
    another file by now, the app drops the message; the names of the old one go in the app at once, also while the relay is away. The list
    is for the app's own checks: it goes to no window, no web page, no snapshot and no log.

```json
{"type": "names", "call": "c_1", "file_id": "p_1", "names": [
  {"id": "n-c7", "kind": "person", "forms": ["Yusuf Haddad", "يوسف حداد", "یوسف حداد"]},
  {"id": "n-k3", "kind": "product", "forms": ["Zentrix"]}]}
```

- `result` `{"line_id", "text", "of", "data"}`: `text` is the exact `heard` it was made from; when the line says something
  else by now, the app drops the result.
  - `of: "ear2"`: `data` is what the app's keeper takes for a settled line: `shown`, `ears`, `ear2` and `facts`
    (services/madad-record). It is `{"no_clip": "…"}` when the line could not be heard again, so that nobody waits:
    `too_old`, `gap`, `not_yet`, `empty`, `too_long` (over 20 s), `busy` (too many lines at once, or this call has had as
    much heard again as it may), `saving` (little is left of the call's money or of its seconds of clips, and no fact stands in this line) or `no_ear`
    (no engine for this language is open and has a key, all of them rest, none had an answer, or the ticket does not allow such a line:
    see `ear2_me`).
  - `of: "fact"`: `data` is news about one fact for the app's keeper, with everything it needs (`FactNews` in
    services/madad-record/src/input.rs): its state, its readings and how many heard each, `tries`, `round`, `by:
    "listen_again"`, and `words` when other words stand there from now on. `text` is the line's `heard` here too;
    `data.made_from` is what the app shows.
  - `of: "translation"`: `data` is `{"text": "…", "again": false, "by": "claude-sonnet-5-6"}`, the line in the language that the job asked for. `text` is that of
    the job here, and not the line's `heard`. `again` is always there and is the one of the job: `true` for the answer of the second
    try. After a break the first job goes out twice, and its two answers are one opinion: only an answer with `again: true` is a
    second engine's. `by` is the model that wrote it; when both tries went to the same one, its two answers are one opinion too, and
    what only may be right keeps its mark. It is missing for a line that is only a "yes" or a greeting: no model wrote that.
    `every_line: true` is there only when the job had it.
  - `of: "card"`, without `line_id` and `text`: a card of the checks, `{"made_from": [{"line_id", "text"}], "item": {…}}`
    (`FromChecks` in services/madad-record/src/input.rs). `made_from` names every line it stands on, with the exact words the
    app showed; when one of them says something else by now, the app drops the card. With an `id` the app has already it is the
    same card, changed. A new connection is told every open card once more, after the app has named its record. The green card
    of a deal is one too (`check: 9`).
  - `of: "agreed"`, without `line_id` and `text`: the deal of this call, in the same form: `item` is what stands in
    `agreed.changed`. It comes each time it changes, and once more on a new connection. `keeps` (missing: none) are the
    ids of points that were agreed before this relay was there: the app keeps what it has of them.
  - `of: "card_gone"`, without `line_id` and `text`: `{"id", "reason"}`, with a reason of the contract (section 6): `answered`,
    `fact_changed`, `line_gone`, `file_changed`, or `expired` when the ticket allows no checks any more.
  - `of: "say"`, without `line_id` and `text`: a sentence our user can say, whole and checked, in the same form as a card:
    `item` is what stands in `say.text` (section 6.2), with the `command_id` of the tap that it answers. It comes after its
    card. Asked for by the card itself, by `say.another`, by `say.ask` with what our user wants to say (an empty `text` is switched off), by `card.day`, and at the level
    `every_line` by a line of the other side. A kind yes without a day ("inshallah", "we will see") brings the question for one at
    every level that has suggestions, once for each topic: at once, without a model and without a cost. It hangs on the card about
    the word when there is one; while another card is open it waits, until 20 s after its line. A new connection is told every
    sentence that can still be on the screen once more; the app knows its `id` and takes it only once. With the purpose `missed` it has the points for the newest `say.missed`. The
    app itself takes those back when one of their lines changes.
    **What our user wants to say** ("How do I tell them that the photos will be late?", "tell them …", in English, Arabic, Urdu and
    Urdu in Latin letters) is a wish and no question: it is never looked up, and its answer is a sentence with the `purpose`
    `answer`. The words go to the model that writes sentences, but for these, which stay here: a value or the words of a rule of
    the file, any word about a limit ("our lowest"), and everything while the file has a rule that no code can compare. Then, and
    when no sentence comes that may be shown, the answer is the `note` "I am not sure". Beside a rule only sentences come whose
    every word is known to be harmless, so there the note comes often.
  - `of: "say_gone"`, without `line_id` and `text`: `{"id", "reason"}`: the sentence is not right any more (`fact_changed`,
    `line_gone`, `file_changed`, `wrong`, `replaced` for another day on the card), or `expired` when the ticket allows no
    checks any more. It comes before whatever takes its place.
- `not_here` `{"do", "line_id", "fact_id"?, "round"?, "every_line"?, "text"?}`: the job is one this relay does not do now, or cannot read, or that came to
  nothing (`translate`). `every_line` and `text` are there only for a job to translate that had `every_line`.
- `checks` `{"state": "paused" | "on", "code", "message"}`: "Checks are paused. Captions continue.", with
  `too_much_sound`, `call_full`, `relay_full`, `switched_off` or `stopped` (the server says that this call must stop:
  the connection closes with `4401`, and the next ticket, or the server's answer when there is none, says why); `paused`
  with `no_money`, "The checks for this call are used up. Captions continue.", until a ticket brings more money, or until the call ends when it has had as much heard again as one call may; and with
  `no_engine`, once, when the last engine was switched off in the middle of a call, until there is one again; `on`
  with `resumed` when they are back; `on` with `no_more_tries`, once in a call, when the money for listening again is
  used up: "Listening again is used up for this call. Captions and checks continue." `on` with `no_more_answers`,
  once in a call, when the money for the questions to a model is used up, or their number: "Suggested answers are used up for
  this call. Captions and checks continue." The rules go on without a model.
- `translator` `{"state": "used_up", "message"}`: the money of its own that the translator has in this call (`translator` in the ticket) is used up
  for the first model of a line. The one that stands in for it goes on alone, until the call ends: every line after it still comes, with
  `stands_in`. When the server names no other model, nobody here translates the lines after it, and the app goes on with the translation
  that the captions bring. Each connection hears it once. An app that does not know this message leaves it out. A relay whose ticket names no such money
  never says it.
- `ticket` `{"rights", "sound"}`: what counts from now on: the newer ticket, or this one after the server took a right away.
  That right does not come back with the same ticket.
- `viewers` `{"count", "whole"}`: so many web pages follow this call ("A web page that follows a call"). While `count` is
  above 0 the app sends every message it numbers, also with the checks off. With `whole` it sends the whole call now, as
  `call.snapshot` in parts (docs/MADAD_CONTRACT.md, section 8), the newest lines first. An app that knows of no page gets
  no such message; one that comes back, or gives its record another name, hears of the pages again.
- `error` `{"code", "message"}`: `bad_message`, `bad_job` (a job over 16 KiB, with more than 200 words or 32 facts,
  or a text above 6,000 bytes),
  `bad_sound`, `not_allowed` (sound although `sound` is false: once for a ticket), `ticket_refused`. At most one a second,
  never with anything of what was sent.

### A web page that follows a call

The person of a call can read along on our website while it runs. The page only reads: it has an address and a ticket of its
own, and nothing it sends comes to the call.

```
GET https://<relay host>/v1/call/view?from=<seq>
Origin: <our website>
Authorization: Bearer <reading ticket>
```

The answer is an event stream, `text/event-stream`, for as long as the call runs:

```
id: 57
data: {"v":1,"seq":57,"type":"line.final","call":"c_…","at_ms":23900,"data":{…}}

```

- `data` is one message of the contract, on one line. `id` is its number, and says that the page has everything up to there.
  After a break the page asks again with `from` = the last `id` + 1. One that has seen no `id` yet asks without `from`.
- Without `from`, and whenever the page misses something, the whole call comes first (`call.snapshot`), as the app sends it.
  What is said meanwhile may stand between its parts. These events have no `id`; the last part has the newest number.
- After 15 seconds without a message a comment line comes, so that a page can tell silence from a cut line.
- `event: end` with `data: {"code": "…"}` is the last thing: `ended` and the other ways a call ends, `ticket_over`,
  `replaced` (a sixth page came: don't come back), `too_slow` (it did not read: come back with `from`), `not_sent` (the app
  does not send the whole call). An answer that stops without it was cut.

**The ticket** has the form of the call ticket and the same keys, with `aud` = `madad-view` and `role` = `viewer`, without
rights and without `n`. It counts only here, only for the call in `sid`, and only when `sub` and `ws` are those of the call
that runs. The stream ends with it, on the second. When the server stops the call its pages end too, and no reading ticket
from before opens it again.

**The website** is the one at the address of the server (`ECHOLEDGER_SERVER_URL`); without one nobody can read. The browser
names the website that asks in `Origin`, and any other, or none, gets 403 before anything else is looked at. Only our own
gets `Access-Control-Allow-Origin`. `OPTIONS` answers the browser's question whether the page may send its ticket.

| Status | `code` | When |
|---|---|---|
| 401 | `ticket_refused` | Every ticket that does not count, as for the app |
| 403 | `wrong_website` | Not a page of our website |
| 404 | `not_running` | The ticket is good, and this call does not run here now |
| 404 | `not_found` | Switched off |
| 405 | `only_reads` | Anything but `GET` |
| 429 | `too_many_connections` | More than 10 pages at once, then more than one a second |
| 503 | `relay_busy`, `calls_unavailable` | 1,000 pages are open here, or no key is known |

**What no page gets.** A private card keeps `id`, `check`, `level`, `title_key` and `private`, and nothing else (contract,
6.1); a card of the person's own rules (check 6, or a rule among its proof) is private also when it does not say so. A
sentence with a rule among its sources goes whole: `say.text` comes with an empty `data`, and a snapshot without `say`. Of the
deal a value goes when only a rule proves it, and with its last value the whole point; with another proof it stays, without
the rule. Whatever else names a rule goes whole. `meta` of a line (the names, times and costs of the engines) never goes. A
type that is not in the contract's section 6 comes as `hidden`, with its number and without its content, so that no page takes
the number for lost. A message without a number, as a job, never goes to a page.

### Limits of a call

| | `[calls]` | Above it |
|---|---|---|
| One side | 25 KB a second, 50 KB at once | the checks pause 10 s, the call's sound goes |
| One connection | 75 KB a second, 300 KB at once | it is read slower |
| Sound held for one call | 4 MB | the checks pause |
| Lines the checks look back at, for one call | 15 MB, 3,000 bytes and more for each: about four hours of talk | the oldest go, with their cards (`line_gone`) |
| Sound and lines held for all calls | 530 MB, enough for every call that has a place | with less than a tenth free, a call that has more than 1 MB of lines forgets its oldest. With nothing free, the checks of the call that comes last pause, until there is room again |
| Sound kept | 90 s of each side | the older goes |
| Clips cut for one call | 90 s at once, then 1.5 s a second, 8 hours in all, more than a call of 4 hours can use. With a fifth left nothing starts early any more, with a tenth only lines with a fact are heard again (`saving`) | its lines are `busy`; the checks pause with `no_money`, once; the captions go on |
| Lines heard at a time | 3 of one call, and 20 that wait | `busy` |
| Facts listened to again | 4 at a time, 40 for all calls (`[again]`), at most 8 of one line | the question comes at once |
| Money for everything but the captions | the ticket's `cents`, counted for the call and not for each ticket; a ticket without `cents` gives none. With less than a fifth left, only lines with a fact are heard again | nothing leaves that is not paid for; the checks pause with `no_money`, once; the recording and the captions go on |
| Money for listening again, inside that | 0.30 US dollars for a call, 2 for a person and 20 for all calls in 24 hours (`[again]`) | no clip leaves; the question comes at once |
| Lines translated at a time | 4 of one call, and 4 more of those with `every_line` for each model; 20 questions with those that wait | `not_here`; the live translation stays |
| Early starts | 1 at a time, 2 for a line; their clips count as clips cut | the line is heard when it is finished |
| An older line | 1 at a time, 20 s of sound, gone 10 s after its first message; its clip counts as a clip cut | `busy`, `too_long`; the question comes at once |
| Web pages | 5 of one call, 1,000 in all | the oldest of the call goes; 503 |
| What waits for the pages | 512 messages for one, 8 MB for those of a call, 64 MB for all | the page that is furthest behind goes; the call and the others go on |
| A page that does not read | 20 s, while something waits for it | it goes. Whatever waits for a page that goes is freed at once, and a connection that is still there 2 s later is cut |
| The whole call, when it was asked for | 200 KB a second, 8 MB at once, besides the 75 KB | it is read slower |
| A frame | 3,220 bytes of sound, 64 KiB of text | the connection closes with `1009` before it is read |
| A message in parts | 64 parts, and none before the last is empty | the connection closes with `1002` |

Its close codes: `4410` the call is over here: it has ended, calls were switched off, or it made room for another (don't
reconnect); `4401` the ticket is over (`ticket_refused`: get a new one and come back); `1002` not a WebSocket frame; `1008`
more than 20 records on one connection; `1009`,
`1012`, `4408` and `4409` as below.

## Close codes

| Code | Meaning |
|---|---|
| `1009` | A message above `max_message_bytes` (2 MiB) |
| `1012` | The relay is restarting: reconnect (the session resumes on the same relay, or starts fresh after a restart) |
| `4401` | The token expired (after `error token_expired`), a failed first-message `auth`, or an older token that raced a refresh |
| `4403` | The session belongs to someone else |
| `4404` | The phone's view (since 1.10.4): its session isn't running here, or isn't offered to the phone yet |
| `4408` | Nothing received for 60 s |
| `4409` | Replaced by a newer connection for the same session (or a newer phone): don't reconnect |
| `4410` | The phone's view closed (after `companion_end`): don't reconnect |

The relay never sends `1000` itself.

## Still open

1. **First render:** the plan's telemetry includes "first render", which only the app knows. Report it with the
   batched turns to the server, or add `rendered {"suggestion_id", "first_render_ms"}` (app → relay)?
2. **Second screen (L6):** done in 1.10.4 ("The phone's view": `role: "companion"`), with the phone's own
   audience `"assist-relay-companion"` since 1.10.5.
