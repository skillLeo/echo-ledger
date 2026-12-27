# Paid AI features: off switches and budget stops

Every feature that costs money per use (an AI model or a speech engine), how to turn it off at once, and what stops it
on its own when a budget runs out. Use it when costs jump (docs/runbooks/INCIDENT.md), before launch, and when a
provider has an outage or a price change.

All switches are in the admin console. A switch is read each time a new paid action starts: turning one off stops new
work at once, and what is already on its way finishes (at most one answer, one transcript or one live session). Nothing
needs a deploy or a restart.

## The fastest stops

| Situation | Do this |
|---|---|
| One feature costs far too much | Admin › Settings › Storage › Monthly limit › **Turn off now**: tick the feature, Save. For the features with their own switch, use the switch in the table below. |
| Everything AI costs too much this month | Admin › Settings › Storage › Monthly limit › **AI stops at**: lower it (for example 50%). The AI features pause for everyone; recording and transcription go on. |
| All paid work must stop now | Set **Monthly limit (US$)** to what is already spent. Then remove the provider key in Admin › API Credentials, or turn it off in the provider's dashboard. |
| One account causes it | Admin › Server usage: find the account, then Suspend it in Admin › Customers. |

## Every paid feature

| Feature | Off switch | Budget stops | What people see while it is stopped |
|---|---|---|---|
| **Call Assistant**: live suggestions, Practice, Ask about a call, Get ready, Go deeper, call reports | Admin › Interface flags › `live_assist` (off, or only some people). Every assist route on the server checks it, token refreshes included. | The plan's assist minutes and US$ a month, and Practice's own (Admin › Plans); Go deeper units and Get ready count per plan; **AI stops at** (a refreshed relay token then has nothing to spend). | The assistant is not offered. A running call keeps its captions; the relay token runs out within 15 minutes. At a budget stop: the plan's limit message, or "Live Assist is paused for now". |
| **Screen help** (pictures of a window during a call) | Admin › Interface flags › `ca_screen_help`. Since contract 2.0.0-bv the relay token carries no screen help and no looks while it is off. | The plan's looks a month (Admin › Plans: Free 5, Pro 60, Business 200); the plan's `screen_help` feature; **AI stops at** (looks become 0). | Screen help is not offered. At a stop: the looks meter shows 0 left. |
| **Ask and project AI**: Ask, notes, the brief, memory, suggested fixes, reading PDFs | **Turn off now** › Project AI | **AI budget for projects (US$ a month)** per workspace (Settings › Recording › Engine per language) and the plan's AI credits; **AI stops at**; no AI key: nothing runs. | "AI is turned off for now. Try again later." (`403 turned_off`) |
| **Summaries: views** (Roman Urdu, translations and the other views of a transcript) | **Turn off now** › Views | **Views budget per workspace (US$ a month)** and **Longest transcript for views** (Settings › Recording › Engine per language); **AI stops at**. | "Views are turned off for now. Try again later." The transcript itself is always there. |
| **Summaries: automatic titles** | **Turn off now** › Automatic titles | **AI stops at** | A recording is titled with its first words. Nothing is shown as an error. |
| **Summaries: screen descriptions** (screens shared in a recording) | Settings › Recording › Screen moments › **Describe screens** | **Screens described per workspace (a month)**; **AI stops at**. | The screen keeps the text the device read on it. |
| **Translation: Live Translate** (game and watch) | **Turn off now** › Live Translate | **Monthly Live Translate budget (US$)** per workspace (Settings › Game translate); the plan's `live_translate` feature; **Live sessions open per person**; each key lasts at most 10 minutes; the server's **Monthly limit (US$)**, which counts its cost (not its minutes); **AI stops at**. | "Live Translate is turned off for now. Try again later." (`403 turned_off`). At AI stops at: "Live Translate is paused for now" (`403 budget_exceeded`, `reason: ai_paused`); phones show "Live Translate's budget for this month is used up." |
| **Transcription**: final transcripts, retries, re-transcribes, voice notes | **Turn off now** › Transcription | **Monthly limit (minutes)** and **(US$)** for the whole server, counting transcripts on their way; the plan's minutes a month. | The recording waits in Failed uploads: "Transcription is turned off for now". The audio is kept; Retry once it is back on. |
| **Second-engine checks** (unsure lines, short notes, projects) | **Turn off now** › Transcription stops them too. Each also has its own switch in Settings › Recording › Engine per language: **Double-check unsure lines with a second engine**, **Double-check short notes**, **Always double-check recordings filed under a project**. | As transcription. | Nothing: the first engine's transcript stays. |
| **Live captions** | Settings › Captions › **Live caption channels**: Off | **Monthly limit** (minutes and US$); the plan's minutes; **Live sessions open per person**; a session lasts at most what the month has left. | Captions are not offered; recording goes on. At the limit: "Monthly transcription limit reached". |
| **Dictation** | **Turn off now** › Dictation | **Monthly limit** (minutes and US$); the plan's minutes; **Live sessions open per person**. | "Dictation is turned off for now. Try again later." (`403 turned_off`) |

**Turn off now** is in Admin › Settings › Storage › Monthly limit. It is meant for an emergency or a provider problem,
not as a plan setting: it applies to everyone on the server. Turning a feature off is instant; turning it back on asks
**Confirm it's you**, as raising a spend limit does.

Every other switch and limit on this page asks **Confirm it's you** both ways, so have your authenticator app at hand. One
code is enough for all of them for 10 minutes.

## The AI provider refuses our account

No credit left at Anthropic, or its spend limit is reached: the server sees the refusal itself. One request finds out,
then nothing is sent for 5 minutes, then one request tries again. The Dashboard and Settings show one banner, "The AI is
paused: …", with what to do, and the log has one warning for each pause ("The AI company takes
no request of our account"). People read that views,
suggestions, Practice, Get ready or project AI are paused for now and that their recording is safe. Recording, uploads,
transcripts and captions go on. After the credit is bought or the limit raised, everything works again by itself within
5 minutes; reports that came without the AI's part get it within the hour.

## What is never stopped by these switches

- **Recording and uploads.** They cost storage, not AI. Storage has its own limits per plan.
- **A person's own Groq key.** A transcript made with it costs the server nothing, so Turn off now › Transcription does
  not stop it. The person's key, the person's cost.
- **Work already on its way.** An answer being written, a transcript already sent to an engine, or a live session
  already open finishes. A live session's token lasts at most 15 minutes (Call Assistant) or what the month has left
  (captions, dictation); a Live Translate key at most 10 minutes.

## Known gaps

- **The apps show a generic line for `turned_off`** until their next release names it. The transcript's message already
  says the right words, and the console shows them.

## Checking that a switch works

1. Turn the feature off.
2. Try it once from the console or a test account: it must be refused with the message above.
3. Admin › Server usage: no new cost for that feature after the time you turned it off (allow for work that was on its way).
4. Turn it back on and try once more.
