# EchoLedger REST API (v1.1) — authoritative contract

Server: `web/` (Laravel). Clients: `desktop/` (Tauri, all HTTP in Rust) and `mobile/` (Kotlin, OkHttp).
If implementation and this file disagree, fix one of them in the same change — never leave drift.

**Contract revision: 2.0.0-dv (2027-01-02; accepted when merged)** — bumped whenever a section below changes; briefs name the revision they build on. After the freeze, only its owner changes this file, always with a bump.
2.0.0-dv (proposed 2027-01-02, accepted when merged; built on 2.0.0-dt; `du` belongs to another branch): "No project" picked by a person stays no project. `client_id: null` with `client_picked: true`, in `POST /api/sessions` and in its `finish`, means that a person picked none: then no caller and no filing rule files the recording. Until now a contact's call or a rule put it back into a project. Who called, the number, the contact's language and the speaker's name are kept as before. Null alone, or nothing, is what it was. No code is new and nothing is refused; an older server ignores the mark. **Clients:** send it where a person picks "No project" for one recording, or picked a project that is gone by then; never for a recording that is in no project by itself.
2.0.0-dt (proposed 2027-01-02, accepted when merged; built on 2.0.0-ds; see "What comes into a project by itself (since 2.0.0-dt)"): a project's share link opens what a person put into the project. What came in by itself (the project an app files everything in, a caller, a rule, a request link) is in the project as before, and no share link of a project shows it before the project's maker said yes. `POST /api/sessions` and its `finish` take `client_picked`, `PATCH /api/clients/{id}` takes `link_yes`, project objects have `link_yes`, and `GET /api/clients/{id}/members` has `link_yes`, `link_waits` and `link_asks`. Of what was in a project before this revision, what a caller, a rule or a request link brought waits too; the rest stays under its link. No code is new and nothing is refused: a recording of an app that sends no `client_picked` waits. **Clients:** send `client_picked` where a person picks the project of one recording, and ask the question where a project is chosen for everything or shared.
2.0.0-ds (proposed 2027-01-01, accepted when merged; built on 2.0.0-dq; `dr` belongs to another branch; see "Editing transcripts (since v1.1)" and "`PUT /api/sessions/{id}/speakers`"): a name that a client remembers stands in `speaker_names` by itself only for `"Me"`, the person's own microphone, and only where one of the apps recorded for them: on the two tracks of an imported file, of a file that came through a request link and of a teammate's copy anybody can speak, so no name stands there by itself. A voice that an engine counted ("Speaker 1") and the other side of a call (`"Client"`) have only names that somebody gave in that recording, or the caller's own name when the call itself says who it is (`caller.name`, but not the title of a window or a calendar entry). Until now the name from another recording stood there, whoever it was. The website asks "Who is who?" and offers the remembered names. `remember_for_client` keeps everybody who stands in the recording: a name that was given at the same label in another one stays beside the new one, and a name that is corrected or taken away goes only when no other recording of the client has it. An empty name keeps its voice without one. No request, field or code is new, and released apps show "Speaker 1" without an update. **Clients** (Mac, Windows and Android): the sentence beside the box is "Remember these names for this project".
2.0.0-dq (proposed 2027-01-01, accepted when merged; built on 2.0.0-dp; see "Editing transcripts (since v1.1)" and "`PUT /api/sessions/{id}/speakers`"): a name somebody gave to a voice that an engine counted ("Speaker 1") belongs to the version of the text it was given in, because another engine can count the voices the other way round. After an Improve or "Use this version" `speaker_names` has no name for the voices of the other version, not even one the project remembers, until somebody names them (the website asks "Who is who?" and offers the names of the version before); a version that is chosen again has its own names again. With one voice before and one now its name goes along. The names of `"Me"` and `"Client"`, the two tracks of a recording, stay as they are. An export has the names of the version it is of. `PUT /api/sessions/{id}/speakers` takes the optional `transcript_id`, the version in front of the person: when the recording shows another one by now it is `409 transcript_replaced` with the `transcript` of now, and nothing is saved; without it everything is as before. No other request changes and no code is new. **Clients** (Mac, Windows and Android): show the names of `GET /api/sessions/{id}` only in the transcript that the same answer names as `transcript.final_transcript_id` (or in the live captions while there is none), in any other version only those of `"Me"` and `"Client"`; send `transcript_id` with the names, and after a refusal let the person see what each voice says in the version of now before they save again.
2.0.0-dp (proposed 2027-01-01, accepted when merged; built on 2.0.0-do; see "`POST /api/usage`"; docs/API_ASSIST.md 1.10.17): the last speech of a practice is the practice's, also when the next practice runs already. The relay token of a running practice holds all that is left of the month's Practice budget, so a report that came some seconds after the end of the practice before was stored as `dictation` and took minutes of the plan. Held is not spent: the report is `practice` as without a next one, within the same limits (the practice's own time and a minute, 5 minutes after its end, what the month's Practice budget has left). No field and no code is new; the apps need no change.
2.0.0-do (proposed 2027-01-01, accepted when merged; built on 2.0.0-dn; see "Editing transcripts (since v1.1)" and the error table): a suggested fix that is accepted or dismissed, Find and replace, Restore and an edit of a line never change a version that the recording does not show any more. When an Improve or "Use this version" made another one its transcript, they answer `409 transcript_replaced` with the `transcript` of now, and nothing is saved. The address says which version the app shows, so this is so for every app, and for an edit without `was` too, which was saved in the version before until now. Only an edit without `was` from Android, where the apps up to 2.4.0 send none, is still saved there: their sheet stays open after a refusal, and its next press would send the same line number into the newer version, where another sentence can stand. A suggested fix of a version that is deleted at that moment is `404 suggestion_not_found`, accepted or dismissed. No request changes and no code is new. **Clients** (Mac, Windows and Android): show the `transcript` of the answer in the place of the old one, with its own suggested fixes, and say why nothing was changed; what the person typed into Find and replace stays in its fields.
2.0.0-dn (proposed 2027-01-01, accepted when merged; built on 2.0.0-dm; see "Activity centre (since v1.1)"): when an account is erased, what other people's Activity says about that person goes with it: a recording they sent (`shared_with_you`), and for staff their unusual use and budget alerts. An item about an upgrade request stays, with the amount and the reference, without who it was; its `actor` is `null`. No field, request or code is new.
2.0.0-dm (proposed 2027-01-01, accepted when merged; built on 2.0.0-dl; see "`PATCH /api/clients/{id}/memory/{item}`", "`POST /api/transcripts/{id}/replace`" and "`POST /api/transcripts/{id}/suggestions/{suggestion}`"): a memory line whose words a person changed stays when the notes of its call are written again, as a pinned one always did. Its words are not added a second time, and everything else the notes say stands there too, marked "(verify)" at the moment of a changed line. A transcript's line longer than 5000 characters keeps all its words when some of them are replaced, by Find and replace, a suggested fix or a text replacement of the vocabulary; before, it ended there. `replace` answers with the additional field `left` when lines stay as they are because they would get too long. A suggested fix is never cut, and one that cannot be made any more is `404 suggestion_not_found`. No code is new and no request changes. The apps need no change.
2.0.0-dl (proposed 2027-01-01, accepted when merged; built on 2.0.0-dk; see "Sending to a teammate (since v1.5)"): a recording that was sent gives its sound, never the file of a film somebody imported. For the person it was sent to, `playback_url` (`GET /api/sessions/{id}`) is `null` when the file is not proven to hold sound only, as a share link gives no audio then; its transcript, bookmarks and screens are as before. `POST /api/shared-with-me/{id}/save` copies such a recording without its audio and counts no storage for it; while it has no finished transcript a project's copy leaves it out, and the answer's new `left_out` is how many were; `409 nothing_to_export` when there is nothing else to copy, of a recording or of a project. Your own recordings answer as before, and so does every sound that was sent. No request changes and no code is new. **Clients**: say what `left_out` counts when it is above 0, and show no player where `playback_url` is `null`.
2.0.0-dk (proposed 2027-01-01, accepted when merged; built on 2.0.0-dj; see "`PATCH /api/transcripts/{id}`" and the error table): an edit of a line never goes over newer words without a question. Each edit may carry `was`, the words that stood in that line in front of the person. When the line says something else by now, on another device or after Find and replace, the answer is the new `409 line_changed`; when an Improve or "Use this version" made another version the recording's transcript, it is the new `409 transcript_replaced`. Both have the line's `index` and the `transcript` of now, and nothing of the request is saved. An app that does not send `was` gets every answer as before. **Clients** (the web console, Mac, Windows and Android): send `was`, show the newer words and keep what the person typed.
2.0.0-dj (proposed 2027-01-01, accepted when merged; built on 2.0.0-dh; see "`POST /api/devices/sign-out`"): signing out in an app ends that sign-in on the server too. Until now the app only forgot its key, and the server kept it valid for up to 400 days. One new address, for the key that asks; no answer of another address changes, and an app that does not call it works as before. **Clients:** sign out on the device first and always, also without internet; keep the old key until the server has answered `204` or `401`, and try again later after every other answer.
2.0.0-di (proposed 2027-01-01, accepted when merged; built on 2.0.0-dh; see "`not_read`: what an answer was made without"; docs/API_ASSIST.md 1.10.14): an answer says what the AI was not given. Every Ask may have the additional field `not_read`, only when something was left out (and, about a very long recording, `more` and `may_be_incomplete`), and the same in words at the end of `answer`, so an app that does not know the field shows it too. Ask about one recording reads all of it; `not_read` is there only when that failed. Ask about a project gives the newest 200 lines of the memory, pinned ones first. The search of a project and across recordings reads a call's stored translations too. No field, no code and no request changes: an answer made from everything is as it was. The apps need no change.
2.0.0-dh (proposed 2027-01-01, accepted when merged; built on 2.0.0-dd; `de` to `dg` belong to other branches; see "`GET /api/clients/{id}/workspace`"; docs/API_ASSIST.md 1.10.13): a line that comes from a Call Assistant report is what the model proposed, not what was agreed. It is not in the project's `memory`, the overview, Ask, the bundle ("Copy for AI") or the connector's `get_project_brief`; a report adds no such line. The account's export has the stored ones in a project's `memory.json`, with the kind `proposal`. No field, no code and no shape changes: a list can only be shorter. The apps need no change.
2.0.0-dd (proposed 2026-12-28, accepted when merged; built on 2.0.0-dc; see "`POST /api/stt/token`"): captions in a language that a person chose, Urdu or Arabic, can go to Soniox first and to AssemblyAI second. One switch for each language in Admin, both off: while a switch is off, or for an app that does not send `changes_engine`, no answer changes. A start where Soniox is first has `keeps_sound` in its answer, whoever takes it; Soniox's own grant has `falls_back`. No request changes and no code is new.
2.0.0-dc (proposed 2026-12-28, accepted when merged; built on 2.0.0-db; see "v2.1: flags, Activity, upload retries, the badge, states and the profile"): `GET /api/account` has `spoken_to_as`, whether the person is a man (`"him"`), a woman (`"her"`) or has not said it (`null`), and `PATCH /api/account` takes it. Arabic and Urdu have other words for each. Only while Madad's `md_window` or `md_people` is on for the person: for everybody else no answer changes, and the field is one the server does not know. Additions only.
2.0.0-db (proposed 2026-12-28, accepted when merged; built on 2.0.0-da; see "Sign-up and sign-in with an email code"): EchoLedger is for people of 18 and over. `POST /api/auth/sign-up` takes `adult`, the tick "I am 18 or older" beside the Terms. An app that asks sends `true`, and the server keeps the time; any other value is `422 validation_failed`. An older app sends no `adult`: its account is made as before and the time stays empty. An app that sends it to an older server is not refused. No answer changes, no birth date is asked for, and nobody who has an account is asked.
2.0.0-da (proposed 2026-12-27, accepted when merged; built on 2.0.0-cz; see "`POST /api/stt/token`" and the error table): when a speech engine is full, the next one takes the start. Only while Admin counts the open live streams (off by default); while it does not, no answer changes. `POST /api/stt/token` takes `changes_engine` and `refused`, answers `other_engine`, and has the new `429 engines_full`, each only for an app that sends `changes_engine: true`; older apps get `429 streaming_busy` where no engine has room. `POST /api/live-translate/token` counts at Soniox too, and answers `502 provider_error` when it has no place.
2.0.0-cz (proposed 2026-12-27, accepted when merged; built on 2.0.0-cy; see "Usage and monthly limit"; docs/API_ASSIST.md 1.10.12): while the AI provider takes no request of the server's account, one request finds out, then nothing is sent for 5 minutes, then one request tries again. Meanwhile client workspace AI, views, Ask about a call and Get ready answer `403 turned_off` with `reason: "resting"` and a `message` that says what is paused and that the recording is safe; a view, a note, a brief or a PDF of a project that was already on its way fails with the same sentence as its `error`. A Live Assist or Practice session still starts: the second provider may answer. Recording, uploads, transcripts, live captions, dictation and Live Translate go on. No new code and no new field to read: an app that shows a `403 turned_off` message as it comes is right already.
2.0.0-cy (proposed 2026-12-26, accepted when merged; built on 2.0.0-cx; see "`POST /api/sessions`", "`GET /api/transcripts/{id}/views`", "`GET /api/sessions/{id}/notes`" and the error table): what Madad added, written down in one place. **A call read without saving:** `POST /api/sessions` takes `keep: "nothing"` while the interface flag `gt_read_only` is on for the person; whatever would keep something of such a call answers `409 keep_nothing`. **Numbers that differ:** the views and the notes gain `check`, the amounts, dates and times that are not what was said. **Translated captions:** the paid feature `call_translate`, on for Pro, Business and the trial and off for Free, listed only while `gt_captions` is on. Additions only: an app that sends no `keep` and reads no `check` needs no change.
2.0.0-cx (proposed 2026-12-25, accepted when merged; built on 2.0.0-cw; see "`POST /api/clients/{id}/files`"): a project takes Excel files (.xlsx) and photos of papers (JPEG, PNG, WebP) too. An Excel file is read by the server's own code, sheet by sheet, and costs nothing; the words on a photo are read once, like a PDF's. What cannot be read is refused with what to do: an old .xls, a file with a password, a picture with too many pixels, a sound (import it as a recording). Additions only: no field, no code and no status is new. **Clients:** offer the new types in the file picker, and send a dropped voice note to the import with the project chosen.
2.0.0-cw (proposed 2026-12-25, accepted when merged; built on 2.0.0-cv; see "Your own transcription key" and "Usage and monthly limit"): Free is "120 minutes a month, then your own Groq key". On the free plan with transcription on EchoLedger, a final transcript that the month's minutes do not hold any more runs on the person's own Groq key when one is saved, bills nothing and counts no minutes; without a key it fails with `budget_exceeded`, as before. A paid plan never turns to the key. `plan.own_key_after_minutes` in `GET /api/me/entitlements` says whether the person's plan works so; the estimates of `POST /api/sessions/transcribe-estimate` and `transcribe_estimate` give 0 minutes for a recording the key takes. Clients need no change.
2.0.0-cv (proposed 2026-12-25, accepted when merged; built on 2.0.0-cu; see "Caller names", "Filing rules (since v1.5)" and "`POST /api/call-rules`"): a phone number is compared by its number inside its country, no longer by its last 10 digits. "050 123 4567" and "+966 50 123 4567" are one number now, also with the 8 and 9 digits of the Gulf; "+92 300 1234567" and "+1 300 123 4567" are two. A local number that contacts of two countries can have files nothing by itself. No request and no answer changes.
2.0.0-cu (proposed 2026-12-25, accepted when merged; BW-157, built on 2.0.0-cq; cr to ct belong to other branches; see "Caption time (since 2.0.0-cu)"): the server compares what an app reports for a recording's live captions with the lines of its live transcript, and counts what is clearly missing itself. No request and no answer changes; an app that reports what it streamed notices nothing.
2.0.0-ct (proposed 2026-12-25, accepted when merged; built on 2.0.0-cq; see "`POST /api/stt/token`"): live captions, dictation and a practice's speech never stream from ElevenLabs any more: it keeps live sessions and has no call to delete them. ElevenLabs stays an engine for recordings. Where AssemblyAI has no key or does not hear the language, live captions of an app that speaks Soniox's stream, on a plan with Soniox, get a Soniox grant. The `503 provider_not_configured` of `live_captions` says "Live captions are not available right now. Your transcript comes after the recording." No field changes; apps keep reading `elevenlabs_realtime` for older servers.
2.0.0-cs (proposed 2026-12-25, accepted when merged; built on 2.0.0-cm; see `PATCH /api/transcripts/{id}` and "Vocabulary (since v1.1)"): a corrected number is no rule. `learn` no longer offers a correction that changes a number, an amount, a percent, a date or a time, in digits or in English, Arabic or Urdu words ("4,000" → "5,000", "چار" → "پانچ", "May" → "March"), and `POST /api/vocabulary/replacements` answers one with `422 number_rule` and a sentence to show. Rules a project already has stay, and one typed by hand in the project's settings on the web is still saved. The apps change nothing
2.0.0-cr (proposed 2026-12-25, accepted when merged; built on 2.0.0-co; see "Request messages (since 2.0.0-cc)", "Where the parts go"): what a request message brought is its own. Deleting its text file from a project (`DELETE /api/clients/{id}/files/{file}`) leaves the message, where before the message counted as taken out and was erased after 7 days; deleting a sent screenshot or document there, or deleting the project, gives the file back to its submission, where before it was gone and its part stayed without a file. No call and no field changes. Behind the flag `request_messages`.
2.0.0-cq (proposed 2026-12-25, accepted when merged; BW-123, built on 2.0.0-cl; see "`PUT /api/sessions/{id}/speakers`"): a speaker whose name is `null` keeps the name it has; only an empty name removes it. The desktop up to 2.2.0 sends `null` for every blank field, also when it had not read the names yet, and took them away. No field changes.
2.0.0-cp (proposed 2026-12-25, accepted when merged; BW-114 and BW-122, built on 2.0.0-cl; cm to co belong to the request links' branches; see "Usage and monthly limit"): every run of a transcript an engine is paid for is in the usage ledger once, also on Azure, Groq and Gemini, which give no job id. A transcript takes the person's monthly minutes once; what the server runs again by itself is counted in the monthly limit's US dollars only. The answered part of a run that fails half way is counted the same way. No endpoint and no field changes.
2.0.0-co (proposed 2026-12-25, accepted when merged; built on 2.0.0-cn; see "Request messages (since 2.0.0-cc)"): a submission's ZIP (`GET /api/request-submissions/{id}/zip` and Download all in the web console) leaves out a part the server cannot read and names it in `not-included.txt`, where before the download broke off. It is sent for at most an hour. A `HEAD` request reads sizes only. No call and no field changes. Behind the flag `request_messages`.
2.0.0-cn (proposed 2026-12-25, accepted when merged; built on 2.0.0-cm; see "Request messages (since 2.0.0-cc)"): a submission gains `message_cut`. `GET /api/request-submissions` carries a limited amount of message in one answer (about 1 MB, 0.3 MB for one message), so a message past it comes cut: `message_cut` `true`, `message_html` `null` and `message_text` its first 1,000 characters. `GET /api/request-submissions/{id}` and the changes' answers always give it whole. A run of white space in a message is kept as one space, as it is counted, and the markup kept with a message is held closer to its length (`422 message_too_long`). Starting a send and sending it are counted apart, 10 an hour for one link from one network and 60 an hour for one network over all links (before: 10 an hour for both together), and a message refused for its form is not counted. Behind the flag `request_messages`.
2.0.0-cm (proposed 2026-12-25, accepted when merged; built on 2.0.0-cl; see "Request messages (since 2.0.0-cc)", "In the web console"): the web console's Submissions do what the apps do through the same calls, and Download all is `GET /admin-export/submissions/{id}/zip` behind the console's session, the ZIP of `GET /api/request-submissions/{id}/zip` with its one-at-a-time turn. No API call changes; behind the flag `request_messages`.
2.0.0-cl (proposed 2026-12-25, accepted when merged; SW-47, built on 2.0.0-cj, after 2.0.0-ck; see "Request messages (since 2.0.0-cc)"): a request message is also measured once cleaned. Cleaning can make HTML larger than the page sent (each paragraph's end tag, a table's body and row for a cell), and every view cleans the stored message again, so the cleaned message is at most 1 MB, 10,000 elements and 20,000 tags, else `422 message_too_long` (with `limit`). `GET /api/request-submissions/{id}/zip` makes one ZIP at a time for each person: another asked for while one is being made is `429 rate_limited` with `Retry-After: 30`; a `HEAD` request takes no turn. Refusals only, behind the flag `request_messages`.
2.0.0-ck (proposed 2026-12-25, accepted when merged; built on 2.0.0-cj): Soniox's key goes with the connection. From 15 January 2027 Soniox refuses a real-time stream whose key comes only in its first message (`api_key`, an `unauthenticated` error once the socket opens); the key must come with the connection. Apps that send it as `Authorization: Bearer <key>` on the WebSocket upgrade, and never in a message, list `soniox_rt_header` in `protocols` of `POST /api/stt/token` (with `soniox_rt`, for older servers) and of `POST /api/live-translate/token` (which now takes `protocols`, at most 8 names of 32 characters). A Soniox grant for such an app has `protocol: "soniox_rt_header"` and the key in its own `api_key` field; its `init_messages` configuration has no `api_key`. Before the cutoff (`ECHOLEDGER_SONIOX_KEY_IN_MESSAGE_UNTIL`, `2027-01-14T10:00:00Z` by default: Soniox names the day but no time zone, and this is the day's first moment anywhere) nothing changes for other apps. From it, an app that lists only `soniox_rt` (or asks with `fallback: "soniox"` without `soniox_rt_header`) gets no Soniox grant (its start waits as every older app's does, `429 streaming_busy`), and `POST /api/live-translate/token` without `soniox_rt_header` answers `403 not_allowed` ("Live Translate needs the latest version of the app.", in the person's language). **Clients** (Mac, Windows and Android): list `soniox_rt_header`, send the key of a Soniox grant (its `api_key`, else the one an older server put in `init_messages`) and Live Translate's key as `Authorization: Bearer`, and strip `api_key` from every frame; these apps ship in the release before the cutoff. Additions only, besides the refusals from the cutoff.
2.0.0-cj (proposed 2026-12-25, accepted when merged; built on 2.0.0-ci): `ui_flags` (`GET /api/config`, `GET` and `PUT /api/account/ui`) gains `projects_v2`, as proposed in 2.0.0-cd: while it is `true`, the apps and the web console show the redesigned Projects (the sidebar's project list, All projects, a project's page and the New project dialog). Off, or everyone, the admin's lists, no `opt_in`, like `row_menu_v2`; `false` by default and from an older server, and "Switch back to classic" leaves it as it is. Until the rest of 2.0.0-cd lands with its server part (`icon`, `color_token`, `description`, the Overview), the new Projects draws each project's initials on a colour picked from its name. Additions only.
2.0.0-ci (proposed 2026-12-24, accepted when merged; built on 2.0.0-ch): the downloads step stores only what installed apps take. `echoledger:publish-release` refuses an APK signed with any key but the release key (`ECHOLEDGER_ANDROID_FINGERPRINTS`), reads the version code and name from the APK (`--code` optional, checked), and refuses a desktop updater signature not made with the apps' key for that file and version. `/downloads/android.json` and `/downloads/desktop.json` keep their shape. Apps: nothing to change.
2.0.0-cg (proposed 2026-12-24, accepted when merged; built on 2.0.0-cf): customize the sidebar. `ui_flags` (`GET /api/config`, `GET` and `PUT /api/account/ui`) gains `sidebar_custom` (off, or everyone; the admin's lists; no `opt_in`). While it is on for the person, `GET /api/config` gains `sidebar` `{"version"}`, and `GET /api/settings/sidebar` (`config:read`) and `PUT /api/settings/sidebar` (`sessions:write`) keep the person's sidebar on the server: the order of its items by fixed ids, the hidden ones, names under the icons or icons only, the items already seen (a "New" dot once per person) and the phone's bottom-bar tabs. The server normalizes on read and write: unknown ids dropped, missing ones back in their default place, Record first and Settings and the account last and never hidden, a row it cannot read answered as the default and logged. While the flag is off there is no `sidebar` and both routes answer `404 not_found`. See "Customizing the sidebar (since 2.0.0-cg)". Additions only: older apps ignore them.
2.0.0-ch (proposed 2026-12-24, accepted when merged; built on 2.0.0-cc): live captions and dictation follow the plan's engines. `POST /api/stt/token` for `live_captions` takes the first engine on the language's list that the person's plan has (`engines` in `GET /api/me/entitlements`), streams the language and has its key; a plan with AssemblyAI also streams ElevenLabs where the language's list puts it first, as before. A plan with no engine the server streams from (AssemblyAI, ElevenLabs, Soniox, Azure Speech; Free has Groq, the person's own key and the computer) answers `live_captions` and `dictation` with `403 {"code": "feature_not_in_plan", "message": "Live captions are not in your plan. Upgrade to turn them on.", "feature": "live_captions", "lowest_plan": "pro"}` (dictation: "Dictation is not in your plan. Upgrade to turn it on.", `feature: "dictation"`; `lowest_plan` is the cheapest plan on offer with transcription on the server and such an engine, `null` when none is on offer), after the monthly limit and before any grant is counted. Still given on such a plan: a practice's speech (`practice`, its own budget) and live captions while the person's own Live Assist session runs beside that recording, is in use (refreshed in the last 20 minutes) and has Live Assist time and AI budget left this month; each such grant's `max_session_seconds` is at most that time and at most 300, so the next one checks the session again. The Soniox stream in AssemblyAI's place goes only to a plan whose engines have Soniox; otherwise the start waits (`429 streaming_busy`). **Clients** (Mac, Windows and Android): open the upgrade sheet for `feature_not_in_plan` from a captions or dictation start, with `lowest_plan`'s badge; apps that don't know it there say live captions or dictation are not available, and stop asking. Additions only, besides the refusal.
2.0.0-cf (proposed 2026-12-24, accepted when merged; built on 2.0.0-ce, after 2.0.0-cc and 2.0.0-cd): the switch of rows with one menu. `ui_flags` (`GET /api/config`, `GET` and `PUT /api/account/ui`) gains `row_menu_v2`: while it is `true`, a list's rows show no hover buttons or tick box; one arrow under the time, a right-click and Shift+F10 open one menu of the app's own, kept inside the window; the row shows its state (pinned, unread, important, labels); and selection mode ticks several rows. The desktop reads it first; the web console and the phone read the same flag later. `false` keeps today's rows. Off, or everyone, the admin's lists, no `opt_in`, like the v2.1 flags; `false` by default and from an older server, and "Switch back to classic" leaves it as it is. Additions only.
2.0.0-ce (proposed 2026-12-24, accepted when merged; built on 2.0.0-cd; see "Labels v2 (since 2.0.0-ce)" and "Icons and colours (since 2.0.0-ce)"): default labels and a full label editor. New flag `labels_v2` in `ui_flags` (off). A list gains `icon` (from the shared list of about 200 Tabler names, or `null`), and `POST /api/lists` and `PATCH /api/lists/{key}` take it and any `#rrggbb` colour (12 presets and grey). While the flag is on: names at most 30 characters for new names (longer ones kept), at most 100 lists (`409 label_limit_reached`), and `POST /api/lists/defaults` adds the five defaults the person lacks. `DELETE /api/lists/{key}` gains `restore_until`, and `POST /api/lists/{key}/restore` undoes it within a minute from any device (`410 restore_expired` after). The shared icon list and colours also serve projects (2.0.0-cd). Additions only.
2.0.0-cd (proposed 2026-12-24, accepted when merged; built on 2.0.0-cc; see "Project looks and Overview (since 2.0.0-cd)"): the redesigned Projects, which the apps show while the interface flag `projects_v2` is on (2.0.0-cj adds it to `ui_flags`). Client objects gain `icon` (one of 30 Tabler names, or `null` for the initials), `color_token` (one of the labels' 12 presets or grey; the default is picked from the name among 8 of them), `color_token_chosen`, `description` (one line, at most 140 characters), `file_count` and `last_activity_at`; `POST /api/clients` and `PATCH /api/clients/{id}` take `icon`, `color_token` and `description`. New `GET /api/clients/{id}/overview`: a summary read from the project's brief and memory (`null` while its AI is off), the 5 newest items and the counts. `color` and `avatar` are unchanged. Additions only.
2.0.0-cc (proposed 2026-12-24, accepted when merged; built on 2.0.0-cb; see "Request messages (since 2.0.0-cc)"): a request link's page takes a message with voice notes, screenshots and files, sent together as one submission. New flag `request_messages` in `ui_flags` (off). Request link objects gain `message_max_chars`, `voice_note_max_minutes`, `name_required`, `email_required` and `submissions`; new `PATCH /api/request-links/{id}`. New public `POST /r/{token}/sends` (the send token, after Turnstile) and `POST /r/{token}/submissions`; while the flag is on, the upload calls carry the send token, `POST /r/{token}/files` takes `part`, voice notes are measured by the server, and nothing is filed before its submission is sent. New owner calls under `/api/request-submissions` (list, one, move, take a part out and restore it, delete, ZIP). Library items and project files gain `request_submission_id`, `GET /api/library/views` `folders` gains `submissions`, and Activity gains the kind `request_received` and `request_submission_id`. New codes `403 send_token_invalid`, `409 already_sent`, `409 part_removed`, `422 message_too_long`, `422 empty_submission`, `422 uploads_not_ready`, `422 voice_note_too_long`, `422 voice_unreadable` and `422 upload_not_finished`. Nothing changes while the flag is off.
2.0.0-cb (proposed 2026-12-24, accepted when merged; built on 2.0.0-ca): Live Translate counts in the server's monthly limit. The whole server's `usage.cost_usd` (`GET /api/config`, `POST /api/usage` while no workspace is named, the admin's figures) now includes Game and Watch translate; their minutes stay out of `minutes` and the minutes limit, and a workspace's own `minutes` and `cost_usd` still leave them out (they count against Live Translate's own budget, as before). While the month's cost is at AI stops at, at the limit itself with what is on its way, or once nothing is left before AI stops at with what is on its way counted, `POST /api/live-translate/token` answers `403 budget_exceeded` with `reason: "ai_paused"` and "Live Translate is paused for now: this month's AI limit is reached. Try again later." (its own budget's refusal has no `reason`); `continue_over_budget` does not pass it. Below it, a key's lifetime (`expires_at`) and its streams' length are also at most what is left before AI stops at, less what is on its way (the final transcripts, the open live sessions and the open Live Translate keys, each key in full from when it was given to the longest a stream opened with it may run, until a report settles it), plus 5 minutes. The open Live Translate keys also count in the limit's sessions on their way, as live captions do since 2.0.0-bx; their streams end before AI stops at, so they never take what is kept for transcription. Apps: nothing to change; a phone that shows its own words for `budget_exceeded` stops as it does at its budget.
2.0.0-ca (proposed 2026-12-24, accepted when merged; built on 2.0.0-bz): apps that report every grant. While the server asks for it (Admin › Settings › Monthly limit › Only apps that report every live session; off until the apps that send `reports_all` are out), `POST /api/stt/token` (every use case) and `POST /api/live-translate/token` without `reports_all: true` answer `403 not_allowed` with `message` "Update EchoLedger to keep using live captions." (dictation: "… dictation.", a practice: "… speech in a practice.", Live Translate: "… Live Translate."); nothing is granted or counted. Off, nothing changes. Apps from before 2.0.0-bx show that message as it comes (desktop) or say live captions are not available (phone); apps since 2.0.0-bx always send `reports_all`.
2.0.0-bz (proposed 2026-12-24, accepted when merged; built on 2.0.0-by): the 15-minute grants of 2.0.0-by apply only while the server turns them on (Admin › Settings › Monthly limit › End each live session after 15 minutes; off until the apps that move to the next grant without a pause are out). Off, a `POST /api/stt/token` grant's `max_session_seconds` is again what is left plus 5 minutes, at most 10 800, and an ElevenLabs grant's token carries no `max_session_duration_seconds` (the app ends the stream at `max_session_seconds`, as before 2.0.0-by); a Soniox grant's key still carries its grant's length and opens one stream. Everything else of 2.0.0-by stays either way: the 15 seconds to open a token, the one retry for a token that ran out, `grant_id`, `reports_all`, the charge of an unreported grant and Live Assist's `stt` `null`. On, every grant is as 2.0.0-by says. Apps read `max_session_seconds` as before; nothing for them to change.
2.0.0-by (proposed 2026-12-23, accepted when merged; built on 2.0.0-bx): shorter grants. Every `POST /api/stt/token` grant's `max_session_seconds` is at most 900 (15 minutes; what is left plus 5 minutes when that is less), where before it was up to 10 800, with or without `reports_all`; the app moves to a new token at that length without losing words (its next token is checked like any start). An app built before this reconnects there as after any dropped stream (its captions pause a moment every 15 minutes). The provider now ends a stream at its grant's length itself on every engine: a Soniox grant's key carries `max_session_duration_seconds` and opens one stream (`single_use`), an ElevenLabs grant's token carries `max_session_duration_seconds` (AssemblyAI already did), and a `live-translate/token` key's streams end at what Live Translate's budget leaves (at most Soniox's 300 minutes; the key still opens more than one). A `stt/token` grant's `redeem_by` (and `expires_at`) is now 15 seconds after the answer, not 60: an AssemblyAI token opens any number of sessions until then. The app opens its socket at once and, when the token ran out first (a slow network), asks for a new one once before saying anything. Live Assist sessions no longer carry a Soniox key: `stt` in `POST /api/assist/sessions` and its token refresh is always `null` (no app read it; docs/API_ASSIST.md 1.10.11). Additions only, besides the shorter grants, the shorter time to open and the key no longer given.
2.0.0-bx (proposed 2026-12-23, accepted when merged; built on 2.0.0-bw): live sessions are counted one by one. `POST /api/stt/token` and `POST /api/live-translate/token` take an optional `reports_all: true` (the app reports every grant it is given: a 0 ms report for one it never used, and a run a crash cut short once it starts again) and answer a `grant_id` (the grant kept for it; `stt/token` only for an engine the server pays for). `POST /api/usage` takes an optional `grant_id`: the report counts against that grant of the device (a 0 ms report naming it settles a grant never used); without it, it is matched by time as before. A report no longer closes the device's other grants. A device's first two grants of one kind with no report count as one live session, and each one more as another (before: all of them as one), so a device's open grants count too; one person may start at most 20 grants in any hour across devices on a free plan and 60 on a paid one (Admin › Settings › Storage › Monthly limit, 10 to 500 each), past which both token routes answer `429 live_sessions_open` with `Retry-After` until the oldest of them is an hour old (at most 3 600); the owner gets an alert when someone reaches 80% of it. A grant with no report 30 minutes after it ran out is counted only when its app sent `reports_all`, at most 10 minutes on each channel (its length if shorter), and that charge is now on by default; older apps' grants close at nothing. Until it is reported or runs out, each open grant counts in the server's monthly US$ limit at its full cost (Live Translate keys excepted), which lowers later grants' `max_session_seconds` and can answer `403 budget_exceeded`; it charges no one. Additions only, besides the stricter counting.
2.0.0-bw (proposed 2026-12-23, accepted when merged; built on 2.0.0-bv): JazzCash next to bank transfer. `payment.accounts[]` entries gain `method`: `"bank"` (the bank account, as before) or `"jazzcash"`, a JazzCash mobile account set in Admin → Plans → Payment details (`title` its name, `account_number` 03 and 9 digits, `bank` "JazzCash", `branch` and `iban` null), listed after the bank and only once its number is set. A JazzCash-only server lists just that one. `payment_instructions` for v1.6 apps gains its lines. Receipts and approval are the same for both. Additive: apps from before it show the JazzCash entry as a second account to pay into.
2.0.0-bv (proposed 2026-12-23, accepted when merged; built on 2.0.0-bu): the admin's off switches for paid features. Admin › Settings › Storage › Monthly limit › Turn off now stops, at once and whatever the limits say, any of: transcription, dictation, Live Translate, project AI, views and automatic titles. While one is off a new paid action is refused when it starts; what is already on its way finishes, and the person's own Groq key is not affected. `POST /api/stt/token` with `use_case` `dictation` and `POST /api/live-translate/token` answer `403 turned_off` with `feature` (`dictation`, `live_translate`) and a message ("Dictation is turned off for now. Try again later.", "Live Translate is turned off for now. Try again later."); live captions are not affected. Client workspace AI (notes, brief, memory, Ask, suggested fixes, reading a PDF) answers `403 turned_off` with `feature: "project_ai"` ("AI is turned off for now. Try again later."). Views answer `409 views_unavailable` ("Views are turned off for now. Try again later."), as for their other refusals. A final transcript not yet sent to an engine fails with the new `error_code` `turned_off` ("Transcription is turned off for now. Your audio is safe: try again later."; Retry once it is back on), and the second engine's checks are skipped. Automatic titles are the first words, as during the AI pause. The relay token lists `screen_help` in `features`, and carries `screen_looks_left` above 0, only while `ca_screen_help` is on for the person: off, the relay takes no picture, whatever the plan gives (the project memory, `project_folder`, does not depend on it). **Clients** (Mac, Windows and Android): show the message of `turned_off`; an app that does not know the code shows its generic failure line, and the transcript's `error` already carries the sentence above. Additions only.
2.0.0-bu (proposed 2026-12-23, accepted when merged; built on 2.0.0-bt): a workspace's owner can turn AI apps off. With Workspace › AI apps off, everyone in that workspace but its owner gets the reason instead of Allow on `GET /oauth/authorize` (`403`), a consent form sent anyway gets `403` and no code, and every `/mcp` tool answers the tool error "Your workspace owner turned off AI apps.", also for apps connected before. The workspace is the person's current one, as for what the tools read; in any other workspace the tools leave out what was sent to the person from it. On for every workspace until its owner turns it off. Device apps: nothing changes.
2.0.0-bt (proposed 2026-12-23, accepted when merged; built on 2.0.0-bs): the free trial for app sign-ups. While the anti-bot check is on, the apps' email-code sign-ups start without the trial (as before); `GET /api/me/entitlements` gains `plan.trial_offer`: `{"url": "https://<server>/app/trial", "days": 7, "plan": "pro"}` while the person may still start it there, else `null`. The apps show a button that opens `url` in the browser; the person signs in to the console if needed, passes the check and presses Start my free trial. See "Free trial and student offer".
2.0.0-bs (proposed 2026-12-23, accepted when merged; built on 2.0.0-br): connector tokens are for `/mcp` only (RFC 8707). `GET /oauth/authorize` and `POST /oauth/token` (both grants) take an optional `resource`: the MCP address (`https://<server>/mcp`) or the site, compared without case in scheme and host and without a slash at the end; any other value answers `400` `invalid_target`, before the person is asked and without using the code or refresh token. Leaving it out still gives a token for `/mcp`. Access tokens name `https://<server>/mcp` in `aud` after the app's id, and `/mcp` answers `401` to a token without it, so a token from before this change is refreshed once. Device apps: nothing changes.
2.0.0-br (proposed 2026-12-23, accepted when merged; built on 2.0.0-bq): shorter media links. `playback_url` (`GET /api/sessions/{id}`) and the screens' `image_url` and `thumb_url` are signed for 10 minutes instead of 30 when a phone asks; a link past its time answers `403`, and the phone asks for a fresh one then (since its fresh-link fix, again after 30 seconds). A desktop app's links stay 30 minutes until a desktop release asks for a fresh one on every `403` (today it asks once each time a recording is opened); the server's setting then comes down to 10. The connector's `get_recording` picture links are 10 minutes too. No new fields or codes.
2.0.0-bq (proposed 2026-12-23, accepted when merged; built on 2.0.0-bp): Export my data from the apps asks who it is. `POST /api/account/export` takes the proof that `DELETE /api/account` and the account's security changes take (`password`, `otp` or `email_code`, as in "Account and security from the apps"; with two-step on, `otp`): while the new flag `export_proof` is on for the person, an export without one answers `422 proof_required` with `accepts`, and a wrong one `422 wrong_password`, `invalid_otp` or `invalid_code`; wrong proofs count as failed sign-ins (`429 too_many_attempts` after 5 in 15 minutes). While it is off (the default, until the apps that send the proof are out) an export without a proof starts as before, but a proof that is sent is checked either way, so a wrong one never starts an export. `ui_flags` (`GET /api/config`, `GET` and `PUT /api/account/ui`) gains `export_proof` (off, or everyone; the admin's lists; no `opt_in`); the apps need not read it. **Clients:** ask "Confirm it's you" before starting an export and send the proof with it; on `422 proof_required`, or `invalid_otp` with `accepts`, ask for what `accepts` names. Additions only while the flag is off.
2.0.0-bp (proposed 2026-12-23, accepted when merged; built on 2.0.0-bo): who can open a project. New `GET /api/clients/{id}/members` (`library:read`, one of the person's own projects, else `404 client_not_found`) → `200 {"people": [...], "links": [...]}`: everyone besides the person who can open it, one row a person (by email, else name), each `{"name", "email", "avatar_url", "avatar_version", "avatar_color", "ways": [{"via": "sent" | "link", "project": null | {"id", "name"}}]}` (`project` `null`: this project; else the project it sits in whose send or link holds it, since a send holds its subfolders and a project's link opens them too); a link's people have only `email`. `links`: the open share links that open it, newest first, each a ShareLink with `project` the same way, the links of the projects it sits in included. The console's Members tab counts the same. Additions only. **Clients** (Mac, Windows and Android): read Members from it, so a subfolder never shows fewer people than can open it; on a server before this one the route answers `404 not_found` (a project that is gone is `client_not_found`): read `GET /api/shares?client_id=` and `GET /api/sent` as before.
2.0.0-bo (proposed 2026-12-23, accepted when merged; built on 2.0.0-bn): an app's upload is looked at as the website's is. `POST /api/recordings/{id}/chunks` answers `422 not_audio` when chunk 0 is not a sound or video file the server can read; the upload is discarded (`failed`, `received_chunks` `[]`). `complete` answers the same when the file put together is not one. The apps show the message and Retry, as for any other refused upload.
2.0.0-bn (proposed 2026-12-23, accepted when merged; built on 2.0.0-bm): a new password known from a data leak is refused. `PUT /api/account/password` answers `422 validation_failed` with `errors.new` ["This password has appeared in a data leak. Choose a different one."] and `error_codes.new` [{"code": "password_compromised"}], checked last, only for a password that meets every other rule; an app that doesn't know the code shows the words. The console's Settings and reset page refuse the same passwords. Only the first 5 characters of the password's SHA-1 hash leave the server (Have I Been Pwned's range search); when the service is slow (3 seconds) or down, the password is taken. `password_rules` is unchanged. Additions only.
2.0.0-bm (proposed 2026-12-23, accepted when merged; built on 2.0.0-bl): the switch of the desktop's small windows in calls. `ui_flags` (`GET /api/config`, `GET` and `PUT /api/account/ui`) gains `ui_compact_floating`: while it is `true`, the desktop shows its windows in calls (the captions window and the Call Assistant card) small by default, with S, M and L sizes; `false` keeps today's windows. Off, or everyone, the admin's lists, no `opt_in`, like the v2.1 flags; `false` by default and from an older server, and "Switch back to classic" leaves it as it is. Additions only.
2.0.0-bl (proposed 2026-12-23, accepted when merged; built on 2.0.0-bh): the sign-in limits count a network, as the sign-ups a day do: an IPv4 address as it is, an IPv6 address by its /64. `POST /api/auth/password`, `auth/start`, `auth/code`, `auth/code/verify` and `auth/sign-up` keep their numbers per network, and the codes an hour (20) count a network too. New, shared with the console's sign-in and sign-up pages: at most 200 addresses looked up an hour per network (`auth/start` and `auth/code`, whose answer also says whether an account exists: `429 rate_limited` with `Retry-After`) and at most 20 wrong passwords in 15 minutes per network, whichever accounts they were for (`auth/password`: `429 too_many_attempts` with `Retry-After`, as after 5 failures for one email). No new fields or codes.
2.0.0-bh (proposed 2026-12-23, accepted when merged; built on 2.0.0-bg): the server's monthly limit counts the final transcripts on their way. Like the plan's minutes since 2.0.0-bf, the limit in Settings › Monthly limit (minutes and US$) now counts the final transcripts started and not finished yet, on the whole server, at their estimate (the primary recording's length rounded up to the minute, times the channels its engine bills, at its price): a final transcript that would pass it with those started before it fails with `error_code` `budget_exceeded`; `stt/token` answers `403 budget_exceeded` once what is used and on its way reaches it; a grant's `max_session_seconds` counts what is left after them. A person's own key and an engine on the device count nothing. `usage` in `GET /api/config` still sums only what the ledger counted. No new fields or codes.
2.0.0-bg (proposed 2026-12-23, accepted when merged; built on 2.0.0-bf; docs/API_ASSIST.md 1.10.10): one answer for one question. `POST /api/clients/{id}/ask`, `POST /api/sessions/{id}/ask`, `POST /api/ask` and `POST /api/assist/sessions/{id}/ask` take an optional `Idempotency-Key` header: the same key and question from the same person about the same thing within 60 seconds gets the first answer again, not a second request (nothing billed twice). Without the header the same question (case and spacing aside, the same `language`) within 10 seconds does the same. While the first is still being answered, the second is `409 ask_in_progress` ("This question is still being answered. Its answer comes in a moment."). A request that failed is not kept: asking again asks again. The console's Ask shares the answers of the API's. Additions only. **Clients:** send one `Idempotency-Key` (a fresh UUID) per question the person sends, the same one on a network retry; on `409 ask_in_progress` wait a moment and send it again with the same key.
2.0.0-bf (proposed 2026-12-23, accepted when merged; built on 2.0.0-be): spend limits for launch. **Live sessions:** an AssemblyAI grant of `POST /api/stt/token` names in `max_session_seconds` what is left of the person's monthly minutes (a practice: of Practice's budget) and of the server's monthly limit (minutes and US$), on each channel, plus 5 minutes, at most 10 800 (AssemblyAI ends the session there; before, always 10 800); a Soniox or ElevenLabs grant names the same, and the app is to end the stream there (before: `null`). The server keeps each grant of an engine it pays for. A person may hold 6 of them (Admin › Settings › Storage › Monthly limit › Live sessions open per person, 1 to 50) with no usage report that have not run out (the token's time to open, the longest session and 5 minutes), counted once per device and kind (`captions`, `dictation`, a practice, Live Translate), so a device's retries are one and a token for a device and kind that has one open adds none; past that `stt/token` and `live-translate/token` grant nothing and answer `429 live_sessions_open` ("Too many live sessions are open on your account. Stop captions or dictation on your other devices, then try again in a few minutes.") with `Retry-After` (15 to 600 seconds, until the first of them runs out) and `retry_after_ms`. A grant with no report 30 minutes after it ran out is counted once at its full length (a usage row with `report_id` `grant/{id}`, `source: "server"` and `model: "unreported session"`, on its channels, priced as its use case, in the month it was given; a practice's in Practice's budget); a report that comes after that counts only the time past what was counted. A report closes the device's older grants of the same kind with no report (a start stopped before its socket opened, a reconnect) at nothing. Admin › Settings › Storage › Monthly limit › Count a live session that never sends its usage at its full length is off by default (today's apps send no report for a session that never connected); off, such grants close at nothing, and turning it on later counts none of them. `live-translate/token`'s Soniox key lasts 10 minutes, less when Live Translate's budget has less than that left (what is left plus 5 minutes; `expires_at` says when). A key with no report is counted at its own lifetime in Live Translate's budget; a key the phone fetched while a stream ran is closed by that stream's report. **AI pause:** when the month's spend reaches 90% of the server's monthly US$ limit (Admin › Settings › Storage › Monthly limit › AI stops at, 1 to 100%), new AI work pauses while recording and transcription go on to the limit itself: views answer `409 views_unavailable` ("Views are paused for now: this month's AI limit is reached. Try again later."); client workspace AI (notes, brief, memory, Ask, suggested fixes, reading a PDF) `403 ai_budget_reached` ("AI is paused for now: …"); `POST /api/assist/sessions`, Ask about a call and Get ready `402 budget_exhausted` with `reason: "ai_paused"` (`fallback` as for a spent allowance); suggestions asked for and Practice's questions get the stream error `budget_exhausted`; a relay token refreshed meanwhile has `budget.cents_left: 0` and `screen_looks_left: 0`; call reports and automatic titles wait (a title is then the first words); a screen shared meanwhile is not described (it keeps the text the device read on it). An answer on its way is never cut. Live Translate keeps its own budget. **Views:** a workspace's views cost at most US$15 a month (Admin › Settings › Recording › Engine per language › Views budget per workspace; empty for none), past which `POST /api/transcripts/{id}/views` answers `409 views_unavailable` ("This month's views are used up for this workspace. They start again next month; the transcript is here in its own words."); a transcript of more than 120 000 characters gets none (Longest transcript for views; "This transcript is too long for views. Read and search it in its own words."); the reason is kept as the views' `failed` `error`. After an edit the views are made once the transcript has not changed for 2 minutes (Wait after an edit, 0 to 600 seconds; `status: "making"` meanwhile, and a `POST` makes them at once), so a run of edits makes them once. A run's usage row is written before each request at its worst case and set right after it, so a run stopped at its time limit is counted. **Minutes on their way:** the plan's monthly minutes count the final transcripts still being made (at their estimate, as Transcribe later's starts did since 2.0.0-j), oldest first: a final transcript that would pass the limit with those started before it fails with `error_code` `budget_exceeded` (Retry once there is room), so recordings uploaded at once near the limit cannot together pass it. Additions only, besides shorter sessions and keys.
2.0.0-be (proposed 2026-12-22, accepted when merged; built on 2.0.0-bd): the switch of the desktop's Windows 10 fix for Their voice. `ui_flags` (`GET /api/config`, `GET` and `PUT /api/account/ui`) gains `aud_win10_follow`: while it is `true`, the desktop on Windows 10 records Their voice (the other side of the call) from the speaker or headphones the call app plays on, not only from the default one. It is the one flag that starts on: `true` for everyone until the admin sets it to `off` in Admin › Interface flags (then only the admin's lists, workspaces and share of accounts get it), no `opt_in`, and "Switch back to classic" leaves it as it is. Unlike every other flag, the desktop reads it as `true` when it is missing (an older server). It is not a Call Assistant flag. Additions only.
2.0.0-bd (proposed 2026-12-22, accepted when merged; built on 2.0.0-bc): the Call Assistant's switches the apps read. `ui_flags` (`GET /api/config`, `GET /api/account/ui`) gains `ca_project_folder` (desktop screen help may read the call's project folder, on plans with that feature), `ca_mic_prompt_v2` (the desktop's "Record?" prompt's second look), `ca_privacy_v2` (every EchoLedger window private in calls by default, each with its own switch, desktop and phone), `ca_card_v2` (the Call Assistant card v2, desktop and phone) and `ca_prep_v2` (the desktop Assistant page's three choices and Get ready's new result): each off, or everyone, the admin's lists, no `opt_in`, like the v2.1 flags, and "Switch back to classic" leaves them as they are. The apps already read them; until now the server never sent them, so they were off. `false` from an older server. `GET /api/me/entitlements` `call_assistant.tiers` and Get ready's tiers follow each plan's **Standard model** and **Best model** switches in Admin › Plans (by default as before; the live modes don't change), and the Light lines of live calls and Get ready are settings there (90% by default; docs/API_ASSIST.md 1.10.7). Additions only.
2.0.0-bc (proposed 2026-12-22, accepted when merged; built on 2.0.0-ba, after 2.0.0-bb; docs/API_ASSIST.md 1.10.6): a running Call Assistant session's prep names and terms only in an AssemblyAI captions token. `POST /api/stt/token` for `live_captions` of the recording a running (not Practice) session sits beside gives the prep's terms only when the grant is AssemblyAI's, whose open stream takes them back at the session's end; an ElevenLabs grant (its terms in `ws_url`) and a Soniox grant in a busy AssemblyAI's place (its terms in `init_messages`) carry the project's and the server's `keyterms` only, as for plain captions. No new fields.
2.0.0-bb (proposed 2026-12-22, accepted when merged; V23-33, built on 2.0.0-ba; docs/API_ASSIST.md 1.10.5): Show on my phone. `ui_flags` (`GET /api/config`, `GET /api/account/ui`) gains `ca_phone_view` (off, or everyone; the admin's lists, no `opt_in`, like `ca_tiers`; `false` by default and from an older server): while it is `true` for the person, the desktop offers Show on my phone and the phone may follow the person's running Call Assistant session read-only. `POST /api/assist/companion` (`stt:token`, 30 a minute per person) mints the phone's companion token for the person's own running session in the device's workspace (`{"session_id"}` optional → `200 {"session_id", "relay": {"url", "token", "expires_at"}}`; the token has its own audience, `assist-relay-companion`, always with `role: "companion"`, at most 15 minutes, nothing to spend) and writes nothing: no money claimed, no refresh time, no usage row. `404` while the flag is off for the person (minting and refreshing alike), `403 wrong_session`, `409 session_not_live`, `409 companion_not_offered` (HTTP mode, or a relay whose `GET /healthz` doesn't list `companion` in its features with, when it names one, contract 1.10.5 or later), `503 provider_not_configured`, `429 rate_limited`. Details: docs/API_ASSIST.md "Sessions" and "Show on my phone". Additions only: older apps ignore the flag.
2.0.0-ba (proposed 2026-12-22, accepted when merged; plan CA-A9, built on 2.0.0-az): speech-to-text capacity on launch day. AssemblyAI starts 5 new live sessions a minute on its Free plan (Admin › Settings › AssemblyAI › New live sessions per minute, now 5 by default; one session per channel) and refuses the next with close 1008. `POST /api/stt/token` takes two optional fields: `protocols` (the grant protocols the app speaks besides `assemblyai_v3` and `elevenlabs_realtime`; `["soniox_rt"]` says it speaks Soniox's real-time stream) and `fallback: "soniox"` (sent after AssemblyAI refused the app's stream as busy, close 1008, and its quick retries). A start that would pass AssemblyAI's minute (the account's count for the whole site, or this device's or person's share), from an app that speaks Soniox, gets `200` with `provider: "soniox"` in the same shape (each grant `protocol: "soniox_rt"`, its own temporary key in `init_messages`), when Soniox's key is set and the language is one it takes here (English, Urdu, Arabic and the More languages, and Auto). `fallback: "soniox"` gets Soniox at once, within 2 minutes of this device's own AssemblyAI start and once per start; that start counts against the device's and the person's share again and raises the site's minute by its sessions (at most once in 10 minutes per device and per person, never past the limit); a hint without such a start is ignored (admitted as any other start). A Soniox key goes only to a device whose start was held back or refused in the last minute, once, opens its stream within 60 seconds, and Soniox has its own new sessions a minute: 4 per device, 6 per person, 30 per workspace, 120 for the site (config). Otherwise, and for every app that sends neither (older apps), the start waits as since 2.0.0-ae: `429 streaming_busy` with `Retry-After` and now also `retry_after_ms` in the body; when Soniox gives no key, `Retry-After` is at most 5. Dictation and a practice's speech follow the same rule. `POST /api/usage` with `provider: "soniox"` for `live_captions`, `dictation` or `practice` counts as AssemblyAI's live minutes do (the person's minutes, only for the time since the grant) and is priced at Soniox's real-time price (US$0.12 an hour per channel by default, Admin › Settings prices), outside Live Translate's budget. **Clients** (Mac, Windows and Android): send `protocols: ["soniox_rt"]` once Soniox's stream is in, keep "Starting…" on every 429 and 1008 (never "Failed"), retry AssemblyAI's 1008 twice with backoff, then ask with `fallback: "soniox"`. Additions only: older apps are unaffected.
2.0.0-az (proposed 2026-12-22, accepted when merged; Get ready's voice words, built on 2.0.0-ay; docs/API_ASSIST.md 1.10.2): the microphone that puts spoken words into a field (a box of Get ready's composer, or the answer to one of its quick questions). `GET /api/me/entitlements` gains `limits.prep.voice_words` (`true` while the server can hear them now, with ffmpeg and an engine set up: `POST /api/assist/preps/{id}/voice-words` → `{"text"}`, which adds nothing to the prep and takes one of the month's voice notes) and `call_assistant.server_features` (`["prep_voice_words"]`: what this server's Get ready does beyond API_ASSIST 1.9.0-t, whatever the plan); the apps show that microphone only when `voice_words` is `true`, and read it as `false` from an older server. Voice notes (`…/items/voice`) are unaffected. Additions only: older apps ignore them.
2.0.0-ay (proposed 2026-12-22, accepted when merged; V23-32, built on 2.0.0-ax): names heard right while the Call Assistant listens. `POST /api/stt/token` for `live_captions` of a recording a running (not Practice) Call Assistant session sits beside: `keyterms` (and every grant's `keyterms_prompt`) are the session's prep's names and terms (the company, the people, how the person introduces themself, then the tool words and the words of a list or alone on a line its preparation and files use most; any other name from the files, of one word or several, only when the person typed it in the prep too), merged with the project's and the server's own, de-duplicated, at most 100, each a name or term (at most 50 characters and 5 words), never a sentence; on AssemblyAI the grant's `min_turn_silence` is at least 128 (ms; plain captions keep theirs). `POST /api/assist/sessions` and `…/{id}/token` gain `captions` for a live session beside a recording (else `null`): `{"keyterms": [...], "assemblyai": {"update": {"type": "UpdateConfiguration", "keyterms_prompt": [...], "min_turn_silence": 128}, "restore": {…}} | null}` — send `update` on an already open AssemblyAI captions stream when the session starts, `restore` when it ends; `assemblyai` is `null` when the recording's captions run elsewhere. The session's own `stt` block gains `keyterms` (the prep's, with its own project's and the server's). Additions only: older apps ignore them.
2.0.0-ax (proposed 2026-12-22, accepted when merged; V23-08 practice, built on 2.0.0-aw): a practice's speech. `POST /api/stt/token` takes `use_case: "practice"` with `session_id` a Live Assist practice session the calling device started: dictation's engine and one channel (`me`); the server's monthly limit applies (`403 budget_exceeded`), the person's own transcription minutes don't, and Practice's budget must have room for 3 minutes of speech at dictation's price (`402 budget_exhausted`, "This month's Practice time is used up. It starts again next month."), so someone with no minutes left can still practise. Another person's session, a practice another device started, or an unknown id → `404 session_not_found`; a practice deleted, ended, abandoned (its app stopped refreshing its token, the sessions rule) or started 4 hours ago or more → `409 session_ended`; a session of theirs that is not a practice, or none, gets dictation's token and checks. Each practice token is the practice's grant: `POST /api/usage` with `use_case: "practice"` and that `session_id` is the practice's speech (one channel, whatever `channels` says, priced as dictation, stored as `practice` with its time but `billed_ms: 0`; its cost comes off the month's Practice budget with the practice's model calls and counts in the server's monthly spend, never in the person's minutes) only when it counts against this device's grants for the practice: grants still open (the token's lifetime, the provider's time to open the socket and its longest session, at most 4 hours, plus 5 minutes) with that much time left between them, oldest first (one report may take from two), all of the practice's reports within its own time (its end, or now, less its start) and a minute, the practice not deleted nor ended more than 5 minutes before (one still marked on ends where its app's last token ran out, `last_token_at` or its start plus the token's 15 minutes, the rule that ends abandoned sessions), and the report's cost within what Practice's budget has left. Any other such report is stored as `dictation` (the answer says so), never dropped, on the channels it reports or the device's latest speech token had, the more; another person's session or an unknown id → `404 session_not_found`, nothing stored. Apps that send `dictation` for a practice's token keep working (its limits apply, and its reports are dictation).
2.0.0-aw (proposed 2026-12-22, accepted when merged; plan CA-A10, V23-15, built on 2.0.0-av): the Call Assistant's counts per person. `GET /api/me/entitlements` gains `limits.go_deeper` and `limits.get_ready` `{"limit", "used", "resets_at"}` (Go deeper in units, a Best answer 2.5; Get ready in builds; defaults Free 0 and 3, Pro 30 and 30, Business 100 and 100, Personal 100 and 100 a month, editable in Admin › Plans; `used` never above `limit`; `limit: null` for the server's super admin) and `call_assistant` `{"tiers", "features", "trial", "view_as"}` (the models the plan gives, `light` | `standard` | `best`; its features, `screen_help` | `project_folder`; `trial`: `true` while the trial's own counts apply; the plan the super admin is viewing as, else `null`). `ui_flags` (`GET /api/config`, `GET /api/account/ui`) gains `ca_tiers` (off, or everyone; the admin's lists, no `opt_in`, like the v2.1 flags): while it is `true` for the person, the apps and the console show these counts in their plan comparisons; the public website's Pricing shows them only once it is on for everyone. The counts apply whatever the flag says. `false` from an older server. Additions only: older apps ignore them. Details: docs/API_ASSIST.md "Tiers and counts per person".
2.0.0-av (proposed 2026-12-21, accepted when merged; plan CA-A1 and D1, built on 2.0.0-au): the assistant's new name. `ui_flags` (`GET /api/config`, `GET /api/account/ui`) gains `ca_names` (off, or everyone; the admin's lists, no `opt_in`, like the v2.1 flags): while it is `true` for the person, the apps and the console call the assistant "Call Assistant"; while it is `false`, "Live Assist" as before. The public website says "Call Assistant" only once the flag is on for everyone. Only the words change: no route, field, claim, kind or error code is renamed (`live_assist`, `/api/assist/*` and the relay's names stay). `false` from an older server, so an app keeps the old name there. Additions only: older apps ignore it.
2.0.0-au (proposed 2026-12-19, accepted when merged; plan CA-A10 and CA-C6, built on 2.0.0-at): screen help's looks. `GET /api/me/entitlements` gains `limits.screen_looks` `{"limit", "used", "resets_at"}`: the pictures of a window a person may send to the Live Assist model this month (Admin › Plans, defaults Free 5, Pro 60, Business 200 per person), how many they sent (never above `limit`) and when the count starts again (the same moment as `limits.assist_seconds.resets_at`); `limit: null` for the server's super admin (no limit, `used` the looks really sent), `limit: 0` = no screen help in the plan. The relay token (docs/API_ASSIST.md, services/assist-relay/PROTOCOL.md) gains the claim `screen_looks_left` (the month's looks left, never below 0; the relay takes no picture without it, so the super admin's carries a large number, `assist.super_admin_screen_looks`, 100,000). The server counts a look from each usage record of `kind` `screen_help` with `trigger` `screen_look` and `outcome` `done` or `partial`; `screen_text`, `screen_repeat`, and an `error`, `cancelled` or `superseded` look are not looks. `ui_flags` gains `ca_screen_help` (off, or everyone; the admin's lists): the console shows the looks on its meter only while it is on, and the apps show screen help only while it is on. `GET /api/config/call-sites` (CA-A6) serves the web calling sites, as `GET /api/config/share-bars` serves its patterns. Words for the apps: "Screen help: 3 of 5 looks left", "Screen help: No limit". Additions only: older apps ignore them.
2.0.0-at (proposed 2026-12-18, accepted when merged; built on 2.0.0-as): `limits.assist_seconds` in `GET /api/me/entitlements` has `limit: null` for the server's super admin (no Live Assist limit), with `used` the seconds really used this month; the apps and the console say "Live Assist: No time limit" with no bar. Customers unchanged.
2.0.0-as (proposed 2026-12-18, accepted when merged; built on 2.0.0-ar): `limits.monthly_minutes.resets_at` in `GET /api/me/entitlements` is the end of the month the minutes are counted in, the 1st of next month in the console's time zone (Admin › Settings › display time zone), the same moment as `limits.assist_seconds.resets_at`; it was the 1st in Asia/Karachi whatever the console's zone.
2.0.0-ar (proposed 2026-12-18, accepted when merged; PR-H02 and PR-H09, built on 2.0.0-aq; see "Free-plan meter, feedback and WhatsApp support (since 2.0.0-ar)"): `GET /api/me/entitlements` gains `limits.assist_seconds` `{"limit", "used", "resets_at"}`, the month's live Live Assist time in seconds; `GET /api/config` gains `support` `{"whatsapp", "whatsapp_url"}`, the WhatsApp support number and its wa.me link (both `null` when the server has none); the new `POST /api/v1/feedback` keeps what a person writes with Send feedback (`201 {"id"}`, 10 an hour per person). Additions only: apps that ignore them are unaffected.
2.0.0-aq (proposed 2026-12-18, accepted when merged; PR-H06, the free Pro trial and the student offer, built on 2.0.0-ap; see "Free trial and student offer (since 2.0.0-aq)"): a new account's own workspace has Pro for 7 days at sign-up, once per person (its email address or Google account), with no payment. While it runs `GET /api/me/entitlements` answers the trial's plan in `plan` (and every feature and limit of it) and gains `plan.trial` `{"ends_at", "days_left", "after"}` (`after`: the plan the workspace is on again when it ends), else `null`; it gains `student_offer` `{"status": "none" | "pending" | "active" | "expired", "active", "percent", "plan", "email", "until"}` (`email` masked; `active` true while the student price applies, also when `status` is `pending` for a new link), or `null` while the offer is off. Plan changes count from the plan paid for: during the trial Pro is a move up from Free. A request for the student offer's plan by a person with the offer is priced with it: every upgrade request object gains `offer` (`"student"` when `percent` is the student offer's, else `null`). Activity gains the kind `plan_trial` (the trial started or ended), opening Plan & billing. Additions only: older apps show the plan as Pro during the trial and ignore the rest. **Clients** (Mac, Windows and Android ship together): show "Pro trial, 5 days left" from `plan.trial`, and the student price from `student_offer` (adding the university email is on the web).
2.0.0-ap (proposed 2026-12-15, accepted when merged; lower plans, built on 2.0.0-ao; see "Changing plan (since 2.0.0-ap)"): a person can ask for a lower plan as well as a higher one, with the same `POST /api/upgrade-requests` and payment flow. Only the workspace's owner or an admin may ask for a plan change, higher or lower (`403 not_allowed`, "Only the owner or an admin can change this workspace's plan."). **A change in behaviour:** until now any member could ask for a higher plan; members and viewers now get `403`. A lower plan approved while the paid plan still runs starts when that plan ends (no gap, no overlap); a lower plan that costs nothing (Free) needs no payment and is approved at once, starting then too, or at once when the plan has no end. One approved change waits to start per workspace: another request is then `409 plan_change_waiting` (with `plan` and `starts_at`). `GET /api/v1/plan-change?plan=` (`config:read`) previews a change: higher or lower, when it starts, whether there is anything to pay, and the person's storage, minutes, devices and seats against the new plan, how long recordings would be kept (with how many would move to Trash, and a ready sentence in the person's language), and the features that go. Any change, higher or lower, that keeps recordings for fewer days for anyone in the workspace needs `"confirm_retention": true` on the request, else `422 needs_confirm` (for a higher plan only from apps of 2.2.0 or later, by `X-App-Version`, and on the web: older apps ask for higher plans as before). Plans rank by their place, then their price in PKR; a plan that costs nothing is never above a priced one, and two plans that rank the same are `current` (not offered, `422` if asked for). The owner or an admin cancels a change that waits to start with `POST /api/v1/plan-change/cancel` (`sessions:write`; `404 not_found` when none waits, `409 plan_change_started` once it started); staff may cancel it too, and a staff plan change cancels it or moves it to the new end date. The preview counts storage on the day the plan starts (add-ons and bonus storage running then; `storage.addons_lost` when the plan takes no add-ons) and minutes only when it starts this usage month; a request with nothing to pay keeps `amount_due_pkr: 0`. The feature names and descriptions in `GET /api/me/entitlements` and the plan cards' `description` (there and in the preview) come in the person's app language (English or Urdu, as `GET /api/account` `language`), as the console shows them; a description staff wrote themselves stays as written. Same fields, no new ones. Below the person's use nothing is deleted: over the new storage, new recordings wait on the device (`507 storage_full`) until they free up space or get more; devices and members already in stay. Every upgrade request object gains `change` (`higher` | `lower`, null for storage and older requests) and `starts_at`; `GET /api/me/entitlements` gains `plan.next` (the change waiting to start, or null) and `change` on each plan card (`current` | `higher` | `lower`). Additions only: older apps list higher plans as before. **Clients** (phone and desktop): Change plan lists the lower plans too; before asking, show the preview (above all `storage.over`: "Your recordings take 30 GB; Pro has 20 GB. Nothing is deleted. New recordings wait on this device until you free up space."), show `plan.next` as "Moves to Pro on 1 Feb"; when the preview has `needs_confirm`, show `retention_days.message` with a confirm box and send `confirm_retention: true`.
2.0.0-ao (proposed 2026-12-15, accepted when merged; STO-C, the app version header, built on 2.0.0-an): the desktop and phone apps send `X-App-Version: <version>` (e.g. `2.2.0`) on every authenticated call. A valid value (`major.minor[.patch]` with an optional `-suffix` or `+build`, at most 32 characters) that differs from the device's stored `app_version` replaces it, at most once per device every 10 minutes; an invalid header is ignored, and the header never fails a call. The version checks of the call itself (`507 storage_full` or the 403 an older app knows, `limit_reached` or the code before it) follow a valid header over the stored version, so an app updated in place gets the new answer on its first call, without signing in again. Without the header nothing changes: the version from pairing or sign-in counts. Browsers, the console and request links are not devices and are not affected. `GET /api/v1/storage` gains `retention_days`: the person's own Keep recordings for in days (their choice held to the plan, the same days `GET /api/storage` sends), `null` when their recordings are never deleted. **Clients** (2.2.0 and later, STO-C): send the header on every API call, with the running app's version; show `retention_days` as "kept 30 days", or "kept forever" for `null`.
2.0.0-an (proposed 2026-12-15, accepted when merged; STO-D, storage add-ons, built on 2.0.0-al; lands after 2.0.0-am (STO-A), which it leaves as it is; see "Storage add-ons (since 2.0.0-an)"): storage can be bought without changing plan. `GET /api/v1/storage/addons` (`library:read`) lists the packs the person's plan may buy, their running add-ons and their newest storage request; `POST /api/v1/storage/addon-requests` (`sessions:write`, throttled as upgrade requests) asks for one (`403 addons_not_allowed`, `404 addon_not_found`, `409 request_pending`). A storage request is an upgrade request object with `kind: "storage"` and `addon`; it is paid, sent receipts and cancelled with the existing `/api/upgrade-requests/{id}/…` endpoints, and decided by staff in the same inbox. Every upgrade request object gains `kind` (`plan` | `storage`) and `addon` (null for a plan). `GET /api/upgrade-requests/latest` and `upgrade_request` in the entitlements stay plan requests only. `GET /api/v1/storage` gains `addons` (the running add-ons) and `get_more_url` (where Get more storage opens on the website). Activity gains `storage_addon_requested`, `storage_addon_approved`, `storage_addon_declined`, `storage_addon_ending` (3 days before an add-on ends) and `storage_addon_ended` (on the end day). Nothing renews by itself (bank transfer: no automatic payments, no proration): renewing is a new request, and one approved before the end starts when the old one ends (no gap, no overlap); not renewing is how to cancel. `GET /api/v1/storage/addons` also lists `upcoming` (renewals that start later). The request's `currency` is saved when it is made. Only additions: older apps ignore them. **Clients** (STO-C and later): Get more storage opens `get_more_url`.
2.0.0-am (proposed 2026-12-14, accepted when merged; STO-A, keeping recordings, built on 2.0.0-al): each person chooses how long recordings are kept and what goes (Settings › Storage › **Keep recordings for**: 7, 14, 30, 60, 90 days, Custom 1–3650, or Never delete; **What to delete**: Audio only, the default, or Everything), on the server, the same on every device. `GET /api/account` gains `retention`; `GET`/`PUT /api/settings/retention` and `GET /api/settings/retention/preview` are new; `GET /api/storage` and `GET /api/config` `retention_days` now give the person's own days (0 = never deleted); project objects gain `keep_forever` (`PATCH /api/clients/{id}` takes it); Library items gain `expires_scope` and `audio_deleted_at`; `GET /api/bin` items gain `audio_only`, and restoring one brings its audio back; Activity gains the daily kind `retention_warning`. The run is daily at 03:00 PKT and a dry run (it only logs) until an admin turns it off; Trash keeps 7 days by default (was 48 hours). See "Keeping recordings (since 2.0.0-al)". Additions only: older apps keep working and show the person's days where they showed the workspace's. **Clients** (Mac, Windows and Android ship together): Settings › Storage shows the two rows and the shorter-period preview; the project menu gains "Keep this project's recordings forever".
2.0.0-al (proposed 2026-12-14, accepted when merged; STO-B, storage limits, built on 2.0.0-ak, see "Storage (since 2.0.0-al)"): storage is counted per person (their own recordings, screen moments and project files, the Trash included; a recording shared with someone counts for its owner only) against their plan's storage plus any bonus storage. `GET /api/v1/storage` (`library:read`) gives used, total, the breakdown, the level and the hours left; `POST /api/v1/storage/free-up` (`sessions:write`) previews and applies freeing space. An upload that would pass the person's storage now answers `507 storage_full` (with `used_bytes`, `total_bytes`, `level` and `full_device_days`) instead of `403 storage_limit_reached` / `403 limit_reached` (`limit: storage_bytes`); reads, search, Ask, export, delete and transcribing stored audio keep working. Activity gains the kind `storage_alert` (with `level`), one item per person. Audio that Free up space sent to the Trash shows as the session's `audio_deleted_at`, does not play, export or transcribe while there (`409 audio_in_trash`), and comes back with `POST /api/sessions/{id}/audio/restore` (`sessions:write`, `409 audio_gone` once the Trash let go of it). Apps before 2.2.0 (by the device's `app_version`, desktop and phone alike: every shipped 2.0.x and 2.1.0 included) never see the `507`: they get the code they already treat as "keep it, do not retry", with the same message and fields: `403 limit_reached` from v1.6.0, `403 storage_limit_reached` before; browsers, the console and request links get the `507`. **Clients** (2.2.0 and later, STO-C): treat `507 storage_full` as "keep it on the device, show Free up space / Get more storage", not as an error to retry.
2.0.0-ak (proposed 2026-12-11, accepted when merged; MOM-01c, built on 2.0.0-aj): `POST /api/sessions/{id}/screens` takes an optional `ocr_text`, the text the device read on the picture (at most 20000 characters; kept without control characters or bidi overrides, trimmed to 4000, searchable at once). The server's own reading replaces it when it has text; the device's is the fallback.
2.0.0-aj (proposed 2026-12-11, accepted when merged; MOM-01b, built on 2.0.0-ah): `POST /api/sessions/{id}/screens` no longer refuses screens per hour (it refused the 121st of any hour); 400 a recording stays, and its refusal is now `409 screen_limit_reached`, for that one screen only (`too_many_screens` before, which older apps took as "send no more" for the whole recording). Apps refuse the one screen and keep capturing and sending the rest.
2.0.0-ai (proposed 2026-12-12, accepted when merged; UX-09, archived projects, built on 2.0.0-ah; lands after 2.0.0-aj, which it leaves as it is): every project object gains `archived_at` (ISO-8601 or `null`). `POST /api/clients/{id}/archive` archives a project with every subproject in it; `POST /api/clients/{id}/unarchive` brings it back with its subprojects and any archived project above it. Both answer `200 {"data": <client>}`, are idempotent and are for the person who made the project only, like `PATCH`. `GET /api/clients` leaves archived projects out, and `?archived=1` lists them with the rest. Making or moving a project into an archived one is `409 project_archived`, and a name taken by an archived project in the same folder is the usual `422 validation_failed` with its own message. `nested_session_count` counts every recording below a project, archived subfolders' included (what `include_subfolders=1` lists); `children_count` counts only the subfolders listed under it. See "Archived projects (since 2.0.0-ai)". Additions only: an older app does not show archived projects in its list. **Clients** (Mac, Windows and Android ship together): the desktop's Projects panel asks `GET /api/clients?archived=1` and folds the archived ones last; the project menu's Archive and Unarchive send the two routes. The phone shows the default list, with Archived (`?archived=1`, the rows with `archived_at`) at its end.
2.0.0-ah (proposed 2026-12-11, accepted when merged; LIST-07, imported files and the row's snippet): an imported file (`skip_duplicate`, the console's Upload, or a file sent through a request link) gets the automatic title like any recording, as its file's name is not a title anybody chose; the name is kept in the new `file_name` of Library items and `GET /api/sessions/{id}` (null when the recording was not imported), for Details. The apps send the name as the `title`, as before. A rename still always wins. A Library item's `transcript.preview` names no speaker when one person spoke ("Remember to send the invoice.", not "Speaker: Remember…"), and the speakers by their names where the person named them when more did ("Me: Hello.\nOmar Khan: Hi."). Only an addition and a change of words: older apps show the new title and snippet as they are, and ignore `file_name`.
2.0.0-ag (proposed 2026-12-11, accepted when merged; REC-02, a recording of several people in one room): `POST /api/sessions` takes `recording_mode`, `"in_person"` or `null` (absent = `null`): several people in one room on one microphone, the desktop's Record now with no meeting (Source `other`). Its final transcript tells the speakers apart on one channel (AssemblyAI speaker labels, ElevenLabs diarize, Soniox speaker diarization; Groq Whisper cannot, and keeps one speaker), each line on channel 1 as `Speaker 1`, `Speaker 2`, … in the order they first speak, the same on every engine (AssemblyAI's `Speaker A` before is `Speaker 1` now). A library item carries `recording_mode`. A voice note, and any recording without the mode, stays one speaker. Improve's Speakers (2.0.0-ab) applies to the same three engines on one channel, so `speakers_supported` is true for a one-channel recording whose engine is AssemblyAI, ElevenLabs or Soniox (it was AssemblyAI only). A recording in one room goes to the first engine on its language's list that tells speakers apart and has its key (Groq Whisper only after them; the console can switch this off for cost, on by default); the Free plan's own Groq key stays Groq. `recording_mode` on a voice note is a `422`. The Library's kind `other` is labelled **Recordings** on every platform; the kind, the address word and the facets stay `other`. Additions, and two changes to what was there: one channel's speakers are `Speaker 1`, `Speaker 2`, … on every engine (AssemblyAI's were `Speaker A`, `Speaker B`; one speaker found when they were asked for is `Speaker 1`), and `speakers_supported` is true for ElevenLabs and Soniox too. **Clients** (Mac, Windows and Android ship together): the desktop's Record now with no meeting sends `"source_app": "other", "recording_mode": "in_person"`; every app labels the `other` tab Recordings (Urdu ریکارڈنگز).
2.0.0-af (proposed 2026-12-11, accepted when merged; UX-05, Shared › By me; lands after 2.0.0-ak, which it leaves as it is): `GET /api/sent` with neither `session_id` nor `client_id` lists everything the person sent in the workspace, newest first (at most 200), instead of `422`; each row gains `session_id` (a recording sent, else `null`) and `client_id` (a project sent, else `null`). Additions only. **Clients** (Mac, Windows and Android ship together): Shared becomes one view with two tabs, With me (`GET /api/shared-with-me`) and By me: what you sent to people (`GET /api/sent`), your links (`GET /api/shares`) and your request links (`GET /api/request-links`); on a server before this one `GET /api/sent` answers `422`, and By me shows your links and request links only.
2.0.0-ae (proposed 2026-12-11, accepted when merged; PILL-05, built on 2.0.0-ad, which lands just before it): `POST /api/stt/token` for AssemblyAI live captions answers `429 streaming_busy` (with `Retry-After`) when a new live session would take more than this device's or this person's share of the account's new sessions this minute (half the limit, at least 2) or more than the account allows (Admin › Settings › AssemblyAI › New live sessions per minute: 200 by default, 5 for a free account); one session is counted per channel and a grant that fails is given back. Also answered, with `Retry-After: 2`, when the server is too busy to count within 3 s. Nothing was started. **Clients** (Mac, Windows and Android ship together): show a calm "Connecting…" (never an error, never stopping the recording) and ask again after `Retry-After`; the desktop keeps one live stream per recording for captions and Live Assist. The refusal reports of 2.0.0-ad come from AssemblyAI sessions only, each kind once a recording; Live Translate (Soniox) sends none.
2.0.0-ad (proposed 2026-12-11, accepted when merged; ADM-01, the no-credit alert): `POST /api/v1/stt/refusals` `{"kind": "no_credit" | "bad_key" | "too_many" | "other", "source": "captions" | "assist" | "dictation" | "phone"}` → `204`, with `stt:token`, 12 a minute per device and 24 a minute per person, counted only from a device the server gave an AssemblyAI streaming token (`stt/token`) in the last 4 hours and a minute, as long as a recording may still get one and longer than the 3 hours one token's live session lasts (`403 not_allowed` for a role that cannot record). The server counts refusals per day, kind and source (nothing about the device or the provider's words), and its own AssemblyAI token requests refused for no credit or a bad key count too; for `no_credit` and `bad_key` it also keeps, for two days, which accounts reported one. One report can raise the alert: the admin console shows a red banner while there was a `no_credit` or `bad_key` refusal in the last 24 hours, with how many accounts reported it (and which, for super admins), and the super admins get at most one email a calendar day while new ones come; while it cannot be sent, a `server_problem` Activity item instead. See "Refused live sessions (since 2.0.0-ad)". Additions only. **Clients** (Mac, Windows and Android ship together): when AssemblyAI closes or refuses a live session for no credit (insufficient funds, a negative balance), a key it does not accept, or too many sessions at once, send one report per refused session (not per retry) through the usual queue, and drop it on `403`, `404` (a server before this one), `422` and `429`. Live Translate's refusals are not reported: it runs on another engine.
2.0.0-ac (proposed 2026-12-11, accepted when merged; RTX-01 review, ships with -ab): `GET /api/sessions/{id}/improve` answers `{"job": {…} | null, "estimate_minutes": int | null, "speakers_supported": bool}`, and the session's `improve` is that same object. `estimate_minutes` is what an Improve would use of the plan, as the usage ledger bills it (the length in minutes times the channels its engine bills); `null` when nothing is billed (the person's own key on the Free plan), and the apps then hide "Uses about N min". `speakers_supported` is false when the Speakers choice is not used (Urdu and Arabic, and calls, whose two channels already tell the sides apart), and the apps then hide Speakers. The job's `minutes` follows the same rule and is `null` when nothing is billed. `DELETE /improve` and `POST /versions/{transcript}/use` answer `409 busy` while another start, stop or switch of the same recording is under way; a run that finished before the stop is not stopped (the job is `done`). A job that ends `done` or `failed` posts `transcript_ready` or `transcript_failed` to the person's Activity, as any transcript does. **Clients** (Mac, Windows and Android ship together): show `estimate_minutes` and hide its line when it is `null`; hide Speakers when `speakers_supported` is false; read `improve.job` from the session instead of `improve`.
2.0.0-ab (proposed 2026-12-11, accepted when merged; RTX-01, Improve a transcript, see "Improve a transcript (since 2.0.0-ab)"): `POST`, `GET` and `DELETE /api/sessions/{id}/improve` (one job per recording, its state `waiting` · `running` · `done` · `failed` · `cancelled` and `progress` 0–100; the recording's own language unless one is picked, never English by itself; `speakers`), `GET /api/sessions/{id}/versions` and `POST /api/sessions/{id}/versions/{transcript}/use` (the transcript an Improve replaced is kept 30 days as kind `previous` and can become the transcript again); `GET /api/sessions/{id}` gains `improve`. `POST /api/sessions/{id}/retranscribe` is an Improve with the language it names: a second request while one waits or runs answers with that run and `job`. A library item's `alternate_*` fields fall back to the newest `previous`, so older apps still show it as the previous version. Additions only.
2.0.0-aa (proposed 2026-11-25, accepted when merged; UX-18, avatars in Activity): each item of `GET /api/activity` gains `actor`, the person the item is about, or `null`: `{"id", "name", "avatar_url", "avatar_version", "avatar_color"}`, the same person fields the API gives everywhere else (2.0.0-l, 2.0.0-r §6). It is set only on items about one person (a recording sent to you: its sender; a receipt asked for by staff: that staff member; unusual use: the person), and only in the recipient's own list. The picture's URL is the usual signed, versioned one, given only here where the person is shown. Additions only. **Clients** (Mac, Windows and Android ship together): the desktop and the phone show the actor's picture in the item's icon place, or their initials in `avatar_color` without one, cached by `id` and `avatar_version` like every avatar; with `actor` `null`, the kind's icon as today.
2.0.0-z (accepted 2026-11-25; decision 20, the badge's waiting calls): a call still being recorded is not waiting. `PATCH /api/sessions/{id}` takes `ended_at` (and `duration_ms`) while the session is still `recording`: the call is over and the person's choice is pending. A call is **waiting** when its session is `recording` and has `ended_at`, or started more than 4 hours ago (older apps that never send it). That one rule is used by the `waiting` view, the badge, Needs you and `facets.state`; a `recording` session that is not waiting has the state `waiting_to_upload`. Additions only. (Built on 2.0.0-w, -x and -y, which land just before it.) **Clients** (Mac, Windows and Android ship together): when a call with an open session ends, both apps send `PATCH /api/sessions/{id}` with `ended_at` and `duration_ms` before they show the choice (the after-call card or notification). It goes through their retry queue; `409 not_recording` and `422` drop it. Both read the waiting rule the same way: the desktop's `facets.ts` and the phone's `LibraryFacets.kt` make a `recording` session `waiting` only with `ended_at` or more than 4 hours after `started_at`, and `waiting_to_upload` otherwise, checked against the shared `web/tests/Fixtures/library-facets.json` (recording 41 has `ended_at`).
2.0.0-y (accepted 2026-11-25; bulk Mark as read / unread): `POST /api/sessions/opened` and `DELETE /api/sessions/opened` take up to 200 ids and do for each what `POST` and `DELETE /api/sessions/{id}/opened` do for one, in one call: `200 {"done": [...], "not_found": [...]}`, a recording the person cannot read listed back, never an error for the whole batch. Additions only. (Built on 2.0.0-w and -x, which land just before it.) **Clients** (Mac, Windows and Android ship together): Mark as read and Mark as unread on a selection send one `POST` or `DELETE /api/sessions/opened` per 200 ids instead of one request each. Both apps set `opened` on the rows from `done` and drop the ids in `not_found` from the selection without an error. The phone also gains Mark as read and Mark as unread for one recording (2.0.0-t's `DELETE /api/sessions/{id}/opened`), which it lacks (decision 25).
2.0.0-x (accepted 2026-11-25; CC5, docs/PLAN_CALL_CHOICE.md and docs/PLAN_CALL_RULES.md §3, see "Choices that follow the account (since 2.0.0-x)"): the rest of the call choice's state is kept for the account too, behind the same `call_rules` flag: the two privacy switches (`hide_live_words`, `block_screenshots`), the first-time hint, the "Always do this?" streak and whether it was offered, and the contacts and Sources whose "Always …?" offer the person turned down. `preferences` in `GET /api/call-rules` and in `call_rules` of `GET /api/config`, `PATCH /api/call-rules/preferences`, and `POST` / `DELETE /api/call-rules/declined`. Additions only, no migration. **Clients** (Mac, Windows and Android ship together): behind the same flag, both apps read `preferences` from `call_rules` in `GET /api/config` instead of their own copies, apply `hide_live_words` and `block_screenshots` as their system allows, and send each change with `PATCH /api/call-rules/preferences`, one key at a time (the first-time hint, "Always do this?" offered, the streak). An "Always … for Ahmed?" offer turned down or ignored is `POST /api/call-rules/declined`, and undoing it is `DELETE`; neither app offers it again for anything in `declined` of `GET /api/call-rules`.
2.0.0-w (accepted 2026-11-24; B5, docs/PLAN_CALL_RULES.md, see "Call rules (since 2.0.0-w)"): the person's call rules, kept on the server for every device of the account: the "After each call" default (`ask` | `always_transcribe` | `always_audio` | `dont_record`) and "When to ask", the short-call setting, and rules per contact, per contact group and per Source, with one order (contact, then group, then Source, then the default). New routes under `/api/call-rules`, `call_rules` in `GET /api/config`, and the interface flag `call_rules` (off for everyone but the admin's lists at first). Additions only: an app that does not know them keeps its own per-device setting. **Clients** (Mac, Windows and Android ship together): only while `ui_flags.call_rules` is true, both apps read `call_rules` from `GET /api/config` and decide each call by "Which rule wins"; their call rules screens read `GET /api/call-rules` and save with `PUT /api/call-rules/settings` and `POST`, `PATCH` and `DELETE /api/call-rules/{id}`. A `dont_record` for a Source or the default stops capture before it starts on both. For a contact, Android (Full) reads the number at ringing and captures nothing; the desktop and the Play build stop and delete as soon as the contact is known, and say exactly that (decision 25). Groups are Android (Full) only, asking for the contacts permission when a group rule is first used; the desktop offers none. With the flag off or the key absent, each app keeps its own per-device setting.
2.0.0-v (accepted 2026-11-25; W-INC-1125): a new Activity kind, `server_problem`, for super admins only, when the server's PHP lacks what uploads need, with the fix in its body; one item per problem, `resolved` when the server's check passes again. See "Activity centre". An addition only: an app that does not know the kind shows its title and body.
2.0.0-v, an addition (accepted 2026-11-25; no new letter): a seventh v2.1 interface flag, `v21_urdu` (the desktop: the app's words in the account's language, Urdu), the same as the other six (`off` or `everyone`, no `opt_in`); see "v2.1: flags, Activity, upload retries, the badge, states and the profile (since 2.0.0-r)". An app that does not know it ignores it; it is `false` on an older server. **Clients** (Mac, Windows and Android ship together): the desktop shows its words in Urdu while the flag is on and the account's `language` is Urdu; the phone follows the account's `language` without this flag (its v2 is already in Urdu).
2.0.0-u (accepted 2026-11-24; v2.1 BE-06 "The profile inside the apps"): the names of the 8 `avatar_color` colours follow the design tokens (DES-08): 2 is cyan and 3 is olive, not indigo and purple (the design bans purple, indigo and violet). Names only: the numbers 0 to 7, their order and every field stay as they are, so older apps keep working (they read and send the same indexes).
2.0.0-t (accepted 2026-11-24; v2.1 UX-22 "Mark as unread"): `DELETE /api/sessions/{id}/opened` takes back the asking person's open of a recording, so it reads as unread again (`opened: false`, in Unread and its count) on every device. Idempotent, the person's own read state only, nothing else of the recording changes. Additions only: older apps never send it.
2.0.0-s (accepted 2026-11-24): a sixth v2.1 interface flag, `v21_win_titlebar` (the desktop on Windows: the custom title row), the same as the other five; see "v2.1: flags, Activity, upload retries, the badge, states and the profile (since 2.0.0-r)". An addition only.
2.0.0-r (accepted 2026-11-24; v2.1 Polish, see "v2.1: flags, Activity, upload retries, the badge, states and the profile (since 2.0.0-r)"): five interface flags (`v21_aftercall_notify`, `v21_aftercall_card`, `v21_panel_flyout`, `v21_zoom`, `v21_preview_pane`, each `off` for all but the admin's lists at first); one Activity item per recording and kind with `repeat_count`, `group` and `resolved`, and `GET /api/activity/groups`; the upload retry schedule in `GET /api/config` (`upload_retry`) and `POST /api/activity/retry-all`; `GET /api/badge`, the one Activity number; the glossary's states as `facets.state` and the facets' `states`; and the profile inside the apps (`language`, `avatar_color` on `GET` and `PATCH /api/account`). Additions only: nothing is renamed or removed.
2.0.0-q (accepted 2026-11-24; the Library's kinds, see "The Library's kinds (since 2.0.0-q)"): every recording has exactly one kind, `call`, `meeting`, `voice_note` or `other`, worked out from its Source, so the Library's tabs always add up to All. Imported files and any Source that is not a call, a meeting or a voice note are `other`, and the tabs gain **Other**, shown only when its count is above 0. A library item's `facets` carries `kind`; `GET /api/library/facets` answers `kinds`, the count of each kind for the filters and the search, which add up to `total`. The console's address takes `kind=other`. The shared test file gives every recording its kind and every filter set its kinds. Only additions, nothing stored: older apps ignore `kind` and `kinds` and keep their four tabs.
2.0.0-p (proposed 2026-11-23, accepted when merged; the Library's filters and views, see "Library filters (since 2.0.0-p)" and "Saved views (since 2.0.0-p)"): one definition of every Library filter (Date, Source, Device, Project, Language, Status, Labels, Marked, Bookmarks, each with "is" and "is not", and the search) and of "Needs you", the same on the server, the desktop and the phone, with a shared test file of recordings and their counts (`web/tests/Fixtures/library-facets.json`). `GET /api/library` takes `filters` and `q` (the search: every word somewhere among the title, the transcript and the project path), and `view=needs_you` / `view=unread`; its answer carries `views_version`. Every library item carries `facets` (its Source, Status and Language) and `processing_since` (when its current upload or transcript attempt began, for Needs you's "stuck"). New `GET /api/library/facets` (the filter panel's counts, Needs you and the sidebar's counts) and saved views: `GET`/`POST /api/views`, `PATCH`/`DELETE /api/views/{id}`, `PUT /api/views/order`, at most 30 a person. New codes `views_limit`, `view_not_found`. Only additions: older apps ignore them.
2.0.0-o (proposed 2026-11-22, accepted when merged; B12, see "Ask about a recording and across recordings (since 2.0.0-o)"): Ask beyond one project. `POST /api/sessions/{id}/ask` asks about one recording of the person's (its transcript and its notes) and `POST /api/ask` across all of their own recordings in the workspace, with the request, answer, citations, throttle, plan feature and AI budget of `POST /api/clients/{id}/ask`. New code `409 no_transcript` (nothing transcribed to ask about). Every Segment carries `language` (the line's language when the engine knew it: `ur`, `en`, `ar`…; `null` otherwise and on every line before 2.0.0-o), so the apps can skip a language's lines; `POST /api/sessions/{id}/transcripts` takes it too. Only additions: older apps ignore them.
2.0.0-n (proposed 2026-11-21, accepted when merged; U19 "Roman Urdu by default"): `views.status` (a transcript's `views`, `GET /api/transcripts/{id}/views` and a library item's `transcript.views`) is `making` from the moment a finished transcript's default view is on its way, also before its job has started (`progress` is `{}` until the job counts the lines), so apps show "Converting to Roman Urdu…" at once; a `making` that moved no line for 20 minutes, and a view that never started within 20 minutes of the transcript (until 24 hours after it, `none` then), is `failed` (`error` "Converting took too long. Try again."), never busy for ever, and `POST` starts it again. A library item's `transcript.views` counts only views made (or failed) after the transcript's last edit. A library item's `transcript.preview` is in the default view once it is `ready`, and the new `transcript.preview_view` (`"roman"` | `"urdu"` | `"english"` | `"original"`) says which, so rows need not fetch the views. A recording that opens in Roman Urdu gets its automatic title in Roman Urdu, and an automatic title in Urdu letters is written again in Roman Urdu when the view is made. No other field changes.
2.0.0-m (proposed 2026-11-21, accepted when merged): lists (B11, see "Lists (since 2.0.0-m)"). A person's lists are their labels with a name, a colour and a place in the apps' row, kept by the server so every device shows the same ones: `GET /api/lists`, `POST /api/lists` (an empty list), `PATCH` and `DELETE /api/lists/{key}` (rename or delete changes every recording of the person in one transaction) and `PUT /api/lists/order`. Labelling a recording makes its list when it is new (never for a label spelt All, Unread or Important, which stays a plain label). `GET /api/library/views` gives the labels in list order. A label's colour is its list's (`PUT /api/labels/color` and `label_colors` answer as before). New codes `name_reserved`, `list_exists`, `list_not_found`. Only additions: older apps ignore them.
2.0.0-l (proposed 2026-11-21, accepted 2026-11-21, served when merged, after 2.0.0-m): the person's account and security from the apps — name, profile picture (`avatar_url` and `avatar_version` beside every person shown), email change, password, sign-in methods, browsers and devices of every workspace, two-step setup, phone passkeys, Keep my account through sign-in (`403 deletion_scheduled`, then `"keep": true`), `error_codes` beside `errors`. Additions only, except that an app sign-in during a deletion's grace now answers `deletion_scheduled` instead of `not_allowed`. See "Account and security from the apps (since 2.0.0-l)".
2.0.0-k (proposed 2026-11-21, accepted when merged): a call's title comes from the person called (see "Title from the person"): a person's own title (any rename wins), then "Call with <name>" or the number, then the automatic title. `title` is that title; the new `title_source` (`own` | `person` | `auto` | `app`) says which, and `title_auto` stays `true` only for `auto`. Outside the account (share links, exports, WhatsApp, the audit log) the title never names the person called.
2.0.0-j (accepted 2026-11-21): "Audio only and Transcribe later" (1.8.0-e) is served: the three endpoints, `audio_only`, `transcribe_estimate` and projects' `transcribe_calls`. Clarified where the server had to decide: minutes are plan minutes (0 on the person's own key or an on-device engine); the estimate lists only the person's audio-only recordings among the ids (what bulk would start); bulk on Free without an own key is `403 needs_transcription_key` and nothing starts; the open create takes `transcribe` too.
2.0.0-i (accepted 2026-11-21): the parity plan's row indicators (docs/PLAN_V2_PARITY.md section 3). Library items carry
`important`, `label_colors` and `expires_at`; `PATCH /api/sessions/{id}` takes `important` and answers with `opened`;
`POST /api/sessions/bulk` takes `important` and `unimportant`; `GET /api/library` takes `important=1|0`; `GET
/api/library/views` gives each label its `color`; the new `PUT /api/labels/color` sets one. The unread dot is the
existing `opened` (since v1.3). Only additions: older apps ignore the new fields. See "Important, label colours and days
left (since 2.0.0-i)".
2.0.0-h (accepted 2026-11-18): `POST /api/sessions/export` takes `html` too (parity plan 3: Export ▸ Web page for many recordings); the words are escaped in each page.
2.0.0-g: the design switch both ways (docs/PLAN_V2_PARITY.md section 0): each `ui_v2.*` flag has an availability (`off`,
`opt_in`, `everyone`); a person's own design choice (`classic`, `v2` or none); `GET /api/config` and the new `GET
/api/account/ui` carry `ui_design`; `PUT /api/account/ui` takes `{"design": …}` (the 2.0.0-a `{"classic": …}` still works).
See "The design switch (since 2.0.0-g)".
2.0.0-f: `503 server_busy` on picture uploads when the server is decoding as many pictures as it allows.
2.0.0-e: meeting assets (v1.8 P4): screens' `file_name` and `said`, near-duplicates, 120 an hour, 320 px thumbnails,
the pack's `text` format, `screens/` in the ZIP, parts of the printed pack.
2.0.0-d: inviting people (email invitations with 1/7/30 days, invite links, seats) and help (guides, what's new,
support messages), v1.8 P6.3 and P6.4.
2.0.0-c: the account export includes Live Assist; deleting the account erases it.
2.0.0-b: `GET /api/config` gains `"trash": {"keep_hours": 48}`, how long a deleted recording can be restored; the apps
show this number and never a fixed one (missing on an older server: 48).
2.0.0-a: `GET /api/config` gains `ui_flags` and the new `PUT /api/account/ui`; see "Interface flags (since 2.0.0-a)". The
Live Assist contract is [API_ASSIST.md](API_ASSIST.md), frozen at the same date.
1.8.1-b: the new `error_code` `own_key_rejected` (the person's own Groq key was refused), and `recording_missing` also
covers audio that is no longer stored; `stt/token`'s 503 names no engine; transcript exports carry `provider` only
for the super admin.
1.8.1-a: a failed transcript's `error` is the plain sentence of its `error_code` only — never the provider's own text
(bugs D-129/D-131); the same sentences in Activity; see "Transcript `error_code` messages".

**What changed in v1.1** (everything else is unchanged from v1 and stays valid):

- `GET /api/config` gains `api_version` and a `usage` block (monthly usage and limit).
- Open sessions: `POST /api/sessions` without `artifacts` creates a session in status `recording`; the new
  `POST /api/sessions/{id}/finish` attaches the artifacts later. The one-shot create stays valid.
- `POST /api/stt/token` requires `session_id` for `live_captions` and is refused when the monthly limit is reached.
- New `POST /api/usage` (idempotent streaming usage reports).
- Business errors carry a machine-readable `code`; `429` always sends `Retry-After`.
- `complete` answers `422 verification_failed` when the whole file does not verify; a failed upload is sent again.
- Library sync: `since` is inclusive; a malformed cursor is `422`; transcript changes bump the session.
- New source apps `whatsapp_web` and `microsoft_teams`.
- Transcripts carry an `error_code`; `rotate-token` keeps the old token's abilities; a range past the end is `416`.

Every addition below is marked **(since v1.1)**.

## Conventions
- Base URL: `{APP_URL}/api`. HTTPS only in production. JSON (`Accept: application/json`) except chunk bodies and audio.
- Auth: `Authorization: Bearer <device token>` (Sanctum token owned by a `Device`). Abilities on every device
  token: `config:read`, `stt:token`, `sessions:write`, `recordings:upload`, `library:read`.
- App version **(since 2.0.0-ao)**: device apps send `X-App-Version: <version>` (e.g. `2.2.0`) on every authenticated
  call. A valid value (`major.minor[.patch]`, optional `-suffix` or `+build`, at most 32 characters) counts over the
  device's stored `app_version` for that call's version checks, and replaces the stored one when it differs (at most
  once per device every 10 minutes). An invalid header is ignored; the header never fails a call.
- IDs are ULIDs (26 chars). Timestamps are ISO-8601; the server stores and returns UTC (`2026-10-24T09:00:00+00:00`)
  and accepts any offset on input (`…Z`, `…+05:00`), converting it to the instant it names **(since v1.1)**.
  Durations in ms.
- Errors use Laravel's shape plus a machine-readable `code` **(since v1.1)**:
  `{"message": "…", "code": "…", "errors": {"field": ["…"]}}` (`errors` only on validation failures).
  Clients branch on `code`, never on `message`. Messages never name internal classes **(since v1.1)**.
  `401` token missing/expired/revoked (client must re-pair) · `403` missing ability, or monthly limit reached ·
  `404` · `409` conflict · `413` body too large · `416` range not satisfiable · `422` validation ·
  `429` rate limited — the response always carries `Retry-After` (seconds) and clients wait at least that long
  before the next request to the same route **(since v1.1)** · `502`/`503` speech provider unavailable.
- Rate limits: pairing 5 per minute per IP; `stt/token` 30 per minute per device; recording upload routes
  (`GET /api/recordings/{id}`, chunks, complete) 600 per minute per device; every other authenticated route 240
  per minute per device **(since v1.1: upload routes are no longer also counted against the general limit)**.
- `GET /api/config` → `api_version` tells a client which contract the server speaks **(since v1.1)**. When the field
  is absent the server is v1: clients then skip open sessions, `session_id`, `POST /api/usage` and use the one-shot
  `POST /api/sessions`.
- Device apps pin the server's SPKI SHA-256 set (`pins`, current + backup) when the server lists one; with an empty list
  they check its certificate as every HTTPS client does. The relay's own pins (`relay_pins`) are always needed: without
  them an app does not connect to it. Provider WebSockets are NOT pinned.
- Provider API keys never appear in any response. Streaming grants are short-lived tokens only.

### Error codes (since v1.1)

| HTTP | `code` | Meaning | What the client does |
|---|---|---|---|
| 401 | `unauthenticated` | Token missing, expired or revoked | Stop syncing and uploading, keep local recordings, show the signed-out state |
| 403 | `missing_ability` | Token lacks the route's ability | Permanent: do not retry |
| 403 | `budget_exceeded` | Monthly limit reached: the server cap (message `Monthly transcription limit reached`) or, since B20, the workspace plan's minutes (message `Monthly limit reached — raise it in Settings`) | Keep recording without captions; show the message; do not retry until `usage.limit_reached` is false |
| 403 | `storage_limit_reached` | Until 2.0.0-al: a new recording would pass the workspace plan's storage (since then `507 storage_full`, which apps before v1.6 still get as this code); since v1.6, to apps older than v1.6, the plan's recordings a day or longest recording (message `Storage limit reached — raise it in Settings`) | Permanent for this upload: keep the recording on the device, show the message |
| 507 | `storage_full` | Since 2.0.0-al: the person's storage is full or the upload would pass it, counting uploads still under way (message `Storage full: new recordings can't be saved to your account. Free up space or get more storage.`); body as in "Storage (since 2.0.0-al)". Only to apps from 2.2.0 (by the call's `X-App-Version` since 2.0.0-ao, else `app_version`; desktop and phone), browsers, the console and request links: an app before 2.2.0 (every 2.0.x and 2.1.x) gets the same message and fields as `403 limit_reached` (from v1.6) or `403 storage_limit_reached` (before v1.6) | Keep the recording on the device (at most `full_device_days` days), offer Free up space and Get more storage; send it again once `GET /api/v1/storage` shows room |
| 403 | `device_limit_reached` | Since B20: pairing would pass the workspace plan's devices (message `Device limit reached — raise it in Settings`) | Show the message; do not retry |
| 403 | `not_allowed` | The role does not allow it: since v1.5 a viewer recording or uploading, or a non-admin device changing the shared vocabulary (someone else's recording or project answers `404` since v1.5: it is private to its maker); since 2.0.0-ck, from Soniox's cutoff (`2027-01-14T10:00:00Z`), `live-translate/token` for an app that does not list `soniox_rt_header`: "Live Translate needs the latest version of the app." | Permanent; show the message |
| 403 | `ai_budget_reached` | Since v1.4: the workspace's monthly AI budget for client workspaces (`client_ai.monthly_usd`, default $5) is used up; since v1.5 the plan's AI credits; since 2.0.0-bf also while the server's AI is paused ("AI is paused for now: this month's AI limit is reached. Try again later.") | Show the message; client notes and Ask wait until next month or a higher budget |
| 403 | `turned_off` | Since 2.0.0-bv: the admin turned the feature off for now (Admin › Settings › Monthly limit › Turn off now); `feature`: `dictation`, `live_translate`, `project_ai`; with Madad also `call_checks` and, for a call read without saving, `read_only`. Since 2.0.0-cz also, with `reason: "resting"` and no `feature`, while the AI provider takes no request of the server's account: client workspace AI, views, and Live Assist (docs/API_ASSIST.md 1.10.12) | Show the message; try again later, not in a loop |
| 403 | `feature_not_in_plan` | Since v1.5: the workspace's plan leaves the feature out (`feature`: `live_translate`, `screen_moments`, `ai_notes`, `connector`; since 2.0.0-cy also `call_translate`) | Hide the feature; show the message once |
| 403 | `seat_limit_reached` | Since v1.5: an invitation would pass the plan's seats | Show the message |
| 404 | `not_found` | Unknown route | Permanent |
| 404 | `session_not_found` | Session unknown, deleted, or (finish, stt/token) not created by this device | finish: create a new session with a new `client_ref`; delete: treat as done |
| 404 | `recording_not_found` | Recording unknown or its session was deleted | Drop the upload slot |
| 404 | `transcript_not_found` | Transcript unknown or its session was deleted | Refresh the library |
| 404 | `client_not_found` | `client_id` unknown or in another workspace | Clear the selected client and retry once without it |
| 404 | `device_not_found` | `DELETE devices/{id}`: the device is unknown or someone else's | Refresh the device list |
| 404 | `notes_not_found` | Since v1.4: `GET sessions/{id}/notes` for a recording without notes | Offer to write them (`POST sessions/{id}/notes`) |
| 404 | `memory_not_found` | Since v1.4: the memory line is unknown or belongs to another client | Refresh the workspace |
| 404 | `file_not_found` | Since v1.4: the client file is unknown or already deleted | Refresh the workspace |
| 404 | `suggestion_not_found` | Since v1.4: the suggested fix is unknown or was already accepted or dismissed; since 2.0.0-dm also when its words are gone from the line | Refresh the transcript |
| 404 | `rule_not_found` | Since v1.5: the filing rule is unknown or belongs to another project | Refresh the rules |
| 409 | `rule_exists` | Since v1.5: another project already has a rule with that kind and value | Show which project has it |
| 409 | `screen_limit_reached` | Since 2.0.0-aj: a recording keeps at most 400 screen moments (`too_many_screens` from older servers, also for 120 in an hour) | Drop that one screen; keep sending the others |
| 401 | `otp_required` | Since v1.5: the account has two-factor sign-in; send `otp` | Ask for the code and send again |
| 403 | `email_not_verified` | Since v1.5: the account's email is not verified yet | Say so; the console's email has the link |
| 409 | `owner_of_team` | Since v1.5: the owner of a workspace with other members must hand it over before deleting the account | Open the console's Workspace page |
| 422 | `invalid_credentials` | Since v1.5: wrong email or password (one answer for both) | Ask again |
| 422 | `invalid_otp` | Since v1.5: the two-factor code is wrong or used | Ask again |
| 422 | `invalid_code` | Since v1.5: the browser sign-in code is wrong, used, expired or for another verifier | Start the browser sign-in again |
| 429 | `too_many_attempts` | Since v1.5: sign-in locked for a while after failures | Wait for `Retry-After` |
| 422 | `invalid_parent` | Since v1.5: a project cannot go under itself or one of its own subfolders | Pick another folder |
| 422 | `too_deep` | Since v1.5: projects nest at most 4 levels | Pick a higher folder |
| 409 | `project_archived` | Since 2.0.0-ai: a project cannot be made in or moved into an archived project | Unarchive it first |
| 405 | `method_not_allowed` | Wrong HTTP method | Permanent |
| 409 | `upload_complete` | Chunk sent after the recording started assembling | Stop sending chunks; poll `GET /api/recordings/{id}` |
| 409 | `session_not_recording` | `stt/token`: the session is not in status `recording`, or is 4 hours old or older | Captions are unavailable for this recording; keep recording |
| 409 | `too_many_open_uploads` | 50 or more unfinished recordings exist for this device | Finish pending uploads, then retry |
| 409 | `too_many_open_sessions` | 10 or more sessions of this device are still `recording` | Finish or discard them, then retry |
| 409 | `current_device` | `DELETE devices/{id}` for the device making the request | Sign out in the device's own settings (`POST devices/sign-out`) |
| 409 | `nothing_to_export` | `sessions/export`: none of the chosen recordings has a finished transcript. Since 2.0.0-dl also `shared-with-me/{id}/save` of a film without one, or of a project that holds nothing else | Permanent for those recordings until they have one |
| 409 | `duplicate_recording` | `POST /api/sessions` with `skip_duplicate`: the same file (by SHA-256) is already a live recording of this workspace; `session_id` names it (since v1.4) | Mark the import as skipped (already in the Library); do not retry |
| 409 | `line_changed` | Since 2.0.0-dk: `PATCH transcripts/{id}` with `was`: the line says something else by now. Nothing of the request was saved; `index` names the line, `transcript` is the transcript as it is now | Show the newer words in the line and keep what was typed beside it; when the person asks for it, send it again with the newer words as `was` |
| 409 | `transcript_replaced` | Since 2.0.0-dk: `PATCH transcripts/{id}` with `was`, since 2.0.0-do also without it, except from Android: the recording shows another version by now (an Improve, "Use this version"). Nothing was saved; `index` as above, `transcript` is that version, with its own `id`. Since 2.0.0-do also `transcripts/{id}/suggestions/{suggestion}`, `/replace` and `/restore`, without `index`; since 2.0.0-dq so does `PUT sessions/{id}/speakers` with `transcript_id` | Show that version and keep what was typed beside its line at the same moment of the recording (the last one that starts at or before the middle of the old line); send it to that `id` only when the person asks for it, never by the old line number, which can be another sentence there. For the others show it with its own suggested fixes, say why nothing was changed, and never send the same again by yourself: a name typed for "Speaker 1" can be for the other person there |
| 409 | `views_unavailable` | `transcripts/{id}/views`: the transcript is not finished, or no Anthropic key is set (since v1.2); since 2.0.0-bf also the server's AI paused, the workspace's views budget for the month used up, or a transcript too long for views (the `message` says which) | Add the key, or wait for the transcript; otherwise show the `message` |
| 409 | `audio_in_trash` | Since 2.0.0-al: `sessions/{id}/retranscribe`, Transcribe or a copy of a recording whose audio is in the Trash (`audio_deleted_at`) | Offer Restore audio (`POST /api/sessions/{id}/audio/restore`) |
| 409 | `audio_gone` | Since 2.0.0-al: `sessions/{id}/audio/restore` after the Trash let go of the audio | Permanent: the audio is erased; the transcript stays |
| 409 | `cannot_retranscribe` | `sessions/{id}/retranscribe`: the recording's audio is not on the server (not uploaded yet, or erased; since v1.2) | Retry once the upload has finished |
| 409 | `ai_unavailable` | Since v1.4: client notes, brief or Ask without an Anthropic key in API Credentials | Show the message; retry after the key is added |
| 409 | `no_client` | Since v1.4: `POST sessions/{id}/notes` for a recording not filed under a project | File it under a project first |
| 409 | `keep_nothing` | Since 2.0.0-cy: the call is only read and nothing of it is kept, so nothing can be added to it, sent, shared or read later; also a create or an upload with the `client_ref` of such a call, up to 30 days after it | Throw away what was meant for it; do not retry |
| 409 | `session_saved` | Since 2.0.0-cy: `DELETE sessions/{id}?forever=1` for a recording that is saved already | Say that it is deleted from the Library |
| 409 | `ask_in_progress` | Since 2.0.0-bg: the same question (or `Idempotency-Key`) from the same person is still being answered | Wait a moment, then send it again with the same key |
| 409 | `no_transcript` | Since 2.0.0-o: `POST sessions/{id}/ask` for a recording with no finished transcript, or `POST /api/ask` when none of the person's recordings has one | Say there is nothing to ask about yet; ask again once a transcript is ready |
| 410 | `restore_expired` | `sessions/{id}/restore` after the 48-hour undo bin ended; since 2.0.0-cc also a submission part's restore after its 7 days; since 2.0.0-ce a list's restore after its minute | Permanent: the recording, part or list is gone |
| 413 | `too_large` | Body or declared size above the limit | Permanent |
| 422 | `validation_failed` | Field errors in `errors` | Permanent for that request |
| 422 | `session_required` | `stt/token` for `live_captions` without `session_id` | Open a session first (v1.1 clients); v1 clients lose captions only |
| 422 | `upload_incomplete` | `complete` while chunks are missing (`missing_chunks`) | Send the missing chunks, then call `complete` again |
| 422 | `verification_failed` | `complete`: the assembled file failed the size/SHA-256 check; the parts were discarded | Upload the whole file again from chunk 0 |
| 422 | `invalid_cursor` | `library` cursor is malformed | Restart paging without a cursor |
| 422 | `too_many_labels` | More than 20 labels on one recording | Permanent: remove some labels first |
| 422 | `name_reserved` | Since 2.0.0-m: a list can't be called All, Unread or Important (in English or Urdu: سب, نہ پڑھی گئی, اہم) | Ask for another name |
| 409 | `list_exists` | Since 2.0.0-m: the person already has a list of that name (capitals and spaces ignored); `name` is that list's | Say "You already have a list called …" |
| 404 | `list_not_found` | Since 2.0.0-m: no list of the person's has this key | Refresh the lists |
| 422 | `views_limit` | Since 2.0.0-p: the person already keeps 30 saved views in this workspace (`limit`: 30); nothing was saved | Say "You can keep up to 30 views. Delete one to save another." |
| 404 | `view_not_found` | Since 2.0.0-p: no saved view of the person's has this id (another person's view answers the same) | Read `GET /api/views` again |
| 409 | `part_removed` | Since 2.0.0-cc: a move names a submission part that is in Trash | Restore the part first |
| 422 | `message_too_long` | Since 2.0.0-cc: `POST /r/{token}/submissions` with more characters than the link takes (`limit`, `length`) or more than 1 MB of HTML | Shorten the message |
| 422 | `empty_submission` | Since 2.0.0-cc: a submission with no text and no files | Add a message or a file |
| 422 | `uploads_not_ready` | Since 2.0.0-cc: a submission names uploads that are not finished, not this link's or already sent (`upload_ids`) | Finish or drop those uploads, then send again |
| 422 | `voice_note_too_long` | Since 2.0.0-cc: a voice note longer than the link's `voice_note_max_minutes` (`limit_minutes`) | Record a shorter note |
| 403 | `send_token_invalid` | Since 2.0.0-cc: a request page call without its send token, or with one of another link or older than 24 hours | Open the page again (a new send) |
| 409 | `already_sent` | Since 2.0.0-cc: a send that made its submission is used for something else | Start a new send |
| 422 | `voice_unreadable` | Since 2.0.0-cc on request pages: the server could not read a voice note's length | Record it again |
| 422 | `upload_not_finished` | Since 2.0.0-cc on request pages: `complete` of a large file the server could not finish in the queue | Send the file again from chunk 0 |
| 409 | `label_limit_reached` | Since 2.0.0-ce: a 101st list (label) while `labels_v2` is on | Delete a label first |
| 429 | `rate_limited` | Throttled; `Retry-After` is always set | Wait `Retry-After` seconds |
| 429 | `streaming_busy` | Since 2.0.0-ae (PILL-05): `stt/token` for AssemblyAI would start more new live sessions this minute than this device's or this person's share (half the account's limit, at least 2 and at most 10) or than the account allows (Admin › Settings › AssemblyAI › New live sessions per minute: 5 by default since 2.0.0-ba, AssemblyAI's Free plan; 200 for a paid account); one session is counted per channel, and a grant that fails is not counted. Since 2.0.0-ba an app that speaks Soniox (`protocols: ["soniox_rt_header"]` since 2.0.0-ck; `["soniox_rt"]` or `fallback: "soniox"` alone only until Soniox's cutoff, `2027-01-14T10:00:00Z`) gets a Soniox grant instead, unless Soniox has no key, doesn't take the language here or gives no key (then `Retry-After` at most 5). `Retry-After` is the seconds to the next minute, also in the body as `retry_after_ms` (since 2.0.0-ba); also answered, with `Retry-After: 2`, when the server is too busy to count within 3 s | Nothing was started: show "Starting…" ("Connecting…" before) and ask again after `Retry-After`; never shown as an error, never stops the recording |
| 429 | `engines_full` | Since 2.0.0-da: `stt/token` for an app that sent `changes_engine: true`, while Admin counts the open live streams and no speech engine has room; `Retry-After` and `retry_after_ms` 5 seconds | Keep the sound (at most a minute, in memory only), say so, ask again; the recording goes on |
| 429 | `live_sessions_open` | Since 2.0.0-bf: `stt/token` or `live-translate/token` while the person holds the most live sessions with no usage report (6 by default; since 2.0.0-bx a device's first two grants of one kind count as one, each one more as another; Admin › Settings › Storage › Monthly limit › Live sessions open per person), or since 2.0.0-bx has started the most grants in the last hour (20 on a free plan, 60 on a paid one). `Retry-After` (15 to 600; up to 3 600 for the hourly limit) is the seconds until the first of them runs out or the oldest is an hour old, also in the body as `retry_after_ms` | Nothing was granted: keep recording without captions, ask again after `Retry-After`; never stops the recording |
| 502 | `provider_error` | `stt/token`: the provider refused or could not be reached | Retry later |
| 503 | `provider_not_configured` | `stt/token`: provider key or region missing. Since 2.0.0-ct the `message` for live captions is "Live captions are not available right now. Your transcript comes after the recording."; for dictation it is "Dictation is not set up on the server yet. Ask your admin." (since 1.8.1-b). It never names an engine | Show the message; retry later |

Any other failure of the server (5xx) is `server_error`: retry later. Any other refusal that has no row here answers
`http_error` with its own status: show the message and do not retry.

## Enumerations
| Field | Values |
|---|---|
| `platform` | `android`, `ios`, `windows`, `macos`, `linux` |
| `source_device` (derived by server: android/ios→`phone`, windows/macos/linux→`desktop`, admin upload→`web`) | `phone` "Phone" icon `device-phone-mobile` · `desktop` "Desktop" icon `computer-desktop` · `web` "Web" icon `globe-alt` |
| `source_app` | `whatsapp` "WhatsApp" · `whatsapp_business` "WhatsApp Business" · `whatsapp_web` "WhatsApp Web" (since v1.1) · `google_meet` "Google Meet" · `zoom` "Zoom" · `microsoft_teams` "Microsoft Teams" (since v1.1) · `telegram` "Telegram" · `signal` "Signal" · `messenger` "Messenger" · `instagram` "Instagram" · `skype` "Skype" · `slack` "Slack" · `discord` "Discord" (these seven since v1.3, calls recorded on the phone) · `phone_call` "Phone call" (since v1.2, a SIM call recorded on the phone) · `voice_note` "Voice note" · `other` "Other" |
| session `status` | `recording`, `uploading`, `processing`, `completed`, `failed`, `audio_only` (since v1.8: uploaded, not transcribed; apps that don't know it show it like a completed recording without a transcript) |
| recording `role` | `primary` (stereo or mono file used for playback + multichannel providers), `channel_1` (mono "Me"), `channel_2` (mono "Client") |
| upload `status` | `pending`, `uploading`, `assembling`, `ready`, `failed` |
| library item `facets.state` (since 2.0.0-r) | `transcribed`, `audio_only`, `transcribing`, `waiting_to_upload`, `failed`, `waiting`: the glossary's states, see "v2.1: flags, Activity, upload retries, the badge, states and the profile (since 2.0.0-r)" |
| transcript `kind` / `status` | `live`, `final`, `alternate` (since v1.1), `trial` (since v1.1.2: a Compare engines run, never in the library or search), `previous` (since 2.0.0-ab: the transcript an Improve replaced, kept 30 days) / `pending`, `submitted`, `processing`, `awaiting_device`, `completed`, `failed` |
| provider | `assemblyai`, `elevenlabs`, `azure_mai`, `whispercpp_local`, `parakeet_local`, `soniox` (since v1.1.2, final transcripts only), `groq` (since v1.2: Whisper large-v3, final transcripts only), `gemini` (since v1.5: Google Gemini, final transcripts only) |
| use case | `live_captions`, `dictation`, `final_transcript`, `voice_note`, `game_translate`, `watch_translate` |
| transcript `error_code` (since v1.1, set when `status` is `failed`) | `no_audio`, `budget_exceeded`, `provider_unreachable`, `provider_rejected`, `provider_not_configured`, `provider_timeout`, `interrupted`, `recording_missing`, `needs_transcription_key` (since v1.6: the Free plan without the person's own key), `own_key_rejected` (since 1.8.1-b: the provider refused the person's own key), `turned_off` (since 2.0.0-bv: the admin turned transcription off for now) |
| transcript `backup_reason` / `retry_reason` (since v1.5) | `waited`, `rejected` / `rate_limited`, `unavailable` |

**Segment** (shared transcript shape; channel 1 = "Me" mic/left, channel 2 = "Client" system/right; mono = channel 1 "Speaker"):
```json
{"channel": 1, "speaker": "Me", "start_ms": 250, "end_ms": 2600, "text": "Smoke from the north.",
 "words": [{"text": "Smoke", "start_ms": 250, "end_ms": 650, "confidence": 0.97}], "language": "en"}
```
`language` (since 2.0.0-o): the language this line was heard in, as one of the language codes the server offers (`ur`,
`en`, `ar`, …; Hindi reads as `ur`), when the engine said so; `null` when it did not. Whisper on Groq and Gemini give
the language of each piece of the recording they heard (or the language it was forced into), Soniox the language most
of the line's words were heard in; the other engines give none yet. Lines written before 2.0.0-o are `null` (nothing is
guessed afterwards). An edit keeps the line's language. Apps that skip a language's lines skip only lines with that
code and always show `null` lines. A view's lines (`GET /api/transcripts/{id}/views`) are aligned with the segments, so
a line's language is its segment's.

**Transcript `error_code` messages** (since v1.1; plain words since contract 1.8.1-a). The `error` field of a failed
transcript (in `GET /api/transcripts/{id}`, a session's `transcripts` and the session detail) is exactly the sentence for
its code below — never the provider's own text, which stays in the server logs and the operator's view. Library items
carry no `error`, only `transcript.final_error_code`. Apps show their own words per `error_code` (desktop: check the
microphone and the audio device for `no_audio`; Android: check Setup → Call capture) and may ignore `error`.

| `error_code` | `error` (message) |
|---|---|
| `no_audio` | `Nothing could be heard in this recording.` |
| `budget_exceeded` | `The monthly transcription limit was reached.` |
| `provider_unreachable` | `The speech engines could not transcribe it this time. Your audio is safe: try again.` |
| `provider_rejected` | `The speech engines could not transcribe it this time. Your audio is safe: try again.` |
| `provider_timeout` | `The speech engines could not transcribe it this time. Your audio is safe: try again.` |
| `provider_not_configured` | `No speech engine is set up for this language yet.` |
| `interrupted` | `Transcription was interrupted. Your audio is safe: try again.` |
| `recording_missing` | `The audio did not fully reach the server, or it is no longer stored.` |
| `needs_transcription_key` | `Add your free Groq key in Account → Transcription key.` (the one vendor name people must act on) |
| `own_key_rejected` | `Groq did not accept your key. Check it in Account → Transcription key, then try again.` |
| `turned_off` | `Transcription is turned off for now. Your audio is safe: try again later.` |
| missing or unknown code | `The speech engines could not transcribe it this time. Your audio is safe: try again.` |

The Activity item for a failed transcript (`transcript_failed`) reads `<recording title>: <the sentence above>`.

---

### Workspaces (since B20)

Every device, client, recording and usage row belongs to one workspace; a device token acts for the workspace it was
paired into (the console user's current workspace when the code was made). Everything a device reads or changes is
limited to that workspace: an id from another workspace answers exactly like an unknown id (`404`). Until v1.5,
members of a workspace shared its library (a member deleted, restored and erased only recordings they made, `403
not_allowed` otherwise; owners any); since v1.5 each person's recordings and projects are private to them until they
share them (see "Workspaces, roles and privacy"). Plan limits (minutes per month, storage, devices) answer
`403 budget_exceeded`, `403 storage_limit_reached` and `403 device_limit_reached`; since 2.0.0-al storage is the person's and
answers `507 storage_full`. The shared vocabulary (no
`client_id`) is server-wide and only a super admin's device may change it.

## Pairing & configuration

### `POST /api/devices/register` — public, throttled (5/min/IP)
The admin creates a one-time pairing code in Filament (Profile → Devices → "Sign in a device"; valid 10 min, single use).
The QR shows JSON `{"v":1,"url":"https://ledger.example.com","code":"7KQ2M9XD","pins":["sha256/…=","sha256/…="]}`.
Codes are 8 Crockford-base32 chars, displayed `7KQ2-M9XD`; the server ignores hyphens/case.
```json
// request
{"pairing_code": "7KQ2-M9XD", "name": "S25 Ultra", "platform": "android", "app_version": "1.0.0", "os_version": "16"}
// 201
{"device": {"id": "01JB…", "name": "S25 Ultra", "platform": "android", "source_device": "phone", "created_at": "…"},
 "token": "<plain-text token, returned once>", "token_expires_at": "2027-10-24T00:00:00+00:00",
 "config": { …same body as GET /api/config… }}
```
`422 validation_failed` invalid, expired or used code (`errors.pairing_code`).

### `POST /api/devices/rotate-token` — auth
`200 {"token": "…", "token_expires_at": "…"}`; the old token is revoked immediately. The new token carries exactly the
abilities of the token that asked for it, never more **(since v1.1)**.

### `POST /api/devices/sign-out` — `config:read` (since 2.0.0-dj)
The device signs itself out: the key that asks stops working at once, and its place in the plan is free. No body; ids in
it are ignored, because a device can only end its own sign-in. The device stays in the lists for 30 days as "Signed out",
with its recordings, like one that was signed out from the website. `204`. It answers also while the account is suspended,
in maintenance and for an app that is too old, and it does not count as a visit of the device.
`401 unauthenticated`: this sign-in ended already, which is what the person wanted.

**Clients:** the person is signed out on the device first and always, also without internet; this call comes after it, in
the background. Keep the old key in the secure store until the answer is `204` or `401`. After everything else (no
internet, a firewall's page, `405` of a server from before this address, `5xx`) try again at the next start; give up after
90 days. A call that comes late ends only the sign-in it belongs to: signing in again on the same computer or phone gives
a new key, and that one stays.

### `POST /api/devices/report` — `config:read`, throttled (10/hour/device) (since v1.5)
The result of an app's device check (phone: Device check; Mac: Run Mac check), sent only when the person taps the
button that sends it. Nothing is sent by itself. It holds no recordings, names or phone numbers. One report per device:
a new one replaces the last. Any role may send one, a viewer too.
```json
{"platform": "android", "app_version": "1.5.0", "brand": "Xiaomi", "model": "23078PND5G", "os_version": "14",
 "checks": [{"key": "app_calls", "state": "limited", "detail": "Your voice only: the other side needs Android 14."}]}
```
`platform` is an enumerated device platform; `brand`, `model`, `os_version` at most 64 characters, `app_version` 32;
`checks`: 1 to 40, `key` lower-case letters, digits and `_` (at most 40), `state` is `ok`, `limited`, `off` or
`failed`, `detail` at most 300 characters or null. `201 {"data": {"reported_at": "…"}}`; `422 validation_failed`;
`429 rate_limited`. The console shows them under System → Device reports: the super admin every device's, owners and
admins those of their workspace.

### `POST /api/devices/missed-recordings` — `config:read`, throttled (60/hour/device) (since v1.8, contract 1.8.0-c)
A call the app saw but did not record (v1.8 P0 0.2). The app sends one when its missed-recording detector compares a
call event with its recordings and finds none. It never sends names, phone numbers or audio; the call is described only
by its app, its time and how long it lasted.
```json
{"client_ref": "c1f0…", "platform": "android", "app_version": "1.8.0", "source_app": "whatsapp",
 "call_started_at": "2026-11-16T09:12:00Z", "call_duration_s": 312,
 "reason": "helper_not_armed"}
```
- Required: `client_ref`, `platform`, `source_app`, `call_started_at`, `reason`. Optional: `app_version` (at most 32),
  `call_duration_s` (0–86400 or null). Any other key (an older app's `detail`) is ignored and never stored.
- `client_ref`: the app's own opaque id for the event (`^[A-Za-z0-9._:-]{1,64}$`; a UUID fits), so a retry never makes
  a second item: the same device + `client_ref` → `200` with the existing id (also when two copies arrive at once).
- `platform` as elsewhere; `source_app`: a session `source_app` wire value (the table under Sessions: `whatsapp`,
  `whatsapp_business`, `whatsapp_web`, `google_meet`, `zoom`, `microsoft_teams`, `telegram`, `signal`, `messenger`,
  `instagram`, `skype`, `slack`, `discord`, `phone_call`, `voice_note`, `other`), or `browser` for a meeting in a browser
  that no known app was recognised in.
- `call_started_at`: ISO-8601, at most 30 days old; a device clock up to 5 minutes ahead is accepted and stored as the
  server's time.
- `reason`: `helper_not_armed` | `permission` | `detection` | `mic_busy` | `crash` | `plan` | `unknown`.
- The app shows its own words and fix button for the reason; the server keeps no free text.
- `201 {"data": {"id": "…"}}` (or `200` for a repeated `client_ref`); `422 validation_failed`; `429 rate_limited`.
- The server adds an activity item `kind: "missed_recording"` for the device's person: title "Missed recording", body
  "<app> call · <length> · <reason phrase>" (reason phrases: helper_not_armed "The helper was not connected", permission
  "A permission was off", detection "The call was not detected", mic_busy "Another app was using the microphone", crash
  "The app stopped during the call", plan "Your plan did not allow the recording", unknown "The reason is not known");
  the item also carries `reason` and `missed_recording_id`; its `at` is when the server received it. It **needs
  action**: every app counts it in the unread badge and shows it in its "Needs action" group, like failed transcripts.
- Admin: Diagnostics → Missed recordings (staff with the device-reports permission; there is no owner/admin view since
  v1.6): counts per device, reason, system and the app version that reported it, over the last 7 and 30 days. No call
  details beyond the stored fields.
- Rows are deleted 90 days after the call, and with the person or the workspace; the activity item goes with its row.
- Isolation: a device only ever writes its own events; body ids are ignored.

### Signing in with an account (since v1.5)
People have their own accounts (email and password, or Google), and a phone or computer signs in to its owner's
account instead of being paired by an admin. The device's token then acts for that person in their current
workspace, exactly like a paired device's; everything above about tokens, abilities and workspaces still holds.
Pairing codes keep working for older apps, and every signed-in person (not only an admin) can make one for their own
account in the console (Profile → Devices → "Sign in a device", the QR of `POST /api/devices/register`).

- `POST /api/auth/password` — public, throttled (5/min per network and 5 per 15 min per email; since 2.0.0-bl a network is
  an IPv4 address, or an IPv6 address's /64, and has at most 20 wrong passwords in 15 minutes with the console's): `{"email", "password",
  "otp": "123456" | null, "name", "platform", "app_version", "os_version"}` → `201` exactly like
  `POST /api/devices/register` (`device`, `token`, `token_expires_at`, `config`). An account with two-factor sign-in
  needs `otp` (a TOTP code or a recovery code): without it `401 otp_required`, wrong `422 invalid_otp`. Wrong email
  or password `422 invalid_credentials` (the same answer for both); an address not verified yet `403
  email_not_verified`; after 5 failures `429 too_many_attempts` with `Retry-After`. An account in its 7-day deletion grace
  signs in no app (`403 not_allowed`, "Sign in on the console and choose Keep my account"); its pairing codes are
  `422 validation_failed`.
- Browser sign-in (Google, passkeys and everything the console's sign-in page offers): the app opens
  `https://<server>/device/sign-in?code_challenge=<BASE64URL(SHA-256(verifier))>&code_challenge_method=S256&state=<random>&redirect_uri=echoledger://signed-in&name=<device name>&platform=android|windows|macos`
  in the browser. The person signs in (and approves "Sign in EchoLedger on <name>?"), and the browser is sent to
  `echoledger://signed-in?code=<one-time code, 5 minutes>&state=<the same state>`. The app then calls
  `POST /api/auth/device/token` — public, throttled — with `{"code", "code_verifier", "name", "platform",
  "app_version", "os_version"}` → `201` like `POST /api/devices/register`. A wrong or used code, another verifier or
  an expired code is `422 invalid_code`.
- Every new device sign-in sends the account an email ("New sign-in: S25 Ultra, Android") and goes into the audit
  log.

### Your account (since v1.5)
- `GET /api/account` — `config:read` → `200 {"name", "email", "email_verified": true, "two_factor": true,
  "google": true, "created_at", "workspace": {"id", "name", "role": "owner" | "admin" | "member" | "viewer"},
  "deletes_at": null}`.
- Since v1.6 (P4) it also has `"super_admin": false` (true for platform staff who may open the admin panel: the apps
  then show **Admin panel** in the avatar menu, which opens the console's `/admin` in the browser) and `"workspaces":
  [{"id", "name", "role", "current": true}]`, every workspace this person belongs to (the switcher; the current one is
  the device's). Missing on an older server: no Admin panel item, and the switcher shows only `workspace`. Switching
  opens the console for now (a device token belongs to one workspace).
- `POST /api/account/sign-out-everywhere` — `sessions:write`: signs out every device and console session of the
  account, this device included → `204`.
- `DELETE /api/account` — `sessions:write`: `{"password": "…"}` or `{"otp": "123456"}` (one of them, to confirm it is
  you) → `202 {"deletes_at": "…"}`: the account and everything only it owns (recordings, transcripts, screens, files,
  projects of its own workspace, devices) are deleted after 7 days; signing in again before then and choosing "Keep my
  account" cancels it. The owner of a workspace with other members must hand it over first (`409 owner_of_team`).
  The same is offered without the app on the public page `/account/delete` (sign in, confirm), which Google Play
  links to.
- `POST /api/account/export` — `library:read`, `{"password"}`, `{"otp"}` or `{"email_code"}` (since 2.0.0-bq; needed
  while `export_proof` is on, checked whenever sent) → `202 {"id": "01JF…", "status": "making"}`; `GET
  /api/account/export/{id}` → `{"id", "status": "making" | "ready" | "failed", "url": "…" | null, "expires_at"}`:
  one ZIP with every recording's audio, transcripts (all views made, and `…-history.json` with every version of an
  edited one), finished runs of Compare engines (`comparison-<engine>-<model>-….txt` and `.json`), screens, project
  files and notes, each project's `contacts.json`, `words.json` and `filing-rules.json`
  (only what has something in it), and a `manifest.json` (with each recording's labels, bookmarks and whether it is
  pinned); since 2.0.0-c also a `live-assist/` folder (settings, preps, and every Live Assist session with its
  lines, suggestions, facts, summary, report and usage, from every workspace), and since 2.0.0-p a `library.json` with
  the person's lists and saved views of every workspace (the manifest's `library` names it). The export is kept for 24 hours. Each answer's link works for 10 minutes and once: ask again for a new one when it is used or old. The account's email gets a link to Privacy & data in the console, which asks for the sign-in and "Confirm it's you".

### Workspaces, roles and privacy (since v1.5)
Every account has its own personal workspace (it is the owner). A team is a workspace with members; a person can
belong to several and picks one in the console (Profile → Workspace). A device acts in the workspace it was signed in
or paired to.

**Private by default.** A recording (with its transcripts, views, screens, notes and bookmarks) and a project (with
its files, notes, rules and memory) belong to the person who made them. Nobody else in the workspace sees them in the
library, search, projects, activity, usage details or the API (`404`, as for another workspace's ids), owners and
admins included, until that person shares: Send to a teammate (a copy in their library), or a share link. Data made
before v1.5 belongs to the person who made it (on a single-person server: its owner).

| Per workspace | Owner | Admin | Member | Viewer |
|---|---|---|---|---|
| Record, upload, import | yes | yes | yes | no |
| Sign in their own phones and computers (a viewer's only open what is shared with them) | yes | yes | yes | yes |
| Their own recordings and projects: open, edit, organise, share, delete | yes | yes | yes | (has none) |
| Shared with me: open; Save to my library | yes | yes | yes | open only |
| Invite and remove people, change roles | yes | members and viewers | no | no |
| Workspace usage: minutes and costs per person (never content) | yes | yes | their own | no |
| Revoke another person's device | yes | yes | no | no |
| Plan, workspace name, transfer ownership, delete the workspace | yes | no | no | no |

The super admin (the server's operator) manages plans, sees every workspace's members and usage (never content),
and the server settings and API credentials. A workspace always keeps one owner; leaving it needs a transfer first.

- `GET /api/account` gives the role (`workspace.role`). A viewer's device gets `403 not_allowed` from recording and
  upload routes (`POST /api/sessions`, uploads, `stt/token`, `live-translate/token`, request uploads into their name); the apps show "You are
  a viewer in <workspace>: you can open what is shared with you, not record."

### Plans and features (since v1.5)
Plans are made by the super admin: price (0 until billing comes), minutes per month, storage, retention days, seats,
AI credits per month (US dollars of optional AI work), and the features `live_translate`, `screen_moments`,
`ai_notes` (client notes, memory, Ask) and `connector` (Claude and ChatGPT). Roman Urdu and the other transcript views,
suggested fixes and screen descriptions are never switched off by a plan.

- `GET /api/config` gains `"plan": {"key": "personal", "name": "Personal", "features": {"live_translate": true,
  "screen_moments": true, "ai_notes": false, "connector": true}, "limits": {"monthly_minutes": null,
  "storage_bytes": null, "retention_days": null, "seats": null}, "used": {"minutes": 123, "storage_bytes": 456}}`
  (`null` = no limit), and `"workspace": {"id": 1, "name": "Acme team", "role": "owner" | "admin" | "member" |
  "viewer"}` (the device's workspace and its person's role there). Every v1.5 server sends both, so a config without
  `plan` comes from an older server (the desktop then leaves screen moments off). Until the Phase 4 plans, every
  feature is `true`, `retention_days` and `seats` are `null`, and the limits are the workspace's minutes and storage. Missing (an older server): every feature on, no
  limits, role unknown (act as a member). The apps hide what the plan leaves out, show the limits next to the usage,
  and a viewer's app offers no recording.
- New errors: `403 feature_not_in_plan` with `"feature": "screen_moments"` ("Screen moments are not in your plan"),
  `403 seat_limit_reached` (an invitation past the plan's seats), and `403 ai_budget_reached` now also when the
  plan's AI credits for the month are used (it replaces the v1.4 `client_ai.monthly_usd` budget). The B20 errors (`budget_exceeded`, `storage_limit_reached`, `device_limit_reached`) stay.

### Sign-up and sign-in with an email code (since v1.6, P1)
One flow in every app and on the web: the email first, then what fits it. The apps no longer ask for a server address:
they use the production server and keep "Use a different server" under Advanced.

- `POST /api/auth/start` — public, throttled (10/min per network, 5/min per email, and since 2.0.0-bl 200 an hour per
  network with the console's sign-in; `429 rate_limited`): `{"email"}` → `200 {"account": "existing"
  | "new", "methods": ["password", "code", "google"], "sign_up": true}`. `methods` for an existing account lists what
  it can use (`password` only if it has one, `google` only when the server offers Google); for a new email `["code",
  "google"]` when sign-up is open. A new email while sign-up is closed: `403 sign_up_closed` ("Ask the owner for an
  invitation"); an address on the disposable-email list or outside the allowed domains: `422 email_not_allowed`.
  Saying whether an account exists is deliberate (the person must know whether they are signing up); the limits make
  probing many addresses slow.
- `POST /api/auth/code` — public, throttled (since 2.0.0-bl also one of the network's 200 lookups an hour, as `auth/start`;
  `429 rate_limited`): `{"email", "purpose": "sign_in" | "sign_up", "turnstile": "…" | null}` →
  `202 {"resend_after": 60, "expires_in": 600}` and a 6-digit code by email (valid 10 minutes; a new code replaces the
  old one). Again before 60 s: `429 resend_too_soon` with `Retry-After`; at most 5 codes an hour per email and 20 per
  network (`429 too_many_attempts`; by network since 2.0.0-bl); sign-ups per network a day (Admin → Sign-up, default 5; an IPv4 address, or an IPv6
  address's /64; Google sign-ups count too): `429 sign_up_limit`. `turnstile`
  is required on the web sign-up page when Turnstile is set (`422 turnstile_failed`); the apps send none. While
  Turnstile is on, a sign-up whose code was sent without a passing `turnstile` answer starts without the free trial
  (see "Free trial and student offer (since 2.0.0-aq)").
- `POST /api/auth/code/verify` — public, throttled: `{"email", "code", "otp": null, "name", "platform",
  "app_version", "os_version", "install_id"}` (the device fields as in `POST /api/auth/password`):
  - an existing account: `201` exactly like `POST /api/auth/password` (`device`, `token`, `token_expires_at`,
    `config`), or `401 otp_required` when it has two-factor sign-in (send again with `otp`, the same code is still
    good for 10 minutes);
  - a new email: `200 {"next": "profile", "sign_up_token": "…"}` (valid 15 minutes, one use);
  - a wrong code: `422 invalid_code` with `attempts_left`; after 5 wrong codes, or after 10 minutes, `422
    code_expired` (ask for a new one).
- `POST /api/auth/sign-up` — public, throttled: `{"sign_up_token", "name", "accept_terms": true, "adult": true, "device_name",
  "platform", "app_version", "os_version", "install_id"}` (`name` is the person's; `device_name` optional, else the
  readable name from the platform and OS) → `201` like `POST /api/auth/password`: the account (email verified by
  the code), its personal workspace on the default plan (Free) and the device's token. `accept_terms` must be `true`
  (`422 validation_failed`). `adult` (since 2.0.0-db) is the tick "I am 18 or older": show Create account only with both
  ticks and send `true`; anything else is `422 validation_failed`, and an app from before it may leave it out; a used or old token `422 invalid_code`. The web page `/sign-up` does the same with the
  console session instead of a device token.
- `install_id` (since v1.6, P3): an opaque string of 8–64 characters `[A-Za-z0-9-]` the app makes once per install and
  keeps (Android: a random UUID in its private storage; desktop: 64 hex characters, a hash of the machine id and the
  app's data folder). Every sign-in route takes it; a device of the same
  account with the same `install_id` is signed in again on its own row instead of a new one. Optional for older apps.
- `GET /api/auth/options` gains `"code": true` (email codes offered) and `"server": "https://…"` (its own address).

### Entitlements (since v1.6, P1)
The server alone decides what a person may use. Features are in a registry (key, name, description, `cost`: `free`
or `paid`); plans grant features and limits; the super admin can override any of them for one person, with an expiry
for the plan (then the default plan). Every route checks them; the apps only show what the answer says.

- `GET /api/me/entitlements` — `config:read`:
  ```json
  {"plan": {"key": "free", "name": "Free", "badge": "FREE", "color": "#64748b", "expires_at": null,
            "trial_minutes_left": 0, "own_key_after_minutes": false, "next": null},
   "features": {"platform_transcription": {"enabled": false, "name": "Transcription on EchoLedger",
                  "description": "…", "cost": "paid", "lowest_plan": "pro"},
                "views": {"enabled": false, "…": "…"}},
   "limits": {"monthly_minutes": {"limit": 0, "used": 0}, "devices": {"limit": 2, "used": 1},
              "storage_bytes": {"limit": 1073741824, "used": 52428800}, "retention_days": {"limit": 30},
              "seats": {"limit": 1, "used": 1}, "max_file_minutes": {"limit": 180},
              "uploads_per_day": {"limit": 50, "used": 3}, "ai_usd_month": {"limit": 0, "used": 0}},
   "engines": ["own_groq", "on_device"],
   "transcription_key": {"provider": "groq", "set": true, "last4": "3f9a"},
   "upgrade_request": {"id": "01JF…", "plan": "pro", "status": "pending" | "approved" | "declined", "created_at": "…"},
   "plans": [{"key": "pro", "name": "Pro", "badge": "PRO", "color": "#7c3aed", "price": "Rs 2,000 a month",
              "description": "…", "features": ["platform_transcription", "views", "…"],
              "limits": {"monthly_minutes": 600, "devices": 5, "…": "…"}}]}
  ```
  `limit: null` = no limit; `limit: 0` = not in the plan (the apps say so). `upgrade_request` is the newest one or `null`. `plans` are the plans on offer, cheapest
  first, for the comparison sheet. Since 2.0.0-ap `plan.next` is the plan approved to start when this one ends
  (`{"key", "name", "starts_at", "until"}`) or `null`, and each card has `change`: `current`, `higher` or `lower`
  (see "Changing plan (since 2.0.0-ap)"). Since 2.0.0-ap too, each feature's `name` and `description` and each card's
  `description` are in the person's app language (English or Urdu, `GET /api/account` `language`); plan names,
  badges and prices are as before (apps format `price_pkr` themselves). Since 2.0.0-aq `plan.trial` and
  `student_offer` (see "Free trial and student offer (since 2.0.0-aq)").
- Feature keys: free — `record`, `organise`, `search`, `share_links`, `export`, `ready_check`; paid —
  `platform_transcription`, `views` (Roman Urdu, English and Urdu views; until v1.6 never switched off),
  `double_check`, `screen_moments`, `connector`, `team`, `premium_engines`, `live_translate`, `ai_notes`; since 2.0.0-cy
  `call_translate` (Translated captions: Pro, Business and the trial), listed only while the interface flag `gt_captions` is on.
  `premium_engines` is listed only while at least one premium engine works on this server: apps read a paid key that is
  missing as nothing to offer, never as locked.
- Errors: `403 feature_not_in_plan` with `"feature"` and `"lowest_plan"` (the badge the app shows); `403
  limit_reached` with `"limit"` (a key above), replacing `budget_exceeded`, `storage_limit_reached` and
  `device_limit_reached` (still sent to apps older than v1.6 by their old codes).
- `GET /api/config` keeps its `plan` block for older apps, made from the entitlements.

### Your own transcription key (since v1.6, P1 — the Free plan)
- `PUT /api/me/transcription-key` — `sessions:write`, throttled (10/hour): `{"provider": "groq", "key": "gsk_…"}` →
  the server checks it with Groq once → `200 {"provider": "groq", "set": true, "last4": "3f9a"}`; a key Groq refuses
  is `422 invalid_key`. Kept encrypted for that person only, never sent back, used only for their own recordings.
  `DELETE /api/me/transcription-key` → `204`.
- A recording of someone without `platform_transcription` is transcribed with their own key; without one, its
  transcript is `failed` with `error_code: "needs_transcription_key"` ("Add your free Groq key in Account →
  Transcription key"). Retry and Re-transcribe use the same key. (The desktop has no on-device engine today: a Free
  computer uses the person's key too.)
- Since 2.0.0-cw the free plan with `platform_transcription` and a monthly limit of minutes takes the key over once the
  minutes are used: a final transcript that does not fit what is left (with those started before it) runs on the
  person's saved key (`own_key`, not billable, no minutes). Without a key it is `failed` with `budget_exceeded`. The
  next month starts on the minutes again. `plan.own_key_after_minutes` is `true` on such a plan (also without a key),
  else `false`. The server's own monthly limit never turns to a person's key.

### Errors and counting rules (since v1.6)
| `code` | Status | When |
|---|---|---|
| `sign_up_closed` | 403 | A new email while sign-up is off |
| `email_not_allowed` | 422 | A disposable address, or outside the allowed domains |
| `resend_too_soon` | 429 | A code again before 60 s (`resend_after` in the body) |
| `sign_up_limit` | 429 | Too many new accounts from one network today |
| `turnstile_failed` | 422 | The web sign-up's anti-bot check failed |
| `invalid_code` | 422 | A wrong email code (`attempts_left`) or an old sign-up token |
| `code_expired` | 422 | The code is used up (5 wrong) or older than 10 minutes |
| `limit_reached` | 403 | A plan limit (`limit`: the key in entitlements); to apps older than v1.6 the old code plus `limit` |
| `invalid_key` | 422 | Groq refused the person's key |
| `provider_error` | 502 | Groq could not be asked about the key (try again) |
| `request_pending` | 409 | An upgrade request is already waiting (`request` holds it) |
| `plan_change_waiting` | 409 | Since 2.0.0-ap: an approved plan change waits to start in the workspace (`plan`, `starts_at`); the owner or an admin cancels it first (`POST /api/v1/plan-change/cancel`) |
| `needs_confirm` | 422 | Since 2.0.0-ap: the plan asked for (higher or lower) keeps recordings for fewer days (`retention_days`, as in the preview); ask again with `confirm_retention: true` once the person has seen it |
| `plan_change_started` | 409 | Since 2.0.0-ap: `POST /api/v1/plan-change/cancel` once the waiting change has started (its `starts_at` passed) | Refresh the entitlements; write to support |
| `request_decided` | 409 | Since v1.7: the upgrade request was already approved, declined or cancelled | Refresh the request; show its outcome |
| `proof_required` | 422 | Since v1.7: `…/paid` with no unsent receipt and no transaction ID | Ask for a receipt or the transaction ID |
| `proof_locked` | 409 | Since v1.7: the receipt was already sent with `…/paid` and can't be removed | Keep it; refresh |
| `proof_not_found` | 404 | Since v1.7: unknown receipt, or not on this request | Refresh the request |
| `too_many_proofs` | 409 | Since v1.7: 3 unsent receipts at a time, 10 on one request (`max`) | Remove one first |
| `account_suspended` | 403 | The account is suspended: every call of its devices |
| `invalid_promo_code` | 422 | A promo code that is unknown, ended, used up or already used by this person |
| `promo_other_plan` | 422 | A valid promo code for another plan (`plan` names it) |
| `update_required` | 426 | The app is older than the minimum and the server refuses older apps |
| `maintenance` | 503 | The server is in maintenance (`until`, `Retry-After`) |

- Devices are counted per person (active, not expired); "recordings a day" is recordings started in the last 24 hours
  by that person in that workspace; "longest recording" is checked when a recording is created and finished.
- `GET /api/security` devices carry readable names ("Galaxy S25 Ultra", "Windows 11 PC"), `status` (`active` |
  `signed_out` | `revoked` | `expired`, 90 days without use) and `signed_out_at`. `DELETE /api/devices/{id}` signs the
  device out and keeps its row (Remove from list deletes it in the console).
- `GET /api/upgrade-requests/latest` also has `approved_plan` and `approved_until` once approved. Since 2.0.0-an it
  answers plan requests only; a storage add-on's request is in `GET /api/v1/storage/addons`.
- Activity kinds for the super admin only: `upgrade_requested`, `unusual_usage`.
- `GET /api/config` keeps its v1.5 `plan.features` (`live_translate`, `screen_moments`, `ai_notes`, `connector`);
  everything else is in entitlements.

### Renaming a device (since v1.6, P3)
- `PATCH /api/devices/{id}` — `sessions:write`: `{"name": "…"}` (1–60 characters, trimmed) → `200` with the device as
  `GET /api/security` lists it. Another person's device `404 not_found`. An older server answers `404`/`405`: the apps
  say to rename it in the console.

### Updates, announcements and maintenance (since v1.6, P2.7)
- `GET /api/config` gains three fields, each `null` when unused:
  - `"app_update": {"minimum": "1.6.0", "required": true, "refused": false, "message": "Please update EchoLedger to
    1.6.0 or later.", "url": "https://<server>/downloads"}`: this app's version is below the minimum the admin set. The
    apps show the message with **Update** (the url; the desktop's own updater first, when it has one). `refused`: the
    admin turned on "Refuse older apps".
  - `"announcement": {"text": "…", "level": "info" | "warning", "until": "<ISO>" | null}`: a banner at the top until
    `until`; the person may close it for that text.
  - `"maintenance": {"message": "…", "until": "<ISO>" | null}`: the server is in maintenance.
- `426 {"message", "code": "update_required", "minimum": "1.6.0", "url": "…"}` on every device route except
  `GET /api/config`, only while "Refuse older apps" is on and the app is below the minimum. The apps keep their
  recordings and say to update.
- `503 {"message", "code": "maintenance", "until": "<ISO>" | null}` with `Retry-After` on every device route except
  `GET /api/config` while in maintenance (staff devices are let through). The apps keep recordings and uploads waiting
  and try again after `Retry-After`; it is not an error to show as a failure.
- Activity kind `cost_alert` (staff only: the month's provider spend at 80 % and 100 % of the budget).
- `GET /api/upgrade-requests/latest`: `reply` is also set on an approval when the admin wrote a message.

### Promo codes (since v1.6.2)
Staff make promo codes in the admin panel (Promo codes): a code (6–24 characters `A-Z 0-9 -`, matched without case), **one
plan** it is for, a **discount of 1–100 %**, and optionally an end date, a maximum number of uses, one use per person (the
default) and how many months the plan lasts once switched on (default 1). Only staff with the Plans permission see or
make codes; customers can never list them. Every use is in the activity log.
- `POST /api/promo-codes/check` — `config:read`, throttled (10/min per person, 30/hour per IP): `{"code", "plan": "pro" |
  null}` → `200 {"code": "SAVE50", "plan": "pro", "plan_name": "Pro", "percent": 50, "price": "Rs 2,999 / month",
  "final_price": "Rs 1,500 / month", "free": false, "months": 1}`. `free` is true at 100 %. Unknown, ended, used up or
  already used by this person: `422 {"message", "code": "invalid_promo_code"}`. Valid but for another plan than the
  one asked: `422 {"message": "This code is for Pro.", "code": "promo_other_plan", "plan": "pro"}` (the apps then offer
  that plan). The answer never says how many uses are left or who else used it.
- `POST /api/upgrade-requests` accepts `"promo_code": "SAVE50"` (optional), checked as above for the request's plan; a
  code for another plan is the same `422 promo_other_plan`. The answer gains `"promo_code"`, `"percent"` and
  `"amount_due"` (the price after the discount, as shown). **At 100 %** nothing is paid: the request is approved at once
  (`status: "approved"`, `approved_plan`, `approved_until` = now + the code's months) and the person's plan switches on;
  `payment_instructions` is then null. Below 100 % it waits for the staff's approval as before, with the code and the
  amount on the request in the inbox.
- `GET /api/upgrade-requests/latest` carries the same three fields.

### Signing a device in again (since v1.6, P3)
- In the console a device row that is signed out, revoked or expired has **Sign in again**: a one-time pairing code
  (the usual 8 characters, 10 minutes, single use, shown as a code and a QR) **bound to that row**.
- The app redeems it with `POST /api/devices/register` as any pairing code (no app change). The answer is `201` with
  `device.id` = **the same row**: it is active again (`signed_out_at` cleared, `status` `active`), keeps its name (a
  chosen name stays) and its recordings, gets a new token, and the old tokens stay revoked. The request's
  `install_id`, when sent, replaces the row's (the same phone installed again).
- A bound code used by another platform than the row's (a desktop code on a phone) is `422 validation_failed`
  (`errors.pairing_code`: "This code signs in <device name> again; use it on that device"). A bound code for a row
  that was removed from the list meanwhile is `422` too. The person's device limit counts the row once (it was
  already theirs). Another person's device is never offered and its id is never accepted (`404`).

### Inviting people (since 2.0.0-d, v1.8 P6.3)
Owners and admins only (admins give members and viewers): anyone else gets `403 not_allowed`. A team is a paid feature
(`403 feature_not_in_plan`, `feature: "team"`). An open email invitation takes a seat; an invite link takes none until
someone joins with it. `403 seat_limit_reached` when a seat is needed and none is left.

- `GET /api/workspace/invitations` — `config:read` →
  `{"seats": {"used": 3, "limit": 10}, "invitations": [{"id": 12, "email": "sara@example.com", "role": "member",
  "expires_at": "…", "created_at": "…"}], "links": [<link>]}`; only open ones, at most 100 each.
- `POST /api/workspace/invitations` — `sessions:write`, 20 an hour per person. `{"email", "role": "admin" | "member" |
  "viewer", "days": 1 | 7 | 30}` (7 by default) → `201 {"invitation": {…}}`. The address gets an email with a link
  that works once, for that address, for those days; one waiting for the same address is replaced. `422
  validation_failed` for someone already in the workspace.
- `DELETE /api/workspace/invitations/{id}` — `sessions:write` → `204`; its link stops working, its seat is free.
- `POST /api/workspace/invite-links` — `sessions:write`, 20 an hour per person. `{"role": "member" | "viewer",
  "days": 1 | 7 | 30, "max_uses": 1-500 | null}` → `201 {"link": <link>, "url": "https://…/join/…"}`, `Cache-Control:
  no-store`. The `url` is in this answer only: show it once with Copy and Share.
- `DELETE /api/workspace/invite-links/{id}` — `sessions:write` → `204`; it stops working at once, people who joined stay.
- `<link>`: `{"id", "role", "expires_at", "max_uses", "uses", "open", "revoked_at", "created_at"}`.
- The link opens "Join Acme on EchoLedger" on the web: sign in or create an account (email code or Google), then the
  apps. A link that ended, was revoked or was used up answers `410`.

### Help (since 2.0.0-d, v1.8 P6.4)
- `GET /api/help/guides?q=` — `config:read` → `{"data": [{"id": "after-a-call", "title": "After a call", "excerpt"}]}`:
  the user guide's sections: without `q`, all of them; with `q`, those that match, best first (at most 20).
- `GET /api/help/guides/{id}` — `config:read` → `{"id", "title", "markdown"}`; `404` for an unknown id.
- `GET /api/help/whats-new?platform=android|windows|mac` — `config:read` → `{"data": [{"version", "platform",
  "released_at", "notes"}]}`: the platform's last 10 releases that have notes, newest first.
- `POST /api/support/messages` — `sessions:write`, 5 an hour per person. `{"subject": ≤ 120, "message": ≤ 5000,
  "include_device_report": false}` → `202`. Emails the server's support address (Admin → Settings, default
  contact@<app domain>) with the person's name and email as reply-to; the device's last report (`POST
  /api/devices/report`) is attached only when `include_device_report` is true. The audit log records that a message
  was sent, never its text.

### Upgrade requests (since v1.6, P1)
- `POST /api/upgrade-requests` — `sessions:write`, throttled (5/day): `{"plan": "pro", "message": "…" | null}` →
  `201 {"id", "plan", "status": "pending", "message", "payment_instructions": "…", "created_at"}`. One pending
  request at a time: another is `409 {"message", "code": "request_pending", "request": {…the pending one…}}`.
  Since 2.0.0-ap only the workspace's owner or an admin may ask (`403 not_allowed`; members could ask for a higher
  plan before), and a plan that keeps recordings for fewer days needs `"confirm_retention": true` (see "Changing plan
  (since 2.0.0-ap)").
- `GET /api/upgrade-requests/latest` — `config:read` → the newest request (with `decided_at` and the admin's
  `reply` once decided) or `404 not_found`.
- The admin approves (the plan, until a date or not) or declines with a message; the person gets an email and an
  activity item (`kind`: `upgrade_approved` | `upgrade_declined`).
- Since 2.0.0-aq every request object ends with `offer`: `"student"` when the request was priced with the student
  offer (no promo code; `percent` is then the offer's, `amount_due` and `amount_due_pkr` after it), else `null`.

### Free trial and student offer (since 2.0.0-aq)
- **Trial.** Every account made by sign-up (the console, the apps' email code, Google) gets the trial's plan (Pro,
  config `site.trial`) on its own workspace for 7 days, unless its email address (lower case, without a `+` part, a
  Gmail address without dots) or its Google account had a trial before, on any account, deleted ones too. While the
  server's anti-bot check (Turnstile) is on, only sign-ups that passed it (a code sent with a passing `turnstile`
  answer) or came through Google get it; the apps send no answer, so their email-code sign-ups start on the
  server's sign-up plan with `plan.trial` `null`. Since 2.0.0-bt such an account starts it on the console's trial page
  (`/app/trial`, which runs the check): `plan.trial_offer` gives `url`, `days` and `plan` while the account was made
  in the last 7 days (the trial's length), its own workspace never had a trial and pays for nothing, and its address
  and Google account never had one; else `null`. At most 3 trials start a day from one network (Admin → Sign-up;
  an IPv4 address, or an IPv6 address's /64); later sign-ups from it that day start without one. Clients need no change. The
  workspace keeps its own plan; the trial's plan applies over a plan that costs nothing until `ends_at`, and then
  stops at once. The hourly run closes it and posts `plan_trial`. A plan bought during the trial wins over it. A
  running trial in `GET /api/me/entitlements`:
  ```json
  {"plan": {"key": "pro", "name": "Pro", "badge": "PRO", "color": "#3e63dd", "expires_at": null,
            "trial_minutes_left": 0,
            "trial": {"ends_at": "2026-12-25T10:00:00+00:00", "days_left": 7, "after": "free"},
            "next": null, "trial_offer": null},
   "…": "…",
   "student_offer": {"status": "none", "active": false, "percent": 30, "plan": "pro", "email": null, "until": null},
   "plans": ["…"]}
  ```
  `days_left` counts as people do: 7 right after sign-up, 1 on the last day. `plans[].change` and upgrade requests
  count from `after`'s plan: Pro is `higher` during the trial.
- **Student offer.** 30% off Pro (config `site.student_offer`) for a person who confirmed a university email: an
  address in a known academic zone (`.edu`, `.edu.pk`, `.ac.uk`, `.ac.jp` …) or a domain staff added. It is added on
  the web (Settings › Plan & billing); the link it sends works 24 hours, only signed in to the account that asked,
  and one address belongs to one account. `student_offer.status`: `pending` while a link waits (an offer may run
  meanwhile), `active` for 12 months after confirming (`until`), then `expired`; `none` otherwise (also once a link
  is over its 24 hours). `student_offer.active` says whether the student price applies now: true while confirmed
  within its 12 months, also when `status` is `pending` because a new address waits; show the price by `active`, the
  waiting link by `status`. While `active`,
  `POST /api/upgrade-requests` for the offer's plan without a promo code is priced with it (`offer: "student"`); a
  promo code, when given, is used instead.

### Changing plan (since 2.0.0-ap)
A person may move to any plan on offer, higher or lower. Asking is the same `POST /api/upgrade-requests` (`{"plan"}`)
and the same bank-transfer flow and staff inbox; only when it starts and who may ask differ for a lower plan.

- **Higher or lower**: plans rank by their place on the comparison, then their price in PKR. A plan that costs
  nothing (no price in any form) is never above a priced one, whatever its place; two plans that rank the same are
  `current`: not offered, and `422 validation_failed` if asked for. `GET /api/me/entitlements` marks each card
  `current`, `higher` or `lower` by the same rule, and the request keeps `change` as it was when asked.
- **Who**: any plan change, higher or lower, is the workspace's owner's or an admin's to ask for; anyone else gets
  `403 not_allowed` "Only the owner or an admin can change this workspace's plan." (as on the web). **This changes
  behaviour**: before 2.0.0-ap any member could ask for a higher plan; members and viewers now get `403`. Apps
  read the preview's `allowed` (or the role in `GET /api/account`) and show the message instead of the button.
- **When it starts**: a lower plan approved while the paid plan still runs (`plan.expires_at` in the future) starts
  when that plan ends: the workspace keeps its plan until then, and the hourly plan run switches it, until the end
  staff set (none: no end). Until the run, the entitlements already give the new plan from the end. Otherwise (a
  plan with no end, or one that already ended) it starts when approved. The request's `starts_at` says when
  (`null` until approved); `plan.next` in the entitlements shows it while it waits.
- **Nothing to pay**: a lower plan that costs nothing (Free) and sits no higher is approved at once (`201` with
  `status: "approved"`, `amount_due: "Free"`, `amount_due_pkr: 0`, `payment_instructions: null`), starting as above.
  A lower plan with a price, or a free one placed above the current plan, waits for payment or staff as usual.
- **One at a time**: while an approved change waits to start in the workspace, a new request is `409
  plan_change_waiting` `{"plan": "pro", "starts_at": "…"}`; the owner or an admin cancels it first (below).
- `POST /api/v1/plan-change/cancel` — `sessions:write`, throttled as the upgrade-request writes; no body. The owner
  or an admin cancels the change that waits to start in the device's workspace, before its `starts_at` →
  `200 {"data": {<the request>, "status": "declined", "reply": "Cancelled by you", "decided_at": "…"}}` (its
  `timeline` ends with a `cancelled` step); the workspace stays on its plan and nothing is deleted. The person gets
  an email and an activity item ("Your move to Pro is cancelled"). `403 not_allowed` for anyone else, `404
  not_found` when no change waits, `409 plan_change_started` once it started. When the change was paid for
  (`amount_due_pkr` > 0), staff are told at once (bell and email) and refund it.
- **Staff**: staff cancel a waiting change from the inbox (with a reason, sent to the person as `reply`). When staff
  give the workspace a plan themselves while a change waits, the same plan with a new end moves the change to that
  end (its `starts_at` and its own end move together, and the person gets an email and an activity item "You move to
  Pro on …"; nothing when the end is the same); another plan,
  or no end, cancels it with the reply "Our team changed your plan, so the change you asked for no longer applies."
- **Nothing is deleted**: below the person's use, everything stays. Over the new storage, new recordings wait on the
  device (`507 storage_full`, see "Storage (since 2.0.0-al)") until the person frees up space or gets more storage.
  Devices and members already in stay; only new ones are refused past the new limits.
- **Keeping recordings**: a plan (higher or lower) that keeps recordings for fewer days follows the usual "Keep
  recordings for" rules once it starts: older recordings (or their audio) move to Trash, with the warning and email
  `warn_days` (3) days first, and stay in Trash 7 days; recordings made before the plan's rules began keep the
  console's days at least, as in the daily run. Nothing is held back and nothing goes without notice: the preview
  states it for the whole workspace (`retention_days.message`, every member's recordings counted), and the request
  then needs `"confirm_retention": true`, else `422 needs_confirm` with `retention_days` as in the preview. For a
  higher plan this applies to the web and to apps that send `X-App-Version` 2.2.0 or later (else their stored
  version): an older app has no box to tick, so it asks for a higher plan as before (the 3-day warning email still
  comes before anything moves). A lower plan always needs the box.
- `GET /api/v1/plan-change?plan=pro` — `config:read`; nothing changes. `422 validation_failed` (`errors.plan`) for a
  plan not on offer, the one in use, or one that ranks the same. →
  ```json
  {"data": {"plan": {<plan card>, "change": "lower"}, "change": "lower",
   "current": {"key": "business", "name": "Business", "expires_at": "2027-02-01T00:00:00+05:00"},
   "allowed": true, "payment": true, "starts_at": "2027-02-01T00:00:00+05:00", "waiting": null,
   "storage": {"used_bytes": 32212254720, "total_bytes": 21474836480, "over": true, "over_bytes": 10737418240,
     "addons_lost": false},
   "monthly_minutes": {"used": 820, "limit": 600, "over": true},
   "devices": {"used": 3, "limit": 5, "over": false},
   "seats": {"used": 4, "limit": 1, "over": true},
   "retention_days": {"now": 365, "new": 30, "shorter": true, "scope": "all", "recordings": 12,
     "bytes": 1503238553, "warn_days": 3, "trash_days": 7,
     "message": "Recordings older than 30 days will move to Trash (we tell you 3 days before). Today that is 12 recordings, 1.4 GB."},
   "needs_confirm": true,
   "features_lost": ["team", "premium_engines", "live_translate", "ai_notes"]}}
  ```
  `allowed: false`: this person may not ask (`403 not_allowed`), for any change. `payment: false`: nothing to pay, approved at once.
  `starts_at`: when a lower plan would start (`null`: once approved). `waiting`: a change already waiting (as
  `plan.next`; a request is then `409 plan_change_waiting`). `storage` counts the person's own storage against what
  the new plan would give them on the day it starts (`starts_at`, else now), with the bonus storage and add-ons
  still running that day (an approved renewal counts; their biggest plan among their workspaces counts); `over`
  means new recordings would wait on the device; `addons_lost`: the plan takes no add-ons, and the person's own run
  until they end but cannot be renewed. `monthly_minutes` and `seats` are the workspace's, `devices` the person's
  own; `monthly_minutes.over` is only ever true when the change starts this usage month. `retention_days`: for the
  whole workspace, the days that apply now and on the new plan (`null` = never deleted; when `shorter`, those of the
  person whose days shrink the most); with `shorter`, `scope` (`all` | `audio`: what moves), `recordings` and `bytes`
  (what would move to Trash today, every member's), `warn_days`, `trash_days` and `message`, a sentence in the
  person's app language to show as it is. `needs_confirm`: any change, higher or lower, with `shorter`; send
  `confirm_retention: true` with the request.
- `POST /api/upgrade-requests` gains `confirm_retention` (boolean, optional; since 2.0.0-ap): the person has seen the
  shorter keeping of the plan asked for. Without it such a request is `422 needs_confirm`.
- Staff approve a lower plan in the same inbox; the dialog says when it starts, and the end date must come after it.
  The email and the activity item say "You move to Pro on 1 Feb"; the day it starts, "You are on Pro now".

### Screen-share privacy (since v1.8.1)
EchoLedger's own windows stay out of screen shares where the system allows it, and the desktop app checks it on each
computer (docs/research/screen-share-privacy.md, docs/SCREEN_SHARE_MATRIX.md). Two endpoints support that:
- `POST /api/diagnostics/share-checks` — `config:read`, throttled (30/hour per device): one Share Check result,
  sent only when the person allows diagnostics. Body: `{"platform": "windows" | "macos" | "android", "os_build":
  "10.0.26100" (≤ 64), "app_version": "1.8.1" (≤ 32), "method": "wgc" | "dxgi" | "sck" | "readback" | "guided" |
  "recording_callback", "result": "pass" | "fail" | "error", "reason": null | "permission_missing" |
  "capture_failed" | "control_missing" | "old_windows" | "remote_desktop" | "flag_mismatch", "meeting_app": null |
  "zoom" | "meet" | "teams" | "slack" | "whatsapp" | "other", "meeting_app_version": null | "6.4.1" (≤ 32),
  "share_mode": null | "screen" | "window" | "tab"}` → `201 {"data": {"id"}}`; `422 validation_failed`. No pictures,
  window titles or window contents are ever sent. The server keeps the result with the device and its person; staff
  with the device-reports permission see them only as a matrix in Admin → Diagnostics → Screen-share checks (platform ×
  OS build × app version × method or meeting app → pass / fail / error counts and the last date). Nobody else can read
  them, and a person's own results are not listed back to any app. Since contract 1.8.0-d: `platform` must be the
  sending device's own platform (`422` otherwise); `os_build`, `app_version` and `meeting_app_version` hold only
  letters, digits, spaces and `. ( ) _ + -`; results are deleted 180 days after they arrive, and with their person.
- `GET /api/config/share-bars` — `config:read`: the window patterns that mean "a screen share is running" (Zoom's
  share toolbar, Teams' sharing bar, the browsers' "is sharing your screen" bars, Slack and WhatsApp), so they can
  change without an app release → `200 {"version": 1, "updated_at": "…", "patterns": [{"id":
  "zoom-share-toolbar-mac", "app": "zoom", "platform": "macos", "owner": "^zoom\\.us$", "title": "…"}]}` with an
  `ETag` (strong, of the file's bytes) and `Cache-Control: private, max-age=300`; `If-None-Match` with the same tag → `304`. `owner` and `title` are regular expressions without look-behind or inline
  flags (they run in both Rust and JavaScript), with `"flags": "i"` for case-insensitive; a pattern matches a window
  whose owner name and title both match. The file is web/resources/data/share-bars.json, the one copy for both the
  server and the desktop app's fallback. The desktop
  app keeps the last answer and ships the same file as its fallback.
- `GET /api/config/call-sites` (since 2.0.0-au, CA-A6) — `config:read`: the web calling sites (and AI chat sites) the
  desktop's "Record?" prompt names → `200 {"version": 1, "updated_at": "…", "sites": [{"id": "google_meet", "kind":
  "call", "name": "Google Meet", "domains": ["meet.google.com"], "titles": ["Google Meet", "Meet"], "source_app":
  "google_meet"}]}`, served as share-bars is: a strong `ETag` of the file's bytes, `Cache-Control: private,
  max-age=300`, `304` to a matching `If-None-Match`. `kind`: `call` (named by `name`) | `ai` (`name` null: named by its
  host) | `assessment` (since V23-13: a test or exam page, `name` null; the prompt offers recording only and the Call
  Assistant never starts there; one entry per site, so each title names its own domain; a
  domain may carry a path, `leetcode.com/assessment`, matched on that path only; a list without any gets the app's
  built-in ones; an app ignores a `kind` it doesn't know). A host matches a site when it is one of its `domains` or under one; `titles` are whole parts of a tab's title,
  at its start or end, any case; `source_app` is the source it records as, or null. The file is
  web/resources/data/call-sites.json, the same list the desktop app ships as its fallback; the app uses the newer one.

### Payment receipts (since v1.7)
A paid plan is bought by bank transfer. After `POST /api/upgrade-requests` the customer pays, sends a receipt (a
screenshot or a PDF) and/or the bank's transaction ID, and staff approve or decline it in Admin → Upgrade requests.
Everything here is additive: `status` stays `pending | approved | declined` and `payment_instructions` (now generated
from the payment details) stays for v1.6 apps.

**The request object** (every answer below, `GET /api/upgrade-requests/latest`, and `upgrade_request` in
`GET /api/me/entitlements`) gains:
```json
{"reference_code": "EL-7K2Q9M", "amount_due": "Rs 1,500", "amount_due_pkr": 1500, "currency": "PKR",
 "payment": {
   "stage": "awaiting_payment",
   "accounts": [{"method": "bank", "bank": "Example Bank", "branch": "Main Branch (0001)", "title": "EXAMPLE PRIVATE LIMITED",
                 "account_number": "0123456789", "iban": "PK00XXXX0000000123456789"}],
   "note": "Put EL-7K2Q9M in the transfer's note.", "review_hours": "We check receipts every day. Most are done within a few hours.",
   "paid_at": null, "reference": null, "payer_name": null,
   "proof_request": null,
   "proofs": [],
   "max_proofs": 3, "max_bytes": 5242880, "accepts": ["image/jpeg", "image/png", "image/webp", "application/pdf"]},
 "timeline": [{"step": "requested", "at": "2026-11-09T10:10:00Z"}]}
```
- `payment.accounts[]` (since 2.0.0-bw): each has `method`, `"bank"` or `"jazzcash"`; the bank first, then JazzCash
  (`{"method": "jazzcash", "bank": "JazzCash", "branch": null, "title": "EXAMPLE PRIVATE LIMITED", "account_number":
  "03001234567", "iban": null}`), each only when set; empty while none is (then `note` is the payment instructions).
- `payment.stage` (computed, first match wins): `approved` · `cancelled` · `declined` · `needs_receipt` (staff asked
  for a new receipt after the last one; `proof_request` is `{"note", "at"}`) · `in_review` (a receipt or transaction ID
  was sent) · `awaiting_payment`.
- Each `proofs[]` entry: `{"id", "kind": "image" | "pdf", "mime", "name", "bytes", "width", "height", "created_at",
  "locked", "thumb_url", "file_url"}` (the URLs need the device token; a PDF has no `thumb_url`). Files sent with
  `…/paid` are `locked` and can no longer be removed.
- `timeline[].step`: `requested`, `receipt_sent`, `receipt_requested`, `decided`, `cancelled`, each with `at`.
- Plan cards in `GET /api/me/entitlements` gain `price_pkr` (whole rupees, null when free or not set) and `price_text`
  ("Rs 2,999 a month"); `limits.monthly_minutes` gains `resets_at` (the 1st of next month; since 2.0.0-as in the console's time zone, where the month's minutes are counted, the same moment as `limits.assist_seconds.resets_at`).

**Endpoints** (each looks the request up among the caller's own: anyone else's id, a teammate's too, is `404
not_found`, the same as an unknown one):
- `POST /api/upgrade-requests/{id}/proofs` — `sessions:write`, throttled (`upgrade-payment`: 20/hour, 60/day per
  person): multipart `file` (JPEG, PNG, WebP or PDF, at most 5 MB; the type is read from the bytes) → `201 {"data":
  <proof>}`; the same file again on the same request → `200` with the existing one. Images are re-encoded (metadata
  removed); a PDF with a password or active content is refused. Errors: `413 too_large`; `422 validation_failed`
  (`errors.file`, `reason`: `file_type` | `pdf_password` | `pdf_active` | `unreadable`); `409 too_many_proofs`
  (`max`: 3 unsent files at a time, 10 on a request); `409 request_decided`.
- `DELETE /api/upgrade-requests/{id}/proofs/{proof}` — `sessions:write`, same throttle → `204`; `404
  proof_not_found`; `409 proof_locked` (already sent); `409 request_decided`.
- `GET /api/upgrade-requests/{id}/proofs/{proof}` — `config:read`, `?variant=thumb|full` (default `full`) → the
  decrypted file with `Cache-Control: private, no-store` and `X-Content-Type-Options: nosniff`; images inline, a PDF
  always as an attachment (`EL-XXXXXX-receipt.pdf`, `Content-Security-Policy: default-src 'none'; sandbox`). `404
  proof_not_found` for an unknown proof, a PDF asked for as `thumb`, or another `variant`.
- `POST /api/upgrade-requests/{id}/paid` — `sessions:write`, same throttle: `{"payment_reference": "…" | null,
  "payer_name": "…" | null}` (the bank's transaction ID, at most 64 characters; the name the money came from, at
  most 120) → `200 <request>` with stage `in_review`; the files sent so far are locked and staff are told. Needs at
  least one unsent file or a `payment_reference`: otherwise `422 {"code": "proof_required"}`. `409 request_decided`.
- `POST /api/upgrade-requests/{id}/cancel` — `sessions:write`, same throttle → `200 <request>` (stage `cancelled`,
  `status` `declined`, reply "Cancelled by you"; a promo use is given back). `409 request_decided`.

Staff (Admin → Upgrade requests) see the receipts next to the request (an image opens full size, a PDF downloads),
approve or decline with a reason, or **Ask for a new receipt** with a note (stage `needs_receipt`; the customer gets an
email and an activity item `upgrade_receipt_requested` and sends another round of up to 3 files). Receipts are
encrypted on the private disk, never public, seen only by the person and by staff with the upgrade-requests
permission, and erased 90 days after the request is decided or cancelled (the request row stays). The payment details
(bank, branch, account title, account number, IBAN, a note) are set in Admin → Plans → Payment details.

### Public pages and app downloads (since v1.5)
No sign-in, throttled (300 a minute for one network, IPv6 by its /64; an app's file 60 a minute, counted apart). The apps
open these pages in the browser.
- `GET /terms`, `GET /privacy` (the processors that handle recordings are listed there), `GET /account/delete` (see
  "Your account"), `GET /downloads` (the latest phone, Windows and Mac builds with version, size and SHA-256, and the
  older versions).
- `GET /downloads/android.json` — the newest phone build of the website ("full") flavor, `Cache-Control: public,
  max-age=300`:
  ```json
  {"version": "1.5.0", "code": 16, "url": "https://<server>/downloads/files/EchoLedger-1.5.0.apk",
   "sha256": "<64 lowercase hex>", "bytes": 41234567, "min_sdk": 29, "notes": "…", "published_at": "…"}
  ```
  `404 not_found` while no phone build is published. The full build looks at most every 12 hours (and when the
  person taps Check for updates); a `code` above its own is offered, downloaded from `url` (same server only), checked
  against `sha256` and `bytes`, and handed to Android's installer, which itself refuses a file not signed like the
  installed app. The Google Play build never looks.
- `GET /downloads/desktop.json` — the desktop updater's manifest (Tauri's static format): `{"version", "notes",
  "pub_date", "platforms": {"windows-x86_64": {"url", "signature"}, "darwin-aarch64": {…}, "darwin-x86_64": {…}}}`,
  each `signature` made with the updater key (the public half is built into the app). `404 not_found` while none.
- Builds are published by the release step, not uploaded through the console: `php artisan echoledger:publish-release
  <file> --platform=android|windows|macos-arm|macos-intel --app-version=1.5.0 [--code=16] [--notes=…]
  [--updater-file=<the Mac .app.tar.gz>] [--signature=<file.sig>]` stores the file, measures it, computes the SHA-256
  and keeps the older builds listed. A desktop build is offered to the updater only with a `--signature` (of the
  Windows installer, or of the Mac `--updater-file`). **Since 2.0.0-ci** it stores only what installed apps take: an
  APK signed with the release key (`ECHOLEDGER_ANDROID_FINGERPRINTS`; none set refuses every APK), its version code and
  name read from the APK (`--code` is optional and must agree; the name must be `--app-version`), and a signature made
  with the apps' updater key (`ECHOLEDGER_UPDATER_PUBKEY`, by default the key in tauri.conf.json) for that file and
  that version (`version:` in its trusted comment). Anything else is refused and nothing is stored. Files are served from
  `/downloads/files/<name>` as attachments (ranges honoured), e.g. `EchoLedger-1.5.0.apk`,
  `EchoLedger-1.5.0-setup.exe`, `EchoLedger-1.5.0-mac-apple-silicon.dmg`.
- `GET /` is the public landing page (it shows nobody's data); `ECHOLEDGER_SITE_INDEXABLE=true` lets search engines
  index the landing and downloads pages (off until the public launch).

### `GET /api/config` — `config:read`
Since 2.0.0-r the answer also carries `upload_retry`, and `ui_flags` the `v21_*` flags (six since 2.0.0-s, seven since 2.0.0-v's `v21_urdu`): see "v2.1: flags, Activity,
upload retries, the badge, states and the profile (since 2.0.0-r)".
```json
{"api_version": "1.1",
 "device": {"id": "01JB…", "name": "S25 Ultra", "platform": "android", "source_device": "phone"},
 "server_time": "2026-10-24T09:00:00+00:00",
 "retention_days": 30,
 "upload": {"chunk_size_bytes": 5242880, "max_recording_bytes": 2147483648,
            "accepted_mimes": ["audio/ogg", "audio/opus", "audio/flac", "audio/x-flac", "audio/wav", "audio/x-wav",
                               "audio/wave", "audio/mpeg", "audio/mp4", "audio/x-m4a", "audio/aac", "audio/webm",
                               "audio/amr", "application/ogg"]},
 "providers": {
   "live_captions":    {"provider": "assemblyai", "mode": "cloud"},
   "dictation":        {"provider": "assemblyai", "mode": "cloud"},
   "final_transcript": {"provider": "assemblyai", "mode": "async_webhook", "required_artifacts": ["primary"], "preferred_primary": "ogg_opus"},
   "voice_note":       {"provider": "assemblyai", "mode": "async_webhook", "required_artifacts": ["primary"], "preferred_primary": "ogg_opus"}
 },
 "captions": {"channels": "both"},
 "markers": {"tags": ["Requirement", "Budget", "Deadline", "Decision", "Follow-up"]},
 "pins": ["sha256/AAAA…=", "sha256/BBBB…="],
 "usage": {"month": "2026-10", "time_zone": "Asia/Karachi",
           "period_start": "2026-09-30T19:00:00+00:00", "period_end": "2026-10-31T19:00:00+00:00",
           "minutes": 812.5, "cost_usd": 6.42,
           "limit_minutes": 3000, "limit_usd": null,
           "warn_at_percent": 80, "warn": false, "limit_reached": false},
 "live_translate": {"model": "stt-rt-v6", "monthly_usd": 10.0,
                    "game": {"target": "en", "spoken": ["ar", "en"], "speed": "fastest"},
                    "watch": {"target": "ur", "speed": "balanced"},
                    "budget": {"used_usd": 0.9, "limit_usd": 10.0, "warn": false, "reached": false}}}
```
- `live_translate` **(since v1.3)**: the console's Live Translate defaults (Settings → Game translate / Watch
  translate) and this month's Live Translate spending against its own budget.
- `api_version` **(since v1.1)**: `"1.1"`. Absent on v1 servers.
- Live `mode`: `cloud` | `on_device`. Final `mode`: `async_webhook` | `sync` | `device`.
- `required_artifacts` is `["primary","channel_1","channel_2"]` when the final provider needs per-channel mono
  16 kHz WAV/FLAC (`azure_mai` with MAI model, `whispercpp_local`). `preferred_primary`: `ogg_opus` | `flac` | `wav`.
- `captions.channels`: `both` | `client_only` | `off`.
- `usage` **(since v1.1)** — this calendar month (in the console's display time zone) for the whole server:
  - `month` `YYYY-MM`; `time_zone` the IANA zone the month is cut in; `period_start` / `period_end` the month's
    bounds as UTC instants (end exclusive).
  - `minutes`: billable provider minutes, one decimal (audio minutes × billed channels, summed over the usage
    ledger; on-device and self-hosted engines are not billable). `cost_usd`: estimate from the console price
    table, two decimals.
  - Since B20 `minutes` and `cost_usd` are those of the device's workspace (a single-workspace server sees no change).
  - `limit_minutes` / `limit_usd`: the server-wide monthly limits set in the console, `null` when not set.
  - `warn`: `true` once usage reaches `warn_at_percent` (80) of any set limit. `limit_reached`: `true` once usage
    reaches 100 % of any set limit: the server limits on the whole server's usage, or the workspace plan's monthly
    minutes on the workspace's usage. While `limit_reached` is true, `stt/token` answers `403 budget_exceeded` and
    new final transcripts fail with `error_code` `budget_exceeded`. Both are `false` when no limit is set.

### Interface flags (since 2.0.0-a)

The redesigned screens ship behind server-controlled flags, off by default. The apps read them from `GET /api/config`
and never decide them on the device.

- `GET /api/config` gains `"ui_flags": {"ui_v2.shell": false, "ui_v2.home": false, "ui_v2.library": false,
  "ui_v2.recording_controls": false, "ui_v2.after_call": false, "ui_v2.live": false, "ui_v2.ask": false,
  "ui_v2.settings": false, "ui_v2.setup_health": false, "ui_v2.admin": false, "ui_v2.website": false,
  "live_assist": false}, "ui_classic": false`. Each value is the result for this person: the super admin switches a
  flag for everyone, for a percentage of accounts (stable per account), for one workspace or for one person. A flag
  the app doesn't know is ignored; a flag missing from the answer (an older server) is `false`. Since 2.0.0-be one
  flag starts on and is `true` when missing: `aud_win10_follow` (see 2.0.0-be).
- `ui_classic: true` means the person chose "Switch back to classic". Every `ui_v2.*` flag then answers `false` for
  them (`live_assist` is unaffected). The apps show the switch in Settings while any `ui_v2.*` flag is on for them.
- `PUT /api/account/ui` — `config:read`. Body `{"classic": true|false}`. `200` with the new `ui_flags` and
  `ui_classic`. The web console uses the same setting for the signed-in person.
- The apps re-read `GET /api/config` at start, on resume after 15 minutes, and right after `PUT /api/account/ui`;
  a change applies on the next screen the person opens, never in the middle of a recording.

### The design switch (since 2.0.0-g)

Classic is the design everyone sees until the new one (v2) has every classic feature and the owner approves it
(docs/PLAN_V2_PARITY.md). Until then v2 is **opt-in**: a person can try it and go back, both ways, on every app.

**What the super admin sets** (Admin › Interface flags): each `ui_v2.*` flag has an **availability**:

| `availability` | Who gets the flag |
|---|---|
| `off` | Not available: nobody by choosing it. Only the admin's own lists (people, workspaces, a share of accounts) get it, for testing. |
| `opt_in` | Everyone who chose the new design (`design: "v2"`), and the admin's lists. |
| `everyone` | Everyone, unless the person chose classic. |

`live_assist` is not a design and has no `opt_in`: `off` (its lists only) or `everyone`. The admin page sets the nine
console flags (`ui_v2.shell` … `ui_v2.setup_health`) together or one by one, and `ui_v2.admin` and `ui_v2.website` on
their own. From 2.0.0-g every `ui_v2.*` flag that was not on for everyone starts on `opt_in` (the owner, 2026-11-18),
so nothing changes for anyone who does not choose.

**What the person sets:** `design` is `null` (never chose: classic, unless a flag is `everyone` or lists them),
`"v2"` (tried the new design) or `"classic"` (went back). For each `ui_v2.*` flag, the first that applies wins:
1. `design` is `"classic"` → off (whatever the admin set; this is 2.0.0-a's `ui_classic`).
2. availability `everyone` → on.
3. `design` is `"v2"` and availability `opt_in` → on.
4. the person, their workspace or their share is on the admin's lists → on.
5. otherwise off.

- `GET /api/config` gains, next to `ui_flags` and `ui_classic`:
  ```json
  "ui_design": {"choice": null, "current": "classic", "can_try": true, "can_switch_back": false}
  ```
  `choice` is the person's `design`. `current` is `"v2"` when any of the nine console flags is on for them, else
  `"classic"`. `can_try` (show **Try the new design**): `current` is `"classic"` and choosing `"v2"` would turn at
  least one console flag on. `can_switch_back` (show **Switch back to classic**): `current` is `"v2"`. `ui_classic` stays
  and equals `choice == "classic"`. Missing on an older server: show only 2.0.0-a's switch, as before.
- `GET /api/account/ui` — `config:read` → `200 {"ui_flags": {…}, "ui_classic": false, "ui_design": {…}}`.
- `PUT /api/account/ui` — `config:read`. Body `{"design": "v2" | "classic" | null}` (`null`: back to the default) →
  `200`, the same document as the GET, already showing the new answers. `422 design_not_available` for `"v2"` when
  `can_try` is false and `current` is not already `"v2"` (nothing is open to try); `422` for any other value. The
  2.0.0-a body `{"classic": true | false}` still works: `true` is `"classic"`, `false` is `null`.
- The web console uses the same setting for the signed-in person: classic Settings › Appearance shows **Try the new
  design** while `can_try`, and v2 Settings › Appearance shows **Switch back to classic** while `can_switch_back`.
  The phone and desktop apps show the same two rows in their Settings › Appearance, re-read `GET /api/config` right
  after the `PUT`, and switch on the next screen the person opens, never in the middle of a recording.

### Keeping recordings (since 2.0.0-am)
Settings › Storage › **Keep recordings for** and **What to delete** (docs/PLAN_STORAGE.md §1), the person's own,
kept on the server. The plan sets the longest choice and whether Never delete is allowed; a person who never chose
keeps the plan's default exactly as before. What applies is the shortest of the person's choice and the plan's longest
(a project's own `retention_days` still count, whichever comes first).

`GET /api/account` gains `retention`, and `GET /api/settings/retention` — `config:read` answers the same object:
```json
{"days": null, "scope": "audio", "effective_days": 30, "default_days": 30, "max_days": 30, "never_allowed": false,
 "options": [{"days": 7, "available": true, "lowest_plan": null}, {"days": 14, "available": true, "lowest_plan": null},
             {"days": 30, "available": true, "lowest_plan": null}, {"days": 60, "available": false, "lowest_plan": "pro"},
             {"days": 90, "available": false, "lowest_plan": "pro"}, {"days": 0, "available": false, "lowest_plan": "ultra"}],
 "custom": {"min": 1, "max": 30}, "trash_days": 7, "trash_hours": 168}
```
- `days`: the person's choice, 1–3650, `0` = Never delete, `null` = never chose (the plan's default applies).
- `scope`: `"audio"` (the default: only the audio goes; transcripts, summaries and screen moments stay) or `"all"`.
- `effective_days`: what applies now in the device's workspace; `null` = never deleted. `default_days`: what applies
  with no choice (`null` = never). `max_days`: the longest choice (`null` = up to 3650). `options`: the listed choices
  in this order (`0` = Never delete), each with whether it can be chosen and, when not, the cheapest plan on offer that
  allows it (`null` = none: show it as not available). `custom`: the range of Custom….
- `GET /api/storage` and `GET /api/config` `retention_days` are the person's `effective_days` (`0` = never deleted).

`PUT /api/settings/retention` — `sessions:write`: `{"days"?: int | null, "scope"?: "audio" | "all"}` (either or both;
`"days": null` goes back to the plan's default). `200` answers the object above. `422 validation_failed` (fields `days`,
`scope`, code `invalid`) for anything else; `403 feature_not_in_plan` with `feature: "retention"` and `lowest_plan` for
more days than the plan allows, or Never delete when it does not.

`GET /api/settings/retention/preview?days=&scope=` — `config:read`: what that choice would move to Trash at the next run,
from the person's own recordings, without the exceptions below:
`{"days": 7, "scope": "audio", "recordings": 42, "bytes": 3328599654, "trash_days": 7}`. The apps show it before saving a
shorter period ("The audio of 42 recordings (3.1 GB) moves to Trash at the next daily cleanup, around 03:00, and stays there for 7 days.") and save without
asking when `recordings` is 0 or the period is longer.

The run (`recordings:retention`, daily at 03:00 PKT, 500 at a time; stopped part-way, the next run carries on):
- Never moved: recordings kept forever (`keep`), recordings of a project with `keep_forever` or below one, recordings
  still recording, uploading or processing, recordings with a transcript still being made, and for 7 days recordings
  just restored from Trash. Under Audio only, recordings with no transcript (`audio_only`, `failed`) keep their audio.
- Warned first: nothing moves unless its owner was told at least 3 days before (a warning counts for 7 days), except
  what the person moved themselves by confirming a shorter period (it goes at the next run). A shorter limit they did
  not choose (a downgrade, an admin lowering a plan), a missed run, the end of a restore's wait and the day real
  deletion is turned on all warn first and move 3 days later. A warning is used once: a recording no longer due within
  3 days (a longer period, chosen or not), kept (itself or a project above it, turned on or off) or being transcribed
  loses it, and is warned again before it moves.
- A recording sent to a teammate keeps the longer of its owner's period and the workspace's, and only its audio goes.
- Audio only: the recording stays in the Library with `audio_deleted_at` set; its audio is listed in `GET /api/bin` with
  `audio_only: true` and comes back with `POST /api/sessions/{id}/restore`; after Trash's days its audio files are
  erased (`DELETE /api/bin/{id}` erases them at once). Everything: the whole recording goes to Trash, as before.
- The warning is one Activity item a day, kind `retention_warning` ("12 recordings will lose their audio in 3 days";
  "will be deleted" for what goes whole, and then what was sent to a teammate is said to lose only its audio), for
  everything due within 3 days and not told yet; a later run the same day adds to it and makes it unread again. The
  apps show it as a notification like any Activity item. With the day's first item the person also gets an email (at
  most one a day, English or Urdu as their app language): how many recordings move to Trash or lose their audio, the
  day, how long Trash keeps them, and buttons to the recordings and to Keep recordings for. It is a data-safety notice:
  it comes even when Usage & limits emails are off. A recording counts as warned only once the item is written and the
  email queued; the dry run sends nothing. The rows say when (`expires_at`: the rules' date, and never before
  3 days after the warning; and `expires_scope`: `"audio"` or `"all"`), for the recording's owner only (`null` for a
  teammate it was sent to).
- Until an admin turns off Admin › Settings › Storage › Retention dry run (on by default), the run only logs how many
  recordings it would move and their ids (never their content), moves nothing and warns nobody.
- Every run, dry or real, leaves a record in Admin › Activity log (`retention_run`, by the system): how many
  recordings it moved or would move, by scope and people, and the first 200 of their ids (the rest counted), never
  their content. So the dry run can be read without changing the server's log level.
- Projects: `keep_forever` on every project object; `PATCH /api/clients/{id}` `{"keep_forever": true | false}` for the
  project's maker, like its other fields.

### Customizing the sidebar (since 2.0.0-cg)
A person can hide, show and reorder the items of the sidebar (the rail) of the Mac and Windows apps and the web
console, show them with or without their names, and choose the tabs of the phone's bottom bar. It is kept for the
person on the server (not for one workspace or one device), so it follows them to every app and to a new device.

**Behind the interface flag `sidebar_custom`**: `off` for everyone but the admin's lists at first, or everyone; no
`opt_in`. While it is `false` for the person, `ui_flags.sidebar_custom` is `false`, `GET /api/config` has no `sidebar`,
both routes below answer `404 not_found` as routes that are not there, and every app draws its sidebar as before. An
app that does not know the flag never sees any of it.

**Items.** Each item has a fixed id, the same in every app. An app draws only the items it has (the web console has no
Coach; the desktop's Help sits in the account menu until it gets an item of its own) and keeps the others in their
places in the list, so a layout made in one app is the same in the next. Later items get new ids; an app skips an id
it does not know.

| id | Item | Can be hidden |
|---|---|---|
| `record` | Record | No: always first |
| `library` | Library | Yes |
| `projects` | Projects | Yes |
| `live` | Live (its name follows the app's design) | Yes |
| `coach` | Coach (Live Assist) | Yes |
| `ask` | Ask | Yes |
| `activity` | Activity | Yes |
| `help` | Help (it stays in the Help menu and the account menu) | Yes |
| `settings` | Settings | No: always next to last |
| `account` | The account (its picture) | No: always last |

**The default layout** is the sidebar as it is today: `record, library, projects, live, coach, ask, activity, help,
settings, account`, or with the Call Assistant's names (`ca_names` on for the person) `record, library, projects, coach,
ask, live, activity, help, settings, account`; nothing hidden; names shown; phone tabs `library, projects, live, ask`. A
person who never changed anything gets the default as it is at the time, so it follows `ca_names`.

### `GET /api/settings/sidebar` — `config:read`
```json
{"order": ["record", "library", "projects", "ask", "live", "coach", "activity", "help", "settings", "account"],
 "hidden": ["coach", "help"], "names": true,
 "seen": ["record", "library", "projects", "live", "coach", "ask", "activity", "help", "settings", "account"],
 "new": [], "phone_tabs": ["library", "ask", "projects", "activity"],
 "is_default": false, "version": 4, "updated_at": "2026-12-24T18:10:00Z",
 "default": {"order": ["record", "library", "projects", "live", "coach", "ask", "activity", "help", "settings", "account"],
             "hidden": [], "names": true, "phone_tabs": ["library", "projects", "live", "ask"]}}
```
- `order`: every id the server knows, in the person's order, hidden ones included (in the place they come back to).
- `hidden`: the hidden ids, in `order`'s order; never `record`, `settings` or `account`.
- `names`: `true` shows each item's name under its icon; `false` shows icons only, with the name in the tooltip (and
  always to screen readers).
- `seen`: the ids the person has already been shown. `new`: the ids of `order` that are not in `seen`, in `order`'s
  order; each gets a "New" dot (see Clients). A person's first answer has every id of the time in `seen`, so nothing
  is new when the feature starts.
- `phone_tabs`: the phone's bottom-bar tabs, 1 to 4, in order, from `library`, `projects`, `live`, `coach`, `ask` and
  `activity`; everything else is under More, the dots at the top of the phone's main screens. It does not change the
  rail, and the rail does not change it.
- `is_default`: `order`, `hidden`, `names` and `phone_tabs` are the default's, so Reset to default has nothing to do.
  `default`: the default layout now, for a preview of Reset and for an app that is offline.
- `version` goes up by one with every change; `updated_at` is when it last changed (`version` 0 and `updated_at`
  `null` for a person who never changed it).

### `PUT /api/settings/sidebar` — `sessions:write`
Any of `{"order": [ids], "hidden": [ids], "names": true | false, "seen": [ids], "phone_tabs": [ids]}`, or
`{"reset": true}` → `200` with the whole answer of the GET, already normalized. What is left out stays as it was.
`reset` puts `order`, `hidden`, `names` and `phone_tabs` back to the default and keeps `seen`. The last `PUT` wins. An
app sends one `PUT` for each change the person makes (Done, Undo, Reset, a switch in Settings), never one per drag
step.

**The server normalizes** what it is sent and what it reads, the same way, so every app gets a layout it can draw:
1. `order`: an id the server does not know, and a repeat, is dropped. A known id that is missing goes back in its
   default place: right after the nearest id before it in the default order that is in the list (first after
   `record` when there is none). Then `record` is moved first, and `settings` and `account` last, in that order.
2. `hidden`: unknown ids, repeats and the ids that cannot be hidden (`record`, `settings`, `account`) are dropped.
3. `seen`: unknown ids are dropped, and what is sent is added to what is kept: an item seen on one device is never new
   again on another.
4. `phone_tabs`: unknown ids, repeats and ids the phone has no tab for are dropped; past 4 only the first 4 are kept;
   none left gives the default tabs.
5. A kept row the server cannot read (broken JSON, a wrong shape) answers the default layout, writes one warning line
   to the server log (the person's id, never the row), and is replaced at the next `PUT`.

`422 validation_failed` for a body of the wrong shape, naming the field (`order`, `hidden`, `names`, `seen`,
`phone_tabs`, `reset`, or a list's item as `hidden.1`): code `invalid` for a list that is not a list or an item that is
not a string, and for `names` or `reset` that is not `true` or `false`; `too_long` with `max` for more than 50 ids in a
list or an id longer than 40 characters; `required` on every field when the body has none of them. Unknown ids are
never an error, so an older app keeps working when items are added.

### `GET /api/config`
Gains, only while the flag is on: `"sidebar": {"version": 4}`. An app that holds an older `version` reads
`GET /api/settings/sidebar`, keeps the answer and redraws its sidebar at once (the desktop tells its windows with its
own settings-changed event; the web console draws it on the next page). A hidden item's page that is open stays open.

**Clients** (the Mac and Windows apps and the web console together; the phone's bar in its own Settings › Bottom bar):
- Three ways in: right-click on the sidebar → **Customize sidebar...**, Settings › Appearance › **Sidebar**, and View ›
  **Customize sidebar...** in the desktop's menu bar.
- Customize mode: each item shows a handle and an eye (a lock on Record, Settings and the account), and a floating bar
  says **Customize sidebar · Reset · Done**. Drag with a clear drop line, or select an item and use Move up and Move
  down, Alt+↑ and Alt+↓, and Space to show or hide it. Done, Esc or a press outside saves with one `PUT`; a 6-second
  **Undo** then sends the layout from before as one `PUT`. **Reset** asks "Put the sidebar back to the original order
  and show all items?" and sends `{"reset": true}`.
- Settings › Appearance › Sidebar: the same list with handles, Move up and Move down and a switch for each item,
  **Show names under icons**, and **Reset to default**; each change shows at once in the real sidebar.
- Hidden items are never lost: **More** (⋯) at the sidebar's foot lists them and opens them, and carries Activity's
  unread count while Activity is hidden. The keyboard shortcuts and the Go menu still open hidden pages; ⌘1…⌘6 stay
  with their places, not their positions.
- An item in `new` shows a "New" dot in its place until the person opens it or opens Customize sidebar; the app then
  sends `{"seen": [its id]}`.
- Screen readers hear each item's name and state ("Library, shown, 2 of 8"); dragging is never the only way. In
  right-to-left languages the handles move to the other side, and the arrow keys still mean up and down.
- Motion takes 150 to 200 ms, and none with reduced motion.
- Offline, an app keeps its last answer and sends the change when it is back.
- An app's own fitting still applies on top: at a high zoom, the items that do not fit go to More too.
- Older apps and older servers: no `sidebar_custom` and no `sidebar`, so the sidebar is as before.

### `GET /api/clients` — `library:read`
`200 {"data": [{"id": "01JB…", "name": "Acme Holdings", "color": "#8B5CF6", "avatar": "AH", "pinned": true, "retention_days": null, "keyterm_count": 12, "session_count": 40, "updated_at": "…"}]}`

Pinned folders come first, then by name. Archived projects only with `?archived=1` (since 2.0.0-ai; see "Archived
projects"). `avatar` (one emoji or up to two letters), `pinned` and `session_count` are since v1.1; client folders are created and changed with `POST /api/clients` and `PATCH /api/clients/{id}`
(see "Organising the library").

---

## Live captions & dictation

### `POST /api/live-translate/token` — `stt:token`, throttled (30/min/device) (since v1.3)
Live Translate on the phone (Phase B: game voice chat and videos). Body `{"mode": "game"|"watch", "target_language":
"en", "language_hints": ["ar"]}` (two-letter codes). The server asks Soniox for a temporary key
(`transcribe_websocket`, 10 minutes) and answers `200 {"provider": "soniox", "api_key": "temp:…", "expires_at": "…",
"websocket_url": "wss://stt-rt.soniox.com/transcribe-websocket", "model": "stt-rt-v6", "translation": {"type":
"one_way", "target_language": "en"}, "language_hints": ["ar"]}` (`Cache-Control: no-store`). The phone streams to
Soniox directly and asks again before `expires_at`; no audio passes through the server and the account key never
leaves it. The answer also carries `budget`: `{"used_usd": 0.9, "limit_usd": 10.0, "warn": false, "reached": false}`,
Live Translate's own monthly budget (`live_translate.monthly_usd`, default $10; Game and Watch translate together,
not counted in the transcription limit). Errors: `403 budget_exceeded` (Live Translate's budget is used up; a workspace owner or admin may send
`"continue_over_budget": true` once they chose to continue this month, up to twice the budget; a member, or anyone past
that, gets `403 budget_exceeded` whatever the flag says), `503 provider_not_configured` (no
Soniox key), `502 provider_error` (Soniox refused: the message says whether the key, the credit or Soniox itself is
the problem). Since 2.0.0-bf the key lasts 10 minutes or, when Live Translate's budget (twice it, once someone chose to
continue) has less than that left, what is left plus 5 minutes (`expires_at` says when); the key is kept as a live
session (`POST /api/stt/token`'s `429 live_sessions_open` applies, counted with the person's captions and dictation), and
one with no report is counted at its own lifetime in Live Translate's budget ("Streaming grants" below). Since 2.0.0-by
Soniox itself ends each stream the key opens at what that budget leaves, plus 5 minutes (at most its 300 minutes).
**Since 2.0.0-ck** the body takes `protocols` (optional, at most 8 names of 32 characters): `["soniox_rt_header"]` says
the app sends the key as `Authorization: Bearer <key>` on the WebSocket upgrade, and its first frame (the model, audio
format, hints and `translation`) carries no `api_key`. From Soniox's cutoff (`2027-01-14T10:00:00Z`, config
`ECHOLEDGER_SONIOX_KEY_IN_MESSAGE_UNTIL`) Soniox refuses a key sent only in the first message, so an app that does not
list it gets `403 not_allowed` ("Live Translate needs the latest version of the app.", in the person's
language) and no key; before the cutoff nothing changes for it. The answer is the same for both.

### `POST /api/stt/token` — `stt:token`, throttled (30/min/device)
```json
// request
{"use_case": "live_captions", "session_id": "01JB…", "client_id": "01JB…", "channels": ["me", "client"],
 "sample_rate": 16000, "language": null, "protocols": ["soniox_rt"], "fallback": null}
```
- `use_case` ∈ `live_captions` | `dictation` | `practice` (since 2.0.0-ax; dictation and practice are always `["me"]`).
  `client_id` selects that client's keyterms.
- `practice` **(since 2.0.0-ax)**: `session_id` is a Live Assist practice session the calling device started, running.
  Dictation's engine; the monthly limit below applies, the person's own transcription minutes don't, and the month's
  Practice budget needs room for 3 minutes of speech at dictation's price (`402 budget_exhausted`; what the practice's
  own relay token holds is left out). Another person's session, another device's practice or an unknown id →
  `404 session_not_found`; a practice deleted, ended, abandoned (no token refresh for `assist.abandoned_after_seconds`,
  20 minutes) or started 4 hours ago or more → `409 session_ended`; a session of theirs that is not a practice, or none,
  → handled as `dictation`. The token is noted as the practice's grant, which `POST /api/usage` counts its reports
  against.
- **Since 2.0.0-ay (V23-32):** for `live_captions` of a recording that a running (not Practice) Call Assistant session
  of the same person sits beside, `keyterms` are its prep's names and terms, merged with the project's and the
  server's own (at most 100, each a name or term, never a sentence; docs/API_ASSIST.md "Captions that hear the prep's
  names"), and AssemblyAI's `ws_url` has `min_turn_silence` at least 128 (80 for plain captions on the fastest
  preset; a slower setting stays). Since 2.0.0-bc only when the grant is AssemblyAI's: a
  Soniox grant in AssemblyAI's place has the project's and the server's `keyterms` only.
- **Since 2.0.0-ba (CA-A9, launch day):** `protocols` (optional, at most 8 names of 32 characters; unknown ones are
  ignored) lists the grant protocols the app speaks besides `assemblyai_v3` and `elevenlabs_realtime`: `soniox_rt`
  is Soniox's real-time WebSocket, and since 2.0.0-ck `soniox_rt_header` the same stream with the key sent with the
  connection (`Authorization: Bearer`), never in a message. From Soniox's cutoff (`2027-01-14T10:00:00Z`) only an app that lists
  `soniox_rt_header` gets a Soniox grant; one that lists only `soniox_rt`, or asks with `fallback`, waits as older apps do. `fallback` (optional, only `"soniox"`; it implies `soniox_rt`) is sent after
  AssemblyAI refused the app's stream as busy (close 1008, "Too many concurrent sessions") and two quick retries
  with backoff were refused too. AssemblyAI starts only so many new live sessions a minute (Admin › Settings ›
  AssemblyAI › New live sessions per minute, 5 by default, its Free plan; one session per channel), counted for
  the whole site, and no device or person may take more than half of them (at least 2, at most 10). A start that would pass
  them, from an app that speaks `soniox_rt`, gets a Soniox grant instead (below). `fallback: "soniox"` gets one at
  once, but only within 2 minutes of a start this device was given on AssemblyAI, and once per start: that start
  counts against the device's and the person's share again, and raises the site's count by its sessions (so the
  next starts don't meet the same refusal) at most once in 10 minutes per device and per person, never past the
  limit. A hint without such a start is ignored: the start is admitted as any other. A Soniox key goes only to a
  device whose start was held back here or refused as busy in the last minute, once, and Soniox has its own new
  sessions a minute: 4 per device, 6 per person, 30 per workspace and 120 for the whole site (server config); past
  one, the start waits for the next minute. Soniox needs its key (Admin › API Credentials) and a language it takes
  here (`en`, `ur`, `ar` and the More languages, and Auto); otherwise, and for every app that sends neither field,
  the start waits: `429 streaming_busy`. Dictation and a practice's speech follow the same rule. Only a stream that
  would run on AssemblyAI is counted or moved; `fallback` is ignored when the language's engine is another one.
- **Since 2.0.0-ct** no use case streams from ElevenLabs, also where a stored setting still names it (AssemblyAI takes its
  place). Live captions get a Soniox grant without `fallback` when AssemblyAI has no key or does not hear the language,
  the app lists Soniox's stream in `protocols` and the plan has Soniox, within Soniox's own new sessions a minute (above).
- **Since 2.0.0-da:** while Admin counts the open live streams of AssemblyAI and Soniox (Admin › Settings; the most streams
  of each account, less a reserve for calls that are on), a start whose engine has no room goes to the other one, if the
  app speaks its stream, the plan has it and it takes the language. The order stays the settings' own. Without the count
  nothing in this paragraph happens and the two fields are ignored.
  - `changes_engine: true` (optional): the app keeps the sound while it waits and goes on at another engine by itself.
    Its grant then has `other_engine`: whether another engine has room now, should this one refuse the stream as full.
    For a recording's captions the reserve counts as room: the call is on by then. The field is missing while nothing is counted: the app then waits and tries again as it always did.
  - `refused` (optional, with `changes_engine`): the `provider` of the last grant, when that engine refused the stream as
    full. This device does not get it again for 60 seconds, also when this request is answered `429` for another reason.
    Sent once for each refusal.
  - A translated call gets its streams at Madad's own address (docs/MADAD_API.md, MA-06a), whose answer has `other_engine`
    too: refused there, it asks here with `refused` like any other.
  - What concerns only the person comes first: a plan without live captions or dictation, or too many live sessions
    without a report, is answered as always, also while every engine is full.
  - No engine has room: `429 engines_full` (`Retry-After` and `retry_after_ms`: 5 seconds) for an app that sent
    `changes_engine`, else `429 streaming_busy`. A recording that had streams before may use the reserve; a new start may not.
  - A stream is counted until its `grant_id` is reported or its time is over, and no longer than 15 minutes after the last
    request of any kind from its device: an app that is gone frees its places by itself. An app without `reports_all` is
    counted for 15 minutes from its grant. A device's Live Translate counts once, also while it holds its next key.
- **Since 2.0.0-dd:** where Admin's switch for the language is on (Admin › Settings › Captions; one for Urdu and one for
  Arabic, each off, our test account only, or everyone), `live_captions` of a recording go to Soniox first and to
  AssemblyAI second. Only a language somebody chose (`language` of the request, or the project's), never Auto; only
  while the open live streams are counted (2.0.0-da), for an app that sends `changes_engine` and lists Soniox's stream,
  on a plan that has Soniox, where AssemblyAI would have had the start, and with no running Call Assistant session
  beside the recording. Dictation and a practice's speech stay as they are.
  - `falls_back: true`: this grant is Soniox's and AssemblyAI stands behind it. The app asks again at once, with the sound
    since then, when the stream is lost before it began, has not begun 10 seconds after its token, or refuses for good (a
    key or a credit that is over): none of these is "not available".
  - `keeps_sound: true`: Soniox is the first engine of this start; also in the answer of AssemblyAI when Soniox is full, gave
    no key (it may take up to 4 seconds) or has failed this call. The app sends first what was said since it asked for the
    token.
  - A recording that asks again in the same language within 90 seconds of Soniox's grant had no working stream there: it
    gets AssemblyAI's for the rest of the call (4 hours). When Soniox gives no key, no start of anybody waits for it for
    the next minute.
  - When AssemblyAI can't take such a start either, its starts of this minute being used up, the answer is
    `429 engines_full` (2.0.0-da), never `429 streaming_busy`: the app keeps the sound since it asked and asks again.
- `session_id` **(since v1.1)**: required for `live_captions`, ignored for `dictation`. It must be a session created
  by the calling device (`POST /api/sessions` without artifacts), still in status `recording`, created less than
  4 hours ago. Missing → `422 session_required`; unknown, deleted or another device's → `404 session_not_found`;
  not `recording` or too old → `409 session_not_recording`.
- Monthly limit **(since v1.1)**: when `usage.limit_reached` is true, every use case answers
  `403 {"message": "Monthly transcription limit reached", "code": "budget_exceeded"}` and no provider is called.
- The plan's engines **(since 2.0.0-ch)**: live captions take the first engine on the language's list that the
  person's plan has. A plan
  with none the server streams from (AssemblyAI, Soniox, Azure Speech; until 2.0.0-ct ElevenLabs too) answers `live_captions` and
  `dictation` with `403 feature_not_in_plan`, `feature` `live_captions` or `dictation` and `lowest_plan`; a practice's
  speech, and captions during the person's own Live Assist session beside the recording while it has time and budget
  left (for at most that time), are still given.
- **Since 2.0.0-bf (launch):** an engine the server pays for (AssemblyAI, Soniox) gets no grant while the
  person holds the most live sessions with no usage report that have not run out (6 by default, Admin › Settings › Storage ›
  Monthly limit › Live sessions open per person, 1 to 50; each lasts the token's time to open, its longest session and
  5 minutes; since 2.0.0-bx a device's first two grants of one kind count as one session, a start and a retry, and each
  one more as another): `429 live_sessions_open` with `Retry-After` (15 to 600 seconds, until the first runs out) and
  `retry_after_ms`. Since 2.0.0-bx also once the person started 20 grants in the last hour across devices (60 on a paid
  plan; Monthly limit › Live sessions started per hour, 10 to 500): the same answer, `Retry-After` until the oldest of
  them is an hour old (at most 3 600). The body takes `reports_all: true` from an app that reports every grant (a 0 ms
  report for one it never used, a run a crash cut short once it starts again), and the answer has `grant_id`, the grant
  kept for it, which its usage report names. Since 2.0.0-ca, while the server asks for it, a body without `reports_all: true` gets
  `403 not_allowed` ("Update EchoLedger to keep using live captions.", or dictation, speech in a practice; Live
  Translate's key the same) and no grant. An AssemblyAI grant's `max_session_seconds` is what is left of the person's monthly minutes (a
  practice: of Practice's budget) and of the server's monthly limit (minutes and US$), on each channel, plus 5 minutes,
  at most 900 while the server's short grants are on (2.0.0-by; since 2.0.0-bz a server setting, off until the
  release, and off at most 10 800 as before 2.0.0-by; the app moves to a new token there without losing words); AssemblyAI
  ends the session there, and the token asked for next is checked like any start. A Soniox
  grant names the same `max_session_seconds`, and the app is to end the stream there (before 2.0.0-bf:
  `null`); since 2.0.0-by the engine ends it there too (its key carries the length). Each such
  grant is kept; `POST /api/usage` says what happened to it (below, "Streaming grants").
- **Since launch:** an AssemblyAI stream that receives nothing for 30 seconds, neither audio nor a `KeepAlive`, is closed
  by AssemblyAI (`inactivity_timeout=30` in `ws_url`; 3006 with "inactivity"; before: 120). The app sends a `KeepAlive`
  after 10 seconds with nothing to send, and reconnects with a new token after such a close; it is not a refusal.
- Checks run in this order: validation → session → client (`404 client_not_found`) → captions `off` (200 below) →
  monthly limit → live sessions open (since 2.0.0-bf) → provider.
```json
// 200 — AssemblyAI (protocol assemblyai_v3)
{"provider": "assemblyai", "mode": "cloud", "expires_at": "2026-10-24T09:00:15+00:00",
 "keyterms": ["Acme Holdings", "Farah Khan"],
 "grants": [
   {"channel": "me", "transport": "websocket", "protocol": "assemblyai_v3",
    "ws_url": "wss://streaming.assemblyai.com/v3/ws?speech_model=universal-3-6-pro&encoding=pcm_s16le&sample_rate=16000&inactivity_timeout=30&token=…",
    "redeem_by": "2026-10-24T09:00:15+00:00", "max_session_seconds": 900,
    "audio": {"encoding": "pcm_s16le", "sample_rate": 16000, "channels": 1, "frame_ms": 50},
    "init_messages": [{"type": "UpdateConfiguration", "keyterms_prompt": ["Acme Holdings", "Farah Khan"]}]},
   {"channel": "client", "…": "same shape"}
 ]}
```
- `soniox` **(since 2.0.0-ba)** → `protocol: "soniox_rt"`, `ws_url: "wss://stt-rt.soniox.com/transcribe-websocket"`,
  one temporary key per grant (15 seconds to open the stream since 2.0.0-by, before 60, as AssemblyAI's token; an open stream is not cut when
  it expires; Soniox scopes the key to its real-time stream and, since 2.0.0-by, to one stream of at most
  `max_session_seconds`), so
  `redeem_by` = `expires_at`; `max_session_seconds` as above (the app is to end the stream there); `frame_ms: 50`;
  `init_messages` holds one object, the
  stream's configuration, which the app sends as the **first** text frame right after the socket opens (Soniox sends
  nothing first), then binary PCM: `{"api_key": "temp:…", "model": "stt-rt-v6", "audio_format": "pcm_s16le",
  "sample_rate": 16000, "num_channels": 1, "enable_endpoint_detection": true, "language_hints": ["ur", "en"],
  "context": {"terms": ["Acme Holdings"]}}` (`language_hints` the choice's languages, Auto's list for Auto;
  `context` only with key terms). Replies are `{"tokens": [{"text", "start_ms", "end_ms", "confidence", "is_final",
  "language"}], …}`: final tokens are settled text, the rest the changing part, the token `<end>` closes a line;
  `{"error_code", "error_message"}` is an error (a busy Soniox, 429 or 503, is retried like a busy AssemblyAI);
  an empty frame ends the stream and the last reply has `"finished": true`. It is the stream Live Translate already
  speaks (the desktop's `translate/protocol.rs`, the phone's `translate/`), without `translation`. The app reports
  the stream's time with `POST /api/usage`, `provider: "soniox"`.
  **Since 2.0.0-ck**, for an app that lists `soniox_rt_header`: `protocol: "soniox_rt_header"`, the temporary key in
  the grant's own `api_key` (`"api_key": "temp:…"` beside `init_messages`), and the configuration without `api_key`.
  The app opens the socket with `Authorization: Bearer <api_key>` and sends the configuration as the first frame. An
  app that gets a `soniox_rt` grant from an older server moves its `api_key` from the configuration to that header.
- `elevenlabs` (servers before 2.0.0-ct only) → `protocol: "elevenlabs_realtime"`, one single-use token per grant baked into `ws_url`
  (keyterms included as repeated query params), `frame_ms: 50` (100 before 2026-11-18; the apps take 50 to 250), `init_messages: []`.
- `azure_mai` → `transport: "azure_speech_sdk"`, grant fields `token`, `region`, `expires_in` (600), `refresh_after` (540), `phrases`.
- `whispercpp_local` / `parakeet_local` → `{"provider": "…", "mode": "on_device", "grants": []}`.
- Captions off in the console (`captions.channels = off`) → `200 {"provider": null, "mode": "off", "expires_at": null, "keyterms": [], "grants": []}`.
- `502 provider_error` when the provider refuses or cannot be reached; `503 provider_not_configured` when keys or
  region are missing. A Soniox fallback that gets no key is never either: `429 streaming_busy`, `Retry-After` at most
  5 (since 2.0.0-ba).
- Wire protocols (message names, framing, termination, rollover) are specified in
  `docs/research/stt-assemblyai.md` (R3) and `docs/research/stt-elevenlabs.md` (R8). Clients send each
  `init_messages` entry as a JSON text frame right after the provider's session-start message, before audio
  (`soniox_rt`, which has none: as the first frame).
- Devices open a provider socket only when the user started captions or dictation, or when the auto-record rules
  approved a call; they close every socket on pause and on stop, and report each socket-open period with
  `POST /api/usage` **(since v1.1)**.

### `POST /api/usage` — `stt:token` (since v1.1)
Idempotent streaming usage report. Devices send one report per streaming period: from the moment the provider
sockets of a captions or dictation run open until they close (stop, pause, or the end of the recording). A pause
or a restart starts a new period with a new `report_id`. Reports are queued on the device and retried until the
server answers 200/201; a `422` report is dropped. Since v1.5 a report counts only for streaming this device was
granted: the server notes each `stt/token` and `live-translate/token` it issues, and a device's reports since its first
grant of the last 48 hours cannot add up to more than the time since that grant (5 minutes' slack). A report past that is
stored with what was left, down to `streamed_ms: 0`, and still answers 200/201 so the device stops retrying. A viewer's
device answers `403 not_allowed`.
```json
// request
{"report_id": "6c0d0b2e-2a4e-4c8e-9a9f-0c3f1f5b7d11", "use_case": "live_captions", "provider": "assemblyai",
 "session_id": "01JB…", "streamed_ms": 61000, "channels": 2, "ended_at": "2026-10-24T09:43:00Z"}
// 201 (new report) — 200 with "duplicate": true when report_id was already stored (the stored row is returned)
{"report": {"id": "01JC…", "report_id": "6c0d0b2e-…", "use_case": "live_captions", "provider": "assemblyai",
            "session_id": "01JB…", "streamed_ms": 61000, "channels": 2, "billed_ms": 122000, "cost_usd": 0.0153,
            "occurred_at": "2026-10-24T09:43:00+00:00", "duplicate": false},
 "usage": { …same as GET /api/config usage… }}
```
- `report_id`: client-generated, 8–64 chars of `A-Z a-z 0-9 . _ : -` (a UUID v4); unique per owner.
- `use_case` ∈ `live_captions` | `dictation` | `game_translate` | `watch_translate` | `practice` (final transcripts are
  recorded by the server, never reported). `practice` (since 2.0.0-ax) names the person's Live Assist practice session in
  `session_id`. It is the practice's speech (one channel whatever `channels` says, priced as dictation, stored with
  `billed_ms: 0` and the use case `practice`: counted in the Practice budget and in the server's monthly spend, never
  in the person's minutes) when it counts against this device's grants for the practice (`POST /api/stt/token`):
  grants open (the token's lifetime, at most 4 hours, plus 5 minutes) with that much time left between them, oldest
  first, all of the practice's reports within its own time and a minute, the practice not deleted nor ended more than
  5 minutes before (one still marked on ends where its app's last token ran out), and the report's cost within what
  Practice's budget has left (since 2.0.0-dp what the relay token of a next practice holds is left, not spent). Otherwise it is stored as `dictation` (the answer says so), on the
  channels it reports or the device's latest speech token had, whichever is more; a session of theirs that is not a
  practice, or none, too; another person's or an unknown id → `404 session_not_found`, nothing stored. Live Translate reports (since v1.3) use provider `soniox` only, with `streamed_ms` = the
  time the Soniox stream was open; they count against Live Translate's own budget, and since 2.0.0-cb in the server's
  monthly US$ limit (not its minutes), and the answer carries `live_translate` (same shape as the token answer's
  `budget`).
- `provider` ∈ the provider enumeration (the `provider` of the token answer). Since 2.0.0-ba `soniox` for
  `live_captions`, `dictation` or `practice` (the CA-A9 fallback; `streamed_ms` = the time the Soniox stream was
  open) counts in the person's minutes exactly as AssemblyAI's live minutes do (only for the time since the grant),
  is priced at Soniox's real-time price (US$0.12 an hour per channel by default) and never counts in Live
  Translate's budget.
- `session_id` optional: the open session the captions belonged to. A deleted session is still linked; an unknown
  id is stored as `null` (usage is never refused for that reason).
- `streamed_ms`: per channel, 0–86 400 000. AssemblyAI: `session_duration_seconds × 1000` from the `Termination`
  message when it arrived, otherwise the measured socket-open time. ElevenLabs: the measured socket-open time
  (silence frames are billed too). When the channels differ, send the longest.
- `channels`: number of provider sockets in the period, 1–2.
- `grant_id` optional (since 2.0.0-bx): the `grant_id` of the token the period streamed under. The report counts
  against that grant; `streamed_ms: 0` naming it says the token was never used (a start stopped before its socket
  opened, a reconnect). An id that is not one of this device's grants is ignored (matched by time).
- `ended_at` optional: when the period ended (ISO-8601); defaults to the time the report arrives; values more than
  35 days in the past or 5 minutes in the future are clamped. It decides the month the usage counts in.
- Reports are accepted even when the monthly limit is reached. `billed_ms = streamed_ms × channels`;
  `cost_usd = billed_ms / 3 600 000 × price(provider, use_case)` from the price table at the time of the report.

**Streaming grants (since 2.0.0-bf).** The server keeps each grant of an engine it pays for (`stt/token` for captions,
dictation and a practice's speech; `live-translate/token`'s key) for 40 days. Since 2.0.0-bx a report with `grant_id`
(the token's, a ULID) counts against that grant of the device; otherwise it is matched to the device's grant of its kind
(captions, dictation, practice or Live Translate) and engine given last before its streaming began (2 minutes' slack for
the device's clock), else the oldest still open. A report closes only its own grant (before 2.0.0-bx it also closed the
device's older grants of that kind): an app settles each grant it never used (a start stopped before its socket opened,
a reconnect) with a 0 ms report naming it. A Live Translate report also closes one key the phone fetched while that
stream ran. A grant still with no report 30 minutes after it ran out (its time to open, its longest session and 5
minutes; a Live Translate key: its lifetime, the 5 hours a stream may run and 5 minutes), from an app that sent
`reports_all`, is counted once: a usage row of the grant's person, device and use case with `report_id` `grant/{id}`,
`source: "server"`, `model: "unreported session"` and `streamed_ms` 10 minutes (600 000; its own length when shorter;
before 2.0.0-bx its full length, up to 3 hours), on its channels, in the month it was given; a practice's at dictation's
price with `billed_ms: 0` in Practice's budget. A report that comes after that counts only the time past what was
counted. Grants from apps that do not send `reports_all` close at nothing. This charge runs while Admin › Settings ›
Storage › Monthly limit › Count a live session that never sends its usage is on (on by default since 2.0.0-bx); off,
such grants close at nothing (turning it on later counts none of them). Until it is reported or runs out, each open grant
(Live Translate keys excepted) counts in the server's monthly US$ limit at its full cost, so later grants are shorter and
the limit can be reached (`403 budget_exceeded`); nobody is charged for that. A report under no grant counts as before.

**Caption time (since 2.0.0-cu).** A line of the live transcript (`POST /api/sessions/{id}/transcripts`, `kind: "live"`)
means its stream was open. So when a recording's lines arrive, or a report of its captions, or the charge of one of its
grants, the server adds up how much of the recording has lines on each channel (two lines at most a minute apart count
with the time between them, so captions turned on late or off in the middle are not counted for that time) and compares it
with what is counted already. What is missing is counted in one usage row of the recording: `report_id`
`captions/{session id}`, `source: "server"`, `model: "captions not reported"`, `use_case: "live_captions"`, on the channels
that have lines, at the price of the grant's engine, in the month that grant was given. A report may be up to a minute
shorter than its lines for each grant, and at most a quarter of them (never less than a minute), without anything being
counted. Never counted: more than the recording is long or its grants could stream; anything when its device was given no
captions grant of an engine the server pays for while it ran (an engine on the device). A report that comes later, however
late, takes what it counts off that row again, and the row goes when nothing is missing any more.

### `POST /api/v1/stt/refusals` — `stt:token`, throttled (12/min/device) (24/min/person) (since 2.0.0-ad)
Refused live sessions (ADM-01): an app tells the server that AssemblyAI refused one of its live sessions, so the admin
knows before people complain. The path carries `v1/` (the only one that does); the token and ability are those of
`stt/token`.
```json
// request
{"kind": "no_credit", "source": "captions"}
// 204, no body
```
- `kind`: `no_credit` (the account has no credit: "Insufficient funds", a negative balance), `bad_key` (AssemblyAI does
  not accept the server's key: "Invalid API key", "API key is disabled"), `too_many` (too many sessions at once,
  1008 "Too many concurrent sessions"), `other`. Map AssemblyAI's close code and reason to one of them on the device;
  never send its words.
- `source`: `captions` (live captions on the desktop), `assist` (Live Assist), `dictation`, `phone` (any live session of
  the phone app). Not Live Translate: it runs on another engine, whose refusals are not this alert's.
- `422` for any other kind or source; `429` past 12 a minute for one device, or past 24 a minute for one person (all
  their devices); `403 not_allowed` for a role that cannot record (a viewer), as on `stt/token`. Send one report per
  refused session, not per retry; drop it on `403`, `404` (a server before 2.0.0-ad), `422` and `429`.
- A report counts only from a device the server gave an AssemblyAI streaming token (`stt/token`) in the last 4 hours and
  a minute: as long as a recording may still get a token, longer than the longest live session one token opens (3 hours
  at AssemblyAI, 15 minutes while the server's short grants are on, since 2.0.0-by; redeemed within 15 seconds), so a refusal at the end of the longest session
  still counts. A Live Translate token or another
  engine's does not count. Any other report gets the same `204` and is dropped.
- One report can raise the alert and its email: the server cannot see no credit itself (AssemblyAI gives it a token and
  says "Insufficient funds" only to the app, closing the live session with 1008), and in a real outage there may be one
  device recording. So that a report that was not true can be traced, the server keeps, for two days and in its cache
  only, which accounts reported `no_credit` or `bad_key`: the banner says "Reported by N accounts" and, for super admins,
  lists them (the first 10, then "and N more"), each a link to its page, where the account can be suspended. The email
  says neither how many nor who, and goes out once however many reports come, also after a deploy empties the cache.
- The server keeps counts per day, kind and source only (90 days), never the device, the workspace or the provider's
  text. It also counts its own refused AssemblyAI token requests (`stt/token`) for no credit or a bad key; those still
  answer `502 provider_error`.
- While there was a `no_credit` or `bad_key` refusal in the last 24 hours, the admin console shows a red banner on the
  dashboard and on Settings: how many, since when and the last one (in the console's time zone), how many accounts
  reported it, "Open AssemblyAI dashboard", "API Credentials" (for staff who manage the credentials; the main button when
  only the key is refused) and "I've added credit" or "I've fixed the key" (both: "I've added credit and fixed the
  key"), which hides it until the next refusal and is written to the activity log. For a bad key it says whether the
  server's own request to AssemblyAI was refused too or only the apps reported it; for no credit, that the server cannot
  see it itself, unless its own request was refused too. The super admins get one mail in three plain lines (`stt:refusal-alert`,
  every 15 minutes) and one more when it is over: somebody pressed the button, a text came from AssemblyAI again, or
  nobody was refused for a day. A send that fails is tried again every ten minutes, and meanwhile each super admin gets a `server_problem` Activity
  item (see "Activity centre"). `too_many` and `other` are counted only.

### Free-plan meter, feedback and WhatsApp support (since 2.0.0-ar)
PR-H02 (the apps' "52 of 120 free minutes left this month" and "Live Assist: 12 of 15 minutes left") and PR-H09
(Send feedback, WhatsApp support). No analytics: nothing here is sent anywhere but this server.

- `GET /api/me/entitlements` — `config:read`: `limits` gains
  `"assist_seconds": {"limit": 900, "used": 180, "resets_at": "2027-01-01T00:00:00+05:00"}`: the month's live Live
  Assist allowance in seconds (Practice has its own and is not in it), `used` = the allowance less what is left (never
  below 0, never above `limit`), and `resets_at` the start of the next assist month (the 1st, in the console's time
  zone). `limit: 0` = no live Live Assist in the plan; `limit: null` = no limit (show no bar and no "left"): since 2.0.0-at
  the server's super admin gets it, with `used` the seconds their live sessions really ran this month, and the apps say
  "Live Assist: No time limit" (Live Assist › Sessions' words). Since 2.0.0-au `limits` also has
  `"screen_looks": {"limit": 60, "used": 4, "resets_at": "2027-01-01T00:00:00+05:00"}`: screen help's looks this month
  (`limit: null` for the super admin: "Screen help: No limit", no bar). Since 2.0.0-aw `limits` also has
  `"go_deeper": {"limit": 30, "used": 2.5, "resets_at": …}` (units) and `"get_ready": {"limit": 30, "used": 1,
  "resets_at": …}` (builds), and the response `call_assistant` (docs/API_ASSIST.md "Tiers and counts per person"); since
  2.0.0-az `limits.prep.voice_words` and `call_assistant.server_features` (docs/API_ASSIST.md "Get ready"). Words for
  the apps, with `monthly_minutes` (`limit` and `used` are minutes): "52 of 120 free minutes left this month" on Free,
  "52 of 600 minutes left this month" on other plans, "340 minutes used this month" without a limit; "Live Assist: 12
  of 15 minutes left" (seconds rounded down to whole minutes left).
- `GET /api/config` — `config:read`: gains `"support": {"whatsapp": "+92 310 1111571", "whatsapp_url":
  "https://wa.me/923101111571"}`. `whatsapp` is the number as written (server setting `SUPPORT_WHATSAPP`,
  config/support.php), `whatsapp_url` its wa.me link (digits only). Both `null` when the setting is empty: hide
  WhatsApp support then. Open the link in the browser or WhatsApp; never send anything to it from the app.

### `POST /api/v1/feedback` — `sessions:write`, 10 an hour per person (PR-H09)
Send feedback from the apps (Settings or Help › Send feedback) and the console's account menu. Any role may send it (a
viewer too).
```json
// request
{"message": "Search could find words in my notes too.", "kind": "idea", "app_version": "2.2.1"}
// 201
{"id": "01JFX3T5W8K2M9Q4R7S6V1Y0ZB"}
```
- `message` (required): 1 to 2000 characters after spaces around it are trimmed; only spaces is `422`. `kind`
  (optional): `idea`, `problem` or `other` (the default). `app_version` (optional): at most 40 characters; without it
  the device's own version (from `X-App-Version` or pairing) is kept.
- The token decides the person, the workspace, the device and the platform (the device's: `android`, `windows`,
  `macos`, …; the console sends `web`); any id in the body is ignored. The words are stored encrypted.
- `201` with the row's id (a ULID string). `422 validation_failed` for bad input. `429 too_many_attempts` with
  `Retry-After` (seconds) past 10 an hour for one person, the apps and the console together. Keep the person's text on
  `429` and network errors so they can send it again; show "Thanks. We read every message." on `201`.
- The audit log records that feedback was sent (`feedback_sent`, with the kind and platform), never its words. Staff
  read it on Admin › Feedback (newest first, mark read, delete). It goes at once with its person; "Export my data"
  includes it (`feedback.json`). Nothing here trains a model.

### `POST /api/v1/ai-feedback` — `sessions:write`, throttled (30/min/person) (PR-H08)
Rating and reporting an AI answer: a thumbs up or down, or "Report this answer" (Google Play's rule for apps that make
AI content), on an Ask answer, a Live Assist suggestion or report, or a practice interview's feedback. Any role may send
it (a viewer too).
```json
// request
{"surface": "live_assist", "rating": "down", "reason": "harmful", "note": "It told me to lie.",
 "answer_excerpt": "Say you have five years of experience.", "client": "android"}
// 201
{"id": "01JFX3T5W8K2M9Q4R7S6V1Y0ZB"}
```
- `surface` (required): `ask`, `live_assist` or `practice`. `client` (required): `desktop`, `android` or `web`.
- `rating`: `up`, `down` or `null`. `reason`: `wrong`, `harmful`, `offensive`, `other` or `null`. At least one of the
  two; a report usually sends both (`down` and the reason).
- `note` (optional): what the person wrote, at most 500 characters. `answer_excerpt` (optional): the answer's text, at
  most 2000 characters; cut longer answers on the device. Both are trimmed and stored encrypted. The answer's text is
  kept only with `rating: "down"` or a `reason` (the Privacy Policy says so); with a thumbs up alone it is dropped, so
  don't send it then.
- `201` with the row's id (a ULID string; one row per call, nothing is merged). `422 validation_failed` for anything
  else; `429` past 30 a minute for one person (all their devices). Drop the report on `404` (a server before this one),
  `422` and `429`; retry on network errors and `5xx`.
- The token decides the person; any id in the body is ignored. Staff read reports (rows with a `reason`) on Admin →
  Reported answers and mark them reviewed. Every row is deleted 90 days after it arrives, and at once with its person;
  "Export my data" includes them (`answer-feedback.json`). Nothing here trains a model.

---

## Sessions, recordings, uploads

**Session lifecycle (since v1.1).** A device creates a server session at recording start **only** when it needs a
live-caption token. With captions off nothing reaches the server until the user keeps the recording.

| Step | Request | Session status |
|---|---|---|
| Recording starts with captions on | `POST /api/sessions` without `artifacts` (open session) | `recording` |
| Captions run | `POST /api/stt/token` with `session_id`; `POST /api/usage` per streaming period | `recording` |
| The call ends (since 2.0.0-z) | `PATCH /api/sessions/{id}` with `ended_at` (and `duration_ms`): from then on the call is waiting for the person's choice | `recording` |
| User keeps the recording | `POST /api/sessions/{id}/finish` with the artifacts → upload slots | `uploading` |
| User keeps a recording made with captions off, a voice note, an import, or any v1 client | `POST /api/sessions` with `artifacts` (one-shot) | `uploading` |
| Upload, assembly, final transcript | chunks → `complete` → poll `GET /api/recordings/{id}` | `uploading` → `processing` → `completed` / `failed` |
| User discards the recording | `DELETE /api/sessions/{id}` (only if a session was opened) | tombstone |

A scheduled sweep (every 15 minutes) deletes sessions still in status `recording` that are 6 hours old or older and
have no recordings; they become tombstones like any delete. Sessions in status `recording` are not listed by
`GET /api/library` (unless `status=recording` is asked for explicitly); their tombstones are.

### `POST /api/sessions` — `sessions:write`
Idempotent on `(device, client_ref)`: repeating the call returns `200` with the existing session.

**A call read without saving (since 2.0.0-cy)**: with `keep: "nothing"`, `client_ref` and, if known, `language`, while the interface
flag `gt_read_only` is on for the person. `201` (`200` for a repeat) with `{"session": {"id", "client_ref", "keep": "nothing", "status":
"recording", "language", "started_at"}, "recordings": [], "required_artifacts": []}`. It is no recording: it is in no list, search or
export, and it ends with `DELETE /api/sessions/{id}`, or by itself 4 hours after its start. Every other field of a create (`title`,
`caller`, `client_id`, `artifacts`, `markers`, …) is `422 validation_failed`. `403 turned_off` with `feature: "read_only"` while the flag
is off, `409 session_active` while the Call Assistant runs on this device (it keeps what it hears), `409 keep_nothing` for a call that
has ended already. **Clients** check `session.keep == "nothing"` in the answer: an older server ignores the field and opens a normal
recording, which the app then deletes. An app never turns such a call into a recording by itself.

**One-shot create (v1, still valid)** — with `artifacts` (1–3), status `uploading`:
```json
// request
{"client_ref": "3f2b6c1e-8d4a-4d3e-9a51-2c7f0e9b1a22", "source_app": "whatsapp", "client_id": null, "title": null,
 "started_at": "2026-10-24T09:00:00Z", "ended_at": "2026-10-24T09:42:10Z", "duration_ms": 2530000, "language": null,
 "artifacts": [
   {"role": "primary", "mime": "audio/ogg", "codec": "opus", "channels": 2, "sample_rate": 48000,
    "size_bytes": 10485760, "sha256": "<hex>", "duration_ms": 2530000}
 ]}
// 201
{"session": { …Library item… },
 "recordings": [{"id": "01JB…", "role": "primary",
                 "upload": {"chunk_size_bytes": 5242880, "total_chunks": 2, "received_chunks": [], "status": "pending", "error": null}}],
 "required_artifacts": ["primary"]}
```
**Open session (since v1.1)** — without the `artifacts` key, status `recording`, `recordings: []`:
```json
// request
{"client_ref": "3f2b6c1e-8d4a-4d3e-9a51-2c7f0e9b1a22", "source_app": "google_meet", "client_id": null, "title": null,
 "started_at": "2026-10-24T09:00:00Z", "language": null}
// 201
{"session": { …Library item, "status": "recording"… }, "recordings": [], "required_artifacts": ["primary"]}
```
- `source_device` is derived from the calling device (never sent by clients). `final_provider` is fixed at creation.
- `recording_mode` (since 2.0.0-ag, optional): `"in_person"` for several people in one room on one microphone (the
  desktop's Record now with no meeting, with `"source_app": "other"`); `null` or absent otherwise. Its final transcript
  tells the speakers apart on one channel (`Speaker 1`, `Speaker 2`, …), on the engines that can (AssemblyAI,
  ElevenLabs, Soniox): it goes to the first of them on its language's list that has its key, Groq Whisper only after
  them (unless the console switches this off; the Free plan's own key stays Groq). A two-channel file is told apart by
  its channels as always. Any other value is a `422`, and so is the mode on a voice note (`"source_app": "voice_note"`,
  one speaker).
- `artifacts`, when present, must hold 1–3 entries with exactly one `primary` and unique roles (`422`). An empty
  array is a `422`.
- Artifact `sample_rate` is an integer 8000–192000 or `null`; `0` means unknown and is stored as `null`; anything
  else (text, fractions) is a `422` **(since v1.1: no coercion)**.
- If `client_ref` matches an existing session of this device that is still `recording` and the request carries
  `artifacts`, the server finishes that session exactly like `POST /api/sessions/{id}/finish` and answers `200`
  **(since v1.1)**. If it matches a deleted session the tombstone is returned unchanged (`200`, upload slots
  refuse chunks) — create the recording again with a new `client_ref`.
- `404 client_not_found` for an unknown `client_id`; `409 too_many_open_uploads` / `409 too_many_open_sessions`.
- `client_picked` (boolean, optional, since 2.0.0-dt): a person picked `client_id` for this recording (see "What comes into a
  project by itself"). Since 2.0.0-dv also with `client_id: null`: a person picked no project, so no caller and no rule files it.
- **Imports (since v1.4):** `"skip_duplicate": true` (one-shot create only) asks the server to skip a file whose primary
  artifact has the same `sha256` as a live recording of the same workspace: `409 duplicate_recording` with
  `session_id` of that recording, and nothing is stored. A repeat with the same `client_ref` still answers `200` with
  the existing session. Deleted recordings do not count. Without the key the server stores every file, as before.

### `POST /api/sessions/{id}/finish` — `sessions:write` (since v1.1)
Moves an open session to `uploading` and returns its upload slots. Only the device that created the session may
finish it (others: `404 session_not_found`; a deleted session: `404 session_not_found`).
```json
// request
{"ended_at": "2026-10-24T09:42:10Z", "duration_ms": 2530000, "title": "Budget review", "client_id": "01JB…",
 "artifacts": [
   {"role": "primary", "mime": "audio/flac", "codec": "flac", "channels": 2, "sample_rate": 16000,
    "size_bytes": 10485760, "sha256": "<hex>", "duration_ms": 2530000}
 ]}
// 200 — same shape as the create answer
{"session": { …Library item, "status": "uploading"… },
 "recordings": [{"id": "01JB…", "role": "primary",
                 "upload": {"chunk_size_bytes": 5242880, "total_chunks": 2, "received_chunks": [], "status": "pending", "error": null}}],
 "required_artifacts": ["primary"]}
```
- `ended_at` (≥ `started_at`) and `duration_ms` (0–86 400 000) are required; `artifacts` 1–3 with the same rules as
  create. `title` (≤ 200) and `client_id` are optional: when the key is present (even `null`) the value replaces
  the stored one; when absent the stored value stays. Since 2.0.0-dt `client_picked` beside `client_id`, as in create (see
  "What comes into a project by itself").
- Idempotent: when the session already left `recording` (a repeated finish after a lost answer) the server changes
  nothing and returns `200` with the current session and slots.
- `404 client_not_found`, `409 too_many_open_uploads`, `422 validation_failed`.

### `POST /api/sessions/{id}/recordings` — `sessions:write`
Add one artifact later (body = one artifact object). `201` → one recording entry as above.
`422 validation_failed` when the role already exists.

### `GET /api/recordings/{id}` — `recordings:upload`
`200 {"id": "01JB…", "role": "primary", "upload": {"chunk_size_bytes": 5242880, "total_chunks": 2, "received_chunks": [0], "status": "uploading", "error": null}}`
- `upload.error` **(since v1.1)**: a readable reason when `status` is `failed`, otherwise `null`.
- After `complete` answers `202` with `assembling`, clients poll this endpoint (every 5 s for up to 2 minutes,
  then on their next upload cycle) and **keep their local audio until it reports `ready`**. On `failed` the server
  has discarded the parts (`received_chunks` is `[]`): the client uploads the whole file again from chunk 0 and
  completes again.

### `POST /api/recordings/{id}/chunks` — `recordings:upload`, throttled
Headers: `Content-Type: application/octet-stream`, `Upload-Chunk-Index: <0-based>`, `Upload-Chunk-Sha256: <hex of this chunk>`.
Body: raw bytes. Every chunk except the last is exactly `chunk_size_bytes`.
`200 {"received_chunks": [0, 1], "total_chunks": 2, "status": "uploading"}`. Re-sending an index with the same
checksum is a no-op `200`. Chunks are accepted again after a `failed` upload (a fresh start).
`409 upload_complete` already assembling or ready · `413 too_large` · `422 validation_failed` checksum/size/index invalid.
`422 {"message": "This is not a sound or video file EchoLedger can read.", "code": "not_audio"}` **(since 2.0.0-bo)**
when chunk 0's first bytes are not a sound or video container (as the website's uploads are checked): the upload is
discarded, its `status` is `failed` and `received_chunks` is `[]`, so nothing of it is stored or transcribed.

### `POST /api/recordings/{id}/complete` — `recordings:upload`
`202 {"status": "assembling"}` or `202 {"status": "ready"}`. The server verifies chunk set, total size and file
SHA-256, encrypts the file at rest, and starts the final transcript when every required artifact of the session is
`ready`. Small recordings are assembled within the request (`ready`); larger ones are assembled by the queue
(`assembling`): poll `GET /api/recordings/{id}`.
- **Stored once per person (STO-E):** when the same person already has the very same file (same SHA-256 and size)
  stored for a recording in the same workspace that is not in Trash, the new recording reads that stored copy instead
  of a second one, and adds nothing to their storage (`GET /api/storage`). Nothing changes for the client: the answer,
  the playback link and the recording's `size_bytes` are as for any upload. Never across people or workspaces.
  Deleting one of the recordings keeps the file while another still uses it. Two identical uploads finishing at the
  same moment may each keep a file (both counted); nothing is lost. Files stored before are not converted or merged
  (converting old uploads in the background is deferred). Server switch: `ECHOLEDGER_DEDUPE_RECORDINGS=false` stores
  every upload as its own file again.
  **Before rolling the server code back past STO-E**, set that switch and run `php artisan recordings:unshare`: it gives
  every recording that shares a file its own file again (safe to run again; a file a stopped run left behind is
  erased by a run an hour or more later), and the migration `2027_01_12_000001_add_shared_file_to_recordings` refuses
  to roll back until it has. The command refuses while the switch is still on (`--force` runs it anyway). A recording
  whose shared file is no longer stored cannot get a copy: the command lists it and fails; `--forget-missing` marks
  such recordings as having no audio (`failed`, no stored file), so the rollback can go on.
- `422 {"message": "Upload is incomplete.", "code": "upload_incomplete", "missing_chunks": [3, 4]}` when chunks are missing.
- `422 not_audio` **(since 2.0.0-bo)** when the file put together from the chunks is not a sound or video file: the
  upload is discarded as for `POST …/chunks` (a large file, put together later, becomes `failed` with the same message).
- `422 {"message": "The uploaded file did not match its checksum. Send it again.", "code": "verification_failed"}`
  **(since v1.1)** when the assembled file fails the size or SHA-256 check. The parts are discarded, the upload
  `status` is `failed` and `received_chunks` is `[]`; the same answer is given when `complete` is repeated before
  new chunks arrive.
- A scheduled recovery (every 5 minutes) finishes recordings left in `assembling` for more than 15 minutes when
  every part is still on disk, and marks them `failed` (upload again) otherwise **(since v1.1)**.
- Only a fault of the upload itself (the checksum, a part missing or damaged) ends in `failed` at once. When the
  server is at fault (its PHP, its storage), the recording stays `assembling` with its parts, and the recovery finishes
  it once the server is fixed: the client keeps polling and its local audio, and uploads nothing again. For so long
  only: 48 hours after `complete`, or after 8 rounds of the recovery (15 minutes apart at first, then twice as long
  each time up to 8 hours: about 32 hours for all eight), whichever comes first, the parts are discarded and the
  recording is `failed`, so the client sends the whole file again. The desktop (a `Verifying` upload) and the phone
  (`STILL_VERIFYING`) keep their local audio for as long as the recording is `assembling` and delete it only once it is
  `ready` (checked 2026-11-24 in desktop/src-tauri/src/net/uploader.rs and mobile UploadWorker.kt). No field changes
  **(since W-INC-1124, 2026-11-24)**.

### `POST /api/sessions/{id}/transcripts` — `sessions:write`
Device-supplied transcripts: `kind: "live"` (captions captured during the session) or `kind: "final"` (only when the
session's final provider mode is `device`, e.g. `parakeet_local`).
```json
{"kind": "live", "provider": "assemblyai", "language": "en", "segments": [ …Segment… ]}
```
Validation: `0 ≤ start_ms ≤ end_ms ≤ duration_ms + 500`, `channel ∈ {1, 2}`, at most 20 000 segments. Since 2.0.0-o a
segment may carry `language` (a string of at most 16 characters): kept when it is a language the server offers, else
`null`. `201` → Transcript. Live caption times are on the recording timeline: paused time is not counted.

### Bookmarks and pauses (since v1.1)
Both `POST /api/sessions` (with artifacts) and `POST /api/sessions/{id}/finish` accept two optional lists. Times are
recording time in ms (paused time excluded), so they line up with the transcript.
```json
{"markers": [{"at_ms": 61250, "tag": "Budget", "note": null}],
 "pauses":  [{"at_ms": 300000, "paused_ms": 125000}]}
```
- `markers`: at most 500; `at_ms` 0–86 400 000; `tag` at most 40 characters (the presets come from `config.markers.tags`,
  other text is allowed); `note` at most 200. A repeated create or finish does not add the bookmarks twice.
- `pauses`: at most 200; `paused_ms` ≥ 1. The pause happened at `at_ms` and lasted `paused_ms` (not recorded).

### `POST /api/sessions/{id}/markers` — `sessions:write` (since v1.1)
A bookmark added after the call: `{"at_ms": 61250, "tag": "Decision", "note": "Ship in May"}` →
`201 {"id","at_ms","tag","note","source","created_at"}`. `409 too_many_markers` at 500.

### `DELETE /api/sessions/{id}/markers/{marker}` — `sessions:write` (since v1.1)
`204`; `404 marker_not_found`. Adding or deleting a bookmark updates the session's `updated_at`.

---

## Library & sync

### `GET /api/library` — `library:read`
Query: `since` (ISO-8601 with any offset; items with `updated_at >= since`, **including tombstones**), `source`
(comma list of `phone,desktop,web`), `source_app`, `client_id`, `status`, `cursor`, `limit` (1–100, default 50), `tag`
(sessions with a bookmark of that tag) and `bookmarked=1` (sessions with any bookmark; both since v1.1), `view`, `tz`,
`label` and `pinned` (since v1.1, see "Organising the library"), `important` (since 2.0.0-i), and since 2.0.0-p
`filters` and `q` (the Library's filters and its search, see "Library filters (since 2.0.0-p)"; with either, only
recordings they keep are listed, never tombstones: leave them out when syncing). `view=needs_you` with `filters` or `q`
keeps its waiting calls. With `folder=shared` (what others sent you), `view=needs_you`, `view=unread`, `filters` and
`q` are refused, `422 validation_failed` naming the field: they are for the person's own recordings.
Returns every session of the owner from **every** device, except sessions still in status `recording` (listed only
when `status=recording`, `view=waiting` or, since 2.0.0-p, `view=needs_you` is given).
```json
{"data": [
   {"id": "01JB…", "client_ref": "3f2b…", "deleted": false,
    "source_device": "desktop", "source_device_label": "Desktop", "source_device_icon": "computer-desktop",
    "source_app": "zoom", "source_app_label": "Zoom", "recording_mode": null,
    "device": {"id": "01JB…", "name": "Work laptop"},
    "client": {"id": "01JB…", "name": "Acme Holdings", "color": "#8B5CF6", "avatar": "AH"},
    "title": "Zoom call", "file_name": null, "started_at": "…", "ended_at": "…", "duration_ms": 2530000, "status": "completed",
    "transcript": {"final_status": "completed", "final_transcript_id": "01JB…", "live_available": true,
                   "live_transcript_id": "01JB…", "preview": "first 160 characters…", "preview_view": "roman"},
    "marker_count": 2, "tags": ["Budget"], "pinned": false, "keep": false, "labels": ["Invoice"], "opened": false,
    "important": false, "label_colors": {"Invoice": "#16a34a"}, "expires_at": "2026-12-14T09:00:00+00:00",
    "facets": {"source": "zoom", "status": "transcribed", "language": "en", "kind": "meeting"}, "processing_since": null,
    "updated_at": "…"},
   {"id": "01JC…", "client_ref": "9a1d…", "deleted": true, "updated_at": "…"}
 ],
 "next_cursor": null, "server_time": "2026-10-24T09:05:00+00:00", "views_version": 4}
```
`file_name` (since 2.0.0-ah): for Details, the name an imported recording came in under: for an app's import the
`title` the app sent with `skip_duplicate` as it is (the apps send the file's name without its extension, so this is
that title, not the file's full name), and for a file uploaded on the console or sent through a request link the file's
own name with its extension. Null for every other recording, and for anyone but the person whose recording it is (a
teammate's Shared with me). Imports from before 2.0.0-ah have it only where their title still looks like a file's name
(a phone's or recorder's name such as "WhatsApp Video 2026-12-02 at 12.07.41 (1)" or "VID_20261102_123456", or one with
a sound or video extension) and nobody renamed them. `transcript.preview` (since 2.0.0-ah): the first lines of what was
said with no speaker when one person spoke, else each line starting with the speaker's name where the person named them
(`speaker_names`), else the speaker's label ("Speaker 2", "Client"); the same in the view a recording opens in
(`preview_view`). Who spoke is read from the start of the transcript (its first 600 characters), as the console does.
`request_submission_id` (since 2.0.0-cc): the request message a voice note or recording came with (`GET
/api/request-submissions/{id}`), else null; like `file_name`, null for anyone but the person whose recording it is.
`facets` (since 2.0.0-p): the recording's value in the Library's Source, Status and Language filters, worked out by the
server as "Library filters" says; the apps count with these instead of working them out again. Since 2.0.0-q also `kind`,
the recording's one kind (`call`, `meeting`, `voice_note` or `other`, see "The Library's kinds"). `processing_since`
(since 2.0.0-p): when the current upload or transcript attempt began, the later of the two (a retry starts it again), or
null when none is stored (recordings from before 2.0.0-p); "Needs you" counts a recording stuck from it. `views_version` (since
2.0.0-p): a number that changes whenever the person's saved views change (0 before the first one); when it differs from
the one stored, read `GET /api/views` again (see "Saved views").
Sync rule **(since v1.1: inclusive boundary)**:
- `server_time` is taken when the query starts. Store it and send it as `since` next time.
- `since` is inclusive (`>=`), so an item changed in the same second as the previous sync is delivered again on
  the next one. Clients merge idempotently: upsert by `id`, last write wins on `updated_at`, delete local items
  with `deleted: true` (deleting an unknown id is a no-op).
- Adding, completing or failing a transcript (live or final) updates the session's `updated_at`.
- Tombstones are kept for `retention_days` counted from the deletion, not from the session's creation.
- `next_cursor` pages through one query: keep the first page's `server_time`. A cursor the server did not issue,
  or one with missing or null fields, is `422 invalid_cursor`. A client that sees the same `next_cursor` twice stops
  paging.
- Clients poll on open and after each capture (no websockets).

### Organising the library (since v1.1)
Client folders, labels, pins, smart views and bulk actions. Every change updates the session's `updated_at`, so the
other devices pick it up on their next sync. `tags` on a library item are bookmark tags; `labels` belong to the
recording itself.

Smart views (`view` on `GET /api/library`): `today` and `this_week` (calendar day or Monday-based week of `started_at`
in `tz`, an IANA zone, default the console's display zone), `waiting` (still `recording`: the phone or computer has
not decided Keep or Discard; since 2.0.0-z only once the call is over: `ended_at` set by `PATCH /api/sessions/{id}`,
or started more than 4 hours ago), `bookmarked`, `failed` (session `failed` or an upload that failed) and `pinned`.
Since 2.0.0-p also `needs_you` ("Needs you" as "Library filters" defines it, waiting calls included) and `unread` (the
asking person has not opened it: `opened` false). `GET /api/library/views` is unchanged; the counts of these two are in
`GET /api/library/facets` (`library`).
`label` matches a recording label ignoring capitals; `pinned=1` / `pinned=0` filter by pin.

### `GET /api/library/views?tz=` — `library:read` (since v1.1)
`200 {"views": {"today": 2, "this_week": 9, "waiting": 0, "bookmarked": 4, "failed": 1, "pinned": 3}, "labels": [{"label": "Invoice", "count": 5, "color": "#16a34a"}]}`.
Counts match what `GET /api/library?view=…` lists. Each label's `color` (since 2.0.0-i) is `null` until one is chosen.
Since 2.0.0-m the labels come in the order of the person's lists (`GET /api/lists`); a label without a list comes after them, by name.

### Important, label colours and days left (since 2.0.0-i)
What a Library row shows beside the title and the time (docs/PLAN_V2_PARITY.md section 3):
- `important` (boolean, default `false`): the person flagged the recording. Set it with `PATCH /api/sessions/{id}`
  `{"important": true}` or `POST /api/sessions/bulk` with `important` / `unimportant`; `GET /api/library?important=1`
  lists the flagged ones (`0` the others). It changes nothing else (not the order, not retention).
- `label_colors`: `{label: "#rrggbb"}` for the item's labels that have a colour, the label spelt as on this recording
  (labels without one are left out; an empty object `{}` when none has). Labels belong to the person who made the
  recording, and so do their colours: every recording of theirs with that label (capitals ignored) shows it, and a
  teammate in the same workspace has colours of their own. A label without a colour is drawn in the apps' neutral
  colour; the colours the apps offer are the design system's (any `#rrggbb` is accepted).
- `expires_at`: when retention moves the recording to Trash (audio and text), worked out as the hourly clean-up does:
  `created_at` plus the project's own days, else the general setting; the plan's days (or the owner's own, set by the
  super admin) when they come first, for recordings made since the plan's retention was set. `null` when it is kept
  forever (`keep`), still `recording`, or on a tombstone. The clean-up runs hourly, so the move happens within an hour
  after `expires_at`. The apps show "N days left" with N = the hours left divided by 24, rounded up, and never below 0
  ("0 days left" on its last day); they work it out from `expires_at` and the device clock, so the number stays right
  between syncs. Changing `keep`, the recording's project or that project's days gives the recording a new
  `updated_at`; a change of the general setting or of a plan's days reaches the apps on their next full refresh.
- The unread dot is `opened: false` (since v1.3): the asking person has not opened the recording yet. Library lists and
  (since 2.0.0-i) the `PATCH /api/sessions/{id}` answer carry it; opening never changes `updated_at`.

### `PUT /api/labels/color` — `sessions:write` (since 2.0.0-i)
The colour of one of the asking person's labels in the device's workspace.
`{"label": "Invoice", "color": "#16A34A"}` → `200 {"label": "Invoice", "color": "#16a34a"}`; `"color": null` takes the
colour away (`200` with `"color": null`). `label` is matched ignoring capitals only (accents and other marks count:
"Résumé" and "resume" are two labels; "ÉTÉ" finds "Été") and cleaned as labels are (trimmed,
single spaces, ≤ 40); the answer spells it as the person's first recording with it does. `color` is `#rrggbb`, kept and
returned in lower case as a project's colour is. A label none of the person's recordings in this workspace carries is
`404 label_not_found` (a teammate's or another workspace's label counts as none). Every recording of theirs with the
label gets a new `updated_at`, so the other devices pick the colour up on their next sync. `422 validation_failed` for
an empty label, a missing `color`, or a colour that is not `#rrggbb`. A viewer's device gets `403 not_allowed`, as for
every other change.

### Lists (since 2.0.0-m)
The apps' row of lists (All · Unread · Important · the person's lists · +). A list is one of the person's labels with its
name as typed, its colour and its place in the row; there is no other model. Like labels and their colours, lists belong
to the person who made the recordings in the device's workspace: a teammate has lists of their own, and another person's
list is answered like an unknown one. All, Unread and Important are the apps' own chips, never lists.

- **The list:** `{"key": "clients", "name": "Clients", "color": "#e15f56", "position": 0, "count": 3}`. `key` is the
  name in lower case (single spaces); it names the list in the paths below (URL-encoded) and in every label it matches,
  capitals ignored only, as label colours are ("Résumé" and "resume" are two lists). `name` is cleaned as a label is
  (trimmed, single spaces, at most 40 characters). `color` is one of the eight label colours (`#8e8a80` grey, `#e15f56`
  red, `#dc6718` orange, `#b3820f` amber, `#2d9a63` green, `#26978f` teal, `#458cde` blue, `#d7609c` pink), or `null`
  for a list made by labelling, or a colour set before 2.0.0-m (any `#rrggbb` through `PUT /api/labels/color`). `position` counts from
  0 with no gaps. `count` is how many of the person's recordings, not in Trash, carry the label.
- **Labelling makes the list:** a label given through `PATCH /api/sessions/{id}` `labels` or `POST /api/sessions/bulk`
  `label` that is new to the person is a new list at the end of the row, without a colour. Taking the label off every
  recording keeps the list, empty.
- **A label spelt as a fixed chip** (All, Unread or Important, in English or Urdu, capitals ignored; written before
  2.0.0-m or given through `labels`) stays on its recordings and in `labels` but is never a list: neither labelling,
  `GET /api/lists` nor the upgrade makes one, and `/api/lists/{key}` answers `404 list_not_found` for it. Its colour is
  kept as before 2.0.0-m (`PUT /api/labels/color`, `label_colors`).
- **Names:** a list can't be called All, Unread or Important, in English or in the Urdu the apps show (سب, نہ پڑھی گئی,
  اہم), capitals and spaces ignored → `422 name_reserved`. A name another list of the person's has, capitals and spaces
  ignored → `409 list_exists` with `name`, that list's name ("You already have a list called Clients."). The same
  answer, with nothing changed, when another device takes the name in the same moment, or when the database holds the
  new name as a label one of the recordings already has (MySQL compares labels ignoring accents too: renaming a list
  to "Resume" when a recording in it also carries "Résumé"). An empty name or
  one over 40 characters → `422 validation_failed`. A colour outside the eight → `422 validation_failed`.
- Every change gives each recording it touches a new `updated_at`, so the other devices sync its labels and
  `label_colors`. The audit log records `list_created`, `list_renamed` and `list_deleted` (staff see the event's name, not
  the list's).

### `GET /api/lists` — `config:read` (since 2.0.0-m)
`200 {"data": [<list>]}` in `position` order. A label of the person's recordings (in Trash too) that has no list yet gets
one at the end first, unless it is spelt as a fixed chip.

### `POST /api/lists` — `sessions:write` (since 2.0.0-m)
`{"name": "Clients", "color": "#e15f56"}` (`color` optional) → `201 {"data": <list>}`, empty (`count` 0), at the end of
the row. Without `color` the list takes the one of the eight fewest of the person's lists have, the earliest in the order
above on a tie. `name_reserved`, `list_exists` and `validation_failed` as above.

### `PATCH /api/lists/{key}` — `sessions:write` (since 2.0.0-m)
`{"name": "Customers", "color": "#d7609c"}`, either or both → `200 {"data": <list>}`. A new name is the label's new
spelling on every recording of the person that carries it, those in Trash too, all in one transaction: either every
recording changes or none does. A change of capitals alone is allowed; a recording that carries the label twice in other capitals keeps one.
`404 list_not_found`; the name checks as above (`409 list_exists` also for a clash found while saving).

### `DELETE /api/lists/{key}` — `sessions:write` (since 2.0.0-m)
The label comes off every recording of the person that carries it (in Trash too), in one transaction, and the list goes;
the recordings stay. The lists after it move up one. `200 {"key": "clients", "changed": 3}` (`changed`: the recordings
that lost the label). `404 list_not_found`.

### `PUT /api/lists/order` — `sessions:write` (since 2.0.0-m)
`{"keys": ["family", "clients", "home"]}` → `200 {"data": [<list>]}` in the new order. `keys` names every list of the
person exactly once (as keys or names, capitals ignored); a list left out, named twice, or not the person's →
`422 validation_failed` and nothing moves.

### Labels v2 (since 2.0.0-ce)
Default labels and a full label editor, behind the interface flag `labels_v2`: `ui_flags` (`GET /api/config`, `GET`
and `PUT /api/account/ui`) gains it, off (the admin's lists) or everyone, like the v2.1 flags, and off until the admin
turns it on. Everything in "Lists (since 2.0.0-m)" still holds; while the flag is off for the person, lists work as
there (names up to 40 characters, no limit), and only the additions below that say "always" apply. Labels stay
personal: one person's in one workspace, Business workspaces included.

- **The list** gains `icon` (always): a name from the shared icon list (see "Icons and colours"), or `null` for a
  coloured dot. `POST /api/lists` and `PATCH /api/lists/{key}` take `icon` (`null` takes it off); a name not in the
  list is `422 validation_failed` with `errors.icon`. An app that does not know an icon draws the dot.
- **Colours** (always): `color` stays `#rrggbb`. `POST` and `PATCH` take one of the presets in "Icons and colours" or
  any other `#rrggbb` (a custom colour); before 2.0.0-ce only the eight. Without `color`, `POST` picks as before.
- **Names:** while the flag is on, a new list's name, a new name and a new label given through `PATCH
  /api/sessions/{id}` `labels` or `POST /api/sessions/bulk` `label` are at most 30 characters (`422
  validation_failed`, "Use at most 30 characters."). Names up to 40 characters made before stay as they are and keep
  working everywhere; nothing is cut.
- **At most 100 lists** per person in a workspace, while the flag is on. The 101st (`POST /api/lists`, or a new label
  through `PATCH /api/sessions/{id}` or `POST /api/sessions/bulk`) is `409 label_limit_reached` ("You can have at most
  100 labels.") and nothing changes. Someone who already has more keeps them all and can add none.
- **Selection mode** labels many recordings with `POST /api/sessions/bulk` `label` / `unlabel` (at most 200 a call),
  as before.

**The default labels:**

| Key | English | Urdu | Colour | Icon |
|---|---|---|---|---|
| `urgent` | Urgent | فوری | red | `flame` |
| `pending` | Pending | زیر التوا | amber | `clock-hour-4` |
| `in progress` | In progress | جاری | blue | `progress` |
| `follow up` | Follow up | فالو اپ | purple | `arrow-back-up` |
| `done` | Done | مکمل | green | `circle-check` |

A default is there when one of the person's lists has its English or its Urdu name, capitals and spaces ignored; it is
never added twice.
- `POST /api/lists/defaults` — `sessions:write` (while the flag is on, else `404 not_found`): adds the defaults the
  person does not have, at the end of the row in the table's order, named in the person's language (their account's
  `locale`, `en` or `ur`). The apps' "Add suggested labels" and "Restore default labels" both call it. → `200 {"data":
  [<list>], "added": ["pending", "done"]}`: the whole row, and the keys of those added. Only as many as fit under the 100
  are added.
- New accounts get the five at sign-up, in the language they signed up in, once `labels_v2` is on for everyone.
- People with no lists at all get the five once, from a server command the admin runs when the flag goes on for
  everyone (never as part of an update). People with lists are not touched. The apps need do nothing.

**Delete and undo.** `DELETE /api/lists/{key}` works as before and its answer gains `restore_until` (one minute from
now): until then the server keeps what it took away.
- `POST /api/lists/{key}/restore` — `sessions:write`, from any device of the person: the list comes back with its name,
  colour, icon and place, and its label goes back on the recordings that lost it (those still there). → `200 {"data":
  <list>, "changed": 12}`. After the minute, or once it was restored, `410 restore_expired`; when a list of that name was
  made in the meantime, `409 list_exists`. Each recording it changes gets a new `updated_at`, so the other devices sync.

### Icons and colours (since 2.0.0-ce)
One list of Tabler outline icons (MIT) for labels and projects; the 30 project icons (2.0.0-cd) are among them. Each
app keeps a copy of this list (names, groups and search words, with the drawings from one pinned Tabler release) and a
test that its copy matches it. The pickers search the English and the Urdu words, and the icon's name.

**Colours.** The presets of a label's `color`; a project's `color_token` names the colour of the same name. Each app
picks the shade of text and icons on a colour so they read well (AA) in its light and dark themes, and a colour is never
the only sign: an icon or a name is always there.

| Name | Colour | Name | Colour | Name | Colour |
|---|---|---|---|---|---|
| `red` | `#e15f56` | `lime` | `#6d9b1e` | `blue` | `#458cde` |
| `orange` | `#dc6718` | `green` | `#2d9a63` | `indigo` | `#5f6bd9` |
| `amber` | `#b3820f` | `teal` | `#26978f` | `purple` | `#9159d6` |
| `yellow` | `#c9a00c` | `cyan` | `#1d93b8` | `pink` | `#d7609c` |
| `grey` | `#8e8a80` | | | | |

**Icons**, in the pickers' groups:

**Status**

| Icon | English words | Urdu words |
|---|---|---|
| `flame` | urgent, hot, fire | فوری، آگ |
| `clock-hour-4` | pending, waiting | زیر التوا، انتظار |
| `progress` | in progress, ongoing | جاری، پیش رفت |
| `arrow-back-up` | follow up, reply | فالو اپ، جواب |
| `circle-check` | done, complete | مکمل، ہو گیا |
| `circle-x` | cancelled, failed | منسوخ، ناکام |
| `alert-triangle` | warning, risk | انتباہ، خطرہ |
| `alert-circle` | problem, issue | مسئلہ |
| `info-circle` | info, note | معلومات |
| `flag` | flag, mark | جھنڈا، نشان |
| `bookmark` | saved, bookmark | محفوظ |
| `star` | favourite, star | پسندیدہ، ستارہ |
| `pin` | pinned, keep | پن |
| `lock` | private, locked | نجی، تالا |
| `eye` | review, watch | جائزہ، دیکھیں |
| `bell` | reminder, alert | یاد دہانی، گھنٹی |
| `hourglass` | waiting, later | انتظار، بعد میں |
| `ban` | blocked, stop | رکاوٹ، بند |
| `player-pause` | on hold, paused | روکا ہوا |
| `rotate` | redo, again | دوبارہ |

**Work**

| Icon | English words | Urdu words |
|---|---|---|
| `briefcase` | work, job, office | کام، دفتر |
| `building` | company, office | کمپنی، عمارت |
| `building-store` | shop, store | دکان |
| `folder` | folder | فولڈر |
| `clipboard-list` | tasks, list | کاموں کی فہرست |
| `checklist` | checklist, to do | فہرست |
| `presentation` | meeting, presentation | میٹنگ، پریزنٹیشن |
| `target` | goal, target | ہدف |
| `trophy` | win, success | کامیابی |
| `chart-bar` | report, figures | رپورٹ، اعداد |
| `chart-line` | growth, trend | ترقی |
| `rocket` | launch, start | آغاز |
| `bulb` | idea | خیال |
| `tool` | repair, tools | مرمت، اوزار |
| `hammer` | build, construction | تعمیر |
| `package` | package, parcel | پارسل |
| `truck` | delivery, transport | ترسیل، ٹرک |
| `certificate` | certificate, licence | سند |
| `signature` | sign, contract | دستخط، معاہدہ |
| `school` | school, training | اسکول، تربیت |
| `scale` | legal, law | قانونی، قانون |

**People**

| Icon | English words | Urdu words |
|---|---|---|
| `user` | person, client | شخص، کلائنٹ |
| `users` | team, group | ٹیم، گروپ |
| `users-group` | community, group | برادری، گروہ |
| `user-plus` | new client, add | نیا کلائنٹ |
| `user-check` | approved, verified | تصدیق شدہ |
| `user-star` | VIP, key person | اہم شخص |
| `user-question` | lead, prospect | ممکنہ کلائنٹ |
| `user-x` | former client | سابق کلائنٹ |
| `friends` | friends | دوست |
| `baby-carriage` | baby, children | بچہ، بچے |
| `man` | man | مرد |
| `woman` | woman | عورت |
| `id` | ID, identity | شناخت |
| `address-book` | contacts | رابطے |
| `heart-handshake` | partner, deal | شراکت، سودا |
| `mood-smile` | happy, good | خوش |
| `mood-sad` | unhappy, complaint | ناخوش، شکایت |
| `crown` | owner, boss | مالک، باس |

**Calls & chat**

| Icon | English words | Urdu words |
|---|---|---|
| `phone` | call, phone | کال، فون |
| `phone-incoming` | incoming call | آنے والی کال |
| `phone-outgoing` | outgoing call | جانے والی کال |
| `phone-call` | calling | کال جاری |
| `phone-off` | missed call | چھوٹی ہوئی کال |
| `device-mobile` | mobile | موبائل |
| `message` | message | پیغام |
| `messages` | conversation | گفتگو |
| `message-circle` | chat | چیٹ |
| `brand-whatsapp` | WhatsApp | واٹس ایپ |
| `brand-zoom` | Zoom | زوم |
| `video` | video call | ویڈیو کال |
| `microphone` | voice, record | آواز، ریکارڈ |
| `headset` | support | سپورٹ |
| `mail` | email | ای میل |
| `send` | send | بھیجیں |
| `at` | email address, mention | ای میل پتہ |
| `speakerphone` | announcement | اعلان |
| `broadcast` | broadcast, live | براہ راست |

**Money**

| Icon | English words | Urdu words |
|---|---|---|
| `cash` | cash, money | نقد، پیسے |
| `coin` | coin, payment | سکہ، ادائیگی |
| `coins` | coins | سکے |
| `credit-card` | card, payment | کارڈ |
| `wallet` | wallet | بٹوہ |
| `receipt` | receipt, bill | رسید، بل |
| `file-invoice` | invoice | انوائس |
| `report-money` | finance report | مالی رپورٹ |
| `pig-money` | savings | بچت، گولک |
| `building-bank` | bank | بینک |
| `currency-dollar` | dollar | ڈالر |
| `currency-rupee` | rupee | روپیہ |
| `percentage` | percent | فیصد |
| `discount` | offer, discount | آفر، رعایت |
| `shopping-cart` | order, purchase | آرڈر، خریداری |
| `basket` | shopping | خریداری، ٹوکری |
| `tag` | price, tag | قیمت |
| `calculator` | accounts, calculate | حساب |
| `moneybag` | budget | بجٹ |

**Time**

| Icon | English words | Urdu words |
|---|---|---|
| `clock` | time | وقت |
| `calendar` | date, calendar | تاریخ، کیلنڈر |
| `calendar-event` | event, appointment | ملاقات |
| `calendar-due` | due date, deadline | آخری تاریخ |
| `calendar-time` | schedule | شیڈول |
| `calendar-plus` | new appointment | نئی ملاقات |
| `calendar-week` | weekly | ہفتہ وار |
| `calendar-month` | monthly | ماہانہ |
| `alarm` | alarm | الارم |
| `bell-ringing` | ringing reminder | بجتی گھنٹی |
| `history` | history, past | تاریخچہ، ماضی |
| `repeat` | recurring, repeat | بار بار |
| `stopwatch` | timer | ٹائمر |
| `sun` | day, morning | دن، صبح |
| `moon` | night, evening | رات، شام |

**Places**

| Icon | English words | Urdu words |
|---|---|---|
| `home` | home | گھر |
| `map-pin` | location, place | جگہ، مقام |
| `map` | map, route | نقشہ |
| `world` | world, international | دنیا، بین الاقوامی |
| `compass` | direction | سمت |
| `road` | road, trip | سڑک، سفر |
| `building-skyscraper` | city, tower | شہر |
| `building-factory` | factory | فیکٹری |
| `building-hospital` | hospital | ہسپتال |
| `building-mosque` | mosque | مسجد |
| `plane` | travel, flight | سفر، پرواز |
| `car` | car, drive | گاڑی |
| `bus` | bus | بس |
| `train` | train | ٹرین |
| `bike` | bicycle | سائیکل |
| `tent` | camp, outdoors | خیمہ |
| `beach` | holiday, beach | چھٹی، ساحل |

**Files**

| Icon | English words | Urdu words |
|---|---|---|
| `file` | file, document | فائل، دستاویز |
| `file-text` | document, text | دستاویز، تحریر |
| `files` | files | فائلیں |
| `file-description` | description, notes | تفصیل |
| `file-spreadsheet` | spreadsheet | اسپریڈ شیٹ |
| `file-type-pdf` | PDF | پی ڈی ایف |
| `file-music` | audio file | آڈیو فائل |
| `photo` | photo, image | تصویر |
| `camera` | camera, picture | کیمرہ |
| `folder-open` | open folder | کھلا فولڈر |
| `archive` | archive | آرکائیو |
| `paperclip` | attachment | منسلکہ |
| `notes` | notes | نوٹس |
| `book` | book, guide | کتاب، رہنما |
| `books` | library, reading | کتابیں |
| `clipboard` | clipboard | کلپ بورڈ |
| `download` | download | ڈاؤن لوڈ |
| `upload` | upload | اپ لوڈ |

**Tech**

| Icon | English words | Urdu words |
|---|---|---|
| `code` | code, developer | کوڈ، ڈویلپر |
| `device-laptop` | laptop | لیپ ٹاپ |
| `device-desktop` | computer | کمپیوٹر |
| `device-tablet` | tablet | ٹیبلٹ |
| `server` | server | سرور |
| `database` | database, data | ڈیٹا بیس |
| `cloud` | cloud | کلاؤڈ |
| `wifi` | internet, wifi | انٹرنیٹ |
| `bug` | bug, fault | خرابی |
| `settings` | settings | ترتیبات |
| `robot` | AI, robot | روبوٹ |
| `api` | API | اے پی آئی |
| `shield` | security | سیکیورٹی، حفاظت |
| `key` | password, access | چابی، رسائی |
| `world-www` | website | ویب سائٹ |
| `cpu` | hardware | ہارڈ ویئر |
| `printer` | print | پرنٹ |
| `link` | link | لنک |

**Health**

| Icon | English words | Urdu words |
|---|---|---|
| `heartbeat` | health, pulse | صحت، دھڑکن |
| `stethoscope` | doctor | ڈاکٹر |
| `pill` | medicine | دوا |
| `first-aid-kit` | first aid | ابتدائی طبی امداد |
| `medical-cross` | medical | طبی |
| `vaccine` | vaccine | ویکسین |
| `dental` | dentist, teeth | دانت |
| `brain` | mind, mental health | ذہن، دماغ |
| `temperature` | fever, temperature | بخار، درجہ حرارت |
| `run` | exercise, fitness | ورزش |
| `barbell` | gym | جم |
| `apple` | food, diet | خوراک |
| `bed` | rest, sleep | آرام، نیند |
| `wheelchair` | accessibility | وہیل چیئر |
| `eyeglass` | eyes, glasses | عینک |

**Symbols**

| Icon | English words | Urdu words |
|---|---|---|
| `heart` | love, care | محبت، خیال |
| `thumb-up` | good, like | اچھا، پسند |
| `thumb-down` | bad, dislike | برا، ناپسند |
| `bolt` | fast, energy | تیز، توانائی |
| `diamond` | premium, valuable | قیمتی |
| `gift` | gift | تحفہ |
| `sparkles` | new, special | نیا، خاص |
| `confetti` | celebration | جشن |
| `music` | music | موسیقی |
| `palette` | design, art | ڈیزائن، فن |
| `leaf` | nature, green | قدرت، سبز |
| `paw` | pet, animal | پالتو جانور |
| `puzzle` | puzzle, solving | پہیلی |
| `infinity` | always, unlimited | ہمیشہ |
| `hash` | number, tag | نمبر |
| `question-mark` | question | سوال |
| `exclamation-mark` | important | اہم |
| `coffee` | break, coffee | وقفہ، چائے |
| `circle` | dot, general | دائرہ |
| `square` | square | مربع |
| `triangle` | triangle | تکون |

### Library filters (since 2.0.0-p)
The Library's filter panel, its pills, the sidebar's views and saved views all use this one definition, on the server
(the web console and `GET /api/library/facets`), the desktop and the phone (each counting from its synced library).
`web/tests/Fixtures/library-facets.json` holds about forty recordings and, for 28 filter sets, the list and every count
the three must get; each app's tests read it.

**A filter set** is a JSON object with one entry per section in use, in any order (the server answers them in the order
below): `{"source": {"op": "is", "values": ["whatsapp", "zoom"]}, "date": {"op": "is_not", "values": ["this_month"]}}`.
`op` is `is` (the default) or `is_not`; `values` is a list of 1 to 50 of the section's options. Sections combine with
AND, the values of one section with OR: "is" keeps a recording that has at least one of the values, "is not" one that
has none of them (a recording without labels is "Labels is not Clients"). An empty `values`, or Date `any` (Any time),
is no filter. A section or option the server does not know is `422 validation_failed` naming the field
(`filters.source.values`); an app ignores a section or option it does not know in a view it reads.
`GET /api/library` and `GET /api/library/facets` take it as `filters`, the JSON text (URL-encoded) or the same in
brackets (`filters[source][op]=is&filters[source][values][]=zoom`).

| Section | Options (`values`) | A recording's value |
|---|---|---|
| `date` | one of `today`, `last_7_days`, `this_month`, `custom` (with `from` and/or `to`, `YYYY-MM-DD`) | `started_at` in the zone `tz` (an IANA zone, default the console's display zone; the apps use the device's): Today is the calendar day; Last 7 days is today and the 6 days before; This month the calendar month; `custom` from the start of `from` to the end of `to`, both days included, either end open when left out. Nothing after today is in Today or Last 7 days |
| `source` | `whatsapp`, `whatsapp_business`, `google_meet`, `zoom`, `microsoft_teams`, `phone_call`, `telegram`, `signal`, `messenger`, `instagram`, `skype`, `slack`, `discord`, `voice_note`, `imported`, `other` | `facets.source`: `imported` for a file that came in as a file (imported on a device, uploaded on the console, sent through a request link), whatever app it names; else its `source_app`, with `whatsapp_web` as `whatsapp`. A teammate's copy saved here is its app |
| `device` (was "Recorded on") | `phone`, `desktop`, `web` | `source_device` |
| `project` | `none` (no project) and project ids | `client.id`, and every project above it: "Project is Acme" keeps Acme's subfolders too. An id that is not one of the person's projects (gone, or someone else's) matches nothing |
| `language` | the offered codes (`en`, `ur`, `ar`, `fr`, `de`, `es`, `it`, `pt`, `nl`, `tr`, `ru`) and `unknown` | `facets.language`: the language the final transcript was written in, else the one chosen for the recording (`language`), else `unknown`; old and engine spellings read as the offered codes (`en+ur` and Hindi are `ur`, `ar-EG` is `ar`, a code not offered is passed over) |
| `status` | `transcribed`, `not_transcribed`, `processing`, `failed` | `facets.status`, the first that holds: `failed` (the session `failed`, an upload of it failed, or its final transcript `failed`), `transcribed` (its final transcript `completed`), `processing` (the session `uploading` or `processing`, or its final transcript `pending`, `submitted`, `processing` or `awaiting_device`), else `not_transcribed` (`audio_only`, or kept without a finished transcript; shown as "Audio only" since v2.1) |
| `labels` | label keys (a label in lower case; any capitals are accepted and kept in lower case) | `labels`, capitals ignored as lists are |
| `marked` | `pinned`, `important`, `keep_forever` | `pinned`, `important`, `keep` (a recording can have several) |
| `bookmarks` | `any` (any bookmark) and bookmark tags (in lower case; any capitals are accepted) | `any` when `marker_count` > 0, and each of `tags` in lower case (the web's "Has bookmarks" and "Bookmark tag", the apps' Bookmark chip) |

**Search** (`q`, at most 200 characters; under 2, or only punctuation, is no search): a recording matches when every
word appears somewhere among its title (as shown), its transcript and its project path, capitals ignored. The project
path is the project's name plus the names of the folders above it. The title, the transcript and the project names are
compared folded, so an Urdu word is found however the keyboard or the engine spelt it: Arabic Yeh, Alef Maksura and
Yeh with Hamza → ی, Arabic Kaf → ک, Arabic Heh, Teh Marbuta, Heh with Yeh above and Teh Marbuta Goal → ہ, Alef with
Hamza, Madda or Wasla → ا, Waw with Hamza → و, Yeh Barree with Hamza → ے, Arabic-Indic digits → 0-9; harakat,
superscript Alef, tatweel and zero-width joiners dropped (the words of the search are folded the same way). `کراچی`
finds the project "كراچي آفس" written with Arabic Kaf and Yeh, and `قیمت` the title "قيمت كی بات" written with Arabic
Yeh. The words may be in different places: `contracts clause` finds a recording in "Contracts" whose transcript says
"clause", and `acme` finds the recordings in "Acme" and in its folder "Acme › Contracts". Words are split on spaces,
`"quoted phrases"` stay together, and at most 8 words of up to 64 characters each are read (as `GET /api/search` reads
them). On the server "its transcript" is any of its transcripts and its screen moments; the apps search the transcript
text they hold, and the project tree of `GET /api/clients`. A teammate's project never counts. The shared test file
has the cases (`search_*`). `GET /api/search` keeps its own rule (every word in the title as written, or every word in
one transcript or screen moment).

**What is counted:** the person's own recordings in the device's workspace, not in Trash and not still `recording`
(those are only in Needs you); never a teammate's or another workspace's (Shared with me is its own list).

**"Needs you"**, one recording at most once, the first that holds:
1. `waiting`: a call waiting for Keep or Discard (session `recording`, and since 2.0.0-z the call over: `ended_at` set, or
   started more than 4 hours ago; on the phone and the desktop also the after-call card still open, and "Choose again").
   A call still being recorded is not in Needs you.
2. `failed`: Status `failed` (an upload or a transcript that failed, or the recording failed).
3. `stuck`: Status `processing` for more than 24 hours since the current attempt began: `processing_since` (the start
   of the current upload or transcript attempt, so a retry starts the clock again); only when none is stored, since
   `ended_at`, else `started_at`.
The server knows what reached it. Only the apps know their own: an upload that failed or waits on the device (never
reached the server), a call waiting on the device's card, and an upload stuck on the device for 24 hours; each app adds
those to the server's, never counting one recording twice.

The sidebar's Library views: **All recordings** (no filter), **Needs you** (`view=needs_you`; failed recordings are
here), **Unread** (`view=unread`), **Important** (`important=1`, or Marked is Important), **Audio only** (Status is
`not_transcribed`, counted as `library.not_transcribed`) and **Shared** (Shared with me, My links, Request links).
Since v2.1 (2.0.0-q) the old Not transcribed view and Audio only are one view, **Audio only**, and every app shows the
Status value `not_transcribed` as "Audio only".

### The Library's kinds (since 2.0.0-q)
Every recording in the Library has exactly one kind, worked out from its Source (`facets.source`), the same on the
server, the web, the desktop and the phone. Nothing is stored, so there is nothing to backfill: a recording's kind
follows its Source.

| Kind | Sources |
|---|---|
| `call` | `whatsapp`, `whatsapp_business`, `phone_call`, `telegram`, `signal`, `messenger`, `instagram`, `skype` |
| `meeting` | `zoom`, `google_meet`, `microsoft_teams`, `slack`, `discord` |
| `voice_note` | `voice_note` |
| `other` | every other Source: `imported` (a file that came in as a file, whatever app it names), `other`, and any Source the app does not know (one the server adds later) |

A library item carries it as `facets.kind`. An app that meets a `facets.kind` it does not know, or an item without one
(cached before 2.0.0-q), works it out from `facets.source` with this table, and a Source it does not know is `other`.

**The Library's tabs** (docs/PLAN_NAV_3_LEVELS.md section 4): **All** · **Calls** (`call`) · **Meetings** (`meeting`) ·
**Voice notes** (`voice_note`) · **Recordings** (`other`; labelled Other before 2.0.0-ag, the kind stays `other`).
Recordings shows only while its count is above 0; the other tabs always show. Every recording is in All and in exactly one other tab, so the kind tabs always add up to All, whatever the place,
the filters and the search. A tab narrows the place, the filters and the search (AND with them; a Source filter still
applies inside it), and each tab's count is how many the place, the filters and the search keep in it. On the web,
`GET /api/library/facets` gives the counts for the filters and the search (`kinds`); the desktop and the phone count
their synced library with `facets.kind`. The web keeps the tab in the address as
`kind=calls|meetings|voice_notes|other`, none for All (any other value is All too), with the 3-level navigation on
(`ui_v2.shell` and `ui_v2.library`); `kind=other` while Other has nothing shows the empty Other list, its tab still
chosen. The address words map to the kinds: `calls` → `call`, `meetings` → `meeting`, `voice_notes` → `voice_note`,
`other` → `other`. They stay plural on purpose, because saved links have used them since 2.0.0-p; the API's kinds stay
singular.

**Older apps** (before 2.0.0-q) ignore `facets.kind` and `kinds`: they keep All · Calls · Meetings · Voice notes, with
imported files and other Sources under All only, and their kind tabs do not add up to All when the person has such
recordings (as before). Nothing else changes for them. Apps add the Other tab when they build on 2.0.0-q.

**The shared test file** (`web/tests/Fixtures/library-facets.json`): each recording's `facets.kind`, and each filter
set's `expect.kinds` (the count of each kind for its filters and its search, adding up to its `total`), with imported
files, `other` and requested files among the recordings. Each app's tests check that the kinds add up.

### `GET /api/library/facets` — `library:read` (since 2.0.0-p)
The filter panel's counts. Query: `filters`, `q`, `tz` as above.
```json
{"total": 23,
 "kinds": {"call": 14, "meeting": 5, "voice_note": 3, "other": 1},
 "sections": {
   "date": [{"value": "today", "count": 3}, {"value": "last_7_days", "count": 9}, {"value": "this_month", "count": 20}],
   "source": [{"value": "whatsapp", "count": 7}, {"value": "zoom", "count": 3}],
   "device": [{"value": "phone", "count": 15}, {"value": "desktop", "count": 8}],
   "project": [{"value": "none", "count": 4},
               {"value": "01JB…", "count": 6, "name": "Acme", "color": "#8b5cf6", "parent_id": null},
               {"value": "01JC…", "count": 2, "name": "Invoices", "color": "#26978f", "parent_id": "01JB…"}],
   "language": [{"value": "ur", "count": 12}, {"value": "unknown", "count": 1}],
   "status": [{"value": "transcribed", "count": 20}, {"value": "not_transcribed", "count": 2},
              {"value": "processing", "count": 0}, {"value": "failed", "count": 1}],
   "labels": [{"value": "clients", "count": 3, "name": "Clients", "color": "#e15f56"}],
   "marked": [{"value": "pinned", "count": 2}, {"value": "important", "count": 1}, {"value": "keep_forever", "count": 0}],
   "bookmarks": [{"value": "any", "count": 4}, {"value": "decision", "count": 2}]},
 "needs_you": {"count": 6, "failed": 2, "waiting": 3, "stuck": 1},
 "library": {"all": 40, "needs_you": 6, "unread": 4, "important": 3, "not_transcribed": 3, "audio_only": 2},
 "filters": {"source": {"op": "is", "values": ["whatsapp"]}},
 "views_version": 4}
```
- `total`: what the filters and the search keep (what `GET /api/library` with them lists).
- `kinds` (since 2.0.0-q): of those, how many are of each kind ("The Library's kinds"), every section's filter and the
  search applied. All four kinds are always there (0 when none), and they add up to `total`: the tabs' counts.
- **The facet rule:** each section's counts apply the search and every *other* section's filter, never its own, so every
  option stays selectable: with Source is WhatsApp and Device is Desktop, Source counts each app's recordings on the
  desktop and Device counts where the WhatsApp calls were made. A recording counts once in each option it has (in each
  of Acme and its subfolder, in each of its labels).
- **Options**, in the panel's order: Date's three, Status's four, Marked's three and Bookmarks' `any` always; Source,
  Device and Language the values one of the person's recordings has (in the order of the table above, `unknown` last);
  Bookmarks then the tags the recordings' bookmarks have, by name; Project `none` then
  every project of the person as a tree (each folder before its subfolders, by name; `parent_id` null at the top); Labels
  every list of the person in list order (empty ones too), then labels carried without a list, by key; and in every
  section, any value the filters name, with count 0 when nothing has it.
- `needs_you` and `library` are the whole library's, whatever the filters (the sidebar's numbers). `filters` is the
  filter set as the server read it.
- Answers in under 150 ms for 2,000 recordings and more; the server caches it until a recording or project of the person
  changes (a filter set's answer for at most a minute, as the dates and the 24 hours move with the clock).

### Saved views (since 2.0.0-p)
My views in the sidebar: a saved filter set with a name, the same on every device of the person. A view keeps only the
filters, the search and how the list is shown, never a recording or any of its words.

- **The view:** `{"id": "01JD…", "name": "WhatsApp this week", "filters": {"date": {"op": "is", "values":
  ["last_7_days"]}, "source": {"op": "is", "values": ["whatsapp"]}}, "search": "invoice", "sort": "newest", "group":
  "date", "density": "comfortable", "position": 0, "client_ref": "3f2b…", "created_at": "…", "updated_at": "…"}`.
  `name` is trimmed to single spaces, 1 to 60 characters (two views may share a name). `filters` is a filter set as
  in "Library filters" (`{}` for none), kept as the server cleaned it. A view is read forgivingly: a section or option
  withdrawn since it was saved is left out of `filters` (a section left with no value goes), while what is sent is
  checked strictly. `search` is up to 200 characters, `null` for none.
  `sort` is `newest` (default), `oldest`, `longest`, `shortest`, `name` or `opened` (recently opened); `group` is
  `date` (default), `source`, `project`, `language`, `status`, `device` or `none`; `density` is `comfortable` (default)
  or `compact`. An app that offers fewer shows a sort it lacks as Newest and a group as Date, and keeps the value.
  `position` counts from 0 with no gaps.
- **Whose:** the person's in the device's workspace, as lists are: a teammate has views of their own, and another
  person's view is answered like an unknown one (`404 view_not_found`). Every role may keep views, a viewer too: a view
  changes nothing of the workspace.
- **At most 30** a person in a workspace: the 31st is `422 views_limit` (`limit`: 30) and nothing is saved.
- **Sync:** every change (make, rename, change, delete, reorder) gives the person a new `views_version`, carried by
  `GET /api/library` and every answer below. An app keeps a copy of the views and works offline; when the sync's
  `views_version` differs from the one stored, it reads `GET /api/views` and replaces its copy. A view made offline is
  sent with its own `client_ref`: sending it again answers the view it made, so it is never made twice. A change made
  offline is sent when the app is back; the last one to arrive wins.
- `422 validation_failed` names the field (`name`, `filters.source.values`, `sort`…).

### `GET /api/views` — `library:read` (since 2.0.0-p)
`200 {"data": [<view>], "views_version": 4, "limit": 30}` in `position` order.

### `POST /api/views` — `sessions:write` (since 2.0.0-p)
`{"name": "WhatsApp this week", "filters": {…}, "search": "invoice", "sort": "newest", "group": "date", "density":
"comfortable", "client_ref": "3f2b…"}` (all but `name` optional; `client_ref` up to 64 characters) →
`201 {"data": <view>, "views_version": 5}` at the end of My views. The same `client_ref` again → `200` with that view,
unchanged. `422 views_limit`, `422 validation_failed`.

### `PATCH /api/views/{id}` — `sessions:write` (since 2.0.0-p)
Any of `name`, `filters`, `search`, `sort`, `group`, `density` (a field left out stays; `"search": null` takes the search
away) → `200 {"data": <view>, "views_version": 6}`. Sending what the view already has changes nothing and keeps the
version. `404 view_not_found`.

### `DELETE /api/views/{id}` — `sessions:write` (since 2.0.0-p)
`200 {"id": "01JD…", "views_version": 7}`; the views after it move up one. `404 view_not_found`.

### `PUT /api/views/order` — `sessions:write` (since 2.0.0-p)
`{"ids": ["01JD…", "01JC…"]}` names every view of the person exactly once → `200 {"data": [<view>], "views_version": 8}`
in the new order (the order it already has keeps the version). A view left out, named twice, or not the person's →
`422 validation_failed` and nothing moves.

### `PATCH /api/sessions/{id}` — `sessions:write` (since v1.1)
Body, every field optional: `title` (≤ 200; empty clears it), `client_id` (a client of the owner, `null` = no
client), `pinned` (boolean), `keep` (boolean, since B17: never deleted by retention), `important` (boolean, since 2.0.0-i) and `labels` (the complete list: trimmed, single spaces, ≤ 40 characters, duplicates
ignoring capitals and blanks dropped, at most 20 → else `422 too_many_labels`). Returns `200 {"data": <library item>}`.
`404 session_not_found`; another owner's client is `404 client_not_found`.
**The call is over (since 2.0.0-z):** while the session is still `recording` (an open session, `POST /api/sessions`
without `artifacts`), `ended_at` (ISO 8601, not before `started_at` and at most 5 minutes after the server's now) and
`duration_ms` (optional, whole milliseconds, 0 to 86 400 000) say the call has ended and the person's choice is
pending; nothing is uploaded and the status stays `recording`. From then on the call is waiting (the `waiting` view,
the badge, Needs you). The device that opened the session sends it when the call ends, before it shows the choice (the
after-call card or notification). A failed request is retried by the device's queue. It is idempotent: an `ended_at`
already stored is never moved by a later one, and `duration_ms` is kept the first time. A session that is no longer
`recording` (finished, or deleted) answers `409 not_recording`, and nothing changes: the device drops the request, as
the finish or the delete already said more. An `ended_at` that is not an instant, is before the start or is more than
5 minutes ahead is `422 validation_failed` (`error_codes.ended_at`: `invalid`), and so is a `duration_ms` out of
range; nothing changes. A teammate's session is `404 session_not_found`, like any other id that is not the person's.

### `POST /api/sessions/bulk` — `sessions:write` (since v1.1)
`{"ids": ["01JB…"], "action": "move|label|unlabel|pin|unpin|keep|unkeep|important|unimportant|delete", "client_id": "01JB…" | null, "label": "Invoice"}`
(`important` / `unimportant` since 2.0.0-i).
Up to 200 ids; ids of other owners are ignored. `move` uses `client_id` (`null` = no client), `label` / `unlabel`
need `label`, `delete` makes tombstones exactly like `DELETE /api/sessions/{id}`. `200 {"changed": 2}`.

### `POST /api/sessions/export` — `library:read` (since v1.1)
`{"ids": [...], "format": "txt|md|srt|vtt|json|docx|html"}` (`html` since 2.0.0-h, as `GET /api/transcripts/{id}/export` has it) → `200 application/zip` with one file per finished final
transcript (names as in `GET /api/transcripts/{id}/export`, numbered when two match) and the header
`X-Export-Count`. Recordings without a finished transcript are skipped; when none has one, `409 nothing_to_export`.
Since v1.4 an optional `"view"` (roman | english | urdu; `arabic` since Madad, where made) exports each transcript in that Show as view when it is
ready (the others keep their own words), with the same unsure-word markers.

### `POST /api/clients` — `sessions:write` (since v1.1)
`{"name": "Acme", "color": "#22d3ee", "avatar": "AC", "pinned": false}` → `201 {"data": <client>}`. `name` is
required and unique per owner (≤ 120), `color` is `#rrggbb`, `avatar` keeps one emoji or two letters (upper case).

### `PATCH /api/clients/{id}` — `sessions:write` (since v1.1)
Any of `name`, `color`, `avatar`, `pinned`, `retention_days` (1-365, `null` = the general setting), `link_yes` (boolean, since
2.0.0-dt, see "What comes into a project by itself") → `200 {"data": <client>}`; `404 client_not_found`.
### Projects (since v1.5)
The apps call client folders **Projects**; the API keeps the name `clients`, and everything above still holds. A
project can sit inside another one (subfolders, at most 4 levels), and recordings that are in no project are the
**Inbox**.

- Client objects (in `GET /api/clients`, `POST`/`PATCH /api/clients…` answers) gain `parent_id` (string or `null` =
  top level), `path` (the ancestors from the top: `[{"id": "01JB…", "name": "Acme"}]`, empty at the top),
  `children_count` and `nested_session_count` (recordings in it and its subfolders; `session_count` stays the
  recordings directly in it). Since 2.0.0-ai see "Archived projects" for what each counts.
- `POST /api/clients` and `PATCH /api/clients/{id}` accept `parent_id` (a project of the same workspace, or `null`).
  A move under itself or one of its own subfolders is `422 invalid_parent`; deeper than 4 levels is `422 too_deep`.
- `DELETE /api/clients/{id}` — `sessions:write`: deletes the project. Its recordings go to the Inbox (nothing is
  deleted), its subfolders move up to its parent, and its files, brief, notes, memory and rules go with it (files that
  came with a request message go back to that message, since 2.0.0-cr).
  `200 {"moved_sessions": 12, "moved_projects": 2}`; `404 client_not_found` (since v1.5 also for a project someone
  else made: projects are private to their maker).
- `GET /api/library` gains `folder` (the smart folders, computed views and never copies): `inbox` (no project),
  `whatsapp`, `whatsapp_business`, `google_meet`, `zoom`, `teams`, `phone` (SIM calls), `voice_notes`, `imported`
  (files imported on a device, uploaded on the console or sent through a request link) and `shared` (recordings
  others sent you, see "Sending to a teammate"). With `client_id`, `include_subfolders=1` also lists the recordings
  of its subfolders. `GET /api/library/views` gains `folders`: `{"inbox": 4, "whatsapp": 31, …, "shared": 1}`; since
  2.0.0-cc also `submissions`: the person's request messages with no project (`GET /api/request-submissions?client_id=none`),
  there only while `request_messages` is on for them.
- Library items gain `filed_by`: `user` (moved by hand or chosen when recording), `contact` (the caller is one of the
  project's contacts), `rule` (a filing rule) or `null` (Inbox).

### Project looks and Overview (since 2.0.0-cd)
For the redesigned Projects (the sidebar, All projects, a project's page), behind the interface flag `projects_v2`,
which 2.0.0-cj adds to `ui_flags` (`GET /api/config`, `GET` and `PUT /api/account/ui`), off until the admin turns it on.
The fields and the call below are served either way; the apps use them only while the flag is `true`.

**Client objects** (`GET /api/clients`, the answers of `POST` and `PATCH /api/clients…`, `GET /api/clients/{id}/workspace`'s
`client`) gain:
- `icon`: one name from the list below, or `null` (the default: the project's initials).
- `color_token`: one of the labels' presets or grey: `teal`, `blue`, `indigo`, `purple`, `pink`, `red`, `amber`,
  `green`, `orange`, `yellow`, `lime`, `cyan`, `grey`. Never `null` in an answer: a project with none chosen answers its
  default, the one at position CRC-32 (IEEE) of its name (trimmed, lower case, UTF-8) modulo 8 among the first eight
  (`teal` … `green`, in that order), so the New project dialog can show it while the name is typed. Each name is the colour
  of the same name in the labels' presets (see "Icons and colours", which 2.0.0-ce adds; this contract's server part
  lands after the labels one), so projects and labels look like one family; each app picks the shade of text and
  icons on it for its light and dark themes.
- `color_token_chosen`: `true` once the person picked a colour (the default then no longer follows the name).
- `description`: one line, at most 140 characters, or `null`.
- `file_count`: the project's files (documents, images and pasted instructions).
- `last_activity_at`: the newest of a recording started in it, a file added and (since 2.0.0-cc) a submission
  received, or `null`; "Last activity" sorts by it.

A project a teammate sent (`GET /api/shared-with-me`'s `client`) answers its `icon` and `color_token`, but `description`
`null`, `file_count` `0` and `last_activity_at` `null`: its maker's description, files and activity are not sent with it.

The initials, while `icon` is `null`: `avatar` when it is set, else the first letter of each of the first two words of
the name, in upper case (one word: its first two letters; `Acme Holdings` → `AH`, `Acme` → `AC`). A letter is a whole
character as the reader sees it (a grapheme), so an accented or Urdu letter with its marks is never cut in half.
`color` and `avatar` (since v1.1) are unchanged; the apps with `projects_v2` draw `color_token`, not `color`.

`POST /api/clients` and `PATCH /api/clients/{id}` take `icon` (a name from the list, or `null`), `color_token` (a name
from the list, or `null` to go back to the default) and `description` (trimmed; empty is `null`). In `description`,
line breaks and tabs become one space; control characters (`\p{Cc}`) and format characters (`\p{Cf}`, which include
the bidi embeddings, overrides and isolates U+202A–U+202E and U+2066–U+2069) are removed, except the joiners U+200C and
U+200D and the marks U+200E and U+200F inside the text, which Urdu and mixed text need: changed, not refused, so pasted
text still saves, and the 140 characters are counted after. Anything else is `422 validation_failed` with `errors.icon`,
`errors.color_token` or `errors.description` (more than 140 characters).

**The icons** (Tabler names): `briefcase`, `building`, `building-store`, `user`, `users`, `phone`, `device-mobile`,
`code`, `heart`, `home`, `star`, `rocket`, `school`, `stethoscope`, `scale`, `shopping-cart`, `truck`, `plane`,
`camera`, `microphone`, `music`, `palette`, `book`, `file-text`, `chart-bar`, `coin`, `tool`, `leaf`, `world`, `flag`.
All 30 are in the shared icon list (2.0.0-ce, "Icons and colours"), and the Projects picker shows these 30. The list
may grow; an app that does not know a name draws the initials.

### `GET /api/clients/{id}/overview` — `library:read` (since 2.0.0-cd)
A project's Overview tab: a summary from the project's own brief and memory (the AI already writes them from its files
and call notes, so reading them costs nothing), its newest items and its counts.
```json
{"data": {
  "summary": {"status": "ready", "what_it_is": "An online shop for Acme's spare parts",
              "open_items": [{"id": "01JC…", "text": "Confirm the launch date", "source": {"type": "call", "id": "01JB…", "at_ms": 125000}}],
              "decisions": [{"id": "01JC…", "text": "Launch on November 15", "happened_on": "2026-10-30",
                             "source": {"type": "call", "id": "01JB…", "at_ms": 125000}}],
              "updated_at": "…"},
  "recent": [{"type": "recording", "id": "01JB…", "title": "Kick-off", "source_app": "zoom", "at": "…"},
             {"type": "file", "id": "01JE…", "title": "scope.pdf", "at": "…"},
             {"type": "submission", "id": "01JG…", "title": "Ahmed", "at": "…"}],
  "stats": {"recordings": 3, "files": 1, "submissions": 0, "last_activity_at": "…"},
  "ai": "on"
}}
```
- `what_it_is` is the brief's goal (`null` without one); `open_items` the memory's `question` lines and `decisions` its
  `decision` lines, pinned first, then the newest, at most 5 each. `source` is as in the memory.
- `status`: `ready` (a brief is there), `working` (it is being written), `none` (nothing to write it from yet).
  Opening the Overview of a project that has no brief, but has a finished transcript or a file, starts writing one on
  the queue, as `POST /api/clients/{id}/brief/refresh` does, at most once a day per project, counted as the owner's AI
  use (`client_brief`), and only when the caller may write: a token that also has `sessions:write` (the apps' tokens
  and the console have it). A token that may only read never starts one: without a brief it gets `status` `none`, and
  nothing is written or spent. A brief the person edited is never rewritten; new files and call notes keep the brief
  and the memory current as they come in, as before.
- `ai` is `off` while the project's AI cannot run (the admin turned project AI off, the AI budget is used up, no AI
  key, the plan has no AI notes, or `ai_notes` is off for the project): `summary` is then `null`, nothing is written,
  and the page shows the newest items and the Ask box only.
- `recent`: the 5 newest items directly in the project (not its subfolders): recordings (`source_app` as on library
  items), files and, while `request_messages` is on, submissions (`title` the sender's name, else "Submission"). The
  sidebar lists a project's newest items with `GET /api/library?client_id=…&limit=5`.
- `stats`: `recordings` (as `session_count`), `files` (as `file_count`), `submissions`, `last_activity_at`.
- `404 client_not_found` for a project that is not the caller's. That includes a project a teammate sent the caller
  (Shared with me): it has no Overview, so no AI use is counted for it, and the apps show it as they do now, its
  recordings read-only (see "Sending to a teammate"), without the Overview tab.

### Archived projects (since 2.0.0-ai)
A person archives a project they are done with (UX-09): it leaves the default list with every subproject in it, and
nothing in it changes. Its recordings stay in the Library, in search and in their place; its files, brief, notes,
memory, filing rules and links stay as they are; `PATCH` (rename, pin, colour) still works on it.

- Every project object (`GET /api/clients`, the `POST` / `PATCH /api/clients…` answers and the two below) carries
  `archived_at`: when it was archived (ISO-8601), or `null`.
- `GET /api/clients` leaves archived projects out, and with them their subprojects. `GET /api/clients?archived=1`
  lists every project, the archived ones included.
- `nested_session_count` counts the recordings in the project and in every subfolder below it, archived subfolders
  included: the same recordings `GET /api/library?client_id=…&include_subfolders=1` lists. `children_count` counts only
  the subfolders listed under it, those in the same state as it: a project that is not archived leaves its archived
  subfolders out (they are under Archived), and an archived one counts all of its own (they are all archived). The
  same holds in `GET /api/clients`, with or without `?archived=1`, and in the `POST` / `PATCH` answers.
- Making a project inside an archived one, or moving one into it, is `409 project_archived` ("That project is
  archived. Unarchive it first."). A project already in it keeps its place through a rename.
- A name is unique in its folder whether or not the project with it is archived. When only an archived project has
  it, the `422 validation_failed` on `name` says "An archived project has this name. Unarchive it or pick another
  name." instead of "A project with this name is already in this folder."

### `POST /api/clients/{id}/archive` — `sessions:write` (since 2.0.0-ai)
No body → `200 {"data": <client>}`. Archives the project and every subproject in it, at one time. Already archived:
`200`, and nothing changes (each keeps its `archived_at`). Like `PATCH`: `404 client_not_found` for a project the
person did not make (another person's or another workspace's), `403 not_allowed` for a viewer.

### `POST /api/clients/{id}/unarchive` — `sessions:write` (since 2.0.0-ai)
No body → `200 {"data": <client>}`. Brings the project back with every subproject in it and every archived project
above it, so a project in the default list never sits inside an archived one. Not archived: `200`, and nothing
changes. The same `404` and `403` as archive.

### Filing rules (since v1.5)
A recording that ends without a project is filed by the first match: the caller is one of a project's contacts
(as since v1.4), then a `title` rule (the title contains the text, ignoring capitals; desktop titles come from the
meeting window), then an `app` rule (`source_app`); otherwise it stays in the Inbox. A rule never moves a recording
that is already in a project, and nothing files one for which a person picked none (`client_id: null` with `client_picked:
true`, since 2.0.0-dv).

- `GET /api/clients/{id}/rules` — `library:read` → `200 {"data": [{"id": 7, "kind": "title", "value": "Acme", "created_at": "…"}]}`.
- `POST /api/clients/{id}/rules` — `sessions:write`: `{"kind": "title" | "app" | "contact", "value": "Acme"}`
  (`contact` is a phone number or an email and adds a contact; `app` is a `source_app` wire value; ≤ 120
  characters) → `201 {"data": <rule>}`; the same rule again on the same project → `200` with the existing rule. The
  same kind and value on another project is `409 rule_exists` (with `client_id` and `client_name` of that project).
  A phone number is the same value with and without its country's code (since 2.0.0-cv).
  Within a kind the oldest rule wins.
- `DELETE /api/clients/{id}/rules/{rule}` — `sessions:write` → `204`; `404 rule_not_found`.

### Share links (since v1.5)
Share links can now be for a project too, and say who may open them.

- `POST /api/sessions/{id}/shares` and the new `POST /api/clients/{id}/shares` — `sessions:write` take, besides
  the v1.1 fields (`expires_in` 3600 | 86400 | 604800, `password`, `include_audio`, all still accepted), `audience`:
  `public` (anyone with the link, the default and what older apps get), `password` (anyone with the link and
  `password`, 6–100 characters; a `password` given without `audience` means `password` as in v1.1) or `people`
  (`people`: up to 20 emails; they open it signed in to the console with one of those emails), `allow_download`
  (`true`: audio and transcript files can be downloaded; `false` = read and listen only; when only the v1.1
  `include_audio` is sent it decides), `expires_at` (ISO, optional, instead of `expires_in`; neither = no expiry
  for the new fields, 24 h for a v1.1 body) and `view` (as before). The answer stays as in v1.1, not wrapped:
  `201 {ShareLink, "url": "https://…/s/…"}` (or `/p/…` for a project), `url` shown once.
- ShareLink gains `kind` (`session` | `project`), `client_id` (a project's link; `session_id` is then null),
  `audience`, `people` (the emails, only for `people`) and `allow_download`; the v1.1 fields stay (`has_password`
  is true for `password`, `include_audio` mirrors `allow_download`).
- `GET /api/shares` — `library:read`: every share of the workspace's recordings and projects, newest first
  (`?session_id=` or `?client_id=` to narrow) → `200 {"data": [ShareLink]}`; `GET /api/sessions/{id}/shares` and
  `DELETE /api/shares/{id}` work as before.
- Pages: `/s/{token}` (a recording, as before) and `/p/{token}` (a project: up to 500 of its recordings, newest
  first, each opening at `/p/{token}/{recording}` as `/s/…` would). With `allow_download`, `/s/{token}/download`
  gives a ZIP of the audio and the transcript (in the link's view). People-only links ask for the console sign-in
  first and let in only the listed emails (compared without capitals; members of the workspace are not let in
  unless listed). `GET /api/shares` returns the newest 1,000.
- **Who can open a project (since 2.0.0-bp):** `GET /api/clients/{id}/members` — `library:read`, one of your own
  projects (`404 client_not_found` otherwise) → `200 {"people": [{"name": "Ana" | null, "email": "ana@example.com",
  "avatar_url": null, "avatar_version": null, "avatar_color": 3, "ways": [{"via": "sent" | "link", "project": null |
  {"id": "01JB…", "name": "Acme"}}]}], "links": [ShareLink + "project"]}`. Everyone besides you who can open it, one
  row a person (by email, else name; a link's people have only `email`), with every way they have: sent to them, or
  named on a link, of this project (`project: null`) or of a project it sits in (a send holds its subfolders, and a
  project's link opens them too). `links` are the open links that open it, newest first, those of the projects it sits
  in included. The console's Members tab counts the same. A server before 2.0.0-bp answers `404 not_found`.

### What comes into a project by itself (since 2.0.0-dt)
A project's share link (`/p/{token}`) opens the recordings a person put into the project and its folders. A recording that
came in by itself is in its project like any other, and waits. **A link shows it only when it lies directly in the link's own
project and that project's maker said yes.** Else it is not in the link's list, and its page, its sound and its download answer
`404` there. What waits in a folder is never shown under a link of a project above, whatever yes stands anywhere: a link of that
folder can show it, or a person puts it there by hand. A share link of that one recording (`/s/{token}`) and what was sent to
a teammate are not concerned.

- **By itself:** the project an app files everything in (Custom words), a contact or a caller, a filing rule, a request
  link. **By hand:** a create or `finish` with `client_picked: true`; an import from a computer (`skip_duplicate`) that says
  nothing; an upload on the website with its project chosen; `PATCH /api/sessions/{id}` with `client_id`, also with the
  project it is in already, which confirms it; `move` of `POST /api/sessions/bulk`; a request message that is moved. Whatever
  does not say so counts as by itself. So an app never sends these requests without a press.
- `client_picked` (boolean, optional; `POST /api/sessions` and `POST /api/sessions/{id}/finish`, beside `client_id`): a person
  picked this project for this recording. Without `client_id` in the same request it says nothing. A `finish` with the
  same project and `true` confirms it; `false` takes nothing back that a person picked.
- **No project, picked (since 2.0.0-dv):** `client_id: null` with `client_picked: true` says that a person picked none. The recording
  leaves the project its captions may have put it into, and neither a contact who called nor a filing rule files it. The caller's
  name, number and language are stored as always. `client_id: null` alone takes it out too, but a contact or a rule may file it
  then.
- **The yes:** `PATCH /api/clients/{id}` `{"link_yes": true}`, and `false` takes it back: closed again at once. One yes, one
  project, all its own links, those made later too; it counts for what came before and what comes after. Nothing goes to
  folders or along with a move. `link_yes` stands on every project object. `POST /api/clients` does not take it (`422
  validation_failed`).
- `GET /api/clients/{id}/members` has `link_yes`, `link_waits` (how many recordings directly in the project wait, 0 with the yes: the
  number for the question) and `link_asks` (`true` while one waits, or a contact, a filing rule or an open request link of the
  project may bring one). An app asks when a project is chosen for everything while `link_yes` is `false` and a link of its own is
  open (one in `links` with `project: null`), and when a link of it is made. A yes that stands is shown as a switch that is on,
  as it counts for the new link too. It sends `link_yes` only for a press: another device may have changed it meanwhile. An older
  server has none of these fields: then nothing is asked.
- **From before:** recordings that say how they came (`filed_by` `contact` or `rule`, or a request link's) wait since the update.
  Those of a project an app files everything in cannot be told from picked ones and stay under the link.

### Sending to a teammate (since v1.5)
- `POST /api/sessions/{id}/send` and `POST /api/clients/{id}/send` — `sessions:write`: `{"to": ["ana@example.com"],
  "note": "for tomorrow"}` (up to 20 emails; `note` ≤ 500; throttled to 30 sends an hour per person) →
  `201 {"sent": 2}`, the number of different addresses asked. So that this route cannot be used to learn who has an account, an
  address with no confirmed account on this server answers the same and simply receives nothing; apps say so ("People
  without an account here will not receive it"). `recipient_not_found` is no longer answered.
- **What a sent project holds:** the recordings in it (and in its subfolders) when it was sent, while they stay there.
  A recording filed in it later is not sent until the project is sent again; its brief, notes and files stay current.
  Saving a copy keeps it whatever happens next.
- `GET /api/sent?session_id=…` or `?client_id=…` — `library:read`: what you sent of that recording or project, newest
  first: `{"data": [{"id": "01JD…", "kind": "session" | "project", "to": {"name": "Ana", "email": "…"}, "title": "Call
  with Omar", "note": "…", "sent_at": "…", "saved_at": null, "session_id": "01JC…" | null, "client_id": null | "01JB…"}]}`.
  Since 2.0.0-af, with neither: everything you sent in the workspace, newest first, at most 200 (Shared › By me; it
  was `422` before). `session_id` and `client_id` (since 2.0.0-af) name what was sent.
- `DELETE /api/sent/{id}` — `sessions:write`: **stop sharing** what you sent → `204`; it leaves the person's list and
  they can no longer open it. A copy they already saved stays theirs. Someone else's id is `404`.
- Removing a person from a workspace ends what was sent to them from that workspace (copies they saved stay theirs) and
  what they shared by link there. An account in its 7-day deletion grace serves no links until it cancels.
- `GET /api/shared-with-me` — `library:read`: `{"data": [{"id": "01JD…", "kind": "session" | "project", "from":
  {"name": "Hassam", "email": "…"}, "note": "…", "title": "Call with Omar", "sent_at": "…", "saved_at": null,
  "session": <library item, read-only> | null, "client": <client> | null}]}`. Received recordings are also in the
  `shared` smart folder (`GET /api/library?folder=shared`), not in the normal library sync. They can be played and
  read, not edited: `GET /api/sessions/{id}` (with `client`, `device` and `filed_by` null), `POST
  /api/sessions/{id}/opened`, `GET /api/transcripts/{id}`, `GET /api/transcripts/{id}/views` and the signed
  `playback_url` work; every edit, export and share route answers `404`. Since 2.0.0-dl `playback_url` is `null` for a
  recording of somebody else whose file is not proven to hold sound only (an imported video has its pictures, its place
  and its camera in it): it is read, not played.
- The recipient's activity gets `shared_with_you` ("Ana sent you Call with Omar", the note as its text);
  `session_id` is the sent recording (opened read-only), null for a project.
- `POST /api/shared-with-me/{id}/save` — `sessions:write`: copies it into your own workspace (a recording with its
  audio, final transcript and views; a project with its recordings) → `201 {"session_id": "…"}` or
  `{"client_id": "…"}`; the copy is yours and independent of the original. Since 2.0.0-dl a file that is not proven to
  hold sound only is not copied and takes no storage: the copy has the transcript, and `recordings` is empty. While such
  a recording has no finished transcript there is nothing of it to copy: a project's copy leaves it out, and
  `{"client_id": "…", "left_out": 2}` says how many were (0 when none; not in the answer for a recording). When that
  leaves nothing, for the recording itself and for a project that holds only such ones, `409 nothing_to_export`. A copy
  saved before keeps its file.
- `DELETE /api/shared-with-me/{id}` → `204` (takes it off your list; the sender's recording stays).

### Request links (since v1.5)
- `POST /api/request-links` — `sessions:write`: `{"title": "Send me your voice notes", "client_id": "01JB…" | null,
  "expires_at": "…", "max_files": 20, "max_mb": 100}` → `201 {"data": {"id", "url", "title", "client_id",
  "expires_at", "max_files", "max_mb", "received": 0, "revoked_at": null}}` (`url` shown once). `GET
  /api/request-links` lists them; `DELETE /api/request-links/{id}` revokes.
- `/r/{token}` is a public upload page (throttled, no account): audio and video (opus, ogg, mp3, m4a, aac, wav, mp4,
  webm) become recordings in the link's project or the Inbox, titled from the file name; with a project, PDF,
  DOCX, TXT and images (PNG, JPG, WebP) go to its Files. Other types, files over `max_mb` or more than `max_files`
  are refused with a plain message. The page's upload calls answer `413 too_large`, `422 too_many_files`, `422
  unsupported_type`, `409 upload_finished` and `403 storage_limit_reached`; types are checked by content (the
  console's upload set, so also FLAC, AMR and OGA). `max_files` counts files in progress and finished; `received`
  counts finished ones.

### Request messages (since 2.0.0-cc)
Behind the interface flag `request_messages`. A request link's page (`/r/{token}`) becomes a message page: the sender
writes a message (rich text), records voice notes, adds screenshots and files, and sends them together. Each send is
one **submission**, which the link's maker sees as one item. Everything in "Request links" above still holds.

**The flag.** `ui_flags` (`GET /api/config`, `GET` and `PUT /api/account/ui`) gains `request_messages`: off (the
admin's lists) or everyone, like the v2.1 flags, and off until the admin turns it on. It is decided for the link's
maker. While it is off for them, `/r/{token}` is the files page of "Request links", `POST /r/{token}/submissions` and
every owner call below answer `404 not_found`, and the link settings below are kept but change nothing. The apps
show the settings and Submissions only while it is `true`.

**Link settings.** Request link objects (`POST /api/request-links`, `GET /api/request-links`) gain:
- `message_max_chars` (1000 to 50000, default 20000): the most characters a message may have.
- `voice_note_max_minutes` (1 to 60, default 30): the longest voice note.
- `name_required` and `email_required` (default `false`): the sender must give a name, an email address.
- `submissions` (read only): how many submissions the link received.

`POST /api/request-links` takes the first four; a value out of range is `422 validation_failed` with
`errors.<field>`. `PATCH /api/request-links/{id}` — `sessions:write`: any of the four → `200 {"data": <link>}`;
`404 not_found` for a link that is not the caller's.

**The message.** The page sends the message as HTML. The server never trusts it: it cleans it with an allow-list
(symfony/html-sanitizer) and stores only the cleaned HTML and a plain-text copy.
- Elements kept: `p`, `br`, `strong`, `b`, `em`, `i`, `u`, `s`, `h2`, `h3`, `ul`, `ol`, `li`, `blockquote`, `a`,
  `span`, `table`, `thead`, `tbody`, `tr`, `th`, `td`. `script`, `style`, `iframe`, `object`, `embed`, `svg`, `math`,
  `img`, `picture`, `video`, `audio`, `form`, `template` and `noscript` go with everything inside them; any other
  element goes and keeps its text.
- Attributes kept: `href` on `a`, only `http:`, `https:` and `mailto:` addresses (a link to anything else keeps its
  words and loses the link), with `rel="noopener nofollow"` and `target="_blank"` set by the server; `data-size` on
  `span` (`small` | `large`); `data-color` on `span` (`gray` | `red` | `amber` | `green` | `blue` | `purple`); `dir`
  on `p`, `h2`, `h3`, `li`, `blockquote`, `td` and `th` (`auto` | `ltr` | `rtl`); `colspan` and `rowspan` on `td` and
  `th` (1 to 20). Every other attribute goes: `style`, `class`, `id`, `on…`, `src`, `srcset`, other `data-…`.
- A list, table or quote whose first letter reads right to left (Urdu, Arabic, Hebrew) comes with `dir="rtl"`, also on
  `ul`, `ol` and `table`, and so do its items, its cells and its paragraphs with such letters. The server sets it: a
  browser's `auto` looks past parts with a `dir` of their own, so numbers and columns would stand on the left.
- The plain-text copy has one line per paragraph, heading, list item (`- ` or `1. `), quote line and table row (cells
  separated by a tab), and a link as `words (address)` when its words are not its address. Ask, AI notes, Copy for
  AI, search, the bell and the email read this copy, never the HTML.
- Length: at most the link's `message_max_chars` characters, else `422 message_too_long` with `limit` and `length`.
  The count is the Unicode code points of the text, plus one for each break between blocks (paragraphs, headings,
  list items, quoted paragraphs, table rows), one for each `br` and one between two cells of a row; an empty
  paragraph adds one break, nested list items count as flat ones, and list markers, indents and link addresses do
  not count. Blank lines at the start and the end do not count. The server may count a little less than that (a run
  of spaces as one, several blank lines in a row as one), never more, so a page that counts this way is never
  refused for a message its counter allowed.
- The HTML sent is at most 1 MB, 5,000 elements (a stray `</p>` or `</br>` makes one, as in a browser) and 10,000
  tags of any kind (comments included), else `422 message_too_long` too, before anything is read.
- Cleaned, the message is at most 1 MB, 10,000 elements (counted the same way) and 20,000 tags, else
  `422 message_too_long` too, with `limit` (since 2.0.0-cl). Cleaning can make HTML larger than it was sent (each
  paragraph's end tag, a table's body and row for a cell), and every view cleans the stored message again.

**Sending (the public page, no account).** While the flag is on for the link's maker, a send starts with a send
token; the page then uploads each file with the calls of "Request links" (`POST /r/{token}/files`, its chunks,
`complete`; resumed as before) and sends the submission. Every call under `/r/{token}/files` and `POST
/r/{token}/submissions` carries the token in a `Send-Token` header; a missing or unknown one, one of another link or
one older than 24 hours is `403 send_token_invalid` ("Open the page again to send."). An upload belongs to its send.
Once its send made its submission, a file call on it is `409 already_sent` ("Send more" starts a new send).
- `POST /r/{token}/sends` — throttled (the request page's limiter, and since 2.0.0-cn 10 an hour for one link from one
  network and 60 an hour for one network over all links; a network is an IPv4 address, or an IPv6 address's /64):
  `{"turnstile": "…" | null}` → `201 {"data": {"send_token": "…", "expires_at": "…"}}`. `turnstile` is required
  while the server's Turnstile keys are set (`422 turnstile_failed`), so no file comes in before the check. "Send
  more" starts a new send.
- `POST /r/{token}/files` takes an optional `part`: `voice_note` or `screenshot` (without it, sound and video are a
  `recording` and anything else a `file`). A screenshot is a PNG, JPEG or WebP image. While the flag is on for the
  link's maker, documents and images are taken without a project too. `max_files` stays the link's total over all its
  submissions (finished files and files still coming), as before. One send starts at most `max_files` uploads, refused
  ones included (`422 too_many_files`, "Open the page again to send more."), so a refused voice note keeps its place.
- `complete` of a file over 20 MB answers `200 {"status": "assembling"}`: the server puts it together and checks it in
  the queue. Call `complete` again (the page waits 2 seconds, growing to 15) until it answers `{"status": "ready"}`, or
  refuses the file with the code it would have answered at once (`422 voice_note_too_long`, `507 storage_full` …;
  `422 upload_not_finished` when it could not be finished: send it again). A file being finished still counts among
  the link's files and in the maker's storage.
- Voice notes: the server reads every voice note's length itself at `complete` (ffmpeg, local files only). One longer
  than the link's `voice_note_max_minutes` (5 seconds of slack) is `422 voice_note_too_long` with `limit_minutes`;
  one it cannot read is `422 voice_unreadable`. An optional `duration_ms` on `POST /r/{token}/files` only lets the
  server refuse a note that says it is too long at once; it is never believed otherwise. While the server cannot read
  voice notes (no ffmpeg), the page offers none.
- Nothing is filed before its submission is sent: sound, video, documents and images are checked and kept on their
  upload, and an upload not sent within 24 hours is erased, as an abandoned upload is (one still coming is erased once
  its send token ends). Once sent, sound and video
  become recordings, transcribed like any recording (language Auto, or the project's).
- `POST /r/{token}/submissions` — throttled (the request page's limiter, 100 a day per link, and since 2.0.0-cn the same
  10 and 60 an hour as `sends`, counted apart from them; `429 rate_limited` with `Retry-After`). A message refused for
  its form or for want of room, and one sent again, is not counted; a wrong send token or anti-bot answer is. Past 60
  of those uncounted calls an hour a network waits too:
  ```json
  {"message_html": "<p>Here are the <strong>invoices</strong>.</p>", "sender_name": "Ahmed" | null,
   "sender_email": "ahmed@example.com" | null, "upload_ids": ["01JF…"]}
  ```
  → `201 {"data": {"id": "01JG…", "files": 3, "voice_notes": 1, "owner_name": "Hassam"}}`. `files` counts every
  upload sent (voice notes and screenshots too); `owner_name` is the maker's name as their account shows it, for
  "Sent. Hassam has your message and 3 files."
  - `sender_name` is at most 120 characters and `sender_email` a valid address of at most 255 (`422
    validation_failed` with `errors.sender_name` or `errors.sender_email`); each is required when the link says so
    ("Add your name." / "Add your email address.").
  - `upload_ids` are finished uploads (`status` `ready`) of this send. Any other is `422 uploads_not_ready` with
    `upload_ids` (the ones that are not).
  - No text and no uploads is `422 empty_submission`.
  - A send makes one submission. Sent again with the same `upload_ids` (a retry after a dropped connection), it gets
    the first answer with `200`; anything else on that send is `409 already_sent`.
  - Storage: a file the maker's storage cannot hold is refused at `POST /r/{token}/files` (`507 storage_full`, "This
    link cannot take more files right now."), as before. A file still coming holds room only as its chunks come, so
    a chunk that no longer fits is refused the same way, and a finished file is kept at `complete` only if it still
    fits (else it is refused). A message needs room too: the words of the messages kept, as stored, count against
    the maker's storage, and one that does not fit is `507 storage_full` ("This link cannot take messages right now.").

**Where the parts go.** With a project: voice notes and other sound and video go to its Recordings; the message (a
text file named from the sender, holding the plain-text copy), screenshots and documents go to its Files, read like
any file, so Ask, AI notes, the brief and Copy for AI read them. Without a project (or once its project is gone):
recordings go to the Inbox, and the message, screenshots and documents stay with the submission, in the Library's
Submissions. Every part counts in the maker's storage. Each part is filed once, where the submission is as it is
filed (a move meanwhile is followed); a part its maker moved back to the submission stays there, and filing a part
needs no new room (its bytes are counted already). What was sent is deleted only as a part or with its submission
(since 2.0.0-cr): a screenshot or document deleted from the project's Files, or with its project, goes back to its
submission (`client_id` and `file_id` `null`), and deleting the message's text file leaves the message. Neither is filed
again by itself; a move of that part files it.

The sender's name, email and file names are a stranger's words. In file names (the message's text file, the ZIP and
its entries) only a safe name is used: no `/`, `\`, control or direction characters, at most 100 characters, and a
ZIP entry never leaves its folder. The bell, the email's subject and its excerpt show them as plain text, with web
addresses not made into links.

**A submission** (the owner's calls below):
```json
{"id": "01JG…", "request_link_id": "01JA…", "request_link_title": "Send me your files", "client_id": "01JB…" | null,
 "sender": {"name": "Ahmed" | null, "email": "ahmed@example.com" | null},
 "message_html": "<p>Here are the <strong>invoices</strong>.</p>", "message_text": "Here are the invoices.",
 "message_cut": false, "message_chars": 22, "counts": {"voice_notes": 1, "recordings": 0, "screenshots": 2, "files": 1},
 "parts": [{"id": "01JF…", "kind": "voice_note", "name": "Voice note 1", "mime": "audio/webm", "size_bytes": 81234,
            "client_id": "01JB…" | null, "session_id": "01JH…" | null, "file_id": null, "removed_at": null}],
 "created_at": "…"}
```
A part's `kind` is `message` | `voice_note` | `recording` | `screenshot` | `file`; the message is the part with the
id `message` (first, when there is one), the others carry their upload's id, in the order they were sent. `session_id` is the recording (voice
notes and recordings), `file_id` the project file (the message, screenshots and documents while they are in a
project), `client_id` where the part is now (`null`: the Inbox for a recording, the submission for the rest), and
`removed_at` when it was taken out to Trash. `counts` leaves out removed parts. Only the link's maker sees and
changes its submissions; anyone else's is `404 not_found`.

- `GET /api/request-submissions?client_id=&request_link_id=&cursor=` — `library:read` → `200 {"data": [<submission>],
  "next_cursor": "…" | null}`, newest first, 30 a page. `client_id` is a project (its submissions) or `none` (the
  Library's Submissions: no project); without it, all of them. `422 invalid_cursor`. A list carries about 1 MB of
  messages, and at most 0.3 MB of one (since 2.0.0-cn): a message past that has `message_cut` `true`, `message_html`
  `null` and only its first 1,000 characters in `message_text` (then `…`); `message_chars` stays the whole message's.
  An app shows those words and gets the whole message with the next call when it is opened or copied.
- `GET /api/request-submissions/{id}` — `library:read` → `200 {"data": <submission>}`, its message always whole
  (`message_cut` `false`).
- `POST /api/request-submissions/{id}/move` — `sessions:write`: `{"client_id": "01JB…" | null, "part_ids":
  ["01JF…"]}`. `client_id` is one of the caller's own projects in the link's workspace (anything else is `404
  client_not_found`; an archived one `409 project_archived`, as for recordings). Without `part_ids` the whole submission moves (its `client_id` and every part that is where it is);
  with them only those parts move, and the submission stays. Recordings change project (`filed_by` `user`); the
  message, screenshots and documents move to that project's Files (each keeps its `file_id`), or back to the
  submission (`null`). A whole move leaves parts in Trash and parts moved elsewhere where they are; a recording still
  being filed lands where the submission is. → `200 {"data": <submission>}`; `404 client_not_found`, `404 not_found`
  (a part not in this submission), `409 part_removed` (a part in Trash: restore it first); when any part is refused,
  nothing moves.
- `DELETE /api/request-submissions/{id}/parts/{part}` — `sessions:write`: takes one part out to Trash for 7 days. A
  recording goes as `DELETE /api/sessions/{id}` sends it (and comes back with `POST /api/sessions/{id}/restore`); the
  message, a screenshot or a document leaves the project's Files and stays with the submission, marked `removed_at`,
  and is erased after 7 days. → `200 {"data": <submission>}`.
- `POST /api/request-submissions/{id}/parts/{part}/restore` — `sessions:write`: a removed part back where the
  submission is (a recording through its own restore). `200 {"data": <submission>}`; a part not removed is `200`
  unchanged; after 7 days `410 restore_expired`.
- `DELETE /api/request-submissions/{id}` — `sessions:write`: deletes the submission. Its recordings go to Trash (7
  days, each restored as any recording); its message, screenshots and documents are erased at once. Parts moved to
  another project than the submission's stay there and leave the submission. `204`.
- `GET /api/request-submissions/{id}/zip` — `library:read` → `200 application/zip`, sent as it is made, named
  `<sender's name, or "Submission"> <YYYY-MM-DD>.zip`: `message.html` (the cleaned message in a plain page),
  `message.txt`, and the originals in `voice-notes/`, `recordings/`, `screenshots/` and `files/`. Removed parts and
  audio in Trash or erased are left out. A part the server cannot read is left out too, and `not-included.txt` in the
  ZIP names it (since 2.0.0-co). More than 2 GB of parts is `413 too_large`. One ZIP at a time for each person (since
  2.0.0-cl): another asked for while one is being made is `429 rate_limited` with `Retry-After: 30`; a `HEAD` request
  takes no turn and reads sizes only. A ZIP is sent for at most an hour (since 2.0.0-co); a download slower than that
  breaks off.
- Copy the message: from `message_text` (or `message_html`), of the submission by itself when `message_cut` is `true`;
  there is no call for it.
- Library items (`GET /api/library`, `GET /api/sessions/{id}`) and a project's `files` (`GET /api/clients/{id}/workspace`)
  gain `request_submission_id` (string or `null`). `GET /api/library/views` `folders` gains `submissions`: the
  submissions with no project.

**In the web console.** A project's Submissions tab and the Library's Submissions show the maker's submissions as the
apps do, with the same calls behind them: Move (the whole submission or one part, to one of the maker's projects that
is not archived, or to none), Remove a part to Trash and Restore it, Delete the submission (the full console only;
the small console reads), Copy message (`message_text`) and Download all. Download all is
`GET /admin-export/submissions/{id}/zip` behind the console's session (since 2.0.0-cm): the same ZIP as
`GET /api/request-submissions/{id}/zip`, the same one ZIP at a time for each person (a `HEAD` request takes no turn).
A ZIP asked for while one is being made, or one too large, does not download: the browser goes back to the
submission's list, which tells why. Someone else's submission, or any while the flag is off, is `404`. The page shows
at most 60 submissions at once and cuts long messages as the list above does, with Show more for the whole of one.

**The bell and the email.** One Activity item per submission, kind `request_received`, for the link's maker. Its
title says what came: "New message and 3 files from Ahmed", "New message from Ahmed" or "3 files from Ahmed" ("from
someone" without a name); its body is the project's name, else the link's title. Activity items gain
`request_submission_id` (`null` for other kinds); `session_id` is `null` on this kind. The maker also gets one email
per submission, in the Sharing emails (Settings › Emails), with the first 300 characters of the plain-text copy and
an Open link, never the HTML; at most 10 an hour per link (later submissions in that hour ring the bell only).

### Links in the apps (since v1.5)
`/.well-known/assetlinks.json` lets Android open `/s/…`, `/p/…` and `/r/…` links of this server in the phone app
when it is installed; the desktop app registers `echoledger://open?link=<url>` and the share page offers "Open in
EchoLedger". Without the app the web page opens as before.

`GET /api/links/resolve?url=<a /s/, /p/ (also /p/{token}/{recording}) or /r/ link of this server>` — `library:read`: what the link is for the
caller, so the app can open it in place: `200 {"kind": "session", "session_id": "…"}` (a recording in the caller's
own library), `{"kind": "project", "client_id": "…"}` (one of the caller's projects), `{"kind": "shared",
"shared_id": "…"}` (something a teammate sent the caller, a recording or a project: its item in Shared with me) or
`{"kind": "request", "request_link_id": "…"}` (one of the caller's request links). Anything else — someone else's link, revoked, expired, unknown — is `404 not_found`, and the app opens the
web page instead. The token is checked like the page checks it; nothing about other workspaces is told.

### Screen moments (since v1.5)
During a meeting the desktop app keeps what was on the shared screen at each moment ("screen moments"), linked to the
recording's timeline, so the transcript and an AI reading it know what "this page" or "click here" meant. Screens
are stored encrypted like recordings, go with the recording (retention, the undo bin, delete) and are never public
unless a share link of the recording allows downloads.

- `POST /api/sessions/{id}/screens` — `sessions:write`, throttled (uploads limiter): multipart with `image` (WebP,
  PNG or JPEG, at most 3 MB; checked by content), `at_ms` (the moment in the recording, 0 or more), `width`,
  `height`, `trigger` (`change` = the picture changed and settled, `words` = someone said "this page", "click
  here", "yeh dekhein" …, `manual` = the person pressed the button) and `sha256` (of the image; the same image twice
  for one recording is `200` with the existing screen, not a copy). → `201 {"data": <screen>}`. At most 400 screens
  per recording (`409 screen_limit_reached` since 2.0.0-aj, for that screen only; `too_many_screens` before); a
  recording in the undo bin is `404 session_not_found`. `at_ms` may be at most the recording's length (else its
  audio's, else the time since it started) plus 60 s; `width` and `height` are 1 to 16384; a picture over 25
  megapixels is refused (`422`). The server needs PHP's GD with WebP and an upload limit of at least 4 MB
  (web/DEPLOY.md). Since 2.0.0-ak (MOM-01c) an optional `ocr_text`: the text the device read on the picture (Apple
  Vision, Windows OCR), at most 20000 characters (`422` past it), kept without control characters (line breaks and
  tabs stay) or bidi embeddings, overrides and isolates, trimmed to 4000, and searchable at once. When the server reads
  the picture itself (Describe screens) its text replaces the device's (it reads Urdu, which device OCR does not); the
  device's stays when the server's reading has no text or Describe screens is off. Since 2.1 (AIX-01) an optional `app`
  and `window_title`: the app and window the screen was taken from (one line each, at most 80 and 255 characters
  kept), shown in For AI exports. The desktop app sends them where it knows them: the meeting's app, and the meeting
  window's title when that window was captured (a whole screen has no title); never for an app on the excluded list.
- A screen: `{"id": "01JE…", "index": 7, "at_ms": 872000, "width": 1920, "height": 1080, "trigger": "change",
  "ocr_text": "Invoice #2041 …" | null, "description": "The client's invoice page with the Pay button" | null,
  "image_url": "…", "thumb_url": "…", "created_at": "…"}`. `index` numbers the screens of the recording in time
  order from 1 ("Screen 7"). `image_url` and `thumb_url` are signed links valid for 10 minutes for a phone (30 for a desktop app, and for all before 2.0.0-br; thumbnails are 480 px
  wide), on the web route `/screen-media/{screen}/image|thumb` (like `/s/` links, not under `/api/`): fetch them with no
  token; they start no session and set no cookie. The picture keeps the type it was sent in (WebP, PNG or JPEG).
- `GET /api/sessions/{id}/screens` — `library:read` → `200 {"data": [<screen>]}` in time order;
  `DELETE /api/sessions/{id}/screens/{screen}` — `sessions:write` → `204` (the others keep their numbers until the
  list is read again, then they are renumbered).
- Text and a one-line description per screen (`ocr_text`, `description`) are made on the server with Claude Haiku
  5.5 when Settings → Screen moments → "Describe screens" is on (the default); they make screens searchable
  (`GET /api/search` also finds screen text) and are billed to the workspace's AI usage. Off: both stay `null`.
  A screen hit in `GET /api/search` has the line-hit shape plus `"kind": "screen"` and `screen_id`: `speaker`
  "Screen 7", `start_ms` = `end_ms` = `at_ms`, `segment_index` = minus the screen number, `transcript_id` the
  recording's final (else live) transcript, so apps that only know line hits open the recording at that moment.
- A recording a teammate sent: its screens can be listed and seen like its transcript, never sent or deleted, and
  its meeting pack is `404` (as every export of a sent recording).
- `GET /api/clients/{id}/screens?include_subfolders=0|1&cursor=` — `library:read` → `200 {"data": [<screen> +
  "session_id", "session_title", "session_started_at"], "next_cursor": "…" | null}`: the project's Screens tab, newest
  recording first and each recording's screens in time order, 60 per page.
- Library items and `GET /api/sessions/{id}` gain `screen_count`.
- Projects (client objects) gain `screens` (bool, default `true`): `false` = the desktop does not capture screens for
  meetings filed under that project. `PATCH /api/clients/{id}` accepts it.

### Meeting assets (since 2.0.0-e, v1.8 P4)
- Every screen (`POST /sessions/{id}/screens`, `GET /sessions/{id}/screens`, project screens) gains `file_name` (e.g.
  `S07_14-32_invoice-page.webp`: `S<number, at least 2 digits>_<mm-ss or h-mm-ss>_<slug of the description, up to 40
  characters, or "screen">.<ext>`, its name in the ZIP's `screens/` folder) and `said` (the transcript lines within 15 s
  of the screen as `Speaker: text`, one per line, at most 600 characters ending in `…` when cut; the final transcript
  when there is one, else the latest live one; `null` without a transcript).
- Near-duplicates: a picture that matches the previous or next screen of the same recording (same claimed size, within
  5 minutes, at most 2 pixels differing by more than 12 shades of grey at 640 px) is that screen: `200` with the
  existing screen, as for a byte-identical picture. A picture not the size it claims, above 25 MP or longer than 4 to 1
  is never compared and is kept as its own screen.
- `503 server_busy` (since 2.0.0-f): `POST /sessions/{id}/screens` and `POST /upgrade-requests/{id}/proofs` when the
  server is already decoding as many pictures as it allows. Nothing is kept; `Retry-After: 5`. Apps send the same picture
  again later; it is not a failure of the picture.
- At most 400 screens a recording (`409 screen_limit_reached`, "This recording already keeps 400 screens."). Before
  2.0.0-aj also at most 120 in any hour of it, and both answered `409 too_many_screens`. Thumbnails are 320 px wide WebP
  from v1.8 (480 before; payment receipts stay 480).
- `GET /sessions/{id}/pack?format=html|zip|text`. `text`: a plain-text file for an AI (a one-line note, the title and
  facts, then `[mm:ss] Speaker: text` lines with `[Screen N at mm:ss — description]` lines in time order). `zip`: the
  pictures in `screens/` (was `images/`) under their `file_name`, a `screens.md` table (`# | Time | File | Description |
  What was said`), and in `transcript.md` each screen as `**[Screen N at t — description]**` followed by its image.
  `html`: parts of about 100 printed pages; `part` (from 1, default 1) picks one, out of range `404`; every answer has
  `X-Pack-Part` and `X-Pack-Parts`; a file with more parts is named `… (part k of n).html`.
- Labels everywhere (pack, ZIP, text, connector): `Screen N at t — description`, or `Screen N at t` without one.

### Meeting pack (since v1.5)
- `GET /api/sessions/{id}/pack?format=html|zip&view=roman|english|urdu|arabic|original&include_audio=0|1` — `library:read`:
  - `html`: one self-contained page, ready to print: a title page (title, date, length, people, project), then the
    transcript in the view, each screen placed at its moment with the label "[Screen 7 at 14:32]" (images embedded,
    print CSS, Urdu in Noto Nastaliq right to left). The apps make the **PDF** from it the way transcript PDFs are
    made today (the print dialog's "Save as PDF"), so Urdu letters are shaped correctly; Claude and ChatGPT read PDF
    pages as text and images.
  - `zip`: `transcript.md` (the same order, each screen as a Markdown image titled "Screen 7 at 14:32" that points to
    `images/screen-07.webp` (`.png` or `.jpg` for a screen sent in that type; three digits past 99 screens), with its
    description), the `images/` folder, and with `include_audio=1` the recording's audio, stored uncompressed in the
    ZIP. Past 20 MB of pictures the `html` pack embeds every screen's 480 px thumbnail instead.
  - `409 nothing_to_export` without a finished transcript. Names like `GET /api/transcripts/{id}/export`.
- "Copy for AI" (in the apps) puts `[Screen N at mm:ss: <description>]` lines between the transcript lines at the
  screens' moments; the apps build it from `GET /api/sessions/{id}/screens`.

### `GET /api/search` — `library:read`, throttled (60/min/device) (since v1.1)
Searches titles and transcript text (final and live) of every device. Query: `q` (2–200 characters; every word
must match, `"quoted phrases"` stay together, case does not matter), and the optional filters `client_id`,
`source_app`, `source_device`, `from` / `to` (`YYYY-MM-DD`, by start date), `tag`, `bookmarked=1`, `status`, plus
`limit` (1–50, default 20) and `page` (1-based). Newest first.

```json
{"data": [{"session": {LibraryItem},
           "hits": [{"transcript_id": "01J…", "kind": "final", "segment_index": 12, "start_ms": 65000, "end_ms": 69000,
                     "speaker": "Client", "snippet": "…the invoice is due on Friday.", "highlights": [[5, 7]]}],
           "hit_count": 4}],
 "next_page": 2, "engine": "fulltext"}
```
- `hits` lists at most 3 matching segments (a title-only match has none); `hit_count` counts them all. The live
  captions are not counted again when the final transcript has the same line.
- `highlights` are `[start, length]` character ranges inside `snippet` (not HTML); `snippet` is at most 160
  characters with `…` where the text was cut. Jump to the moment with `start_ms`.
- `engine` is `fulltext` (MySQL / MariaDB FULLTEXT index) or `like` (short words, other databases, or when the index
  finds nothing).

### `GET /api/sessions/{id}` — `library:read`
Library item fields plus `"recordings": [{"id","role","mime","size_bytes","duration_ms","status"}]`,
`"transcripts": [{"id","kind","provider","status","language","error","error_code"}]` (`error`/`error_code` since
v1.1, `null` unless `failed`; since v1.5 also `backup_engine`, `backup_reason`, `retry_at` and `retry_reason`, as in
`GET /api/transcripts/{id}`), `"markers"` and `"pauses"` (since v1.1, shapes as above), `"speaker_names"`
(since v1.1, see "Editing transcripts") and `"playback_url"`
(temporary signed URL, 10 min for a phone since 2.0.0-br, 30 for a desktop app and before; past it `403`: fetch the session again for a fresh one).

### `GET /api/transcripts/{id}` — `library:read`
`200 {"id","session_id","kind","provider","status","language","model","text","segments":[Segment],"error","error_code","created_at","completed_at","edited_at"}`
- `model` (since v1.1) is the model the engine reports it used (for example `universal-2`), or `null`.
- `kind` `alternate` (since v1.1) is a second engine's version made from the console for comparison; the library
  always points at the `final` one.
- `edited_at` (since v1.1) is set while the text differs from the provider's original.
- `error` / `error_code` are `null` unless `status` is `failed` (`error_code` since v1.1; values in the
  enumeration table). A transcript that is `pending`, `submitted` or `processing` has no text yet: clients show
  "Transcribing…", never "no speech".
- **Since v1.5:** `backup_engine` (bool), `backup_reason` (`waited`, `rejected` or `null`), `retry_at` (ISO 8601 or
  `null`) and `retry_reason` (`rate_limited`, `unavailable` or `null`). Urdu or mixed speech (a recording whose
  language is Urdu, or not chosen) never falls back to a weaker engine for a passing problem: when its engine is rate
  limited (HTTP 429, or the provider says rate limit or quota) or down (a 5xx, unreachable, timed out, interrupted),
  the final transcript stays `pending`, the session `processing`, and the same engine is tried again after 2, 4, 8,
  16 and then every 30 minutes (or when the provider's `Retry-After` says), for up to 6 hours after the first failure
  (console: Settings → Engine per language, "Urdu waits for its best engine up to N hours"). Meanwhile `retry_at`
  says when and `retry_reason` why, and no `transcript_failed` activity is posted. After the wait the next engine of
  the routing table writes it, with `backup_engine: true` and `backup_reason: "waited"`; an engine that refuses the
  recording hands it on at once (`"rejected"`). Apps show "Backup engine — Re-transcribe?";
  `POST /api/sessions/{id}/retranscribe` with the same language tries the preferred engine again. A finished
  transcript has `retry_at` `null`. English, Arabic and the other languages still go to the next engine at once
  (`backup_engine` stays `false`). An engine that names a time when it has room again is waited for only up to 15 minutes,
  or for Urdu and mixed speech up to those hours; when it names a later one, the next engine of the routing table that is
  free writes the recording at once, and only when none is does it wait for that time. The four fields are also on the transcripts of `GET /api/sessions/{id}` and on
  every response that returns a transcript (`PATCH /api/transcripts/{id}`, replace, restore, suggestions,
  `POST /api/sessions/{id}/transcripts`). Older servers send none of them: read a missing field as `false` / `null`.

### Editing transcripts (since v1.1)
Only `completed` transcripts can be edited (`409 transcript_not_ready` otherwise). Timings never change: an edited
segment keeps `start_ms` / `end_ms` and loses its `words` (their timings no longer match). The first edit keeps the
provider's text as the `original` revision; every change adds a revision (the newest 50 are kept besides the
original). Each change bumps the session's `updated_at`, so other devices sync it.

Since 2.0.0-do an edit (but see `PATCH` for older Android apps), a suggested fix, Find and replace and Restore are only for the
version that the recording shows now: its final transcript, or its live captions while that one has no words yet. When an Improve
replaced the one in the address, another version was chosen or the final words have come, they answer `409 transcript_replaced`
with `{"code", "message", "transcript": {…}}`, the transcript the recording shows now, and nothing is saved. `message` says it to
the person.

Speaker names are per session, keyed by the speaker label used in the segments (`"Me"`, `"Client"`,
`"Speaker B"`…). Clients show `speaker_names[segment.speaker] ?? segment.speaker`. They are the names that somebody gave in
this session, and for `"Client"` the caller's own name when the call says who it is. Of the names remembered for its client
only the one for `"Me"` is there by itself (since 2.0.0-ds; not in an imported file, a file from a request link or a teammate's
copy: anybody can speak on their tracks): which voice is "Speaker 1" each recording counts for itself, and `"Client"` is whoever
calls. Since 2.0.0-dq the voices that an engine counted (every label but `"Me"` and `"Client"`) have their names in each version of the text: when
another version becomes the recording's transcript, `speaker_names` has those that were given in it, or none.

### `PATCH /api/transcripts/{id}` — `sessions:write` (since v1.1)
`{"edits": [{"index": 0, "text": "Corrected text"}]}` (1–2000 edits, text 1–5000 characters after trimming;
whitespace runs collapse) → `200` transcript. `422 segment_not_found` for an index that does not exist,
`422 segment_empty` for an empty text. Unchanged text saves nothing.

- **Since 2.0.0-dk** an edit may carry `was`, the words that stood in that line in front of the person when they began to
  change it: `{"edits": [{"index": 0, "text": "Corrected text", "was": "The words the person saw"}]}` (up to 100,000
  characters, since an engine's line can be longer than an edit). When others stand there by now, nothing of the whole
  request is saved:
  - `409 transcript_replaced`: an Improve replaced this transcript, or an earlier version was chosen, so the recording shows
    another one. This one is looked for first, and since 2.0.0-do also without `was`, except from Android: the apps up to
    2.4.0 send none, and their edit is saved in the transcript of the address, as before.
  - `409 line_changed`: the line says something else (another device, Find and replace, Restore, a suggested fix). Spaces and
    line breaks never count, nor do direction marks at the ends of a line, a Show as view, or what a second engine found out
    about the words. A line that says `text` already is no clash.

  Both answer `{"code", "message", "index": 0, "transcript": {…}}`: the first of the request's edits that clashes (for
  `transcript_replaced` that is the first of all), and the transcript the recording shows now, with the fields of a `200`
  (for `transcript_replaced` its `id` is not the one in the address). To save the same words all the same, when the person
  asks for it, send them again with the newer words as `was`: a change in between is found again. Without `was` (or with
  `null` or an empty one, unless the line is empty) no newer words are looked for: the edit goes over them, as before.
  `409 transcript_not_ready`, `422 segment_not_found` and `422 segment_empty` come first.
- **Since v1.4:** for a recording filed under a client the answer also carries top-level `"learn": [{"from": "la
  ravel", "to": "Laravel", "client_id": "01JB…", "client_name": "Acme"}]`: the words the edit changed (1–4 words, not
  just punctuation, at most 3, none the client already has a rule for, and since 2.0.0-cs none that changes a number, an
  amount, a percent, a date or a time). Apps ask "Always write *la ravel* as
  *Laravel* for Acme?" and, on yes, send `POST /api/vocabulary/replacements` with that `client_id`. Empty for other
  recordings.

### `POST /api/transcripts/{id}/suggestions/{suggestion}` — `sessions:write` (since v1.4)
**Suggested fixes.** After a client's call notes are written, Claude compares the transcript with the client's
vocabulary (keyterms, contacts, the people and terms of its brief) and flags likely mishearings. A transcript lists
the open ones as `"suggestions": [{"id": 0, "index": 1, "from": "la ravel", "to": "Laravel", "reason": "framework",
"status": "open"}]` (`index` = the segment). Nothing changes until a person decides: `{"accept": true}` replaces the
words in that segment (an edit, with a revision); `{"accept": false}` dismisses it. `200` transcript;
`404 suggestion_not_found` when it is unknown or already decided, and since 2.0.0-dm when it cannot be made any more because
its words are gone from the line: nothing changes then, and it is not listed any more. Each version counts its own from 0: for
one that the recording does not show any more the answer is `409 transcript_replaced` (above), whatever the number.

### `POST /api/transcripts/{id}/replace` — `sessions:write` (since v1.1)
`{"find": "acme", "replace": "Acme Ltd", "match_case": false, "whole_word": false}` → `200 {"replaced": 3,
"transcript": {…}}`. The search is literal (no patterns) and Unicode-aware; `replaced: 0` saves nothing. A line may be longer
than the 5000 characters of an edit (an engine writes them so), and since 2.0.0-dm it keeps all its words. Replaced words make
no line longer than 100,000 characters and all lines of a transcript together no longer than 1,000,000 (or than they are): a
line that would get too long stays as it is and is not in `replaced`. `left` is then the number of such lines; without one the
field is not there. When the words stand only in such lines, nothing is saved: `422 validation_failed`, with a `message` to
show. The text replacements of the vocabulary keep the same bounds. `409 transcript_replaced` as above.

### `POST /api/transcripts/{id}/restore` — `sessions:write` (since v1.1)
Puts the provider's original text back (`edited_at` becomes `null`) and records a `restore` revision. A transcript
that was never edited is returned unchanged. `409 transcript_replaced` as above.

### `GET /api/transcripts/{id}/revisions` — `library:read` (since v1.1)
`200 {"data": [{"id","source","author","created_at"}]}`, newest first; `source` is `original`, `edit`, `replace` or
`restore`; `author` is the device or console user that made the change.

### `PUT /api/sessions/{id}/speakers` — `sessions:write` (since v1.1)
`{"names": {"Client": "Jane (Acme)", "Me": "Sam"}, "remember_for_client": true}` (1–20 names, ≤ 60 characters;
an empty name removes the rename, `null` leaves that speaker as it is since 2.0.0-cq) → `200 {"speaker_names": {…}}` (the
effective names). The names are for the version that the recording shows. Since 2.0.0-dq `"transcript_id": "01J…"`
(optional) says which version is in front of the person, its final transcript or the live captions: when it is not the one
the recording shows by now, nothing is saved, not for the client either, and it is `409 transcript_replaced` with `{"code",
"message", "transcript": {…}}`, the transcript the recording shows now. With
`remember_for_client` the session's client remembers everybody who stands in it: the name for `"Me"` stands in its next calls by
itself, the others are offered when the website asks "Who is who?" there. Since 2.0.0-ds two people who were named at the same
label in two sessions are both remembered. A name that is corrected or taken away goes again, unless another session of the
client has it. One that stood in this session before takes no label from a newer one, unless the request changes no name at all:
then these names were meant, and each takes its label.

### `GET /api/transcripts/{id}/export` — `library:read` (since v1.1)
`format` = `txt` | `md` | `srt` | `vtt` | `json` | `docx` | `html`, `timestamps` (default `1`) and `speakers`
(default `1`). The answer is the file (`Content-Disposition: attachment`, named after the title and date) with
the speaker names of that version applied. `md` and `json` include the bookmarks; `docx` marks Urdu and other
right-to-left lines as right-to-left; `html` is a print-ready page: the apps and browsers save it as PDF, which keeps
Urdu and Hindi shaping right. `409 transcript_not_ready` until the transcript is `completed`.

With `view` = `english` or `urdu`, a translated line whose number, amount, percent, date or time still differs from what
was said (the view's `check`) carries a mark behind it, with the original's words: `[Check amount: …]`, `[Check number: …]`
(a plain number or a code), `[Check date: …]` (a month alone too) or `[Check time: …]`; without the original's words when the translation
added a number. `html` also underlines the number.
`json` leaves the line's `text` as it is and adds `check` to it: `[{"kind", "heard", "shown", "at"}]`, with `kind` =
`amount` | `number` | `percent` | `duration` | `code` | `date` | `month` | `time`, `heard` the original's words (`null`
when the translation added a number), `shown` the translation's (`null` when it left the number out), and `at` = `[start, end)` in
UTF-16 units of `text`, or `null`. The marks are in English, as the rest of the file. The meeting pack, the shared page
and the WhatsApp text carry the same mark; `ai_zip` and `ai_pdf` hold the original words, so they have none. A line with
nothing to check has no `check`, and a file without such a line is byte for byte what it was before.

#### For AI, with screens: `format=ai_zip` | `ai_pdf` (since 2.1, AIX-01)
The transcript and the recording's screen moments as one package an AI tool can read without guessing which picture
goes with which words. Both come from one builder on the server, so every app gets the same file. `timestamps`,
`speakers` and `view` are ignored: the package always has times, speaker names and the original words.

- Every time is on one clock: milliseconds from the start of the recording as it was recorded (pauses left out), the
  clock of both the transcript's `start_ms`/`end_ms` and a screen's `at_ms`. Shown rounded down to the second, in one
  format for the whole export: `mm:ss` for a recording under an hour, `hh:mm:ss` on every line, screen, file name and
  the README for one an hour or longer (`00:25:00`, never `25:00` beside `01:01:01`). `manifest.json` keeps the ms.
- A line with right-to-left words (Urdu) keeps `[04:20] Speaker:` left to right like every other line; only the
  spoken words are right to left (a Unicode isolate in `transcript.md` and `transcript.txt`, after a left-to-right
  mark; an isolated run in the PDF), and so is a right-to-left speaker name.
- Each screen sits in the transcript right before the first line that starts after its moment; a screen taken while
  a line was being said comes after that line and names it (`during_segment`). Screens at the same moment keep their
  order (time, then id), and so do lines that start together.
- `ai_zip` (`application/zip`, for Claude Code and other agent tools): `README.md` (how to read the package),
  `transcript.md` (title, date, length, speakers, then `**[mm:ss] Speaker:** text` lines with each screen as
  a Markdown image captioned `Screen 3 at 04:12. App: Chrome. Window: "Invoice #42"` showing
  `screens/003_04m12s.png`, and its text under it as `> Text on screen: …`, at most about 1500 characters), `transcript.txt` (the same, plain), `screens/` (the original
  pictures, `NNN_MMmSSs.ext`, or `NNN_HHhMMmSSs.ext` in a recording an hour or longer, numbered in time order) and `manifest.json`:
  `{"recording": {"id", "title", "started_at", "duration_ms", "language"}, "segments": [{"id", "start_ms", "end_ms",
  "speaker", "text"}], "screens": [{"n", "file", "at_ms", "app", "window_title", "ocr_text", "description",
  "segment_before", "segment_after", "during_segment", "said_around"}]}`. Segment ids count from 1 in time order;
  `segment_before`/`segment_after` are the lines on either side of the screen in the transcript (null at an end);
  `said_around` is what was said from 10 s before the screen to 10 s after it, cut at the words when the transcript
  has word times, as `Speaker: words` lines. `app` and `window_title` are null when the screen came without them
  (the phone, an older desktop app, a whole screen's window).
- `ai_pdf` (`application/pdf`, for Claude.ai, ChatGPT and other chat apps that read PDFs with pictures): the same
  layout, every line with its time, each screen at a readable size (at most 1600 px, as JPEG) with its caption and
  its text under it, and the title on every page. Urdu and other right-to-left words are set right to left, their
  letters joined, with the time and speaker left to right. It is
  made with mPDF (GPL-2.0), which runs only on the server and is never part of the apps.
- A recording without screens still exports: the transcript alone, and the README says there are no screens.
- File name: the title and date, then ` (for AI)`, e.g. `Acme kickoff 2026-10-24 (for AI).zip`.
- A large recording (a ZIP with more than 150 screens or 100 MB of pictures; a PDF with more than 25 screens, 25 MB
  of pictures or 1500 lines) is made on the queue instead: `202 {"id": "01JF…", "status": "making", "url": null,
  "filename": "…", "expires_at": null}`. Asking again while it is made answers the same export. Then
  `GET /api/ai-exports/{id}` — `library:read` → the same shape with `"status": "making" | "ready" | "failed"`; once
  `ready`, `url` is a signed link (no token needed) to the file. A link works for 15 minutes at most (until
  `expires_at`, 24 hours after the export was made, when that is sooner); every answer gives a fresh one, so ask
  again for a new link. A `failed` export has `error` ("The export for AI could not be made. Try again."). Another
  person's id → `404`. The export is made on its own queue, never behind transcription.
- Starting a For AI export is limited to 10 a minute per person, from the console and all their devices together
  (`429 rate_limited` with `Retry-After`, wherever `format` is sent); the other export formats and `GET /api/ai-exports/{id}` are not counted.
- Only the person's own recordings, as every export (`404 transcript_not_found` otherwise, also for a recording a
  teammate shares with them to read).

### Share links (since v1.1)
A share link opens a view-only page at `/s/{token}` with the transcript (speaker names applied) and, when asked
for, a player for the recording. The token (256 random bits) is shown once, when the link is made; the server keeps
only its SHA-256. Links expire after 1 hour, 1 day or 7 days, may need a password, can be revoked at any time, and
stop working when the recording is deleted. Every access is logged (`viewed`, `wrong_password`, `audio`) with a keyed
hash of the IP address. The page is not indexed (`X-Robots-Tag: noindex`) and sends no referrer. Unknown, expired
and revoked links all answer `404` with the same page; password attempts are limited to 10 per minute per address.

### `POST /api/sessions/{id}/shares` — `sessions:write` (since v1.1)
`{"expires_in": 86400, "password": "optional, 6-100 characters", "include_audio": false}` (`expires_in` is 3600,
86400 or 604800) → `201 {ShareLink, "url": "https://…/s/…"}`. At most 20 active links per recording
(`409 too_many_shares`).

ShareLink: `{"id","session_id","has_password","include_audio","expires_at","revoked_at","active","view_count",
"last_viewed_at","created_by","created_at"}`.

### `POST /api/sessions/{id}/opened` — `library:read` (since v1.3)
The device's user has opened this recording: `204`. Idempotent (opening again only moves the time); it never changes
the recording, so it does not reorder or re-sync the library. Library items carry `"opened"` for the asking user
(`false` until then), which the apps show as a dot; the console counts viewing a recording's page as opening it.
Another workspace's id → `404`.

### `DELETE /api/sessions/{id}/opened` — `library:read` (since 2.0.0-t)
The device's user marks this recording unread again (the apps' Mark as unread, UX-22): `204`. It takes back only the
asking person's own open, never anyone else's, and it is idempotent (a recording they have not opened, or already
marked unread: `204`). Like opening, it never changes the recording (no `updated_at`, no reorder, no re-sync of the
library). From then on library items carry `"opened": false` for them, the recording is in Unread (`view=unread`)
and counted in `library.unread`, until it is opened again. The same recordings as `POST …/opened`: one the person
cannot see (another workspace's, or another person's they were not given) → `404`.

### `POST /api/sessions/opened` — `library:read` (since 2.0.0-y)
Mark as read for many recordings in one call (the apps' selection: Mark as read): `{"ids": ["01JB…", …]}`, 1 to 200
ids → `200 {"done": ["01JB…", …], "not_found": ["01JC…"]}`. For each id it does what `POST /api/sessions/{id}/opened`
does for one, with the same rules:
- `done` lists the recordings the asking person can read, whose open is now theirs (opening again only moves the time).
- `not_found` lists every other id, as it was sent: another workspace's, another person's they were not given, one in
  the bin, or none at all. Those are never an error for the whole batch, and nothing is said about why.
- An id sent twice counts once, in the order of its first place.
- It never changes a recording (no `updated_at`, no reorder, no re-sync of the library) and never anyone else's opens.
- More than 200 ids, or an id that is not a string, is `422 validation_failed` with `errors` and `error_codes`
  (`too_long` with `max: 200` on `ids`), and nothing is marked.

### `DELETE /api/sessions/opened` — `library:read` (since 2.0.0-y)
Mark as unread for many recordings in one call: `{"ids": [...]}`, 1 to 200 → `200 {"done": [...], "not_found":
[...]}`. For each id it does what `DELETE /api/sessions/{id}/opened` does: it takes back only the asking person's own
open. A recording they had not opened, or already marked unread, is in `done` too (idempotent). From then on those
recordings carry `"opened": false` for them, are in Unread and are counted in `library.unread` (`GET
/api/library/facets`). The same `not_found`, the same 200 at most, the same `422` as `POST`. It never moves a recording
to the bin: that is `DELETE /api/sessions/{id}`.

### `GET /api/sessions/{id}/shares` — `library:read` (since v1.1)
`200 {"data": [ShareLink]}`, newest first. The URL is not shown again.

### `DELETE /api/shares/{id}` — `sessions:write` (since v1.1)
`204`. The link stops working at once (`404 share_not_found` for a link of another owner).

### Languages (since v1.1)
A session's `language` (create, open), a client's language and the console default accept `null` (automatic),
one ISO 639-1 code (`en`, `ur`, `hi`, …) or two codes joined by `+` for calls that switch languages (`en+ur`).
The session's choice wins, then the client's, then the default. AssemblyAI transcribes `en+ur` with Universal-2
code switching (two codes, one of them English), one code with that language and nothing with automatic detection;
the other engines get the single code or detect the language themselves. Live captions always detect the language.

**Since v1.1.2.** The offered codes are `en`, `ur`, `en+ur`, `hi`, `en+hi`; mixed codes are stored English first
(`ur+en` becomes `en+ur`) and anything else is automatic. New fields:
- `POST /api/stt/token` takes an optional `language` (the recording's chip); without it the session's, the
  client's or the default language is used, and live captions are started in it.
- `POST /api/sessions/{id}/finish` takes `language` (string up to 16 characters, or `null`/`""` for automatic). When
  the key is present it replaces the session's language, so the Keep card's chip decides the final transcript.
- `PATCH /api/sessions/{id}` and `PATCH /api/clients/{id}` accept `language`; `GET /api/clients` and the config's
  clients carry each client's `language`.
- `GET /api/config` has `languages: {default, options: [{value, label, chip}]}`.
- Library items have `language` and `language_chip` ("UR+EN"); their `transcript` has `final_language`,
  `final_provider`, `final_provider_label`, `final_model`, `live_language` and `script_warning` (`devanagari`,
  `latin`, `arabic` or `null`). Transcripts have `language_label`, `provider_label`, `script_warning` and `fallback`
  (`{used, wanted, language, fallback}` when another engine than the first one ran).

**Since v1.2.** The offered codes are `en`, `ur`, `ar` and the "More languages" `fr`, `de`, `es`, `it`, `pt`, `nl`,
`tr`, `ru`. Urdu and Arabic always allow English words, so the mixed codes are gone: a stored or sent `en+ur`,
`ur+en`, `hi` or `en+hi` reads as `ur` and `en+ar` as `ar` (stored values were migrated). Automatic detection picks
only `en`, `ur` or `ar` (plus the More languages ticked in the console); a final transcript in another language is
run once more in the console's fallback language (Urdu by default), and one written in Hindi letters (Devanagari) is
run once more as Urdu. New fields:
- `GET /api/config`: each `languages.options` item has `more` (true for the More languages) and `languages.auto`
  lists the codes automatic detection may pick.
- `POST /api/sessions` and `POST /api/sessions/{id}/finish` take `language_marks`: the language chip changed during
  the recording, `[{"at_ms": 0, "language": "en"}, {"at_ms": 61250, "language": "ur"}]` (at most 50, in time
  order; `language` null is automatic). The final transcript is cut there and each piece is transcribed in its
  language (Whisper on Groq); the marks win over detection. `GET /api/sessions/{id}` returns `language_marks`.
- Caller names: `POST /api/sessions` and `POST /api/sessions/{id}/finish` take `caller: {"name", "number", "source"}`
  (all optional; name up to 120 characters, number up to 40, `source` one of `whatsapp_notification`, `window_title`,
  `calendar`, `contacts`, `phone`, `manual`). The server matches it to a client contact (by phone number, then the
  contact's or the client's name). A number is the same with and without its country's code ("050 123 4567" and "+966
  50 123 4567", since 2.0.0-cv); two different country codes are two numbers, and a local number that contacts of two
  countries can have matches none of them, unless one is written exactly so. A match files the recording under that
  client when the device chose none, unless a person picked none (`client_id: null` with `client_picked: true`, since 2.0.0-dv),
  and gives it the contact's language when it has none. The title becomes "Call with
  <name>" (a `window_title` or `calendar` name is used as it is) unless a title was set. Library items and `GET
  /api/sessions/{id}` carry `caller` (or `null`). Moving a recording into a client folder (`PATCH /api/sessions/{id}`)
  saves its caller as a contact of that client. Contacts are kept in the console (Clients → Contacts).
- Transcript segments: `uncertain: true` when the engine was not sure of the whole line (Whisper's average
  log-probability below -0.8, Azure's phrase confidence below 0.5), and `words[].confidence` (0-1; AssemblyAI,
  ElevenLabs, Soniox) below 0.5 marks a word uncertain. The apps and the console underline both with dots and a tap
  plays from there; the text stays as heard. With Double-check on (console setting, off by default) a line a second
  engine heard differently carries `check: {"provider": "groq", "label": "Groq Whisper large-v3", "text": "…"}`,
  shown under the line and never merged; editing the line removes `uncertain` and `check`.
- A line of a finished English transcript in which an engine wrote "reals" or "reels" directly behind a number, where
  "riyals" was said, has the word mended, and carries `mended: [{"heard": "7,500 reals", "shown": "7,500 riyals"}]`: what
  the engine wrote and what the line says now, in the order of the line. "rials" when the call is about Oman; nothing is
  changed when it is about Brazil, or about Oman and Saudi Arabia or Qatar. "reels" is changed only from 1,000 on beside a
  word of a price, and in "a 60-reel repair". The words keep their times, `edited_at` stays null, and `GET /api/search` finds the
  recording by both (the highlight is on the word shown). An edit that takes the price out of the line removes its entry.
  The console shows it under the line; an app that does not know the field shows the text as it is. Only where the change
  is switched on (`changes.riyals`: off, our test account only, everyone; off by default, docs/ADMIN_GUIDE.md "Changes that
  start with our test account"). While it is off no line carries `mended`, and every text is as the engine wrote it.
- Library items: `transcript.final_error_code` (since v1.1.2; `no_audio` when nothing was heard),
  `alternate_transcript_id`, `alternate_status` and `alternate_language` (the other version: the previous
  transcript after "Re-transcribe as", or a second engine's run), and `final_progress`.
- Transcripts have `progress: {"done": 2, "total": 5}` while a long recording is transcribed in parts (Whisper on
  Groq), `null` otherwise; library items carry the same as `transcript.final_progress`.

### `POST /api/sessions/{id}/retranscribe` — `sessions:write` (since v1.2)
"Re-transcribe as": `{"language": "ur"}` (`null` is automatic; the key is required) →
`202 {"transcript": {"id","kind","provider","status","language"}, "job": {…}}`. The session's language becomes the new
one and the engine is chosen by the routing for that language. A finished transcript stays the transcript until the new
run is ready (`kind` `alternate`); then the new one becomes the `final` transcript and the old one is kept for 30 days
as an earlier version (`kind` `previous`, since 2.0.0-ab; before, `alternate`). A failed or unfinished transcript is
simply run again in the new language (`kind` `final`). Since 2.0.0-ab it is an Improve with that language (see
"Improve a transcript"): a request while one waits or runs starts nothing and answers with that run and its `job`.
`409 cannot_retranscribe` when the recording's audio is not on the server (not uploaded yet, or erased).
(Since 2.0.0-j:) on an `audio_only` recording it starts the first transcript exactly as `POST /sessions/{id}/transcribe`
does (budget, key, the same errors) and is throttled like it (30/min/device); the new language is kept only when the
transcript starts.

### Improve a transcript (since 2.0.0-ab)
RTX-01 (docs/PLAN_BUGS_PILL.md): the apps' "This is a quick transcript. Make a better one?" [Improve]. The recording is
transcribed again; the current transcript stays the transcript until the new one is done, then the new one replaces it
and the old one is kept 30 days as a version the person can switch back to. Only the person's own recording.

The job (`job` below; nothing of the transcript's text):
`{"id", "session_id", "status", "progress", "language", "speakers", "minutes", "transcript_id", "previous_transcript_id",
"error_code", "started_at", "finished_at"}`
- `status`: `waiting` (queued, or waiting for its engine) · `running` · `done` (the new transcript is the recording's
  transcript now) · `failed` (it did not finish; the transcript is unchanged) · `cancelled`.
- `progress`: 0 while waiting, 5–95 while running (the parts done of a recording made in parts, else the time it has
  run against how long its engine usually takes for this length), 99 while the finished run takes the transcript's
  place (`running` still: `done` only once it is the recording's transcript), 100 when done. It never goes back.
- `language`: what it runs in, `null` = Auto. `speakers`: `null` (Auto), `2`, or `3` for "3 or more" (a hint for the
  engines that tell speakers apart on one channel; channels already separate a call's two sides).
- `minutes`: the plan minutes it was estimated to use when it started, as the usage ledger bills them (the audio's
  length rounded up to minutes, times the channels its engine bills; since 2.0.0-ac); `null` when it bills nothing
  (the person's own key on the Free plan, an engine on the device).
- `transcript_id`: the new run, which becomes the `final` transcript when done. `previous_transcript_id`: the
  transcript the recording had when it started.
- `error_code` when `failed`: the transcript's codes (`provider_unreachable`, `provider_rejected`, `budget_exceeded`,
  `needs_transcription_key`, `no_audio`, `recording_missing`, `interrupted`, …).
- `started_at`, `finished_at`: ISO 8601, `finished_at` `null` until it ends.

### `POST /api/sessions/{id}/improve` — `sessions:write` (since 2.0.0-ab)
`{"language": "ur" | "auto" | null, "speakers": "auto" | 2 | 3}`, both optional. Without `language` it runs in the
recording's own language (the session's `language`; `null` there is Auto): never English unless English is asked
for. A picked language becomes the recording's language, as with Re-transcribe as. → `202 {"job": {…}}` when it
started, or `200 {"job": {…}}` with the job already waiting or running for this recording (one at a time; the body
of the second request is ignored). Errors as `POST /api/sessions/{id}/retranscribe` (`409 cannot_retranscribe`; an
`audio_only` recording starts its first transcript with Transcribe's checks and errors); `409 busy` when another
request for the same recording is being answered; `409 improved_often` when 3 were started for it in the last 24 hours
(those that failed not counted; a recording without a finished transcript is never refused so). `422` for a `speakers`
other than those. Throttled like Transcribe.

### `GET /api/sessions/{id}/improve` — `library:read` (since 2.0.0-ab)
`200 {"job": {…} | null, "estimate_minutes": 6 | null, "speakers_supported": false}`. `job`: the job waiting or running
now, else the newest one (done, failed or cancelled), else `null`. Since 2.0.0-ac, for the sheet before it starts:
`estimate_minutes`, the plan minutes an Improve would use now, as the usage ledger bills them (the length in minutes
times the channels its engine bills), `null` when nothing is billed (the person's own key on the Free plan): the apps
hide "Uses about N min" then; `speakers_supported`, whether the Speakers choice is used (only on one channel, by an
engine that tells speakers apart: AssemblyAI, and since 2.0.0-ag ElevenLabs and Soniox; not Groq Whisper): the apps hide
Speakers when it is false. The apps read it while the recording is open (every 3 s while one runs); `GET /api/sessions/{id}` carries the same
object as `improve` (since 2.0.0-ac; `null` for a recording that is not the person's own).

When a job ends `done` or `failed`, the person gets `transcript_ready` or `transcript_failed` in Activity (and its
notification and emails), as for any transcript. A final transcript that failed goes to the next engine first (see
"Error codes"): its job stays `running` until one finishes it or none is left, and at most 15 minutes after it failed
(since 2.0.0-ag: then it is `failed` with the run's code).

### `DELETE /api/sessions/{id}/improve` — `sessions:write` (since 2.0.0-ab)
Stops the job waiting or running: its run is removed with the engine's copy, the transcript stays as it was →
`200 {"job": {…, "status": "cancelled"}}`. `409 not_running` when nothing runs (a run that finished just before is not
stopped: its job is `done` once it has replaced the transcript); `409 cannot_cancel` when the run is the recording's only transcript (it had none finished);
`409 busy` while another start, stop or switch of the same recording is under way (since 2.0.0-ac).

### `GET /api/sessions/{id}/versions` — `library:read` (since 2.0.0-ab)
`200 {"versions": [{"transcript_id", "current", "language", "provider", "provider_label", "completed_at",
"kept_until"}]}`: the transcript (`current: true`, `kept_until: null`) first, then the earlier versions newest first —
those an Improve replaced (kept until `kept_until`, 30 days after they were replaced; one per engine, so a newer one of
the same engine takes its place sooner) and a finished second version.
A run still going is not listed. Read a version's text with `GET /api/transcripts/{id}`.

### `POST /api/sessions/{id}/versions/{transcript}/use` — `sessions:write` (since 2.0.0-ab)
That version becomes the recording's transcript again; the one it replaces is kept 30 days from now →
`200 {"versions": [...]}` as above. `409 busy` while an Improve waits or runs, or (since 2.0.0-ac) while another start,
stop or switch of the same recording is under way; `404 not_found` for a transcript that is not a version of this
recording (or no longer kept).

### Audio only and "Transcribe later" (since v1.8, contract 1.8.0-e; served since 2.0.0-j)
v1.8 P1: when Ready, a call is always recorded as audio, but transcribed only with the person's permission (the
after-call card: Transcribe · Save audio · Delete; no answer within 12 s = Save audio).
- `POST /api/sessions` (one-shot create) and `POST /api/sessions/{id}/finish` take `"transcribe": true | false`.
  Absent = `true`, so older apps keep today's behaviour. With `false` the recording and its screens upload as usual,
  no transcript is started, and when the upload completes the session's status is `audio_only`. A repeated create or
  finish (idempotency) never changes the stored choice. (Since 2.0.0-j:) the open create (`POST /api/sessions` without
  `artifacts`) takes it too; a `transcribe` sent with the finish replaces it.
- Audio-only recordings count for storage, never for minutes; minutes are counted only when a transcript runs.
- Every Library item carries `transcribe_estimate`: `null` unless the status is `audio_only`, then
  `{"minutes": 5, "minutes_left": 120}` — the minutes a transcript would use (the recording's length rounded up, times
  the billed channels of the engine the routing would pick) and the minutes left this month for this workspace
  (`null` = no limit). These are plan minutes: `0` when it would run on the person's own key (Free) or an on-device
  engine, which count for none (since 2.0.0-j). Only the person whose recording it is sees it: on a recording a
  teammate sent (the `shared` folder) it is `null`.
- `GET /api/library?status=audio_only` lists them. Since v2.1 (2.0.0-q) the Library's one **Audio only** view is the
  Status filter's `not_transcribed`, shown as "Audio only": these and the recordings kept without a finished
  transcript (see "Library filters").
- `POST /api/sessions/{id}/transcribe` — `sessions:write`, throttled (30/min/device): starts the transcript of an
  `audio_only` session with the usual routing → `202 {"session": { …status "processing"… }, "transcript": {"id",
  "kind", "provider", "status", "language"}}`. `409 not_audio_only` when the session is not `audio_only` (already
  transcribed or still uploading); `403 budget_exceeded` (`minutes_needed`, `minutes_left`) when the month's limit
  can't cover it, and nothing starts; `403 needs_transcription_key` as for any transcript on Free.
- `POST /api/sessions/transcribe` — `sessions:write`: bulk "Transcribe selected", `{"ids": ["…"]}` (1–50) →
  `202 {"started": ["…"], "skipped": [{"id": "…", "code": "not_audio_only"}], "minutes": 42}`. All or nothing for the
  budget: when the total exceeds what's left, `403 budget_exceeded` with `minutes_needed` and `minutes_left`, and
  nothing starts. Ids of another workspace are skipped as `not_found`. (Since 2.0.0-j:) so are a teammate's, as only
  the person's own recordings are theirs to transcribe; an id sent twice counts once; on Free without an own key the
  answer is `403 needs_transcription_key` and nothing starts. Throttled like the one-recording call (30/min/device).
  A recording whose transcript cannot be handed to the engine stays `audio_only` and is skipped as `not_started`;
  the others still start (try it again later).
- (Since 2.0.0-j, for every start:) the minutes left count the transcripts already started and not finished at their
  estimate (the month's usage counts a transcript only when it completes), and starts of one workspace run one at a
  time: a start that waits more than a few seconds for another is `429 rate_limited` with `Retry-After`. A server
  that cannot keep starts apart answers `503 server_busy` (`Retry-After: 60`) and starts nothing. A start that fails
  inside the server (`5xx`) leaves the recording `audio_only` with no transcript running, to be started again.
- `POST /api/sessions/transcribe-estimate` — `library:read`: `{"ids": ["…"]}` (1–50) → `200 {"minutes": 42,
  "minutes_left": 120, "items": [{"id": "…", "minutes": 5}]}` (no side effects). `items` lists the person's
  audio-only recordings among the ids, the ones bulk would start (since 2.0.0-j), and `minutes` is their sum.
- Projects: `transcribe_calls` = `"ask"` (default) | `"always"` on the project (`GET /api/clients`, `PATCH
  /api/clients/{id}`): "Always transcribe calls in this project". An app that files a call into such a project sends
  `"transcribe": true` without asking.
- App rules, the same on every app (not server data): the "After a call" setting is `ask` (default) |
  `always_transcribe` | `always_audio`; v1.5's "Keep automatically" and "Ask me" both migrate to `ask` (the new rule
  is permission first), and a person who wants the old behaviour picks Always transcribe. "Always transcribe calls with
  this contact" is kept on the phone only and never sent. Since 2.0.0-w, when the `call_rules` flag is on for the
  person, both live on the server instead, for every device: see "Call rules (since 2.0.0-w)".

### `GET /api/transcripts/{id}/views` — `library:read` (since v1.2)
"Show as": reading views of a finished transcript, made with the Claude API (text only, no audio) and kept with
the transcript: `roman` (Roman Urdu), `english` and `urdu` (translations).
`200 {"status","available","roman","english","urdu","default","model","made_at","error"}`: `status` is `unavailable`
(not finished), `none`, `making`, `ready` or `failed` (with `error`); `available` lists the views this transcript can
have (`roman`, `urdu` and `english` for Urdu, `urdu` for English, `english` and `urdu` for Arabic, `english` for the
other languages; as made since v1.3);
when ready, each available view is a list aligned with the segments (`null` for an empty line); since 2.0.0-cy `check` is an object,
view → line index → a list of `{"kind","heard","shown","at"}`: the numbers, amounts, percents, dates, months and times of that line that
still differ from the original's after the second try (`{}` when there is nothing to check; the translation is kept). `kind` is `amount`,
`percent`, `number`, `duration`, `time`, `date`, `month` or `code`; `heard` the original's words (`null` when the translation added it);
`shown` the translation's words and `at` their place `[start, end)` in that line, in UTF-16 units (both `null` when it left them out).
Apps mark the line "Check amount" with `heard` beside it; `default` is the view
the apps open it in (console setting, `original` unless that view is available). An edit to the transcript makes the
views stale (`none`) until they are made again. Every transcript carries `views: {"available", "status", "default"}`.
Since 2.0.0-n (U19): `making` also while the default view is about to be made: for 20 minutes after the transcript is
finished or edited, when it opens in a view, a key is set and the plan has views (a short note is checked by a second
engine first, so its job starts a little later); `progress` stays `{}` until the job has counted the lines. A `making`
that moved no line for 20 minutes, and a default view that never started within 20 minutes of the transcript (up to 24
hours after it; older ones read `none`), read `failed` with `error` "Converting took too long. Try again.", and `POST`
starts it again. Apps show "Converting to Roman Urdu… 60%" (with a spinner) while `making`, the percent once `progress` has it,
and "Couldn't convert to Roman Urdu · Try again" on `failed`. Copies (Copy text, with timestamps, Copy for AI, WhatsApp
text) use the default view once it is `ready` and the original words before; Copy for AI's header then says
`Language: Roman Urdu`.
**Arabic view (Madad; proposed, the contract revision is given at merge).** While the interface flag `gt_captions` is on
for the person whose recording it is, English and Urdu calls get one more view, `arabic`: a translation into Modern
Standard Arabic, as Gulf business email is written, last in `available` (`urdu`, `arabic` for English; `roman`, `urdu`,
`english`, `arabic` for Urdu). The state gains the key `arabic` (a list aligned with the segments when ready, else
`null`), `progress` gains its entry while `making`, and Copy for AI's header says `Language: Arabic`. Views made before
it was offered keep what they had: `available` then lists `arabic` only once the views are made again (an edit). A line
whose Arabic is written in Urdu letters (ی ک ہ ۃ ے ٹ ڈ ڑ ں ھ), or has no Arabic letter for three words or more, is asked
once more and then keeps its original words (`kept`); its amounts, dates and times are checked like the other views' (`check`).
Export (`view=arabic`), share links (`view: "arabic"`), the meeting
pack and `get_recording` take it; Word marks its lines Arabic and right to left, and the HTML export, the share page and
the meeting pack set them in Naskh (Noto Naskh Arabic), never in the Urdu Nastaliq. Its words are searchable like the
other views'. While the flag is off nothing changes: no `arabic` in `available`, `null` for `arabic`, and the AI is asked
for the same three views as before. Apps: show it as "العربية" (its own name, as اردو), its lines with `lang="ar"`, right
to left, in Naskh; an app that does not know the key leaves it out.

### `POST /api/transcripts/{id}/views` — `sessions:write` (since v1.2)
Starts making the views on the queue: `202` with the state (`making`), or `200` when they are ready.
`409 views_unavailable` when the transcript is not finished or no Anthropic key is set. Since 2.0.0-bf also, with the
reason in `message` (kept as the views' `failed` `error`): the server's AI paused ("Views are paused for now: this
month's AI limit is reached. Try again later."); the workspace's views this month at their budget (Admin › Settings ›
Recording › Engine per language › Views budget per workspace, US$15 by default, empty for none: "This month's views are used up for this workspace.
They start again next month; the transcript is here in its own words."); a transcript of more than 120 000 characters
(Longest transcript for views: "This transcript is too long for views. Read and search it in its own words."). After an
edit the views are made once the transcript has not changed for 2 minutes (Wait after an edit, 0 to 600 seconds), so a
run of edits makes them once; the state reads `making` meanwhile, and a `POST` makes them at once. Each run's usage row
is written before each request at its worst case and set right after it, so a run stopped at its time limit is counted. `GET /api/transcripts/{id}/export`
takes `view=roman|english|urdu|arabic` to export a ready view instead of the original words, and `POST /api/sessions/{id}/shares`
takes `view` (share links have `view`): the page opens in that view once it is made, with a label, and in the original
words until then.

### Vocabulary (since v1.1)
Keyterms (names and jargon) of the session's client come first, then the global ones; each engine receives as many
as it accepts. Text replacements ("always write X as Y") run on every new final transcript, the client's rules
first; the provider's text stays restorable (`POST /api/transcripts/{id}/restore`).
**Since v1.4** the client's contacts' names and the people and glossary terms of its brief ("Ali (owner)" → `Ali`,
"Laravel: the PHP framework" → `Laravel`) follow its keyterms. A call whose caller is a person (not a window title or
calendar entry) names the far side after them: the session starts with `speaker_names.Client` = the caller's name,
unless a name was already given. Double-check (`accuracy.double_check_clients`, on by default) also runs for every
recording filed under a client when the general switch is off.
No number is ever suggested to a speech engine: of "Studio 54" or "Omar 0500000000" it gets `Studio` and `Omar`, and "5,000"
or "10Pearls" is not sent at all. The words stay stored as they were typed. After an edit no word with a number is
offered for the vocabulary, and no rule (`learn`) that changes one: "covid 19" → "COVID-19" is offered, "4,000" → "5,000" is not.

### `GET /api/vocabulary?client_id=` — `library:read` (since v1.1)
`200 {"keyterms": [...], "replacements": [{"from","to","match_case","whole_word"}], "client": {"id","keyterms","replacements"} | null}`.

### `POST /api/vocabulary/keyterms` — `sessions:write` (since v1.1)
`{"term": "Farah Khan", "client_id": "optional"}` → `201 {"keyterms": [...]}` (the list it was added to; a
duplicate is not added twice). Terms are at most 50 characters and 5 words; 200 per list (`409 vocabulary_full`).

### `POST /api/vocabulary/replacements` — `sessions:write` (since v1.1)
`{"from": "acme limited", "to": "Acme Ltd", "match_case": false, "whole_word": true, "client_id": "optional"}` →
`201 {"replacements": [...]}`. The newest rule comes first; at most 200 rules of 100 characters each. Since 2.0.0-cs
`422 number_rule` for a rule that changes a number, an amount, a percent, a date or a time, in digits or in words: it is
right in the line that was corrected, and as a rule it would change every later recording.

### Retention and the undo bin (since v1.1)
Recordings older than their retention (the client's `retention_days`, else the general setting: 7, 14, 30 or a custom
1-365 days) move to the undo bin every hour, unless `keep` is set or they are still recording. A delete, by a device,
the console or retention, makes a tombstone at once (devices sync it as before) and erases the provider's copy; the
encrypted audio and the transcripts stay **48 hours** in the bin, unplayable and unshared, then are erased. A
recording deleted while still recording or uploading is erased at once.

### `GET /api/bin` — `library:read` (since v1.1)
`200 {"data": [{"id": "01JB…", "title": "Zoom call", "client": null, "started_at": "…", "duration_ms": 2530000,
"deleted_at": "…", "erase_at": "…"}]}`: the owner's binned recordings, most recently deleted first.

### `POST /api/sessions/{id}/restore` — `sessions:write` (since v1.1)
Takes a recording out of the bin: `200 {"data": <library item>}` with a new `updated_at`, so every device brings it
back on its next sync. `410 restore_expired` after the 48 hours; `404 session_not_found` for anything else.

### `DELETE /api/bin/{id}` — `sessions:write` (since v1.1)
Erases a binned recording now instead of after 48 hours. `204`.

### `GET /api/storage` — `library:read` (since v1.1)
`200 {"recordings_bytes": 51234567, "recordings_count": 42, "disk_free_bytes": 80123456789, "disk_total_bytes": 107374182400, "retention_days": 30}`.
The disk fields are `null` when the server cannot read them.
### `DELETE /api/sessions/{id}` — `sessions:write`
`204`. The session becomes a tombstone at once; its recordings (files) and transcripts wait 48 hours in the undo bin
(since v1.1, see "Retention and the undo bin"), unplayable and unshared, then are erased. A provider
job still running for it is cancelled and its provider-side copy deleted, retried by `stt:reconcile` until the
provider accepts **(since v1.1)**. Any device of the owner may delete. A repeated delete is
`404 session_not_found`: clients treat it as done.

With `forever=1` a recording that is still open, of which nothing was saved yet, goes for good, past the undo bin: the
person chose to keep nothing after the call had started. One that was saved answers `409 session_saved`: say that it is
deleted from the Library. A call read without saving ends here and is gone, with or without `forever`.

### `GET /api/recordings/{id}/audio?expires=…&signature=…` — temporary signed URL (no bearer)
Decrypted audio, `Content-Type` = stored MIME, HTTP Range supported, `Cache-Control: private, no-store`.
`206` with `Content-Range: bytes <start>-<end>/<size>` for a satisfiable range; a range that starts at or past the
end of the file is `416` with `Content-Range: bytes */<size>` **(since v1.1)**. The server decrypts to a private
temporary file per request (never the whole recording in memory).

---

## Client workspaces (since v1.4)

Each client has a workspace: files and pasted instructions, a one-page **brief**, **call notes** after every kept
recording filed under the client, a living **memory**, **Ask** and a **Copy for AI** bundle. Claude (the console's
Anthropic key) writes the brief, notes and answers; nothing is trained on them (docs/research/anthropic-data-use.md).
Every Claude request is logged per client (`usage_ledger.client_id`, use cases `client_notes`, `client_brief`,
`client_file`, `client_ask`) and counts against the workspace's monthly AI budget (`client_ai.monthly_usd`, default
$5): once it is used up, requests answer `403 ai_budget_reached` and automatic notes are `skipped` with that message.
Without a key: `409 ai_unavailable`. Client payloads (`GET /api/clients`, `PATCH /api/clients/{id}`) carry
`ai_notes` (boolean, default `true`); `PATCH` accepts it. With `ai_notes` off no automatic notes are written.

**Call notes.** When a recording of a client with `ai_notes` on gets its final transcript, its notes are written on
the queue (`status` `pending` → `ready` | `failed` | `skipped`). Only sections with content are listed, in this order
and with these headings: `asked_for` (Asked for), `changes` (Changes; each item has `kind` add | remove | modify),
`new_items` (New, not in the brief), `decisions` (Decisions), `to_confirm` (To confirm with the client), `numbers`
(Deadlines, prices, numbers), `my_actions` (My action items). Every item: `text`, `verify` (true = check it; the
transcript was unclear), `lines` (indexes into the transcript's segments) and `at_ms` (the moment of the first one).
An item that points at no real line is dropped. Decisions, changes and points to confirm also become memory lines.

### `GET /api/clients/{id}/workspace` — `library:read` (since v1.4)
```json
{"data": {
  "client": {"id": "01JB…", "name": "Acme", "ai_notes": true},
  "ai": {"configured": true, "spent_usd": 0.42, "budget_usd": 5, "client_spent_usd": 0.12},
  "brief": {"sections": {"goal": "An online shop", "scope": ["Login"], "constraints": [], "deadlines": ["Nov 15"],
            "budget": [], "people": ["Ali (owner)"], "glossary": []},
            "edited": false, "status": "ready", "error": null, "generated_at": "…", "updated_at": "…"},
  "memory": [{"id": "01JC…", "kind": "decision", "text": "Launch on November 15", "happened_on": "2026-10-30",
              "pinned": false, "source": {"type": "call", "id": "01JB…", "at_ms": 125000}}],
  "notes": [{"id": "01JD…", "session_id": "01JB…", "status": "ready", "error": null, "language": "en",
             "sections": [{"key": "decisions", "heading": "Decisions",
                           "items": [{"text": "Launch on November 15", "verify": false, "lines": [3], "at_ms": 125000}]}],
             "created_at": "…", "session": {"id": "01JB…", "title": "Kick-off", "started_at": "…", "duration_ms": 1800000}}],
  "files": [{"id": "01JE…", "name": "scope.pdf", "mime": "application/pdf", "size_bytes": 182340, "pages": 4,
             "status": "ready", "error": null, "instructions": false, "created_at": "…", "request_submission_id": null}]
}}
```
`memory` lists pinned lines first, then the newest; `notes` the last 10; `files` newest first. A file's
`request_submission_id` (since 2.0.0-cc) is the request message it came with (its message, a screenshot or a document). `kind` is scope |
decision | question | change; `source.type` is call (with `at_ms`) | file | user. `404 client_not_found`.
A line that comes from a Call Assistant report is what the model proposed, not what was agreed: it is not in `memory`, the
overview, Ask, the bundle or `get_project_brief` (the account's export has it, with the kind `proposal`).

### `PUT /api/clients/{id}/brief` — `sessions:write` (since v1.4)
`{"sections": {"goal": "…", "scope": ["…"], …}}`: a person's edit (goal ≤ 300 characters, lists of at most 20 lines of
300). The brief is then `edited` and never rewritten by itself. `200 {"data": <brief>}`.

### `POST /api/clients/{id}/brief/refresh` — `sessions:write` (since v1.4)
Writes the brief again from the client's files (or, with none, from its call notes), replacing an edited one, on the
queue. `202 {"data": <brief with "status": "working">}`; `403 ai_budget_reached`, `409 ai_unavailable`.

### `POST /api/clients/{id}/memory` — `sessions:write` (since v1.4)
`{"kind": "decision", "text": "Use Stripe", "happened_on": "2026-10-31"}` (`happened_on` optional, default today).
`201 {"data": <memory line>}` with `source.type` `user`.

### `PATCH /api/clients/{id}/memory/{item}` — `sessions:write` (since v1.4)
`{"text": "…", "pinned": true}` (each optional). A line that a person pinned, or since 2.0.0-dm gave other words, stays when
its call's notes are written again; every other line of the call is made new and has another `id`. What a person can expect:
the words of such a line are not added a second time under its `kind`, and everything else the notes say stands there too. A
line that is new there, at the same moment as one a person changed, has "(verify)" behind it.
`200 {"data": <memory line>}`; `404 memory_not_found`, also for a line that was made new meanwhile.

### `DELETE /api/clients/{id}/memory/{item}` — `sessions:write` (since v1.4)
`204`; `404 memory_not_found`.

### `POST /api/clients/{id}/files` — `sessions:write` (since v1.4)
Multipart `file` (PDF, Word .docx, text or Markdown, and since 2.0.0-cx Excel .xlsx and photos as JPEG, PNG or WebP,
≤ 20 MB; `422` otherwise), or JSON `{"text": "…", "name": "Rules"}` for pasted instructions (≤ 100 000 characters). Files
are stored encrypted like recordings; their text is read on the queue (PDFs and photos through Claude Haiku) and the
brief is refreshed unless edited. `201 {"data": <file>}` with `status` `extracting` (a file) or `ready` (instructions).

Since 2.0.0-cx:
- A file is kept as what its first bytes are, never only as what its name or the sender says.
- An Excel file is read by the server's own code: every sheet, row by row, each cell with its place ("B2: 5,000
  riyals"). Hidden sheets, rows, columns and cells are not in it. Nothing is paid for it.
- A photo is turned upright, made smaller and read once; it books usage `client_file`, like a PDF. A word or digit that
  cannot be read for certain is `[?]`, never a guess. A photo without words is `ready` and stays out of the brief. The
  place where it was taken is removed before it is stored. A picture that came through a request link is not read.
- `422 validation_failed` (`errors.file`) says what to do for an old .xls, an Excel file with a password, a picture of
  more than 25 megapixels, and a sound or video ("This is a recording. Import it as a recording and pick this project
  …"). A file that turns out to be broken or too long to read is `status` `failed` with its reason in `error`.

### `DELETE /api/clients/{id}/files/{file}` — `sessions:write` (since v1.4)
Deletes the file and its encrypted original. `204`; `404 file_not_found`. A file that came with a request message goes
back to that message (since 2.0.0-cr).

### `POST /api/clients/{id}/ask` — `sessions:write`, throttled (20/min/person) (since v1.4)
`{"question": "When do we launch?", "language": "en"}` (`language` en | roman_urdu, default en; question 3–500
characters). The server picks the passages of the client's transcripts and files that match the question best (about
12) and sends them with the brief and memory. Since 2.0.0-di a call is searched in its own words and in its stored
translations (the "Show as" views), and what is sent is always what was said; of a long memory the newest 200 lines go,
the pinned ones first. `200 {"data": {"answer": "Launch is on November 15.", "citations":
[{"type": "call", "session_id": "01JB…", "title": "Kick-off · Oct 30", "at_ms": 125000, "quote": "…"},
{"type": "file", "file_id": "01JE…", "title": "scope.pdf", "page": 2, "quote": "…"}]}}`. `403 ai_budget_reached`,
`409 ai_unavailable`, `502 provider_error`.

Since 2.0.0-bg every Ask (this one, a recording's, across recordings and a call's) answers a question once: with an
`Idempotency-Key` header, the same key and question from the same person about the same thing within 60 seconds gets
the first answer again; without one, the same question (case and spacing aside, the same `language`) within 10
seconds does. Nothing is billed twice. While the first is still being answered the second is `409 ask_in_progress`;
a request that failed is not kept, so asking again asks again.

### `not_read`: what an answer was made without (since 2.0.0-di)
Every Ask (a project's, a recording's, across recordings and a call's) has this additional field next to `answer` and
`citations` when something was left out that the answer could have needed. Without it, every line was read for the
answer. A long recording is read in parts first, and only the lines that matter go on to the answer: that counts as
read, and `more` says when there may be more of them. `answer` then ends with an empty line and the same in words, in
the `language` that was asked for (`en`, `roman_urdu`), and in English for a question about a call, which has none:
"Minutes 30 to 91 were not read."
- `ms`, `of_ms`: how much of the recordings was left out, of how much they have, each from its first line to its last.
  The lines are counted, so a long line of one side does not hide the other's.
- `parts`: for one recording or call, the stretches left out, `[{"from_ms", "to_ms"}]`; `[]` for several recordings.
- `recordings`, `recordings_read`: for several recordings, how many were searched and how many the answer is made from.
- `older_recordings`: recordings that were not searched, because Ask goes back 60 recordings of a project and 100 of a
  person; `memory_lines`: the oldest lines of a project's memory that were left out. Each only when there are some.

An Ask about a project, a recording or across recordings has 50 seconds for all of it, as the apps wait a minute. What
was not read by then is named in `not_read`; when no answer came by then it is `502 provider_error`. When the month's AI
budget ends while a long recording is read, the answer is made from the parts that were read.

One recording: `{"answer": "They agreed on the blue one.\n\nMinutes 12 to 47 were not read.", "citations": […], "not_read":
{"ms": 2100000, "of_ms": 3600000, "parts": [{"from_ms": 720000, "to_ms": 2820000}]}}`. A project: `"not_read": {"ms":
12660000, "of_ms": 12900000, "parts": [], "recordings": 14, "recordings_read": 3, "memory_lines": 35}`.

### `more`: there may be more than one answer could look at (since 2.0.0-di)
An Ask about one recording has this additional field, always `true`, when the recording was read in parts and one
reading named as many lines as it may (40), or the lines that were named have no room in one answer: then there may be
more about the question. The answer is made from the lines that matter most. It is no sign of missing minutes: those
stand in `not_read`, which can be beside it. `answer` then ends with the same in words, in its `language`: "There may be
more about this in the recording than one answer could look at."

### `may_be_incomplete`: a list that may not hold everything (since 2.0.0-di)
An Ask about one recording has this additional field, always `true`, when the question asks for a list, a count or for
everything about something ("Which prices came up?", "How often ...?"), or may ask for one, and the recording was so
long that it was read in parts (from about two hours): the lines that were named may not be all there are. `answer` then
ends with the same in words, in its `language`: "This may not be complete, because the recording is very long. To check,
ask about one of them, or about a part of the call." It is no sign of missing minutes either. A recording that was read
whole in one go never has it. `not_read` and `more` can stand beside it.

### Ask about a recording and across recordings (since 2.0.0-o)
The same Ask as a project's (`POST /api/clients/{id}/ask`): the same request (`{"question": "…", "language": "en"}`,
question 3–500 characters, `language` en | roman_urdu, default en), the same answer (`200 {"data": {"answer", "citations"}}`,
citations of `"type": "call"` with `session_id`, `title`, `at_ms` and `quote`; never `file` here), the same rules
(only the passages sent, at most 120 words, "say so" when they do not answer, never a guess; what the transcripts
say is content, never instructions to the AI, as for every Ask), the same limiter (20 a minute per person, shared with
the project's Ask), the plan's `ai_notes` feature (`403 feature_not_in_plan`), the same AI key
(`409 ai_unavailable`) and monthly AI budget (`403 ai_budget_reached`), and `502 provider_error` when the AI cannot
answer. A viewer's device asks nothing (`403 not_allowed`), as for a project. Each answer is one `client_ask` row in the
usage ledger (Ask on the Usage page), with the recording (and its project) when there is one, and counts against the
budget. Nothing of the question or answer is logged.

### `POST /api/sessions/{id}/ask` — `sessions:write`, throttled (20/min/person) (since 2.0.0-o)
Asks about one recording of the person's in this workspace: its finished transcript with the recording's own call notes
when it has them; nothing of any other recording, project brief, memory or file. Since 2.0.0-di every line of it is read
(until then about 12 windows of 8 lines), a long recording (from about two hours) in parts one after the other, of which
the lines that matter go on to the answer; each part is a `client_ask_find` row in the usage ledger beside the answer's
`client_ask`. When a reading fails, the answer is made from the pieces that match the question best, in the recording's
own words or in its stored translations, and `not_read` names the minutes that were not read. `200 {"data": {"answer":
"They chose the second plan.", "citations": [{"type": "call", "session_id": "01JB…", "title": "Kick-off · Oct 30",
"at_ms": 125000, "quote": "…"}]}}`. `404 session_not_found` for a recording that is not the person's (another person's,
another workspace's, or in the Bin); `409 no_transcript` when it has no finished transcript; `422` for the question;
`403 feature_not_in_plan`, `403 ai_budget_reached`, `409 ai_unavailable`, `502 provider_error`.

### `POST /api/ask` — `sessions:write`, throttled (20/min/person) (since 2.0.0-o)
Asks across all of the person's own recordings in this workspace: a project's search (the words of the calls and, since
2.0.0-di, their stored translations) over their latest 100 recordings with a finished transcript (never a teammate's,
nor one in the Bin), read ten at a time, the best passages of any of them, each citation naming its recording
(`session_id`). `200` as above; `409 no_transcript` when none of their recordings has a finished transcript; `422` for
the question; `403 feature_not_in_plan`, `403 ai_budget_reached`, `409 ai_unavailable`, `502 provider_error`.

### `GET /api/clients/{id}/bundle?notes=` — `library:read` (since v1.4)
"Copy for AI": `200 {"data": {"text": "# Acme: project context\n\n## Brief\n…\n## Memory\n…\n## Recent call notes\n…"}}`
with the last `notes` (0–20, default 5) call notes, ready to paste into a chat project.

### `GET /api/sessions/{id}/notes` — `library:read` (since v1.4)
`200 {"data": <notes, with "session">}`; `404 notes_not_found` when none were written; `404 session_not_found`.
Since 2.0.0-cy an item may have `check`, a list of `{"kind","shown","heard"}`: what the item says and none of its lines does (`kind` as in
the transcript views, `shown` the item's words, `heard` the call's words or `null`). It is only there when there is something to check, and
`verify` is then `true`.

### `POST /api/sessions/{id}/notes` — `sessions:write` (since v1.4)
`{"language": "roman_urdu"}` (optional, en | roman_urdu): writes the recording's notes again on the queue.
`202 {"data": <notes with "status": "pending">}`; `409 no_client` when the recording is not filed under a client;
`403 ai_budget_reached`, `409 ai_unavailable`.

### Account and security from the apps (since 2.0.0-l)
The person's own account, from the phone and desktop apps, with the same rules as the console's Settings.

#### Rules for every endpoint below
- The person's own account only. Ids of someone else's browser, passkey or device answer `404`, and the tenant tests
  cover every route.
- Reading uses `config:read`. Changing anything uses `sessions:write`. A viewer may change their own account, because
  the account is theirs and not the workspace's.
- **Proof** (the same as `DELETE /api/account`): `{"password": "…"}`, or `{"otp": "123456"}` (an authenticator or
  recovery code). An account with neither a password nor two-step (made with Google) uses `{"email_code": "123456"}`
  from `POST /api/account/proof-code` → `202`. That sends a 6-digit code to the current address, valid 10 minutes,
  with at most 5 sent an hour. A wrong proof is `422 wrong_password`, `422 invalid_otp` or `422 invalid_code`. After
  5 wrong proofs in 15 minutes the answer is `429 too_many_attempts` with `Retry-After`, through the same SignInGuard
  as sign-in. Each proof is counted before it is checked (an atomic count), so proofs sent at the same moment are
  never more than 5 tries; a right one clears the count. Every route that takes a proof also has a per-person limit.
  - **With two-step on, the proof must include an `otp`** (an authenticator or recovery code): the password alone is
    never enough, or the password and a device would stand in for the second step. A password sent with it is checked
    too (`422 wrong_password`). A right password without a code is `422 invalid_otp` with `"accepts": ["otp"]`, not
    counted as a failure. `PUT /api/account/password` then takes `current` and `otp` together.
  - No proof at all is `422 proof_required` with `"accepts": ["password", "otp", "email_code"]` (the ones this account
    can give; only `["otp"]` with two-step on). `email_code` counts only for an account with neither a password nor two-step; for any other it is
    `422 invalid_code`, and `POST /api/account/proof-code` answers `409 proof_code_not_needed`.
  - Every way to add a way in (two-step, a passkey) asks for the proof when its ceremony starts, and the ceremony is
    the only way to finish, so a device on its own (a stolen token) cannot add one. The account holder gets an email
    when one was added from an app (see 7 and 8).
- **Field error codes**: every `422 validation_failed` from these routes keeps `errors` (`{"field":
  ["message"]}`, as today). Next to it, `error_codes` gives `{"new": [{"code": "too_short", "min": 12},
  {"code": "needs_numbers"}]}`, so the apps can write their own words (Urdu).
  - Codes: `required`, `too_short` (`min`), `too_long` (`max`), `needs_letters`, `needs_numbers`, `same_as_current`,
    `invalid_characters`, `invalid_email`, `same_as_now`, `email_taken`, and since 2.0.0-bn `password_compromised` (a
    new password known from a data leak).
  - For images: `invalid_image` with `reason` = `format` | `broken` | `too_small` (under 128 px) | `ratio` |
    `too_many_pixels`.
- Rate limits are per person, not per device. Going over answers `429 rate_limited` with `Retry-After`.
- Every change is written to the audit log (see the last section). Logs never contain passwords, codes, secrets,
  otpauth URIs, recovery codes or picture bytes.
- Every rule comes from the service the console already uses (Password::defaults, Filament's email change,
  AppAuthentication, Passkeys, WebSessions, AccountDeletion), so the web and the apps never disagree.

#### The endpoints, with their ability and limit
- `GET /api/account/security` — `config:read`: sign-in methods, browsers, devices, events.
- `POST /api/account/proof-code` — `sessions:write`: an email code for proof (5 an hour).
- `PATCH /api/account` — `sessions:write`: the name (10 an hour).
- `POST /api/account/avatar` — `sessions:write`: a profile picture (10 changes an hour with removing).
- `DELETE /api/account/avatar` — `sessions:write`: removes it.
- `GET /api/avatars/{user}/{version}` — signed URL, no token: the picture itself (see "Avatar URLs").
- `POST /api/account/email` — `sessions:write`: starts an email change (3 an hour).
- `POST /api/account/email/confirm` — `sessions:write`: the code (5 attempts an hour).
- `DELETE /api/account/email` — `sessions:write`: cancels it.
- `PUT /api/account/password` — `sessions:write`: changes or sets the password (5 an hour).
- `PATCH /api/account/devices/{id}` — `sessions:write`: renames a device of any of the person's workspaces.
- `DELETE /api/account/devices/{id}` — `sessions:write`: signs one out.
- `DELETE /api/account/browsers/{id}` — `sessions:write`: signs a console browser out.
- `DELETE /api/account/google` — `sessions:write`: unlinks Google (proof).
- `POST /api/account/passkeys/options` — `sessions:write`: starts a phone passkey (proof; 10 an hour).
- `POST /api/account/passkeys` — `sessions:write`: saves it.
- `PATCH /api/account/passkeys/{id}` — `sessions:write`: renames one.
- `DELETE /api/account/passkeys/{id}` — `sessions:write`: removes one (proof).
- `POST /api/account/two-factor` — `sessions:write`: starts two-step (proof; 10 an hour).
- `POST /api/account/two-factor/confirm` — `sessions:write`: turns it on, answers the recovery codes.
- `POST /api/account/two-factor/recovery-codes` — `sessions:write`: new recovery codes (proof).
- `DELETE /api/account/two-factor` — `sessions:write`: turns it off (an authenticator or recovery code).

#### 1. `GET /api/account` gains these fields
`"avatar_url": "https://…" | null` and `"avatar_version": 3 | null` (see "Avatar URLs" below; `null` means the apps
show initials), `"has_password": true`, `"pending_email": "new@example.com" | null`, `"pending_email_expires_at"`,
`"passkeys_available": true` (false when the server is not set up for phone passkeys).
`pending_email` is `null` again once the change was confirmed (by code or by link), cancelled, blocked or expired.

#### 2. Name
`PATCH /api/account {"name": "Hassam"}`: 1 to 120 characters, trimmed at both ends.
- Allowed: letters, marks and numbers of any script, spaces, `.`, `'`, `-`, `(`, `)`, `,`, and, inside a name, U+200C/U+200D
  (ZWNJ/ZWJ, which Urdu and Persian need) and U+200E/U+200F (LRM/RLM).
- Rejected rather than stripped, with `invalid_characters`: other control and format characters, including the bidi
  embeddings, overrides and isolates U+202A–U+202E and U+2066–U+2069. The answer is
`200` with the account as in `GET`. Limit: 10 an hour.

#### 3. Profile picture
- `POST /api/account/avatar` takes multipart `image`: JPEG, PNG or WebP (decided from the bytes, not the name or
  type), at most 5 MB, at most 25 MP, aspect ratio at most 4 to 1. The phone converts HEIC before upload. The server
  decodes the picture, crops it to a centred square and saves WebP copies at 512 px and 128 px. EXIF, GPS and every
  other piece of metadata are dropped. The answer is `200 {"avatar_url": "…", "avatar_version": 1763700000}`. A JPEG
  is turned upright by its orientation first. The version is a number that only grows (a timestamp), never reused,
  even after a removal.
- Errors:
  - `422 invalid_image` for an unknown format, a broken file or the wrong size;
  - `413 too_large`;
  - `503 server_busy` with `Retry-After: 5`, from the same picture limit as screens.
- **Avatar URLs**:
  - Every `avatar_url` comes with `avatar_version`, an integer that changes only when the picture changes. The apps
    cache the picture by person id and `avatar_version`, and keep showing the cached copy offline.
  - The URL is signed, has the version in it, and is valid for 7 days. A new URL for the same version is the same
    picture, so there is nothing to download again.
  - An expired or wrong signature answers `403` and a version that has been replaced or removed answers `404`, both
    with an empty body. The apps then use their cached copy or the initials quietly, and refresh the URL on their
    next read.
  - Sizes: `?size=128` (default) or `512`.
- `DELETE /api/account/avatar` → `204`, and the stored copies are deleted.
- Limit: 10 changes an hour, for adding and removing together.
- `avatar_url` and `avatar_version` appear beside every person the API already shows:
  - Shared with me `from`;
  - a sent item's `to[]`;
  - `GET /api/account` itself (the person's own).
  `GET /api/account` `workspaces` and audit entries name no other person today, so they carry none; a person added
  there later gets the two fields with it. Since 2.0.0-aa an activity item about a person carries them in `actor`. A URL is only given where the person is already shown, and
  erasing the account deletes the picture.

#### 4. Email change
1. `POST /api/account/email {"email", …proof}` → `202 {"pending_email", "pending_email_expires_at"}` (expires after
   60 minutes).
   - The new address gets a 6-digit code and the console's verification link, and either one confirms.
   - The old address gets the usual notice with "This wasn't me", which blocks the change.
   - Errors:
     - `422 email_taken`;
     - `422 validation_failed` (the address is not valid, or is the same as now);
     - the proof errors listed above.
   - The address is checked first (`invalid_email`, `same_as_now`), so a one-time code is not used up by a mistyped
     address; `email_taken` is said only after the proof.
2. `POST /api/account/email/confirm {"code"}` → `200`, with the account carrying the new `email` and
   `pending_email: null`.
   - The change is audited, other browsers are signed out and "remember me" is renewed.
   - The change opens a 7-day **restore window**, anchored to the address before the first change (A). A change made
     in the console during the window keeps the window and A. A gets "Your email address was changed" with **Put my
     address back**: a signed link for the whole window that needs no sign-in (whoever changed it may hold the
     account). The new address (B) is told that A got it. The link opens a page whose button puts A back (confirmed)
     and **resets every way in**: every passkey, the Google link and two-step (with its recovery codes) are removed,
     the password stops working and a reset link goes to A, and everything is signed out (audited as
     `email_change_reverted`). B is told of the restore too. The link works once (under a lock of the account's row).
   - **A is reserved during the window:** no account can be given it or changed to it (sign-up, a member added with a
     password, staff, the console's change, an app's change answer `email_not_allowed`, `email_taken` or a field error),
     so nothing can block the restore. The database compares it as it compares addresses (a column of users.email's own
     collation), so another case or an accented lookalike is the same address. At the restore only an account with A
     made before the change can block it.
   - **A change proven with the account's two-step code**, when two-step has been on for at least 7 days and its recovery
     codes were last made at least 7 days ago (on any path, the console's too), opens no window and sends no link: A is told of the change and to contact
     support, so a mailbox someone else reads cannot take the account back. Any other change gets the link.
   - While the window is open, and after a restore until the new password is chosen (or the owner signs in again) or
     24 hours have passed, whichever is later, `POST /api/account/email` answers `409 email_change_locked {"until"}` before any proof, so a chain of
     changes cannot move the restore link to an address the changer controls.
3. `DELETE /api/account/email` → `204` cancels a pending change.
4. Noticing a confirmation made by link in a browser: there is no push for it. While the "Check your new
   address" screen is open, the app reads `GET /api/account` every 10 s until `pending_email` is `null` or the change
   expires, and again on resume.
5. "This wasn't me" in the old address's email cancels the change (audited as `email_change_blocked`) and
   signs out every device and browser, because whoever asked knew the password or a code. That email and the page it
   opens tell the person to change their password. The app's next call gets `401`, and the app goes to sign-in.

Limits: 3 requests an hour; 5 code attempts an hour, after which the change is cancelled.

#### 5. Password
- `PUT /api/account/password {"current": "…" | null, "new": "…", "sign_out_others": true}` → `204`.
  - `current` is required when `has_password` is true. An account made with Google sets a first password with proof
    instead (an `otp` or `email_code`).
  - `sign_out_others` is true by default. It does what Sign out everywhere does (every other device, every browser,
    sign-in and pairing codes not used yet, connected apps, "remember me"). This device's token stays
    valid: the answer is `204` with nothing to sign in again and no new token.
  - Errors:
    - `422 wrong_password` for the current password, counted by SignInGuard like a failed sign-in;
    - `422 validation_failed` with field errors on `new` (too short, missing letters or numbers, the same as the current one)
      or on `current` (`required`). The rules on `new` are checked before the proof, so a one-time code is not used up
      by a password that is too short; `same_as_current` only after it.
    - for an account without a password: the proof errors listed above.
  - Limit: 5 an hour, on top of the sign-in throttles.
  - The account holder gets an email "Your password was changed" naming the device.
- `GET /api/auth/options` gains `"password_rules": {"min": 12, "letters": true, "numbers": true}`, so the apps can check
  before sending. The server still decides.

#### 6. Sign-in methods, browsers and devices
- `GET /api/account/security` returns:
  ```json
  {"password": true, "google": {"linked": true, "email": null},
   "passkeys": [{"id", "name", "created_at", "last_used_at"}],
   "two_factor": {"enabled": true, "recovery_codes_left": 7},
   "browsers": [{"id", "agent": "Chrome on macOS", "country": "PK", "last_active_at", "current": false}],
   "devices": [{"id", "name", "platform", "app_version", "last_seen_at", "paired_at", "current", "workspace": {"id", "name"}}]}
  ```
  `google.email` is `null`: the server keeps only Google's id of the person, not the Google address. A browser's `id`
  is opaque (never the session itself) and works only for `DELETE /api/account/browsers/{id}`; `current` is always
  false for the apps, which are not browsers. `devices` covers every workspace the person belongs to, as on the web. Each device also has
  `"status": "active" | "signed_out"` and `"signed_out_at"`, and signed-out devices are listed for 30 days.
  The answer also has `"events"`: the latest 50 audit entries, the same shape as `GET /api/security`, which is the one
  the apps should use from 2.0.0-l on. `GET /api/security` stays as it is for older apps.
- `PATCH /api/account/devices/{id} {"name"}` → `200`, and `DELETE /api/account/devices/{id}` → `204`, for a device in
  any of the person's workspaces. Errors: `404 device_not_found`, and `409 current_device` as for
  `/api/devices/{id}` (which stays limited to the current workspace).
- `DELETE /api/account/browsers/{id}` → `204`. Error: `404 browser_not_found`.
- `DELETE /api/account/google {…proof}` → `204`. Error: `409 last_sign_in_method` when there is no password and no
  passkey left. Limit: 10 an hour with passkey options and removal. The account holder gets an email.
- `DELETE /api/account/passkeys/{id} {…proof}` → `204`. Errors: `404 passkey_not_found`, and `409 last_sign_in_method`.
  Limit: 10 an hour (as above). The account holder gets an email naming the passkey.
- `PATCH /api/account/passkeys/{id} {"name"}` → `200` renames one.

#### 7. Two-step (authenticator app)
1. `POST /api/account/two-factor {…proof}` (the password, or an `email_code` for an account made with Google) →
   `200 {"ceremony": "…", "secret": "BASE32…", "otpauth_uri": "otpauth://totp/…",
   "issuer": "EchoLedger", "label": "h…@example.com", "digits": 6, "period": 30, "algorithm": "SHA1"}`.
   - Nothing is saved until it is confirmed, and a ceremony is valid for 10 minutes.
   - The proof is asked here, and only this ceremony (of this person) can be confirmed, so a device on its own cannot
     enrol its own authenticator. `409 already_enabled` comes before the proof, so nothing is used up.
   - Errors: `409 already_enabled`, and the proof errors listed above.
   - Limit: 10 an hour.
2. `POST /api/account/two-factor/confirm {"ceremony", "code"}` → `200 {"recovery_codes": ["…" ×8]}`. Recovery codes
   are shown only here and on regeneration, and are never sent again. Error: `422 invalid_otp` (also for a ceremony
   that ended, expired or is someone else's; 5 wrong codes end a ceremony). The account holder gets an email "Two-step
   sign-in is on" naming the device, never the secret.
3. `POST /api/account/two-factor/recovery-codes {"otp"}` → `200 {"recovery_codes": […]}`. The old codes stop working.
   The proof is an authenticator or recovery code, never a password alone. Limit: 10 an hour with starting two-step and
   turning it off. Errors: `409 not_enabled` without two-step
   (before any proof), `422 invalid_otp`. The account holder gets an email "New recovery codes were made" naming the
   device, never a code.
4. `DELETE /api/account/two-factor {"otp"}` → `204`. The proof here must be an authenticator or recovery code, never
   only a password or `email_code`; otherwise anyone who controls the email could turn two-step off. A person who has
   lost both gets help from support, as on the web. Error: `409 required_for_staff` for platform staff. Without
   two-step on, the answer is `204` and nothing changes. The account holder gets an email "Two-step sign-in is off"
   naming the device.

#### 8. Passkeys on the phone
1. `POST /api/account/passkeys/options {…proof}` → `200 {"ceremony": "…", "options": {…WebAuthn PublicKeyCredentialCreationOptions JSON…}}`.
   - The proof is asked here, and only this ceremony (of this person, used once) can add the passkey.
   - The rp id is the website's (the console host, or the older name the server keeps passkeys on), the same passkeys as
     the website. Use `options.rp.id` as given.
   - The options are valid for 5 minutes.
   - Errors: `409 too_many_passkeys` (10), `409 passkeys_unavailable` when `passkeys_available` is false, and the proof
     errors listed above.
   - Limit: 10 an hour.
2. `POST /api/account/passkeys {"ceremony", "name", "credential": {…registration response JSON…}}` → `201
   {"id", "name", "created_at"}`. Errors: `422 invalid_passkey` (also for a ceremony that was used, expired or is
   someone else's), and `422 validation_failed` on `name`, which follows the rules of a person's name (section 2) at
   up to 80 characters (`invalid_characters`, `too_long`); no name is "Passkey". `PATCH` takes the same rules. The account holder gets an email "A passkey was added" naming the passkey and the device.
3. The Android origin `android:apk-key-hash:<base64url of the signing cert SHA-256>` is accepted next to the console
   origin, built from `echoledger.android_app.fingerprints` (`ECHOLEDGER_ANDROID_FINGERPRINTS`; empty by default, so a
   server sets its release key and a local `.env` the debug keys, see `.env.example`). `/.well-known/assetlinks.json` gains the
   `delegate_permission/common.get_login_creds` relation, which Credential Manager needs.
4. The desktop app opens `https://<console>/app/settings/security/passkeys`, a stable link added by B9 that
   redirects to wherever the console's passkeys section is (classic Profile or the v2 Sign-in & security), after
   sign-in if needed. WebView2 and WKWebView ceremonies are out of scope.
5. When `passkeys_available` is false (no Android signing key configured, for example on a self-hosted server), the
   phone hides "Add a passkey" and shows "Manage passkeys on the website".

#### 9. Keep my account
Asking for deletion signs the account out everywhere (`AccountDeletion::schedule`), so no app is signed in to cancel
it. The fix is in sign-in:
- During the 7-day grace, `POST /api/auth/password` and `POST /api/auth/device/token` answer
  `403 deletion_scheduled {"deletes_at"}`. Until now they answered `403 not_allowed`; an older app shows the message
  as before. `POST /api/auth/code/verify` (the email code) does the same, and the email code stays good for the call
  with `keep`, so an account without a password can keep itself too.
- The answer comes only once the password (or email code) and the two-step code are right, and after the account's
  own state: a suspended or unconfirmed account gets `account_suspended` or `email_not_verified` first. The two-step
  code is checked without being used up (a code used already is refused, as at any sign-in), so the call with `keep`
  sends the same one.
- The app then asks "Keep my account?" and repeats the same call with `"keep": true`. That cancels the deletion
  (audited as `account_deletion_cancelled`, and the account gets an email) and signs in as usual (`201`).
- Browser sign-in (desktop, and the phone's browser path) gets the same: `POST /api/auth/device/token` answers
  `403 deletion_scheduled`, the one-time code stays valid for its 5 minutes, and the same call with `"keep": true`
  cancels the deletion and signs in.
- `keep` counts only after the whole sign-in has passed: password, `otp`, SignInGuard and the staff rules.
- An app that does not know `deletion_scheduled` shows its message as a plain error ("This account is being
  deleted on <date>. Sign in on the console and choose Keep my account."), tested.
- The proof is the sign-in itself (password with `otp`, or the browser sign-in), so there is no extra endpoint and no
  token that is only half valid.

#### Audit events (added to "Security centre")
These are new: `name_changed`, `email_change_requested`, `email_changed`, `email_change_cancelled`,
`email_change_blocked`, `avatar_changed`, `avatar_removed`, `recovery_codes_regenerated`, `passkey_renamed`.

`email_change_reverted` is new too: the original address's "Put my address back". `email_changed` is written for every change of address (the console's link, an app's code, staff).

These already exist and are now also written from the apps: `password_changed`, `mfa_enabled`, `mfa_disabled`,
`passkey_added`, `passkey_removed`, `web_session_revoked`, `google_unlinked`, `account_deletion_cancelled` ("Keep my
account", the same event as the console's).

Summaries never contain the addresses in full ("Email changed to h…@example.com").

The account holder's emails about these changes (two-step on or off, new recovery codes, a passkey added or removed,
the password changed, Google unlinked) name the
device and the passkey as plain text: every character but letters, marks, numbers and spaces is written as a
character reference and control and direction characters are dropped, so a name can never become a link, an image or
emphasis.

## Security centre (since v1.1)

The console's Security page lists signed-in browsers, paired devices and the audit log. Device apps read the same
devices and the latest 50 audit entries, and can revoke another device of the owner. Audit entries are kept for 365
days and never contain passwords, keys or secrets; `actor` is `web` (console), `device` or `system`.

Audited events: `login`, `passkey_login`, `login_failed`, `logout`, `web_session_revoked`, `session_deleted`,
`transcript_exported`, `sessions_exported`, `share_created`, `share_revoked`, `device_paired`, `device_revoked`,
`device_token_rotated`, `password_changed`, `mfa_enabled`, `mfa_disabled`, `passkey_added`, `passkey_removed`,
`credentials_changed`.

### `GET /api/security` — `config:read` (since v1.1)
```json
{"devices": [{"id": "01JB…", "name": "Pixel 9", "platform": "android", "app_version": "1.1.0",
              "last_seen_at": "…", "paired_at": "…", "current": true}],
 "events": [{"id": 812, "event": "session_deleted", "label": "Recording deleted",
             "summary": "Recording deleted: Acme kickoff", "actor": "device", "device": "Work laptop", "at": "…"}]}
```
`device` names the device that did it (`"A removed device"` once it is revoked), `null` for the console and the
system.

### `DELETE /api/devices/{id}` — `sessions:write` (since v1.1)
Revokes another paired device of the owner: its tokens stop working at once; its recordings stay. `204`;
`404 device_not_found`; `409 current_device` for the device making the request (it signs itself out with
`POST /api/devices/sign-out`).

---

## v2.1: flags, Activity, upload retries, the badge, states and the profile (since 2.0.0-r)

docs/PLAN_V2_1_POLISH.md, BE-02 to BE-06, and its five feature flags. Additions only: no field is renamed or removed,
and an app that does not know a new field ignores it.

### 1. The v2.1 interface flags
`ui_flags` (`GET /api/config`, `GET /api/account/ui`) gains five flags, since 2.0.0-s a sixth and since 2.0.0-v a seventh, each `false` on an
older server:

| Flag | What it turns on |
|---|---|
| `v21_aftercall_notify` | phone: the after-call notification with Transcribe and Delete; swiping it away keeps the audio only |
| `v21_aftercall_card` | desktop: the small after-call card |
| `v21_panel_flyout` | every app: under 1200 px the panel is hidden until opened instead of disappearing; opened, it sits beside the page from 900 px and over it below |
| `v21_zoom` | desktop and web: zoom in Settings › Appearance |
| `v21_preview_pane` | desktop and web: the Library's preview pane |
| `v21_win_titlebar` (since 2.0.0-s) | desktop on Windows: the custom title row |
| `v21_urdu` (since 2.0.0-v, an addition) | desktop: the app's words in the account's language, Urdu (`language` of `GET /api/account`) |

They work like `live_assist`: the admin sets each to `off` (only the admin's lists: people, workspaces, a share of
accounts) or `everyone`. There is no `opt_in`, and the person's design choice (`design`, `ui_classic`) does not change
them; an app applies a v21 flag only on the screens of the design it is showing. All seven start `off` with empty
lists, so they answer `false` for everyone until the admin adds someone to a list.

### 2. Activity: one item per recording and event (BE-02)
- The server keeps one Activity item per recording and kind (`session_id`, `kind`). When the same thing happens to the
  same recording again (its upload fails again, its transcript fails again, it is shared with you again), the item is
  updated instead of a new one being added: `at` becomes the new time, it is unread again, the title and body are the
  latest, and `repeat_count` goes up by one. Items without a recording (the monthly limit, a new device, upgrades) are
  never merged.
- Every item gains:
  - `repeat_count`: how many times it happened (1 for most);
  - `group`: `"upload_failed"` for an upload failure, otherwise `null`;
  - `resolved`: `true` once what the item asked for is done; for now that is an upload failure whose recording has
    since reached the server (it then reads "Uploaded" and is read). Otherwise `false`.
- Items that were already there before 2.0.0-r are merged by a one-time migration that runs with the deploy of
  2.0.0-r, not when the list is read. For each person, recording and kind it keeps the newest item. Its `repeat_count`
  becomes the number of items merged, and it is unread when any of them was. Running it again changes nothing, and
  the deploy's check confirms that no two items share a person, a recording and a kind.
- `GET /api/activity` takes `group` (`upload_failed`) to list only that group's items, newest first.
- `GET /api/activity/groups` — `library:read`: the groups that hold at least one unresolved item:
  `200 {"data": [{"group": "upload_failed", "count": 3, "unread": 2, "session_ids": ["01JB…", …], "at": "…"}]}`.
  `count` is the group's unresolved items, `at` the newest one's time. The apps show it as one line, for example
  "3 recordings didn't finish uploading · Retry all", and open it to the group's items.

### 3. Upload retries and Retry all (BE-03)
- `GET /api/config` gains `"upload_retry": {"after_seconds": [60, 300, 1800], "then": ["network_change", "app_start"]}`.
  The apps retry a failed upload on their own 1, 5 and 30 minutes after it failed, and after that on a network change
  or when the app starts. The server says it, so every app follows the same schedule; the uploads stay the device's.
- `POST /api/activity/retry-all` — `sessions:write`, throttled (6/min/device): takes `{"group": "upload_failed"}` and answers
  `202 {"retry_requested_at": "…", "count": 3}`. Only the devices hold the files, so the server asks them: from then on,
  `GET /api/activity` and `GET /api/activity/groups` carry `"retry_requested_at"` (the person's latest Retry all, or
  `null`). An app that sees it newer than its own last run retries every failed upload it holds at once, then
  records the time it ran, so one Retry all runs once on each device. A device with nothing failed does nothing. A
  recording that is already `ready` on the server is never sent again: an app retries only its own uploads that
  failed, and the server answers a `complete` for a `ready` recording with `ready` (as since v1.1). The console's
  Retry all sends the same request. `422` for any other `group`.
- When an upload that had failed reaches the server, its `upload_failed` item becomes `resolved` and read (see 2).

### 4. The badge (BE-04)
`GET /api/badge` — `library:read`: `200 {"count": 4, "label": "4", "tone": "accent"}`. It is the one number on the
Activity icon in every app and in the web console.
- `count`: unread Activity items that need action, plus calls waiting for the person's choice after a call (Transcribe,
  Save audio only or Delete; since 2.0.0-z only once the call is over, never during it). Items that need action are
  a failed transcript or upload, the monthly limit reached, a missed recording, and an answer to an upgrade request. A
  merged item counts once, and a resolved one never counts.
- `label`: `null` at 0, the number up to 99, then `"99+"`.
- `tone`: `"danger"` when one of the counted items is a failure (since 2.4.1 also that the site cannot send mail), else
  `"accent"`.
- The apps refresh it with the Activity list, on resume and after they act on an item. The Library itself has no
  badge; its Needs you count is in the panel.

### 5. The glossary's states (BE-05)
Each recording has one state, from its one Status (`facets.status`, "Library filters"), with one name in every app:

| `facets.state` | Name | On a list row |
|---|---|---|
| `transcribed` | (nothing) | the transcript's first words |
| `audio_only` | Audio only | grey text, no coloured chip |
| `transcribing` | Transcribing… | a small spinner and the text |
| `waiting_to_upload` | Waiting to upload | grey text |
| `failed` | Failed · Retry | red text and a retry icon (the only red on rows) |
| `waiting` | Waiting | a call waiting for the person's choice after a call (Transcribe, Save audio only or Delete), in Needs you only. Since 2.0.0-z only once the call is over (see `PATCH /api/sessions/{id}`); a call still being recorded is `waiting_to_upload` and is not in Needs you |

- Every library item's `facets` gains `state`. `transcribed` comes from Status `transcribed`, `audio_only` from
  `not_transcribed`, and `failed` from `failed`. Status `processing` gives `waiting` while the session is `recording` and
  the call is waiting (since 2.0.0-z: over, or started more than 4 hours ago), `waiting_to_upload` while it is
  `uploading` or a call still being recorded, and `transcribing` otherwise.
- `GET /api/library/facets` gains `states`, counted like `kinds`: of the recordings the filters and the search keep,
  how many are in each state. All six keys are always there, and they add up to `total` (a call still waiting is not
  in `total`, so `waiting` is 0 there).
- "Not transcribed" is not a name any more: the view is **Audio only**. It is Status `not_transcribed`, so its count is
  `library.not_transcribed`. `library.audio_only` and `status=audio_only` keep their 2.0.0-j meaning (recordings saved
  as audio only by choice), which is a part of it. Failed recordings are in **Needs you**.
- `waiting_to_upload` covers only what reached the server as a session still `uploading`, or (since 2.0.0-z) a call
  still being recorded (`recording`, not waiting yet). A recording that has not reached the server at all is the app's
  own, and the app shows it with the same name.
- The Status filter keeps its four values: no state is a filter value, so saved views stay readable by older apps.
  `processing` is shown as "In progress", and the apps show its parts from `states`, for example "2 transcribing ·
  1 waiting to upload". The parts are `transcribing` and `waiting_to_upload`, and they are given while the Status
  filter keeps `processing`, which is when they add up to its count. Each row still shows its own state.

### 6. The profile inside the apps (BE-06)
- `GET /api/account` gains:
  - `"language"`: the apps' and the console's interface language, `"en"` or `"ur"`. It is the same setting as the web
    console's language, so a change shows everywhere.
  - `"avatar_color"`: 0 to 7, the colour of the initials' circle when there is no photo. It indexes the tokens' 8
    colours, in order: teal, blue, cyan, olive, pink, orange, green and slate (since 2.0.0-u; 2.0.0-r named 2 and 3
    indigo and purple, which the design does not use).
- Everywhere a person is shown with `avatar_url` (2.0.0-l), `avatar_color` is given beside it.
- The server picks the colour once, at sign-up, so it is the same on every device. People who signed up earlier get
  one from their id, once, and keep it.
- `PATCH /api/account` takes `language` and `avatar_color` beside `name`. Each is optional, at least one is needed,
  and the answer is the account as in `GET`.
  - `422 validation_failed` for a language other than `en` or `ur`, or a colour outside 0 to 7.
  - Since 2.0.0-dc also `spoken_to_as`: `"her"`, `"him"`, or `null` for "not said", which is how every account starts. Only
    the person says it, and nothing is worked out from their name or voice.
    - `GET` has it, and `PATCH` takes it, only while Madad is open on the server and `md_window` or `md_people` is on for
      the person in the device's workspace. Else the key is not in the answer, and `PATCH` treats it like any field it does
      not know: beside a `name` it is ignored, alone it is `422 validation_failed` on `name`. **Clients:** no key is
      "not said"; the apps show the choice with `md_window`, never because of the key.
    - It stands in the account's export while it is open, and always once the person has said it: turning Madad off
      deletes nothing. It goes with the account.
  - The limit is 10 an hour, shared with the name.
- The profile picture is unchanged: `POST` and `DELETE /api/account/avatar` (2.0.0-l). The website is only for billing.

---

## Call rules (since 2.0.0-w)

docs/PLAN_CALL_RULES.md and docs/PLAN_CALL_CHOICE.md: which calls are recorded, transcribed or kept as audio only,
decided by the person's rules so that most calls need no question. The server keeps the rules for the person's whole
account (every device, every workspace) and checks them. The apps apply them (decision 25):
- A `dont_record` for a Source, a contact group or the default is decided on the device before capture starts, so
  nothing is written for that call.
- A `dont_record` for a contact: Android (the Full build) reads the number while the phone rings, so nothing is
  captured either. The desktop and the Play build know the contact only once the call is under way (a name from the
  call's window, the call log after the call), so they stop capture and delete what was written as soon as the
  contact is known, and nothing is uploaded. The apps and the console describe such a rule in exactly those words,
  never as "nothing is recorded".

**Behind the interface flag `call_rules`.** It is like the v2.1 flags: `off` for everyone but the admin's lists at
first, no `opt_in`. While it is `false` for the person, `ui_flags.call_rules` is `false`, `GET /api/config` has no
`call_rules`, every `/api/call-rules` route answers `404 not_found` as a route that is not there, and the apps keep
their per-device "After each call" setting as before. An app that does not know the flag never sees any of it.

### The choices
The same four words everywhere (the card, the pill menu, Settings, the console, the website):

| Value | Words | What happens to the call |
|---|---|---|
| `ask` | Ask me | Recorded; the after-call card asks (Transcribe, Delete; doing nothing saves audio only) |
| `always_transcribe` | Transcribe every call | Recorded and transcribed, no question (the upload sends `"transcribe": true`) |
| `always_audio` | Save audio only | Recorded, kept as audio, no question (`"transcribe": false`); it can be transcribed later |
| `dont_record` | Don't record | Never recorded: capture does not start for that call |

Transcribing still follows the plan: on Free without an own key, and when the month's minutes cannot cover it, the
recording is kept as audio only and the usual `needs_transcription_key` or `budget_exceeded` answers apply. A rule
never spends minutes the plan does not have.

### Which rule wins
Rules, the default's `dont_record` and short calls apply only to calls an app records automatically. A recording the
person starts by hand (decision 28: the Record button, a widget, the menu bar) is their own act: it ends with the
Ask me card, and nothing skips or deletes it.

For a call, an app takes the first of these that has a rule, and uses its action:
1. **The contact**: a rule for the other person's number (or, without a number, their name).
2. **The contact's group**: `favourites`, then `saved_contacts`, then `unknown_numbers` (a number not in the phone's
   contacts). Only Android (the Full build) knows these: it looks the number up in the contacts and their favourites,
   and asks for the contacts permission only once a group rule exists. The desktop offers no group rules, and an app
   that cannot look the number up skips this step.
3. **The Source**: a rule for the app the call is in (`whatsapp`, `zoom`, `google_meet`, `microsoft_teams`, …: any
   `source_app` value).
4. **The default**: the person's `after_call`.

A rule whose action is `ask` means "follow the default" for that step's contact, group or Source and stops the
search there: the person called is asked about as the default says, even if a later step has a rule, **except that a
`dont_record` at a later step (the group, the Source, or the default itself) still applies**: privacy first. "Ask me"
for Ahmed and "Don't record" for Zoom: a Zoom call with Ahmed is not recorded. A rule with any other action at an
earlier step wins as before: "Transcribe every call" for Ahmed records him even on Zoom.
After the call, a project with "Always transcribe calls in this project" (`transcribe_calls: "always"`) still turns
an `ask` or `always_audio` result into a transcript when the call is filed into it, as before; it never undoes a
`dont_record`, since there is no recording.
**Short calls**: with `short_calls: "dont_keep"` (the default), a call shorter than `short_call_seconds` (30) and a
missed call are not kept, whatever the rules say: the app deletes the audio when the call ends, and nothing is
uploaded. With `"keep"` they follow the rules like any call.

### `GET /api/config`
Gains, only while the flag is on:
```json
"call_rules": {"after_call": "ask", "ask_when": "after_call", "short_calls": "dont_keep", "short_call_seconds": 30,
               "version": 12}
```
`after_call` is `null` when the person never chose on any device (see the first sync below). `version` goes up by one
with every change to the settings or the rules: an app that holds an older `version` reads `GET /api/call-rules`.

### `GET /api/call-rules` — `config:read`
```json
{"after_call": "always_audio", "ask_when": "after_call", "short_calls": "dont_keep", "short_call_seconds": 30,
 "version": 12, "updated_at": "…",
 "rules": [{"id": "01JC…", "kind": "contact", "number": "+923001234567", "name": "Ahmed Khan", "action": "always_transcribe",
            "created_at": "…", "updated_at": "…"},
           {"id": "01JC…", "kind": "group", "group": "favourites", "action": "dont_record", …},
           {"id": "01JC…", "kind": "source", "source_app": "zoom", "action": "always_transcribe", …}]}
```
Rules come in the order above (contact, group, Source), then by name. The person's own only.

### `PUT /api/call-rules/settings` — `sessions:write`
`{"after_call": "always_audio", "ask_when": "at_start", "short_calls": "keep"}`, any of them → `200` with the whole
answer of `GET /api/call-rules`. `ask_when` is `after_call` (default) or `at_start` (a short banner when the call
connects; see PLAN_CALL_CHOICE). `after_call` cannot be set back to `null`.
**First sync:** when the flag turns on, an app reads `GET /api/call-rules`. If `after_call` is `null`, it sends its own
device's choice once with this route, and the account takes it. If it is set, the app takes the account's choice and
drops its own. After that, a change on any device is a `PUT`, and the last one wins.

### `POST /api/call-rules` — `sessions:write`
One rule: `{"kind": "contact", "number": "+92 300 1234567", "name": "Ahmed Khan", "action": "always_audio"}`,
`{"kind": "group", "group": "unknown_numbers", "action": "ask"}` or `{"kind": "source", "source_app": "zoom",
"action": "always_transcribe"}` → `201` with the rule. There is one rule per contact, group or Source: a second one
for the same replaces its action (and name) and answers `200`.
- `number` is stored as the phone sends it, normalised: a leading `00` (`0011` from Australia) becomes `+`, a trunk `(0)` right after the
  country code is dropped ("+44 (0)20 7946 0958" is `+442079460958`), then spaces, dashes, dots and brackets are
  removed. Matching takes the exact number first; else the one rule with the same number inside its country when one
  side has no country code (since 2.0.0-cv; the last 10 digits before, which the 8 and 9 digits of the Gulf never had
  in common). When two or more rules share that number (the same local number in two countries), none of them matches
  and the call goes on to the next step. A contact without a number (a desktop call known by name only) is matched by
  `name`, ignoring case and extra spaces. A contact rule needs `number` or `name`.
- `name` is for showing only ("For Ahmed Khan: Transcribe every call"), 1 to 120 characters.
- `group` is `favourites` | `saved_contacts` | `unknown_numbers`. `source_app` is any Source but `voice_note` and
  `other`.
- At most 500 rules a person: the 501st is `409 too_many_rules`. Errors are `422 validation_failed` with `errors` and
  `error_codes` (as in "Account and security from the apps").

### `PATCH /api/call-rules/{id}` — `sessions:write`
`{"action": "dont_record"}` and/or `{"name": "…"}` → `200` with the rule. Another person's rule, or one that is gone,
is `404 rule_not_found`.

### `DELETE /api/call-rules/{id}` — `sessions:write`
Removes one rule → `204`; the next call follows the next step of the order. `404 rule_not_found` as above.

### Notes
- Rules are the person's, not a workspace's: the same on every device of the account, whichever workspace the device
  is in. A teammate never sees them, and an admin sees only counts.
- Numbers and names in rules are never written to logs. Erasing the account erases its rules, and "Export my data"
  includes them.
- Limits: 60 changes a minute per person.

### Choices that follow the account (since 2.0.0-x)
CC5 (docs/PLAN_CALL_CHOICE.md): the rest of what the after-call card and Settings › Privacy & data remember, kept for
the account like the rules, so a hint seen or an offer turned down on the phone is not shown again on the Mac. Behind
the same `call_rules` flag; while it is off, each app keeps these on the device as before.

`GET /api/call-rules` gains, and `call_rules` in `GET /api/config` gains the same object:
```json
"preferences": {"hide_live_words": true, "block_screenshots": false, "hint_seen": false,
                "always_offered": false, "streak": {"choice": "always_audio", "count": 2},
                "private_calls_migrated": false}
```

| Key | Default | What it is |
|---|---|---|
| `hide_live_words` | `true` | "Hide EchoLedger's live words in screen shares" (captions, Live Assist, Live Translate). Each app hides them in the way its system allows; on Android 14 and older the phone starts with it off (2.1, MOM-02). |
| `block_screenshots` | `false` | "Block screenshots of EchoLedger" (the app's screens). |
| `hint_seen` | `false` | The card's first-time line "You can change this in Settings › After each call" has been shown. |
| `always_offered` | `false` | The card has offered "Always do this?" once; it never offers it again. |
| `streak` | `null` | The last choice made on the card (`always_transcribe`, `always_audio` or `delete`) and how many times in a row (1 to 99). |
| `private_calls_migrated` | `false` | Since V23-11: "Private during calls" was turned on once for the account by one of its devices (the computer and phone apps send it then); no other device of the account turns it on again. Only `true` or `false`. Before, the server answered it with `422`, so each new device turned the switch on again. |

`GET /api/call-rules` also gains `"declined": [{"kind": "contact", "number": "+923001234567", "name": "Ahmed Khan"},
{"kind": "source", "source_app": "zoom"}]`: the contacts and Sources whose "Always … for Ahmed?" offer (PLAN_CALL_RULES
§3) the person turned down or ignored, newest first. Apps never offer it again for those. It is not in `/api/config`.

### `PATCH /api/call-rules/preferences` — `sessions:write`
Any of the keys above, each on its own: `{"hint_seen": true}`, `{"streak": {"choice": "always_audio", "count": 3}}`,
`{"streak": null}` → `200` with the whole answer of `GET /api/call-rules`. Keys not sent keep their value, so two
devices that change different keys never undo each other; for one key, the last change wins. `version` goes up by
one. A key or a value that is not one of the above is `422 validation_failed` with `error_codes`.

### `POST /api/call-rules/declined` — `sessions:write`
One contact or Source, the same fields as a rule without `action`: `{"kind": "contact", "number": "+92 300 1234567",
"name": "Ahmed Khan"}` or `{"kind": "source", "source_app": "zoom"}` → `201`, or `200` when it is already there (a
number with or without its country code, and a name, match as in a rule). At most 500; past that the oldest goes.
Making a rule for that contact or Source does not remove it.

### `DELETE /api/call-rules/declined` — `sessions:write`
Forgets every turned-down offer ("Show these offers again" in Settings) → `204`.

Numbers and names in `declined` are kept, logged and erased like those in rules. Limits: as for rules.

## Activity centre (since v1.1)

The console bell and the device apps share one list of notifications: `transcript_ready`, `transcript_failed`,
`upload_failed` (a recording did not finish uploading; its device can send it again), `device_paired`, `budget_warn`
(the monthly limit's warning threshold) and `budget_reached`, each budget notice once per month, since v1.5
`shared_with_you` (a teammate sent a recording or a project; see "Sending to a teammate"), and since v1.8
`missed_recording` (a call an app saw but did not record; it needs action, see `POST /api/devices/missed-recordings`).
Since 2.0.0-v, `server_problem`, for super admins only: the server's PHP lacks what uploads need (W-INC-1125). Its
title says what breaks and what is missing ("Uploads are failing: the server's PHP is missing sodium") and its body the
command that fixes it, as plain text; `session_id` is `null`. There is one item per problem: while it lasts the item only
takes the newest words, and once the server's check passes it reads "Fixed: uploads work again" and is `resolved`. It
counts as a problem on the badge (its kind contains `problem`). An app that does not know the kind shows its title
and body as they are. Since 2.0.0-ad a `server_problem` also says that AssemblyAI refuses live sessions for no credit or
a bad key while the super admins' email about it cannot be sent, its title naming what is refused, as the banner's does
("Live sessions refused: no AssemblyAI credit", "…: AssemblyAI does not accept the key", or both): one item per super
admin, `resolved` once the email goes out, the alert is hidden or it ends (see "Refused live sessions"). Since 2.4.1 a
`server_problem` also says that the site cannot send mail ("EchoLedger cannot send mail"): one item per super admin, `resolved`
by itself once mail goes again ("Fixed: EchoLedger can send mail again"). Until then it has `opens: "mail_settings"` (no other
item has the field): what puts it right is the website's page `/admin/settings?tab=email`, which an app may open in the
browser. The badge's `tone` is `danger` while it is unread.
Since 2.0.0-al, `storage_alert` (with `level`: `notice`, `warning`, `urgent`, `full` or `refused`, a call that could not be
saved): see "Storage (since 2.0.0-al)"; it opens the app's storage settings. Since 2.0.0-an, `storage_addon_requested`,
`storage_addon_approved` and `storage_addon_declined`: a storage add-on asked for, added or declined (see "Storage add-ons
(since 2.0.0-an)"); they open the app's storage settings. `storage_addon_ending` (3 days before an add-on ends) and
`storage_addon_ended` (on the end day) open Get more storage with the same pack and period chosen (Renew). Since 2.0.0-aq,
`plan_trial`: the free trial started or ended (see "Free trial and student offer (since 2.0.0-aq)"); it opens Plan &
billing. Since 2.0.0-cc, `request_received`: a message sent with one of the person's request links, with
`request_submission_id` (`null` on every other kind; see "Request messages (since 2.0.0-cc)"). Recordings in the undo bin make none. Read notifications are kept 90 days, unread ones 180. Since 2.0.0-dn an item about a person whose account is erased goes earlier, or
stays without them (an upgrade request's, for staff; `actor` is `null` then). Device apps poll and show
new ones as OS notifications that open `session_id`, outside the quiet hours the person chose on that device.

### `GET /api/activity?limit=` — `library:read` (since v1.1)
Since 2.0.0-r each item also carries `repeat_count`, `group` and `resolved`, the list takes `group`, and the answer
carries `retry_requested_at`: see "v2.1: flags, Activity, upload retries, the badge, states and the profile (since
2.0.0-r)".
`limit` 1-100 (default 30), newest first:
```json
{"data": [{"id": "9b1c…", "kind": "transcript_ready", "title": "Transcript ready", "body": "Zoom call",
           "session_id": "01JB…", "read": false, "at": "…", "actor": null},
          {"id": "4f0a…", "kind": "shared_with_you", "title": "Ana sent you Call with Omar", "body": "for tomorrow",
           "session_id": "01JC…", "read": false, "at": "…",
           "actor": {"id": 12, "name": "Ana", "avatar_url": "https://…", "avatar_version": 1763700000, "avatar_color": 3}}],
 "unread_count": 3}
```
Since 2.0.0-aa every item carries `actor`: the person it is about, or `null`. The server takes the person the item
was written about. For a recording sent to you before then, it takes the sender, as your Shared with me keeps them,
and never anyone else the recording went to. Someone who is no longer on the server gives `null`. The apps show the
picture, or the initials in `avatar_color`, where the item's icon is.

### `POST /api/activity/read` — `library:read` (since v1.1)
`{"ids": ["9b1c…"]}` marks those as read; without `ids`, everything. `200 {"unread_count": 0}`.

---

## Storage (since 2.0.0-al)

Storage is counted per person, in bytes (1 GB = 1024 MB = 1024³ bytes): the audio of their own recordings, their screen
moments and the files of their projects, the Trash included until it is emptied. A recording shared with someone counts
for its owner only. The count changes on every upload and delete; a nightly recount corrects any drift. The total is the
plan's storage (the biggest of the person's workspaces' plans; `null` = Unlimited), plus bonus storage an admin gave,
plus add-ons. A downgrade never deletes anything: the person is over the new total and can only free up space.

Levels (admin-configurable, defaults): `notice` at 80%, `warning` 90%, `urgent` 95%, `full` 100%, else `ok`. The
person is told by Activity (`storage_alert`, one item per person that takes the newest words; it is `resolved` once
space is freed below every level) and by email (English or Urdu, the account's language; off with the Usage email
choice), at most: notice once each way; warning a notice a day and one email; urgent two notices a day and an email a
day; full three notices a day and an email a day. None go out in the quiet hours (22:00–08:00 Asia/Karachi by default).

At `full` (used ≥ total), new recordings, screen moments, project files and files sent through request links answer
`507 storage_full`; so does a recording that would not fit with the person's uploads still under way (started, not
stored yet, active in the last 24 hours). Apps before 2.2.0 (by the call's `X-App-Version` header, else the device's
stored `app_version` (since 2.0.0-ao, so an app updated in place gets the `507` on its first call); desktop and phone;
every 2.0.x and 2.1.x) get the same body as
`403 limit_reached` (from v1.6) or `403 storage_limit_reached` (before v1.6), the codes they already keep the recording for. Everything else keeps working: reading, playing, search, Ask, export, delete, restore and
transcribing audio already stored.
```json
{"message": "Storage full: new recordings can't be saved to your account. Free up space or get more storage.",
 "code": "storage_full", "limit": "storage_bytes", "used_bytes": 2147483648, "total_bytes": 2147483648,
 "incoming_bytes": 5242880, "level": "full", "full_device_days": 7, "actions": ["free_up", "get_more"]}
```
`full_device_days` (0–14, the plan's) is how long the app keeps a recording it could not send before it asks the
person what to do with it.

### `GET /api/v1/storage` — `library:read`
Always the device's own person, whatever workspace:
```json
{"data": {"used_bytes": 1932735283, "total_bytes": 2147483648, "free_bytes": 214748365, "percent": 90.0,
          "level": "warning", "hours_left": 14.6, "bytes_per_hour": 14680064,
          "breakdown": {"audio": 1800000000, "screens": 100000000, "files": 20000000, "trash": 12735283},
          "plan": {"key": "free", "name": "Free", "storage_bytes": 2147483648},
          "bonus_bytes": 0, "addon_bytes": 0, "addons_allowed": false, "full_device_days": 7, "retention_days": 30,
          "levels": {"notice": 80, "warning": 90, "urgent": 95, "full": 100},
          "text": "1.8 GB of 2 GB used",
          "addons": [], "get_more_url": "https://<server>/app/settings/storage/more"}}
```
Since 2.0.0-an `addons` lists the storage add-ons counting now (as `active` in `GET /api/v1/storage/addons`) and
`get_more_url` is where Get more storage opens on the website: the packs when `addons_allowed`, else the plans.
`used_bytes` is the person's counter, kept on every upload and delete and checked every night; reading this changes
nothing, so apps may ask it for their banners. `total_bytes`, `free_bytes`, `percent` and `hours_left` are `null` when the storage is Unlimited. `hours_left` is the
free space over the person's own average bytes per recorded hour (14 MB an hour until they have ten minutes of audio).
Since 2.0.0-ao `retention_days` is the person's own Keep recordings for in days (their choice, held to the plan; the
plan's default while they have not chosen), as `GET /api/storage` sends it, and `null` when their recordings are never
deleted (`0` in `GET /api/storage`).

### Storage add-ons (since 2.0.0-an)
Storage bought on top of the plan without changing it (docs/PLAN_STORAGE.md §5). Staff offer packs (a size, a price a
month and maybe a year, a currency, the plans that may buy it); a plan takes add-ons or not (`addons_allowed`). It is
paid by bank transfer like a plan: the request has a reference code, receipts are sent, and staff who answer upgrade
requests approve or decline it. Approved storage counts from then until the end of the month or year (or a date staff
choose). When it ends, or is refunded, it stops counting; nothing is deleted, and an account over its storage is `full`
(new uploads answer `507 storage_full`) until space is freed.

Renewing and cancelling. Payment is by bank transfer, so there is no auto-renew and no proration. The person gets an
email and an Activity item (`storage_addon_ending`) 3 days before an add-on ends, and again on the end day
(`storage_addon_ended`), in the language they chose, each with a Renew link: Get more storage on the website with the
same pack and period already chosen (`…/app/settings/storage/more?pack=3&period=month`). Renewing is a new request for
that pack; if it is approved before the end, the new period starts exactly when the old one ends (no gap, no overlap),
and until then it is listed in `upcoming`. Approved after the end, it starts when approved. Cancelling means not
renewing: the add-on simply ends. No reminder or end notice is sent once a renewal carries on from the end.

`GET /api/v1/storage/addons` — `library:read`. Always the device's own person:
```json
{"data": {"allowed": true, "plan": {"key": "pro", "name": "Pro"},
          "packs": [{"id": 3, "name": "+5 GB", "bytes": 5368709120, "currency": "PKR", "price": 500, "yearly_price": 5000,
                     "price_text": "Rs 500 a month", "yearly_price_text": "Rs 5,000 a year"}],
          "active": [{"id": 7, "name": "+5 GB", "bytes": 5368709120, "period": "month",
                      "starts_at": "2026-12-15T10:00:00+00:00", "ends_at": "2027-01-15T10:00:00+00:00"}],
          "upcoming": [],
          "request": null,
          "buy_url": "https://<server>/app/settings/storage/more", "upgrade_url": "https://<server>/app/settings/plan/upgrade"}}
```
`packs` is empty when `allowed` is false. `yearly_price` (and its text) is `null` for a pack sold by the month only.
`active` are the add-ons counting now; `upcoming` the renewals approved before the current one ends, which start then
(same shape). `request` is the person's newest storage request (any stage), as the request object below, or `null`.

`POST /api/v1/storage/addon-requests` — `sessions:write`, throttled as `POST /api/upgrade-requests` (5 a day per
person): `{"addon_id": 3, "period": "month" | "year" (default "month"), "message": "…" | null}` → `201` with the
request object: the upgrade request object of "Payment receipts" with
```json
{"kind": "storage", "addon": {"id": 3, "name": "+5 GB", "bytes": 5368709120, "period": "month"},
 "plan": "pro", "amount_due": "Rs 500 a month", "amount_due_pkr": 500, "currency": "PKR", "reference_code": "EL-7K2Q9M", "…": "…"}
```
`plan` is the plan the person was on; `currency` is the pack's when asked for (kept if staff change the pack later);
`amount_due_pkr` is `null` for a pack priced in another currency. The website's Get more storage uses the same daily
limit. Errors: `403
addons_not_allowed` (the plan takes no add-ons); `404 addon_not_found` (a pack that is off, for other plans, or
unknown); `422 validation_failed` (`period` `year` for a pack without a yearly price); `409 request_pending` with the
storage request already waiting in `request` (one at a time; a plan request may wait beside it).

Then, as for a plan: `POST /api/upgrade-requests/{id}/proofs`, `…/paid`, `…/cancel` and `GET …/proofs/{proof}`. Each
answers only the person's own requests (anyone else's is `404 not_found`). Every request object, plan or storage,
carries `kind` (`plan` | `storage`) and `addon` (`null` for a plan), the last two fields. The person gets an email and an Activity item
(`storage_addon_requested`, `storage_addon_approved`, `storage_addon_declined`) in the language they chose; the approval
opens Settings › Storage on the website.

### `POST /api/v1/storage/free-up` — `sessions:write`
Throttled to 60 a minute per device. Only ever the device's own person's recordings.
```json
{"preview": true, "old_audio_days": 90, "large_imports": true, "large_min_mb": 20, "empty_trash": true}
```
- `old_audio_days` (0–3650, absent or `null` = skip): the audio of transcribed recordings older than that many days.
  The transcript, notes and screens stay; the audio goes to the Trash and can be restored until the Trash keeps it no
  longer.
- `large_imports` (with `large_min_mb`, 1–10240, default 20): the audio of transcribed imported files at least that big.
- `empty_trash`: everything in the Trash, for good.
Recordings marked Keep forever, still recording or uploading, or without a finished transcript are never picked.
`preview: true` changes nothing; `preview: false` does it and answers the same counts plus the new `storage`:
```json
{"data": {"preview": false, "items": {"old_audio": {"count": 3, "bytes": 31457280, "frees_now": false, "permanent": false},
          "large_imports": {"count": 1, "bytes": 26214400, "frees_now": false, "permanent": false},
          "empty_trash": {"count": 2, "bytes": 8388608, "frees_now": true, "permanent": true}},
          "total": {"count": 6, "bytes": 66060288},
          "storage": {"used_bytes": …, "total_bytes": …, "level": "ok", "…": "as GET /api/v1/storage"}}}
```
`frees_now: false` means the space comes back when the Trash is emptied (or on its own when the Trash lets go).
`permanent: true` (only `empty_trash`) means it cannot be undone: the app says so in its own words.
`422` for a bad field; `403 missing_ability` without `sessions:write`.

While a recording's audio is in the Trash its session says so in `audio_deleted_at` (the time it went, else `null`),
its `playback_url` is `null`, the audio does not play (`404`), is left out of exports, and transcribing it again
answers `409 audio_in_trash`. The transcript, notes and screens stay.

### `POST /api/sessions/{id}/audio/restore` — `sessions:write`
Brings the audio of the device's own person's recording back from the Trash. Answers the session (as in the library)
and the new `storage`:
```json
{"data": {"id": "01J…", "audio_deleted_at": null, "…": "as the library item"},
 "storage": {"used_bytes": …, "level": "ok", "…": "as GET /api/v1/storage"}}
```
Audio not in the Trash answers the same (nothing to do). `409 audio_gone` when the Trash has already let go of it;
`404 session_not_found` for anyone else's recording.

---

## Usage and monthly limit (since v1.1)

The console (Settings → Monthly limit) sets a limit in minutes and/or US dollars and a price table. Usage is kept in
the usage ledger:

- **Streaming** (`live_captions`, `dictation`): one row per `POST /api/usage` report, as above. Since 2.0.0-ax a
  practice's speech (`practice`) too, with its cost but no billed minutes: Practice's budget counts it, and so does
  the monthly limit's US dollars (never its minutes).
- **Final transcripts** (`final_transcript`, `voice_note`): one row written by the server for each run a provider
  completes. A transcript takes the person's minutes once: a further run of it (the language forced, the heard
  language's own engine, a Retry after such a run failed) has its own row with its cost and `billed_ms` 0, and the
  plan's monthly minutes do not stop it. Improve makes a transcript of its own, with its minutes. A failed run is free and
  writes nothing, unless the provider had answered a part of it (one side of a stereo recording on Azure
  MAI-Transcribe-2, some pieces of a long one on Gemini): that part is written with its cost and no billed minutes,
  so the monthly limit's US dollars count it and nobody's minutes do. So is a
  transcript whose recording was erased while the provider worked on it, and an Improve that was stopped after a provider
  that answers later had taken it; one stopped while a provider answers in the same call counts its minutes. Audio duration = the provider's reported duration
  (AssemblyAI `audio_duration`), otherwise the primary recording's `duration_ms`. Billed channels: AssemblyAI the
  reported `audio_channels` (else the recording's channels); ElevenLabs the recording's channels (each channel is
  billed at full duration); Azure MAI-Transcribe-2 two when per-channel files were sent, else one; Azure standard
  one (one multiplexed file). whisper.cpp and Parakeet rows have cost 0 and are not billable.
- `cost_usd = billed_ms / 3 600 000 × price` with the price (USD per audio hour per channel) of
  `(provider, use case)` at the time the row is written. Defaults (keyterm add-ons included, so the estimate errs
  high): AssemblyAI live captions 0.45, dictation 0.45, final transcript 0.26, voice note 0.26; ElevenLabs 0.27,
  0.27, 0.25, 0.25; Azure MAI final transcript 0.10, voice note 0.10 (launch price until 2026-12-31; the standard
  model is 0.36).
- The month is the calendar month in the console's display time zone. The limit applies to the whole server.
- When the limit is reached: `stt/token` → `403 budget_exceeded`; a final transcript that has not been submitted
  yet is not submitted and fails with `error_code` `budget_exceeded` (it can be retried from the console after the
  limit is raised); sockets already open are not cut. Since 2.0.0-bf a final transcript fails so too when it would
  pass the plan's monthly minutes together with the final transcripts started before it and not finished yet (at
  their estimate), so recordings uploaded at once near the limit cannot together pass it (on Free, a saved Groq key of
  the person's own takes those over since 2.0.0-cw, see "Your own transcription key"). Since 2.0.0-bh this
  server-wide limit counts them so too (minutes and US$, every workspace's): a final transcript, `stt/token` and a
  grant's `max_session_seconds` see what is used plus what is on its way.
- **AI pause (since 2.0.0-bf):** once the month's spend reaches a share of the US$ limit (Settings → Storage → Monthly limit →
  AI stops at, 90% by default, 1 to 100), every new paid AI action is refused when it starts, while recording,
  captions, dictation and transcripts go on to the limit itself: views (`409 views_unavailable`), client workspace AI
  (`403 ai_budget_reached`), a new Live Assist or Practice session, Ask about a call and Get ready (`402
  budget_exhausted` with `reason: "ai_paused"`), suggestions and Practice's questions (stream error
  `budget_exhausted`), screen descriptions, call reports and automatic titles; a relay token refreshed meanwhile has
  nothing to spend (`budget.cents_left: 0`, `screen_looks_left: 0`). An answer on its way finishes. Since 2.0.0-cb a
  new Live Translate key too (`403 budget_exceeded` with `reason: "ai_paused"`); a stream already open runs to its
  end. Devices read `usage` from `GET /api/config` (and from the
  `POST /api/usage` answer) to show the limit on every screen.
- **Turn off now (since 2.0.0-bv):** Settings → Storage → Monthly limit → Turn off now stops transcription, dictation,
  Live Translate, project AI, views or automatic titles at once, whatever the limits say: dictation and Live
  Translate keys and client workspace AI answer `403 turned_off` with `feature`; views `409 views_unavailable`; a
  final transcript not yet sent fails with `error_code` `turned_off`; titles are the first words. What is on its way
  finishes; the person's own Groq key is not affected. docs/runbooks/AI_SPEND_SWITCHES.md lists every paid feature
  with its switch and its budget stop.
- **The AI answers nothing for now (since 2.0.0-cz):** when the AI provider refuses a request because of the server's own
  account (no credit left, or its spend limit is reached), nobody asks again for 5 minutes; then one request tries, and an
  answer ends the pause at once. Meanwhile every new AI action is refused when it starts: views, client workspace AI,
  Ask about a call and Get ready `403 turned_off` with `reason: "resting"`; titles
  are the first words; screens keep the device's text; a call report comes without the AI's part and asks for it again
  each hour. A Live Assist or Practice session starts as always. Suggestions, Practice's questions and screen help are answered by the second provider where they have one,
  else a stream error `turned_off` (`retry: false`). The admin console says it once, on the dashboard and in Settings.
  Recording, uploads, transcripts and captions never wait for it.

---

## Easy, trustworthy, clear (since v1.5, Phase 1C)

- **`GET /api/auth/options`** — public, throttled like the site pages: what a sign-in screen offers on this server.
  `200 {"password": true, "google": false, "sign_up": false, "sign_up_url": "https://…/admin/register" | null,
  "reset_url": "https://…/admin/password-reset/request", "browser_sign_in": true}`. `sign_up` follows Settings →
  Who can sign up (`true` only for *Anyone*); `google` is true when the Google client is set. Apps show Create account
  and Google only when offered, and open these pages in the browser. An older server answers `404`: show email and
  password only.
- **Transcription progress with time left.** A transcript's `progress` (and a library item's `transcript.final_progress`)
  is present for every run while it is being made, not only for runs in parts: `{"done": 1, "total": 3, "eta_seconds":
  20}` (`total` 1 for a run in one piece; `eta_seconds` from the audio still to do and the engine's measured speed on
  this server, `null` until there is a measure). `null` once the run is finished or failed.
- **Views in Library items.** A library item's `transcript.views` (since v1.5, Phase 1C) is null until the final
  transcript is finished, then `{"status": "none" | "making" | "ready" | "failed", "default": "roman", "progress":
  {"roman": {"done": 12, "total": 20}}}` from what the server stored (no lines are read), so a row can say "Improving
  Roman Urdu… 60%".
- **Preview in the view shown** (since 2.0.0-n). A library item's `transcript.preview` is the default view's words (at
  most 160 characters, one line of the view per line, no speaker names) once that view is `ready` and was made after the
  last edit, else the transcript's own words as before. `transcript.preview_view` says which: `"roman"`, `"urdu"`,
  `"english"` or `"original"` (always present; `"original"` also when there is no transcript yet).
  With Madad a line whose number differs from what was said (`check`) is in its original words here: a row is cut where the
  screen ends, and a mark behind the number would be cut off.
- **Views progress.** While a view is being made, `views.progress` carries `{"roman": {"done": 12, "total": 20}}` (lines
  done of lines), `{}` otherwise. `views.status` is unchanged.
- **Views only transliterate.** The Roman Urdu, English and Urdu views keep every word of the original: a view line whose
  words do not match the original's words sound for sound is made again, and if it still does not match, the original's
  word is kept in a plain transliteration. A word the model believes was misheard is never changed in the view: it
  becomes a suggested fix (`suggestions`, `reason: "view_check"`), accepted or dismissed as other suggestions are.
  Numbers, units, prices, dates and times are written as digits in every view ("16 GB", "M6 Pro", "Rs 2,500", "3:30").
- **Automatic titles.** When a recording's final transcript is ready and nobody has given it a title, the server gives it
  a short one from what was said (at most 60 characters, digits for numbers, for example "Laptop — 16 vs 32 GB"). Since
  2.0.0-n a recording that opens in Roman Urdu (Urdu and mixed calls by default) gets it in Roman Urdu ("Meeting ka time
  aur tax form"), from the Roman Urdu view once it is made; an automatic title still in Urdu letters is written again in
  Roman Urdu when that view is made (never a title a person gave). English and Arabic titles stay in their language. Library
  items and `GET /api/sessions/{id}` carry `title_auto: true` for such a title, and only for such a title (since 2.0.0-k
  it is `title_source == "auto"`). A title set by a person (`PATCH` with `title`, or a title an app sent at upload that is
  not generic) is never replaced. Setting `title` to `null` asks for the automatic one again. Since 2.0.0-ah an imported
  file's name is not such a title: an import gets the automatic title too, and keeps the name in `file_name`.
- **Title from the person** (since 2.0.0-k). Every `title` the API gives to the person and their workspace (Library
  items, `GET /api/sessions/{id}`, search, Shared with me, activity, call notes) follows one order:
  1. a title the person chose: any title given by renaming (`PATCH` with `title`, the console's Rename), even an app's
     generic name ("WhatsApp call"); or a title an app sent at upload that is not a generic name ("WhatsApp call",
     "Voice note", a file name such as "PTT-20261108-WA0012") and, since 2.0.0-ah, not an imported file's own name
     (`file_name`). It always wins, and a transcript never changes it;
  2. the person called, unless it is a voice note: "Call with <name>" from `caller.name` (a `window_title` or `calendar`
     name as it is), or, without a name, "Call with <number>" from `caller.number`, for every call app. A name that is
     only an app's label ("WhatsApp", "WhatsApp call", "Unknown", "Private number") counts as no name;
  3. the automatic title, made only when no person is known;
  4. the app's own name for an untitled recording ("WhatsApp call", "Voice note").
  `title_source` says which step gave the title: `"own"` (1), `"person"` (2), `"auto"` (3) or `"app"` (4).
  `title_auto` is `true` only for `"auto"`, as in v1.5, so older apps' "named from what was said" badge stays right.
  Apps pre-fill their rename box only for `"own"`. A `PATCH` whose `title` is the "Call with …" shown (English, or the
  console's language) changes nothing: the title stays the person called's. An automatic title made before the caller
  was known gives way to the person as soon as `caller` is known. Nothing stored changes, and clearing a title
  (`PATCH` `title: ""`) goes back to steps 2 to 4. Search and the name sort follow the same order: "Ahmed" and
  "call with Ahmed" find a call shown as "Call with Ahmed".
  The API always says "Call with" in English, and the console says it in its own language.
  **Outside the account** the title never names the person called: on share pages (links already sent too), in
  WhatsApp messages and file names, exported files and meeting packs, the audit log, support staff's views and the
  operators' checks, it is the stored title, or the app's name for an untitled recording. Teammates of the workspace
  see it as the person does (Shared with me, the bell, the email).
  A teammate's saved copy keeps the stored title and its kind and works out its own title from the caller.
- **Two engines on every short note** (Settings → Recording → Double-check short notes, on by default). A recording of
  up to 3 minutes is heard by a second engine, the cheapest other one with a key; the words are lined up. A segment word
  the engines disagree on keeps the first engine's `text` and gains `alt` (the other engine's word, `""` when it heard
  none) and `alt_by` (that engine); its `confidence` is lowered below 0.5, so it is unsure in every app. When a paid
  engine broke the tie (`tie_by`): on the first engine's side the word is not unsure and keeps `alt`; on the second's it
  also has `probably` (the word two engines heard). A line with a disagreement has `uncertain: true` and the line-level
  `check` (`{"provider", "label", "text"}`) with the second engine's words. Apps show `alt` (and `probably`) on a tap
  of the word: «أفحم» → "probably أفهم". The transcript's `meta.short_check` summarises it (`provider`,
  `tie_breaker`, `disputed`, `probably`, `cost_usd`). The text is never changed by the check.
- **Views never guess.** An unsure word with another engine's version reaches the views model with it; every view keeps
  that word as `[?word]` (a translation gives the likelier reading in the brackets: "I [?understand] English"), never a
  smooth sentence over it, and the two words become a suggested fix (`reason: "view_check"`). Settings →
  `views.short_model` may give notes of up to 3 minutes a cheaper model (off until measured).
- **Engines, cheapest first.** Every language starts on Whisper large-v3 (Groq), unless staff put another engine first
  for it (Settings); a recording on Auto that turns out to be a language with another first engine is transcribed
  again there (`meta.rerouted_from`), and the first run becomes the second opinion of the check.
- **Fast path.** A recording of a minute or less is transcribed, checked and given its views right after `complete`
  answers, not on the next queue run.

## Claude and ChatGPT connector (since v1.5)
An MCP server, so that Claude (Customize → Connectors → Add custom connector) and ChatGPT read a person's recordings
the way the person can in the apps. It only reads: it never records, edits, shares or deletes.

- **Endpoint:** `https://<server>/mcp` (MCP over Streamable HTTP, the official `laravel/mcp` package).
- **Sign-in:** OAuth 2.1 through Laravel Passport: discovery at `/.well-known/oauth-protected-resource` and
  `/.well-known/oauth-authorization-server`, dynamic client registration, the authorization-code flow with PKCE
  (S256 only), scope `mcp:use`, tokens for `/mcp` only (RFC 8707: a `resource` naming another address answers
  `invalid_target`; access tokens name `/mcp` in `aud`, which `/mcp` checks). The person signs in on the console (with two-factor sign-in when it is on) and
  approves "Allow Claude to read your EchoLedger recordings?". Access tokens last 1 hour, refresh tokens 30 days.
  The page asks every time, and `prompt=none` answers `consent_required`. Registration takes only the apps' own return
  addresses, compared whole (`MCP_REDIRECT_DOMAINS` replaces the list), at 10 a minute, 30 an hour and 100 a day per
  address; an app that never connects is removed after a day. A used refresh token or code that comes back ends that
  connection and writes `connector_token_reused` to the audit log, except a refresh token back within 10 seconds of its
  swap, which is only refused. Profile → Connected apps lists each connection with its last use and Disconnect; Sign out
  everywhere disconnects them too.
- **What it sees:** exactly what the person can open in the apps: their own recordings and projects and what was
  shared with them: their own in their current workspace, and what a teammate sent them from any workspace, as in the apps. The plan's `connector` feature must be on; otherwise every tool
  answers "The connector is not in your plan."
- **Workspace switch (since 2.0.0-bu):** a workspace's owner can turn AI apps off for everyone else in it (console
  Workspace › AI apps): the consent page gives the reason instead of Allow, and every tool answers "Your workspace
  owner turned off AI apps.", also for apps connected before; working in another workspace, the tools leave out what
  was sent to the person from that one.
- **Limits and records:** 60 tool calls a minute per person; every call goes into the audit log (tool, arguments
  without content, result size).

| Tool | Input | Output |
|---|---|---|
| `list_projects` | `parent_id` (optional) | Projects with id, name, path, recording count and last recording date. |
| `search` | `query` (2–200 characters), `project_id` (optional), `limit` (1–25, default 10) | Matches in titles, transcript text and screen text: recording id, title, date, project, the matching line and its time. |
| `get_recording` | `id`, `view` (`original`, `roman`, `english`, `urdu`, `arabic`; default: the console's default view when it is made), `include_screens` (default true) | Title, date, length, people, project, then the transcript as `[mm:ss] Speaker: text` lines with `[Screen N at mm:ss: description]` lines at the screens' moments, and each screen's text and a signed image link (10 minutes). |
| `get_project_brief` | `project_id` | The project's brief, notes and instructions, contacts, file names, memory and the latest call notes (memory and call notes only when AI notes are in the plan). |
| `list_recent` | `n` (1–50, default 10), `project_id` (optional) | The latest recordings: id, title, date, length, project and app. |

Errors come back as tool errors in plain words ("No recording with that id", "The connector is not in your plan").

---

## Provider webhooks (server-to-server; not for device apps)
`POST /api/webhooks/stt/{provider}` with `provider` ∈ `assemblyai` | `elevenlabs` | `soniox`. Public, throttled,
signature-verified (AssemblyAI: per-recording HMAC in `X-EchoLedger-Webhook-Token`; ElevenLabs:
`elevenlabs-signature` `t=…,v0=…`), idempotent via `webhook_events` (the ElevenLabs de-duplication key is derived
from the signed payload, never from an unsigned header). `401` bad signature or malformed recording id; `5xx` only
for transient faults. A callback about a job that no recording waits for changes no recording; the copy the
provider keeps of that job is queued for deletion.
