# Speech accuracy test set: accents and names (plan V23-32)

This set checks how well the live speech engine hears two things with Pakistani, Indian, Gulf, UK and US accents:

- **question**: the transcript of each clip is still a question, as the relay reads it (`text::looks_like_question`),
  so a suggestion starts;
- **names**: the names and work words the prep gives as key terms (company, interviewer or client, tools such as
  React or Laravel) come out spelled right.

`manifest.json` lists 54 clips: 18 Pakistani, 12 Indian, 10 Gulf, 7 UK and 7 US speakers. 10 of them mix Urdu,
Hindi or Arabic with English (`mix`). Each clip names its prep (`brief`); the prep's `key_terms` are what the server passes to the
speech session (V23-32: up to 100 terms, merged with the project and global key terms).

## It runs by hand only

- **Ask the owner first.** Recording takes real people's voices, and the run calls the speech engine, which costs
  money. Nothing here runs in CI (tests/speech_set.rs only checks that the manifest is sound).
- **No audio in git.** Recordings are a person's own: keep them outside the repo (for example
  `~/EchoLedgerTeam/speech-pk/<id>.wav`, 16 kHz mono). The repo policy refuses `.opus`, `.m4a` and `.aac` files; do
  not commit `.wav` files either.
- **Consent.** Each speaker agrees to the recording and to its use for this test, and can ask for it to be deleted.

## How to run it

1. Record each clip's `question` once, read naturally, in the speaker's own accent. Name the file after its `id`.
2. Stream each file to the speech engine twice, with the same settings the apps use: once without key terms, once
   with its brief's `key_terms`, and with `min_turn_silence` 128 ms.
3. For each run, write `results/<date>.json` (outside the repo) with one line per clip: its `id` and the final
   transcript.
4. Score it:
   - **question**: the share of clips whose transcript `looks_like_question`;
   - **names**: for each clip, the share of its `names` found in the transcript (case and spacing aside), averaged
     over the clips that have names.

Report the two numbers per accent and per `mix`, with and without key terms. The prep's key terms should raise
**names** without lowering **question**.
