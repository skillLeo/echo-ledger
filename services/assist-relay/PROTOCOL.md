# Live Assist relay protocol (protocol 1)

The messages between an app and the relay in `services/assist-relay`, in detail. They follow the Live Assist contract
**1.9.0-t** (docs/API_ASSIST.md), which wins where the two differ. Field names are snake_case, every error has a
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
  | 403 | `wrong_session` | The session belongs to someone else |
  | 503 | `relay_busy` | The relay holds `max_connections` sockets already: try again with backoff |
  | 429 | (from nginx) | The per-address limits in front of the relay (DEPLOY.md) |

  A failed first-message `auth` is an `error` with `fatal: true` (one of the codes above), then close `4401` (`4403`
  for `wrong_session`).
- **Pinning.** The apps pin the relay host's public key (plus a backup key) as they pin the server's, from the
  device security list, before the first connection. A mismatch refuses the connection with a clear message; recording
  is unaffected.
- **TCP_NODELAY** on the app's socket: a partial and a final sent back to back otherwise wait for an acknowledgement.
  The relay sets it on its side.
- One connection per session. A second connection with a valid token takes over; the first is closed with `4409` and
  should not reconnect.
- **Resume.** After a dropped connection the session waits 120 s (`resume_grace_secs`). A reconnect with a valid token
  for the same `sid` gets `ready` with `resumed: true`, with its context, transcript and spend. Suggestions in flight
  when the connection dropped are cancelled. A relay restart loses live sessions: the app gets `ready` with
  `resumed: false` and sends its `context_update` again.
- Frames are JSON text, one object per frame, named by `type`, each with `seq`: counted per direction and per
  connection, from 1. Binary frames get `error bad_message`. The largest message is 2 MiB; larger closes the socket
  with `1009`. Unknown fields are ignored; an unknown `type` gets `error bad_message` and the connection stays.
- The relay pings every 20 s. A connection that sends nothing (not even a pong) for 60 s is closed with `4408`.
- At most 40 messages a second, bursts of 80; the rest are dropped with `error rate_limited` (at most one a second).
- `GET /healthz` answers `200 {"status": "ok", "version": "…"}` (no token, no session data).

### The assist token

A compact JWS, HS256 only (`alg: none`, other algorithms and `crit` headers are refused), signed with the
`assist_relay` secret (during a rotation the previous secret is accepted too: DEPLOY.md). Claims: `iss`
`"echoledger"`, `aud` `"assist-relay"`, `sub` (user), `ws` (workspace), `sid` (session), `plan` (`free` | `pro` |
`ultra`; the relay checks it again for live sessions: Free allows `fast` (since 2026-12-16), Pro `fast` and `balanced`,
Ultra every mode; a Practice session, `practice: true`, gets `fast` on every plan, Free included, within its allowance),
`modes` (allowed), `models` (allowed ids: primary, fallback and upgrade models alike), `budget.seconds_left` and
`budget.cents_left` (what is left when the server mints the token; the relay counts down from the token's first
arrival), `practice`, `iat`, `exp` (`exp − iat` at most 900 s, 30 s of clock leeway), `jti`.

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
           "goals": "…", "done": "…", "not_done": "…", "to_discuss": "…", "instructions": "…"},
 "settings": {"mode": "balanced", "hint_level": "natural", "language_help": "urdu", "assist": "on", "thinking": "less",
              "answer_language": "english", "key_words": "marked"},
 "documents": [{"id": "01JD…", "title": "CV", "text": "…"}],
 "memory": "…",
 "facts": [{"id": "f1", "text": "Budget: 5,000 USD (minute 2)"}],
 "summary": "…"}
```

- `meeting_type`: `interview` | `boss` | `existing_client` | `new_client` | `general` (default). `prep` is accepted
  for `brief`.
- `settings.mode`: `fast` | `balanced` | `deep` | `max` (default `balanced`). The relay runs the most capable allowed
  mode at or below it and sends `mode_changed` when that changes. `hint_level`: `keywords` | `outline` | `full` |
  `natural` (default: the meeting type's, `natural` for every meeting type since pack 1.2.0). `natural` is the
  natural style (the card's Natural, "Humanize answers" before): what Me can say out loud as it is, starting with the
  point, 2 to 4 short sentences of 8 to 14 words, simple English with contractions, at most 45 words, 2 to 4 key words
  marked `⟦like this⟧`, no question back (but one to clarify an unclear question, or in a client or boss call to agree
  a date or a yes), no filler opener, no stock phrases, nothing the brief, the documents or the call don't say
  (missing experience is bridged: "I haven't used X in production, but I've used Y, which is similar"; a question
  outside a loaded job description starts "That's a bit outside what this role lists, but"). Since pack 1.1.1 the
  paragraph is a promise: a list, bold, a heading or "Say next:" the model still wrote is made plain sentences before
  any `token` (src/plain.rs). Every level is short: at most 35 words in all (natural 45), the
  language line left out, a first line Me can say at once. `thinking` (since pack 1.1.0): `less` (default) |
  `medium` | `more`, still accepted from older apps and told back with `thinking` (below), but **live answers never
  think** (since contract 1.9.0-t): every level sends the model's plain options (Haiku and Sonnet with thinking off at
  effort low, Opus at effort low, gpt-oss at its lowest reasoning effort), with no more time to the first word and no
  more output. Each kind of answer writes at most so many tokens (relay.toml `[answers]`): an answer, help now and the
  one-sentence rewrites 120, Shorter 120, More detail 350, Go deeper 900, Explain in Urdu 200; 80 more when language
  help is on, 60 more for a Roman Urdu answer. `language_help`: `off` (default) | `urdu` | `roman_urdu` | `arabic`. `assist`:
  `on` (default) | `paused` (no automatic suggestions; help now and the rewrites still work; the transcript continues).
  `answer_language` (since 1.9.0-t): `english` (default; `en`) | `roman_urdu` | `urdu` (`ur`) | `arabic` (`ar`): the
  language of the whole answer, the rewrites too, with tech words in English (Explain in Urdu stays its own helper).
  `key_words` (since 1.9.0-t): `plain` (default) | `marked`. With `marked` the key words reach the app as
  `⟦key words⟧` in the `token` text, for the card to tint them; with `plain` (every app before 1.9.0-t) the relay
  takes the marks out as the words stream, so an older card reads plain sentences. `suggestion_end` lists the key
  words either way.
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
and Max the mode's own model; with no stronger model allowed, the mode's model with Go deeper's room. A model held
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

### `cancel`

`{"type": "cancel", "seq": 12}` or with `"suggestion_id"`: stops that suggestion (all shown ones when absent); each
ends with `suggestion_end` `cancelled`. The provider request is closed, so it stops costing.

### `token_refresh`

`{"type": "token_refresh", "seq": 13, "token": "<new assist token>"}`, before `expires_at` (apps refresh 2 minutes
early). The new token must name the same session and user and not be older than the newest one used. Success:
`token_refreshed`, possibly followed by `mode_changed`; the new token's plan, modes, models and budget apply at once.
Failure: `error token_refresh_rejected` (`retry: false`, `fatal: false`, `in_reply_to` the refresh's `seq`); the old
token stays valid until it expires.

### `practice_next` (practice sessions)

`{"type": "practice_next", "seq": 14}`: in a session whose token has `practice: true`, the next practice question.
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
              "first_words_ms": {"less": 800, "medium": 1500, "more": 3000, "measured": false}}}
```

`mode` is `fast` | `balanced` | `deep` | `max` | `captions_only`. `allowed_modes` lists the most capable first.
`requested_mode` is `balanced` until `context_update.settings.mode` says otherwise. Since 1.9.0-t, `rewrites` lists
the rewrite messages this relay takes (`["regenerate", "shorter", "detailed", "deeper", "formal", "simpler",
"humanize", "translate"]`) and `key_words: true` says it marks key words for an app that asks.

### `token_refreshed`

`{"type": "token_refreshed", "seq": 20, "expires_at": "2026-11-16T09:30:00+00:00"}`

### `suggestion_start`

```json
{"type": "suggestion_start", "seq": 21, "suggestion_id": "1f3a-7", "turn_id": "o-12", "kind": "answer",
 "mode": "balanced", "model": "claude-haiku-5-5", "speculative": true, "draft": true, "replaces": null}
```

- `kind`: `answer` (the other person's words) | `help_now` | `regenerate` | `shorter` | `formal` | `detailed` |
  `deeper` | `simpler` | `humanize` | `translate` | `upgrade`.
- `speculative`: started on a partial, before the end of the turn.
- `draft`: Balanced also sent this hard question to the upgrade model; an `upgrade` may replace it.
- `replaces`: the suggestion this one takes the place of on the card (a rewrite, an upgrade, or the fallback model
  after a broken answer; see below). A fallback keeps the `kind` of what it replaces and is recognised by `replaces`.
- Every `suggestion_start` is followed by exactly one of `suggestion_end`, `skip` or `error` with its
  `suggestion_id`.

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
- Since 1.9.0-t, a suggestion that ends `done` (an upgrade too) also carries the answer as a whole: `text`, its words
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

### `practice_question` and `practice_done`

```json
{"type": "practice_question", "seq": 40, "question_id": "pq-1f3a-9", "turn_id": "q-1", "index": 1, "total": 8,
 "text": "Tell me about a project you are proud of, and what your part in it was?"}
{"type": "practice_done", "seq": 90, "asked": 8}
```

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
| `provider_unavailable`, `provider_timeout` | The model failed, after the fallback model if any | yes | Show the message; help now may work |
| `model_declined` | The model declined, after the fallback model if any | no | Show the message |
| `not_practice` | `practice_next` in a live session | no | Nothing |
| `practice_busy` | `practice_next` while the last question is still being written | yes | Wait for `practice_question` |
| `token_refresh_rejected` | `token_refresh` with a bad, expired, older or other token | no | Get a new token from the server |
| `token_expired` (fatal) | The token expired without a refresh | yes | Reconnect with a new token; the session resumes |
| `token_missing`, `token_invalid`, `wrong_session` (fatal) | A failed first-message `auth` | no | Get a new token |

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
- **Balanced upgrade:** a hard question (14+ words, or "why", "explain", "walk me through"…) also goes to the upgrade
  model. When it finishes, it replaces the draft (`kind: upgrade`, `replaces: <draft id>`, the whole text in one
  `token`) unless I spoke after the question, the draft was a `SKIP`, or the draft is gone.

## When a model fails

Each mode has a primary model and a fallback model, usually at another provider (Fast: Claude Haiku 5.5, then
gpt-oss-120b on Groq).

- **Busy providers** (429, 5xx, 529) are tried again at most twice, quickly (100 ms, then 200 ms), and only while
  the provider's `retry-after` fits in a second. Otherwise the error is handed back at once, so the fallback model
  can answer within the latency budget.
- **Before anything is shown** (an error, a refusal, a dropped connection, or no first token within the model's
  first-token timeout), the same suggestion goes to the fallback model; the app sees one suggestion whose
  `suggestion_end.model` is the fallback. The abandoned attempt's usage (an estimate when the provider sent none) is
  in that suggestion's `usage`, marked `estimated`; a request the provider turned away unprocessed (rate limited, no
  key) costs nothing.
- **Refusals are never shown** from models with safety classifiers (Sonnet 5.5 and Opus 5.5, `hold_until_complete`
  in the model catalog): their answer is held until the stream ends, so a refusal there is a failure before anything
  is shown. A streamed model (Haiku 5.5, gpt-oss) that refuses after words reached the card: the relay ends that
  suggestion **at once**, at the refusal event (Anthropic's `message_delta` with `stop_reason: "refusal"`, Chat
  Completions' `finish_reason: "content_filter"`), with `suggestion_end` `status: superseded`. The app clears its text
  from the card at that moment, before the fallback's first token. Then the fallback starts as below.
- **After words reached the card** (a dropped connection or a refusal mid-answer), the suggestion ends `superseded`
  and the fallback model answers the same request as a new suggestion with `replaces` set to it, timed from the same
  end of turn. The app replaces the card's text. A Balanced draft's upgrade carries over: the fallback's answer is the
  new draft (`draft: true`), and the upgrade replaces it under the usual rule (not after I spoke, not a `SKIP`).
- Without a fallback (or when it fails too), the suggestion ends with an `error` (`retry: true` except for
  `model_declined` and `provider_not_configured`).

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

## Close codes

| Code | Meaning |
|---|---|
| `1009` | A message above `max_message_bytes` (2 MiB) |
| `1012` | The relay is restarting: reconnect (the session resumes on the same relay, or starts fresh after a restart) |
| `4401` | The token expired (after `error token_expired`), a failed first-message `auth`, or an older token that raced a refresh |
| `4403` | The session belongs to someone else |
| `4408` | Nothing received for 60 s |
| `4409` | Replaced by a newer connection for the same session: don't reconnect |

The relay never sends `1000` itself.

## Still open

1. **First render:** the plan's telemetry includes "first render", which only the app knows. Report it with the
   batched turns to the server, or add `rendered {"suggestion_id", "first_render_ms"}` (app → relay)?
2. **Second screen (L6):** a linked phone is a second connection to the same session that only receives. That needs
   a viewer role in the token, since today a second connection takes over (`4409`).
