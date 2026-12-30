# Madad: put it on the live server, open it for one person, open it for more, close it

Madad is everything a call gets besides its recording and today's captions: the translation under each line, the second
ear with its red line, the checks with their proof, What to say, People & projects. This page is the whole order for the
live server. The steps of an ordinary release stay where they are: [LAUNCH_DAY.md](LAUNCH_DAY.md) (relay, then web),
[ROLLBACK.md](ROLLBACK.md) (the way back), `services/assist-relay/DEPLOY.md` and `web/DEPLOY.md`.

`<server>` is the console and website, `<relay host>` the relay. No key stands on this page, and none is ever typed into
a command here: keys are pasted in the admin pages only.

**Nothing on this page stops or deletes a recording that runs.** With every switch off, and also when Madad is closed in
the middle of a call, the recording and today's captions go on.

**One switch changes how a recording starts: `md_window`.** While it is on for a person, each recording of a call in their
computer app begins only after somebody pressed "Everybody said yes" in the call window, also one that the app starts by
itself. If nobody presses, nothing is recorded. That is meant: nobody is recorded without a yes. So tell the person before
step 8 of section 4. It begins with that step, not with step 9, and "AI in calls: off" does not end it: take the account
out of `md_window`, or shut the door (section 5).

## 1. What still keeps it shut, whatever is switched on

Look at these first. They are lines of `web/config/madad.php`, so each needs a release: no admin page can change them. Once
the door is open (section 4), Admin › Engines for calls shows them under each company.

| Company | What it does in a call | What is open | Line |
|---|---|---|---|
| Anthropic | checks, What to say, reading after the call | nothing: the privacy page says how long it keeps what it gets. **The release with that sentence has to be the one that is live** | none |
| Groq | nothing any more: OpenAI has its place | it stays closed. Its paid plan hears 10 lines a minute and 100 a day for all customers together, which one call of ten minutes uses up. With a higher limit in writing it could come back: its place in the relay's `[ears.row]`, its name in the two rights, its new numbers in `MA-14a.limits`, and its line in `to_do` gone | `engines_not_allowed`, the rights, `to_do`, `[ears.row]` |
| Microsoft (`mai-2.5`, the first in the relay's list) | second ear | nobody has written down yet whether it trains on what it gets (`trains` is empty in its own print), so its row is not complete. Then a key for calls with its place | `web/resources/madad/engines.jsonl` |
| Soniox | the translated captions, and it can hear a finished recording | its data processing terms have to be accepted in its console. **The translated captions do not wait for this line:** they run without it as soon as they are switched on (`FirstEar`). So accept the terms before section 4 | `to_do`, `soniox` |
| AssemblyAI, OpenAI, Gemini, ElevenLabs, EchoNova, Munsit | second ear | closed until everything in their `to_do` is done; then also out of `MA-04d.engines_not_allowed`. ElevenLabs also needs Settings, "ElevenLabs may hear customers", which is off | `engines_not_allowed` |

**AssemblyAI as the second ear** is built in and shut: the relay asks it before OpenAI, and the two rights name it. It opens for
everybody at once, so only in this order:

1. The account is paid, and training is switched off there.
2. One release: the privacy page gets its sentence under "How long these companies keep it" (the text is agreed, and true only
   from step 1 on), and "Live audio" no longer sends the reader to its own training rules. In the same release its two points in
   `to_do` and its name in `engines_not_allowed` go.
3. The relay's settings file is a copy (section 4, step 1), and a copy from before this version does not name AssemblyAI in
   `[ears.row]`: then everything is on, and it still hears nothing. Make the copy again and restart the relay in a quiet minute.
4. Its key in Keys for calls (a key of its own), and in Admin › Engines for calls the day training was switched off and its row on.

Taking back that day shuts it: the relay asks every 15 seconds, and when the website is silent it forgets the old answer after 60.

**OpenAI as the third ear** (`gpt-transcribe`) is built in and shut: the relay asks it when AssemblyAI is late, and in a
doubt. **While Microsoft and AssemblyAI are shut it hears every line of the other side, and those of our user in which something can
hurt.** So it opens behind AssemblyAI, or the privacy page says that it can hear every sentence. It costs 0.27 US dollars an hour of
sound, and that is in the money of the call. It opens for everybody at once too, so only in this order. What we know of it:

- **Urdu in Hindi letters.** On 28 December 2026 it heard 877 short pieces of real speakers. Where it answered it was as good as Whisper
  or better in numbers, dates, names and "not". But 25 of 227 pieces of Urdu readers came back in Hindi letters, although Urdu was asked
  for, and a line in the request that asked for Urdu letters changed none of them. The relay takes that as no answer, without a fault of
  the company: the line is asked further, and while no other company is open it is "not checked".
  Writing such an answer in Urdu letters ourselves and letting it vote was built, and taken out again before the opening: a number, a
  "not" or half a number that both ears lose could look sure.
- **The time.** Its middle answer took 0.7 to 1.05 seconds, so in the usual case the amber card comes 0.1 to 0.5 seconds later than it did
  with Groq. The owner said yes to that on 28 December 2026. In the slowest 5 of 100 Arabic answers it comes 0.65 seconds later (2.92
  against 2.27 seconds). Until the answer is there the number is grey, never clear.

1. In OpenAI's console: sharing with OpenAI is off for our organisation, so nothing is used for training. **Our server cannot use a
   project made for Europe yet:** Keys for calls has no place to choose for OpenAI (`EngineKeys::COMPANIES`), so every key goes to
   the usual address, and that one promises no country. A project in Europe needs a release of its own first, with the place, and with
   the 10 in 100 more that it costs, which the money of a call does not count today.
2. One release: the privacy page names OpenAI for sound, with the countries, and says Europe only after that release. In the same release `on_our_page` of its row
   (`web/resources/madad/engines.jsonl` and `services/madad-engines`) becomes true, and its points in `to_do` and its name in
   `engines_not_allowed` go.
3. The copy of the relay's settings again, as above: an older copy still has Groq in the third place and OpenAI behind it or not
   at all. That lets nobody in at Groq, because the website gives the relay no key of a closed company.
4. A key of its own in Keys for calls, and its row on.

Its model that decides a doubt (`gpt-6.3-astra`) is another matter: OpenAI may keep what it gets for up to 30 days. It has a row of
its own, which stays off until the privacy page says that too.

What follows from it, for the person Madad is open for:

- **No second ear is open, so there is no red line.** No number of the call is compared with a second hearing.
- Checks and What to say need Anthropic's key in Keys for calls and one of its models switched on. Also the checks that ask no
  model need it, because the ticket of a call has no `checks` in it without one (`CallRights::withEngine`). With no engine
  and no model open a call gets no ticket at all (`503`, "not set up"), and only the translated captions are left.
- One company cannot be opened for one account only. The relay gets one list of engines for all calls, and the ticket of a
  call names no company.
- The translated captions need neither of them. They come from Soniox and need its key and room at Soniox.
- `MA-06a.open_streams` is 48: **24 translated calls at the same time, for everybody together.** It is under half of the 100
  streams that Soniox gives our account since 28 December 2026.

## 2. Before the day

| What | Where | How one sees it is done |
|---|---|---|
| The release commit is green: web, MariaDB, relay, crates | GitHub | all runs of that commit |
| The number of new migrations | `git diff --name-only --diff-filter=A <live commit> <release> -- web/database/migrations` (on the server `php artisan migrate:status --pending` lists them only once the new code is in place, before `migrate`) | written down; from `321ab7c5f` (the live website on 29 December) to version 102 there are 13 |
| The person's account is on Pro, Business or the trial | Admin › Customers | the plan's name; the feature is `call_translate`, which the migration `2027_02_11_000001` gives to these plans |
| A database backup, made on the day, and its size looked at | `services/assist-relay/DEPLOY.md`, step 2 of section 12 | the file with its size |
| The relay's release now, for the way back | `readlink /opt/assist-relay/current` | written down |
| What Admin says today (the list below) | Admin › Settings, Admin › Plans, the price page | written down, to compare after the release |
| "Last changed" on the privacy page and on the terms | `web/resources/views/legal/privacy.blade.php` (`$text`) and `terms.blade.php`, in the release commit | both are the day it goes live |

The 13 migrations (`2027_03_20_000002` to `2027_03_30_000001`) only add. No recording, transcript or account that is
there changes, and nothing is removed.

| Migration | What it adds | Used while Madad is shut |
|---|---|---|
| `2027_03_20_000002` | a table: what a person said about a page after a call | no |
| `2027_03_21_000001` | three tables: signing an agreement, its codes and its signatures | no |
| `2027_03_22_000001` | a table: the PDF of a signed agreement | no |
| `2027_03_23_000001` | `workspaces.is_test`, off for every workspace | yes: the admin's numbers leave out a test workspace |
| `2027_03_23_000002` | `clients.spoken_to_as`, empty | no |
| `2027_03_24_000001` | `users.adult_confirmed_at`, empty for every account that is there | yes: sign-up writes it |
| `2027_03_25_000001` | `users.spoken_to_as`, empty | no |
| `2027_03_26_000001` | `plans.pages_a_month` (empty: no limit) and a table of the pages made | no |
| `2027_03_26_000002` | five times on that table | no |
| `2027_03_27_000001` | `client_keyterms.added_in_call_at`, empty | no |
| `2027_03_28_000001` | `client_agreements.left_call`, empty | yes: **filing a recording under a client asks for it** |
| `2027_03_29_000001` | `madad_calls.langs`, empty | no |
| `2027_03_30_000001` | `madad_calls.translator_cents`, empty | no |

So the new code must never answer before the migrations ran: filing a recording and sign-up would fail. The site is down
for the swap of the code and the migrations. Keep it under a minute, in a quiet hour: the relay asks the website every 15
seconds.

**What to look at in Admin.** The live website of 29 December has only "Groq plan" of the switches below: write that one
and the plans' sentences down before the day. The other switches appear with this release, and each has to be off.

| Where | Has to be | Why |
|---|---|---|
| Settings, "ElevenLabs may hear customers" (new) | off | nothing of a customer goes to ElevenLabs |
| Settings, "Move on before a speech engine is full" (new) | off | on, this server can give a new live session another engine or refuse it, also for the apps customers have today |
| Settings, "Urdu chosen: Soniox hears live captions first" and the same for Arabic (new) | Off | on, live captions of those languages change their way for customers |
| Settings, "Write “riyals” where an engine wrote “reals”" (new) | Off | on, it changes finished English transcripts |
| Settings, "Groq plan" | the plan that our account at Groq has, as before the release | the server paces itself by it; more goes to the paid engines when it says too little |
| The price page and Admin › Plans | each plan's sentence still reads well | the release changes these sentences: with no premium engine switched on, the words "premium engines" leave the sentences and the lists |

**Four settings of the website stay unset** (no line in its `.env`, or an empty one):

| Setting | What it would do |
|---|---|
| `MADAD_OPEN` | opens the door: Madad's addresses and pages answer. Unset, every one of them is a 404 |
| `MADAD_ALL_ON` | only for the owner's own trial server: it gives tickets to a relay that shows cards no customer may see |
| `ECHOLEDGER_SONIOX_STREAMS_AT_MOST` | only for a test server: live streams at Soniox are then always counted and capped at this number, whatever Admin says |
| `DOUBLE_CHECK_ASSEMBLYAI` | AssemblyAI in Europe hears the unsure lines that Groq has no room for, when Soniox wrote the text |

## 3. Put it there, everything off

The relay first, then the website, never the other way round. A relay from before 27 December 2026 asks Claude Haiku first for a doubtful
line, and this website no longer allows it that model: between the two steps a doubtful line would keep the translation of the live engine.
On the way back it is the website first, then the relay.

1. **Relay** (`services/assist-relay/DEPLOY.md`, section 4): build and install the release, note the old one.
   - nginx: the four places `/v1/call`, `/v1/call/view`, `/v1/madad/try` and `/healthz` as in section 6, with the two zones
     `relay_try_conn` and `relay_try`. Without `/v1/call` no call is checked, without `/v1/call/view` the page of the
     website that follows a call stays empty, and without `/v1/madad/try` "Try a sentence" fails for everybody. Then
     `sudo nginx -t` and a reload. (On 29 December the live nginx has all four places and both zones already.)
   - Leave `[calls] enabled = false`. Restart, then the health checks of section 12.
2. **Web** (`web/DEPLOY.md`, "Updating"): the code with `public/build`, `vendor/` when `composer.lock` changed, backup, down,
   swap, migrate, optimize, up. **Code, then all 13 migrations, then up, in one go:** the site and the workers answer only
   after the migrations. None of the four settings of section 2 is set: every address of Madad answers 404 and no page of
   it is in the menu.
3. **While the door is still shut**, once more: `php artisan config:cache && php artisan route:cache`, then
   `php artisan queue:restart`. A worker that began before the swap ends and the next one has the new code.
4. **Admin:** the list of section 2 again, line by line.
5. **Look:** preflight says Ready, one ordinary recording each in English, Urdu and Arabic is made with the test account
   and gets its transcript and its second hearing, the relay's journal shows `providers_fetched`. A second account sees
   nothing of Madad, and `/api/madad/projects` answers 404. Leave it like this until somebody wants to try it.

**The way back:** the website first, then the relay (`docs/runbooks/ROLLBACK.md`, `services/assist-relay/DEPLOY.md`). The
older code knows none of the 13 new things.

## 4. Open it for one person

In this order. Each step is off again by its opposite.

| # | Step | Where | How one sees it |
|---|---|---|---|
| 1 | The relay takes the sound of calls: a settings file named by `RELAY_CONFIG` in `/etc/assist-relay/relay.env`, a copy of `config/relay.toml` with `enabled = true` under `[calls]`; restart in a quiet minute. The website does not switch this. The relay reads this file as its own user, so `runuser -u assist-relay -- test -r <the file>` has to work before the restart | relay | `/v1/call` answers `calls_unavailable`, no longer `not_found`. `/healthz` lists `call` only when the relay also has the key of step 4: it asks for it every 30 seconds |
| 2 | The door: `MADAD_OPEN=true` in the website's settings, and nothing about papers: they stay off as long as nobody writes `MADAD_PAPERS=true`. Then `php artisan config:cache && php artisan route:cache && php artisan queue:restart`. Look first that `web/config/madad.php` knows `MADAD_PAPERS`: a version without it reads papers as soon as the door is open, and only the step "after_call" in AI in calls stops that, together with the facts of finished calls | web | Admin › System has Engines for calls, Keys for calls and AI in calls |
| 3 | The worker that reads finished calls. On shared hosting the cron starts it by itself while the door is open; on a VPS add its program (docs/DEPLOY_VPS.md). One is enough for one person; **two before pages after a call are switched on for customers** | web | preflight, "Queue workers", names `madad-reading` |
| 4 | The key that signs the calls' tickets | Admin › API Credentials, the button "New key for calls" (it is there once the door is open) | the page says when it was made; `/healthz` of the relay lists `call` in `features` |
| 5 | The companies' keys: **Soniox** (API Credentials; the translated captions use the one that is there), **Anthropic** and the company of the second ear (Keys for calls; a key of its own, never the one of the transcripts) | Admin | "saved", with the day and the last four letters |
| 6 | The engines: only rows in which nothing is missing (section 1) | Admin › Engines for calls | the row says it is on |
| 7 | What a call may ask a model, with the names on that page. **On:** Translation of a line, First look, Answer to a question, What did I miss?, Keeping the cache warm, Reading a finished call or a document. **Off:** What to say (`sentence`) and Short reply (`short_reply`): no model writes a sentence at a card, our own ready ones come. "Answer to a question" asks and costs nothing while answers from the web are off in the relay, but without it the window takes away "Say it another way", the question field and "What did I miss?". Second look and Before the call stay as they are, off | Admin › AI in calls | the six rows on, each with its limits, the others off. In a call a card has a sentence, and "What did I miss?" is there |
| 8 | The switches, **for this one account only: put its id into the list, "everyone" stays off and the percentage stays 0** | Admin › Interface flags: `gt_captions`, `gt_doubt`, `md_window`, `md_ear2`, `md_check`, `md_agreed`, `md_people` | the list holds one account. The computer app reads its switches when it starts and then every minute, the phone each time it is opened: then **People** stands in the place of Projects in its rail, and `GET /api/config` of this account has six of the seven names in `ui_flags`, each as `true` (`md_ear2` is never told to an app). **From now on each recording of a call on this account's computer waits for "Everybody said yes"** (the top of this page). A second account that is in no list still sees Projects, and its answer has none of the names. Look with it on another device: a phone keeps the switches of the account before until its first own answer has come |
| 9 | Last: the one switch for all of Madad in calls | Admin › AI in calls, first row | on, with who did it and when |

The five languages under that first row stay closed: they are for customers, and a super admin and the test accounts have every
language without them. An account in the list of step 8 that is neither counts as a customer. Its calls have today's captions, and
its window says that the language is not ready yet, until the language is open (section 6).

**The kinds of warning that are not good enough yet** are off by themselves, no hand is needed: a check that found fewer than 90 of 100
problems in our test talks, or was never counted (`MX-43` in `web/config/madad.php`; the share stands on Admin › Usage › Checks: how often
are they wrong?). Whoever has to see them with the word "test" on each card goes into the list of the flag `madad_trial`, one by one. It has
no "everyone".

**The owner's trial relay is another one.** A relay built with `MADAD_ALL_ON` shows cards that are not for customers. It says `trial_relay`
in its first log line and lists `trial` in `/healthz`, and the website gives no ticket for it. The relay of this page must list no `trial`.
Only the server of the trial has `MADAD_ALL_ON=true` in its own settings, never the live one.

`md_page` (the page after a call), `gt_voice` and `gt_read_only` stay off. `md_ear2_me` (the second ear hears every line of the user's
own side) stays off until the owner has said yes to the text of the privacy page about it. Off again, a call that runs is back to
today's way within a minute. `md_every_line` (a model translates every finished line) stays off too, and does nothing while
`MADAD_TRANSLATES` names no model. On the owner's trial server, where it names some, the switch has to be on for his account: since
this release the translated captions alone no longer give it.

**Then look with a second account that is in no list:** nothing of Madad is in its menu, its call is recorded with today's
captions, and `/api/madad/projects` answers 404. If it sees anything of Madad, do step 9 backwards at once.

The app: the released EchoLedger 2.3.0 has nothing of Madad in it. It needs the build of the joined version.

## 5. Close it in one minute

| | What | It takes |
|---|---|---|
| 1 | **Admin › AI in calls, first row: off, Save.** For everybody, at once: no new ticket, no question to a model, the running calls lose their checks. Recording and today's captions go on. A translated stream that runs ends by itself, after 15 minutes at the latest. An account in `md_window` is still asked for everybody's yes before a call is recorded, until row 2 or 3 | one click; running calls within a minute |
| 1b | **Only one language:** the same page, the languages under the first row: off, Save. For customers only. A call that runs in it loses its checks within a minute. Its translated streams end too: in this app at the same moment, in an older app and on the phone by themselves, after 15 minutes at the latest. Recording and today's captions go on. A finished call in it is not read for its file and gets no page: the app says that this language is not ready, nothing is paid, and the call is read in the night after the language is opened. What was read before stays | one click |
| 2 | For one account: take it out of the lists in Interface flags, `md_window` too. Its calls are recorded without the question again | the computer app sees it within a minute, the phone when it is opened again |
| 3 | The whole door: `MADAD_OPEN=false`, then `config:cache` and `route:cache` | every address of Madad answers 404 |
| 4 | The code before this release: [ROLLBACK.md](ROLLBACK.md), web first, then relay, with the number of migrations written down in section 2. **Take the line `RELAY_CONFIG` out of `relay.env` before the relay goes back:** a relay from before Madad does not know `[calls]` and does not start with that file, and then the Call Assistant is down too. **What people saved in People & projects is gone after it:** the tables go with the migrations. So first 1 to 3, which lose nothing | about as long as the release |

## 6. Open it for customers

Not the same as section 4 with "everyone". Before it, all of this is true:

- One second ear is open (section 1).
- 24 translated calls at the same moment are enough: the next one gets no translation. For more, Soniox gives the account more
  streams, and `MA-14a.limits.soniox.streams` and `MA-06a.open_streams` are raised together.
- The company of the second ear allows more than 10 lines a minute and 100 a day.
- Two workers read finished calls.
- What a person's month may cost is what the owner decided (`MA-04d`).
- `madad_trial` holds only people of ours, and `/healthz` of the relay lists no `trial`.
- Who translates the lines is set up as in the part below, or it stays `soniox`.

Then open the languages that are good enough, each one alone: Admin › AI in calls, under the first row. All five are closed until
the owner opens them there. English needs only "English". A call in Arabic or Urdu may turn to English at any moment, so it needs
its own row and the one "with English". A call whose languages nobody has named needs all five. **On the phone every call of a
customer needs all five:** nobody listens for the language there, so nobody would notice when a call goes on in a closed one.

**What "English" alone gives a customer:** Madad in calls on the computer that are set to English, by the settings or by "Languages" in
the call's window, for somebody who also reads English. Not in a call on Auto, which is how every account begins, and not for
somebody who reads Arabic or Urdu in an English call: today's captions do not name the language of a line, so nobody learns what is
spoken there. The same holds for a call that is set to English while its captions are not translated, because the engine has no room
or somebody switched them off: it could go on in Urdu unnoticed, so it has no checks until translated captions hear it again. The
window then says that there is no translation and there are no checks in this call yet. Nothing closed is ever given.

Then the same seven switches, and `md_every_line` as the eighth when a model translates the lines (below): first a list of a few accounts
for a day, then a percentage, then everyone. Look at Admin ›
Usage, "Checks: how often are they wrong?", and at the cost of a call, before each step.

**Who translates the lines of customers** (decided on 28 December 2026): Claude Sonnet every line from Arabic and from Urdu, GPT-6 Luna
every line from English. Luna also stands in for Sonnet where that one is late. In the settings of the website, with the quotes, because there are spaces in it:

```
MADAD_TRANSLATES="gpt-6-luna; ar-en ar-ur ur-ar ur-en=claude-sonnet-5-6,gpt-6-luna"
```

**This line alone changes nothing for customers, and it opens nothing.** What we ship stays `soniox`. Before the line does anything:

1. The privacy page names OpenAI and Anthropic for the lines of a call, and `privacy_page` of `gpt-6-luna` (`MX-59` in
   `web/config/madad.php`) is `true` in the same release.
2. The switch `md_every_line` (Admin › Interface flags) is on for these people. It is off for everybody by itself and goes by the person. The
   relay has no switch of its own for it: every build translates the lines of a call whose ticket has the right `every_line`. So turn it on last,
   when all the rest here is true. **No phone gets that right, also not the phone of somebody who has the switch:** its app cannot say yet that a
   translation has changed, nor that a simpler translator goes on. Its calls keep the translation of Soniox until the phone has both
   (`EveryLine::isShownOn` in `web/app/Services/Madad`).
3. Both companies have their key in Keys for calls, and both models are on in Admin › Engines for calls.
4. The money of the translator is its own, beside the 150 US cents of the call (decided on 28 December 2026): `MADAD_TRANSLATES_CENTS` is 60 when it
   is not set, for a whole call, and `MADAD_TRANSLATES_CENTS_AR_UR` is 120, for a call between Arabic and Urdu, where both sides go to Sonnet. An
   hour of talk that all goes to Sonnet takes about 110. The limit of the person's month stays, and both count in it. When the money is over, Luna goes
   on alone, and the window says it in one calm sentence. That can come up to about 4 cents too early, when the relay is not sure of the last minute.
   After the website was away the sentence can come up to 10 minutes after Luna is alone. More than the sum is not spent as long as the relay
   runs on. When it starts again in the middle of a call, it takes what the ticket names for unspent, so the app gets a new ticket at once. A few
   cents can still be spent a second time, over the sum and over the person's month: up to about 4 each time, for the last minute or two, when
   the relay ended by a fault or the ticket was younger than a minute. While the website does not answer it is all that was spent since the last
   ticket, at most about 30 cents, and the same each time for an app from before this version, which asks for no new ticket. So do not start the
   relay again while calls run. When both sides speak Arabic and Urdu only after the 60 are over, Sonnet comes back for what is left of the 120:
   the window takes the sentence away and says it again where the 120 end. Somebody who says only "yes" and "ok" counts as speaking the language they read. The relay goes live before the
   website: an older relay pays every translation from the money of the call.
   How long it lasts, counted from the prices and not measured in a real long call: Sonnet 25 to 60 minutes (25 when every line of a call with the
   60 goes to it, 60 between Arabic and Urdu). Then Luna about 3 hours, with the last 12 cents of the same sum, which are kept for it, also when
   the relay starts again (about 2 hours when it does so in the first 13 minutes of the call). Then no model is asked, and each line has
   Soniox's own translation, as in a call without these models. So the sentence of the window stays true. One kind of call comes there sooner:
   it was between Arabic and Urdu, has spent more than 60, and turns to English. When the relay then starts again, or when our user had said
   only "yes" and "ok" until then, the 60 count, and Luna ends at once too.
5. When Sonnet's line comes after Luna's and says anything else, the person sees that it changed: they may have said it already. Only more
   spaces, capital letters and the signs at the end of a line change quietly, and a question mark never does.
6. The time is looked at. `MADAD_TRANSLATES_MS` is 2000 when it is not set, 3000 at the most: 55 of 100 answers of Sonnet came within
   2000, 94 within 3000. Until then Luna's text stands, and Sonnet's takes its place once, up to 6 s after the last word.
