# Store review account

One account on the live server for the people who review EchoLedger at Google Play and the Microsoft Store (Apple
later). It holds only invented sample content, never a customer's or a real person's. The rules behind it are in
[LAUNCH.md §5.6](../LAUNCH.md#56-review-account-on-the-server-no-real-user-data).

`<domain>` below is the product's own domain, and the sign-in password never goes into this repository, a chat or the
board.

## When

Nothing here runs on production until both of these work:
- the product's own domain;
- mail to `support@<domain>`, which forwards to the company inbox.

Then the owner says yes in one line: the "Store review account" step in the owner's step list. After that the team does
everything below, in about 20 minutes.

## Make it (team)

1. **Mailbox.** Add `review@<domain>` to the domain's email forwarding, to the same inbox as `support@`. Check that a
   test mail arrives.
2. **Sign up** on the live site with `review@<domain>`: email, then the 6-digit code, name `Store Review`, then Terms.
   If Admin › Sign-up › "Who can sign up" is not On, turn it On for these minutes and back after.
3. **Password.** Use "Forgot password?" on the sign-in page to set a random password of 24 characters or more. Put it
   straight into the company password manager, and never print it.
4. **Two-step sign-in stays off** for this account. The stores need sign-in details that work without a code from us.
5. **Plan.** Admin › Customers › the account:
   - Change plan to Pro, with an end date 12 months ahead. Pro must have Call Assistant and Practice minutes above 0.
   - Under Features and limits, allow 10 devices: reviewers sign in on several phones and computers.
   - Add the staff note: "Store review account. Do not delete or suspend."
6. **Sample content.** Run on the server:
   - `php artisan echoledger:review-sample review@<domain>` first. It only says what it would add.
   - Then the same command with `--apply`.

   It adds a "Sample project" with a short notes file, three recordings with transcripts, and one share link. Each
   recording is kept forever, so retention never removes it. All names and words are invented, and the audio is a soft
   tone, not a voice. It refuses staff accounts and any account with content of its own, and a second run changes
   nothing.
7. **Check.** Sign in with the account on the Play build (internal testing track) and on the Windows app from the
   Store package. The Library shows the three recordings and the project.

## Before every submission

Sign in once with the account, on the website, to confirm the password still works. Google rejects an app when the
given sign-in fails. Five wrong passwords lock the address for 15 minutes, so always paste the password, never type it.

## What reviewers see

Flags are as on launch day ([LAUNCH_DAY.md, step 4](../runbooks/LAUNCH_DAY.md#step-4-the-flags-admin--interface-flags-last)):
the Call Assistant is on, while screen help ("Look at screen") stays off until the owner decides. If screen help is
turned on before a submission, add its line to the instructions below and to the Play foreground service answer.

## Instructions for reviewers (paste as they are)

### Google Play (App content › App access › "Any other instructions")

```
Open the app and tap Sign in. Enter the email and password above. No code is needed for this account.

The Library has sample recordings: tap one to read its transcript and notes, and to play it.
To record: tap the round microphone button at the bottom, allow the microphone, then tap Stop.
Call Assistant: open the Assistant tab, tap Try a practice first, and answer the questions out loud.
Suggestions appear on a card as you answer.
Watch translate: Assistant tab > Watch translate, pick a video app, tap Start, then accept Android's screen-capture
prompt and play a video.
Every AI answer has thumbs up, thumbs down and "Report this answer".
```

While screen help is on for the review account, add these lines before the last one. A practice can't show it: Look at
screen needs a recording with its captions on.

```
Look at screen: tap Record, then tap Captions in the recording's notification. Assistant tab > Get help on this call;
let EchoLedger appear on top of other apps when it asks. On the card: "..." menu > Screen help > Turn on. Tap Look at
screen, accept Android's screen-capture prompt, then tap Send anyway.
```

### Microsoft Store (Submission options › Notes for certification)

```
Sign in: open EchoLedger, click Sign in, and enter this email and password. No code is needed for this account.
Email: <review mailbox>   Password: <password>

The Library has sample recordings: click one to read its transcript and play it.
To record: click Record at the top left, allow the microphone, then click Stop.
Call Assistant: click Assistant on the left, then Practice an interview, and answer the questions out loud.
Suggestions appear on a card as you answer.
Every AI answer has thumbs up, thumbs down and "Report this answer".
```
