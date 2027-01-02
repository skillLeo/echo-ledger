# EchoLedger admin guide (v1.6)

For the person who runs the server (the super admin) and for workspace owners and admins. Everyday use of the apps
is in [USER_GUIDE.md](USER_GUIDE.md); putting the server up is in [web/DEPLOY.md](../web/DEPLOY.md).

## 1. Who can do what

Every account has a personal workspace of its own. A team is a workspace with more people in it. **A recording or
project belongs to the person who made it.** Nobody else sees it, owners and admins included, until that person
shares it with a link or with **Send to a teammate**.

| In a workspace | Owner | Admin | Member | Viewer |
|---|---|---|---|---|
| Record, upload, import | yes | yes | yes | no |
| Sign in their own phones and computers | yes | yes | yes | yes |
| Open what is shared with them | yes | yes | yes | yes (no Save to my library) |
| Invite and remove people, change roles | yes | members and viewers | no | no |
| See minutes and costs per person (never content) | yes | yes | their own | no |
| Revoke another person's device | yes | yes | no | no |
| Plan, name, hand over, delete the workspace | yes | no | no | no |

The **super admin** runs the server: plans, server settings, API credentials, and every workspace's people and usage,
never their recordings. A workspace always has one owner, so an owner who wants to leave hands it over first.

### The app and the admin panel (since v1.6)

- **The app** is at `/app`: everyone's own recordings, projects, devices, workspace and profile. Owners and admins
  run their workspace there.
- **The admin panel** is at `/admin`, for the platform's staff only. It is orange with an **ADMIN** label next to the
  name, so it is never mistaken for your own app. Staff sign in to the app as usual and open it from the avatar menu
  (**Admin panel**); **Back to the app** returns. It has Plans, Upgrade requests, Server usage, API Credentials,
  Settings (email, sign-up, engines and the rest of the server), Device reports, the Accuracy Lab and Diagnostics
  (screen-share checks and missed recordings).
- **The product's name** lives in one place, `brand.name` in `web/config/echoledger.php`: the website, the console, the
  admin panel, emails and the messages the apps show read it there. The email sender's name follows it while **From
  name** under Settings → Email is empty; a From name saved before (also one that says the old name) stays as it is, so
  change it there by hand, or clear it to follow the product's name.
- Someone who is not staff gets "Forbidden" on every admin page; the bare `/admin` (the console's home before v1.6)
  takes them to `/app`. The app's old addresses under `/admin` (bookmarks, links in emails sent before the update)
  go to the same page under `/app`.

## 2. After the accounts update (once)

1. **Email.** Admin panel → Settings → Email (`/admin/settings?tab=email` opens it): the SMTP server, port, encryption, user, password and sender. **Send a test email**
   tries the values on the page before you save them. When it went out and they are not saved yet, the page says so until
   you click **Save settings**. Then add the SPF, DKIM and DMARC records in
   [EMAIL_DNS.md](EMAIL_DNS.md) at your domain's DNS host. Invitations, confirmations, password resets and sign-in
   alerts all need this. No email goes to an address that can never have a mailbox (names kept for tests and examples:
   `.test`, `.example`, `.invalid`, `.localhost`, `example.com`, `example.net`, `example.org`); the server's log has one
   line about each, without the address. Every sign-in code goes through this server, so:
   - only the super admin and staff whose role has *Provider keys* can change the server, port, encryption, user,
     password or From address; other staff with *Server settings* see them locked, and their saves, imported settings
     files and test emails keep the saved ones;
   - a change needs a code: **Save settings** asks for it in a window, then saves by itself, and asks no more for 10 minutes;
   - every super admin gets an email about the change, sent through the server and From address it was before, and
     the same in their bell; while that server is away or refuses the sign-in, or does not answer in about 5 seconds, only
     the bell says it;
   - **Encryption: None** is only for a server on this machine or a private network (localhost, a private IP address
     such as 10.0.0.5, a name without dots, or a name under .local, .internal or .lan).

   **When the site cannot send mail** (since 2.4.1), super admins see a red line on every page of the admin panel, with the
   time it began and a button to these settings. The tab **Email** says what is wrong and what to do. The bell of the website
   and of their apps says it too. It means that the mail server does not answer, has no encryption, or refuses the sign-in,
   the From address or everybody we write to (three different people in a row within a day: a mailbox over its limit, or
   blocked); that it refuses somebody's address is not meant. After you saved the right settings the line goes by itself within about two
   minutes. When the server let us in and refused our mail, only another account or From address ends it, or a mail that
   really goes out: **Send a test email** is one. Mails that failed before are not sent again by themselves: who waits for a
   code or a link asks for a new one.
2. **Google sign-in (optional).** One OAuth client of type *Web application*: the steps are in
   [Google sign-in: the OAuth client](#google-sign-in-the-oauth-client) below.
3. **Who can sign up.** Admin panel → Sign-up → Who can sign up:
   - **On** (*Anyone*): family and friends make their own free account on the sign-up page, or with **Create account**
     in the apps. Each account gets its own private workspace: they never see your recordings and you never see theirs
     unless one of you shares.
   - **Off** (*Nobody*, the default): there is no sign-up page. You add people on the Workspace page; they join your
     workspace as teammates.
   - **Invite only**: the Workspace page's **Invite** emails a sign-up link to an address without an account.

   Keep it Off or Invite only until the server is ready for the public (VPS, legal pages reviewed).
4. **Members in the console.** Admin panel → Settings → Members can use the console (on by default). When it is on, members and
   viewers get a small read-only console: their own library, Shared with me, their profile and devices. When it is
   off, the console points them to the apps.
5. **Legal pages.** `/terms` and `/privacy` are drafts marked "Draft — for review". Have them read before anyone
   outside your team signs up.

### Google sign-in: the OAuth client

The phone and computer apps sign in with Google **through the console in the browser**: they open
`https://<your server>/device/sign-in`, the console sends the browser to Google, and Google sends it back to the console.
So the server needs **only one OAuth client, of type Web application**. No Android client (no SHA-1 fingerprint) and no
desktop client are needed; create them only if the apps ever sign in with Google without the browser.

1. Open [console.cloud.google.com](https://console.cloud.google.com) and pick or create a project (for example
   *EchoLedger*).
2. **Google Auth Platform → Branding** (older consoles: *APIs & Services → OAuth consent screen*): app name
   *EchoLedger*, your support email, your domain under *Authorised domains*, and a developer contact email.
3. **Audience:** *External*. Press **Publish app** so it is *In production*; while it says *Testing*, only the test users
   listed there can sign in.
4. **Data access:** add the scopes `openid`, `.../auth/userinfo.email` and `.../auth/userinfo.profile`. They are not
   sensitive, so Google asks for no review of them.
5. **Clients → Create client** (older consoles: *Credentials → Create credentials → OAuth client ID*):
   - Application type: **Web application**; name: *EchoLedger console*.
   - Authorised JavaScript origins: `https://<your server>` (optional).
   - Authorised redirect URIs: the address the console shows under **Admin panel → API Credentials → Google sign-in**, exactly, for
     example `https://echoledger.example.com/auth/google/callback`. It is the server's address followed by
     `/auth/google/callback`; `http://` works only for `localhost`.
6. **Create**, then copy the **Client ID** and **Client secret** into **Admin panel → API Credentials → Google sign-in** in the console
   and save. *Sign in with Google* appears on the console's sign-in page at once, and the apps offer Google too
   (`GET /api/auth/options` says `"google": true`).
7. Check it: sign out, choose **Sign in with Google**, and sign in with an account whose email has an account here.

If Google answers *redirect_uri_mismatch*, the address in step 5 differs from the one the console shows (a missing
`www`, `http` instead of `https`, or a slash at the end).

## 3. People and workspaces

Open **Workspace** in the console.

- **Invite:** an email address and a role. The email holds a link that works once, for 7 days. If the plan's seats
  are full, the invitation is refused until you raise the seats or remove someone.
- **Pending invitations** lists the invitations not used yet. **Resend** emails a new link for 7 more days (the old
  link stops working) and counts against the same 20 an hour as Invite; **Cancel** stops the link and frees its seat.
- **Change role** or **Remove** on a person's row. A removed person keeps their own personal workspace, and their
  devices leave this one. Their sign-in codes, share links and request links here stop working, and what was sent to
  them from this workspace ends (copies they saved stay theirs). Coming back does not bring any of it back.
- **Hand over** makes another member the owner; you become an admin. **Leave** works after that.
- **Rename** and **Delete workspace** (owner only). **Switch workspace** when you belong to several.

Each person sees their devices under **Account → Devices** (phones, computers and console browsers, with Revoke) and
can **Sign out everywhere**. A new device or a console sign-in from a new browser sends that person an email.

### Sign-up (since v1.6)

**Admin panel → Sign-up** (since v1.6 the one page for these; Settings → Privacy & security links there).
Everyone signs up the same way: their email, a 6-digit code by email,
their name, the Terms and **I am 18 or older** (no password needed; they can set one later with **Forgot password?**). A sign-up with Google
asks a new person for the same tick on one page after Google, and passes the same checks below (who can sign up, the allowed domains, throwaway addresses, new accounts a day from one
network) and counts towards them (since 2.2).
The time of the tick is kept with the account (`users.adult_confirmed_at`), as the time of the Terms is. It is empty for an account from before
28 December 2026 and for one made in an app too old to ask. Nobody who has an account is asked, and no birth date is ever asked for.
A settings file carries three of these as well: who can sign up, the allowed domains and the new accounts a day from
one network. **Import settings** (Settings) sets them as they are in the file; its window names each one that changes
before you press **Import**.

- **Who can sign up:** On (anyone), Off (only people you add), or Invite only (an address with an invitation waiting;
  the code proves it is theirs).
- **Allowed email domains:** empty for any address, or only these domains. Throwaway addresses (the list in
  `web/resources/data/disposable-email-domains.txt`, one domain a line) are always refused.
- **New accounts a day from one network:** default 5. A network is an IPv4 address, or an IPv6 address's /64 (a home
  or a server may take a new IPv6 address inside its /64 for every request; since 2.2).
- **Free Pro trial for 7 days** (since 2.2): on by default. Every new account's own workspace gets Pro for 7 days
  at sign-up, with no payment details. Once per person: an email address (its `+` part and a Gmail address's dots
  don't count) or Google account that had a trial gets none again, even after deleting the account (only a keyed
  hash of the address and the Google id is kept, keyed with `ECHOLEDGER_HASH_KEY` in `.env`: set it once and keep it,
  as changing it forgets who had a trial; unset, the app key is used). While it runs the workspace keeps recordings
  as Pro does. The workspace stays on the plan above; when the trial ends it is on that plan again on the minute,
  nothing is deleted then (the plan's own keeping applies, with its warning 3 days before), and the hourly run (`echoledger:end-trials`) tells the
  person in the bell and by email. A plan bought during the trial wins over it. Switching it off here stops new
  trials; trials already running go on. The days and the plan are `site.trial` in `config/echoledger.php`.
  While the anti-bot check below is on, the trial starts only for sign-ups that passed it (the web sign-up page) or
  came through Google; a sign-up in the apps by email code starts on the plan above, without the trial (since 2.2).
  Such an account can start it within the trial's length on the console's trial page (`/app/trial`), which runs the
  check; the apps show it a button for that page. The daily count per network applies there too.
- **Free trials a day from one network** (since 2.2): default 3, counted as above. Once that many trials started from one network,
  its further sign-ups start on the plan above, without the trial, until a day has passed since the first of them.
- **More university email domains** (since 2.2): the student offer (30% off Pro) takes addresses in the known
  academic zones (`.edu`, `.edu.pk`, `.ac.uk`, `.ac.jp` and about 40 more, `site.student_offer.academic_suffixes` in
  `config/echoledger.php`). Add a university whose addresses end otherwise (for example `university.example`); its
  subdomains count too.
- **Anti-bot check (Cloudflare Turnstile)**, Cloudflare's free check against robots, protects the web sign-up once its
  site key and secret are saved in **Admin panel → API Credentials → Turnstile** (dash.cloudflare.com → Turnstile → Add
  widget for the console's domain). Without them it is skipped and its switch on the Sign-up page is greyed out and
  says why; with them the switch turns it off and on (on by default). The apps do not show it; the limits per address and network
  protect them, and while it is on their email-code sign-ups get no free trial. Request links' message pages use the
  same check before a sender's first file, so the switch's note says what is open while it is off. In production the
  deploy check (`php artisan echoledger:preflight`, section 7e) fails until it is on.
- Codes: 10 minutes, 5 tries, a new one after 60 seconds, at most 5 an hour per address and 20 an hour per network.
- **Tell me when one person records more than … hours a day** (default 6): an email and a notification to you, at
  most once a day per person. Only the lengths are counted.
- **Suspend or restore a person** (Admin panel → Plans): a suspended person cannot sign in anywhere (the console and the
  apps say "This account is suspended"), and their phones and computers are refused on every call. They stay signed
  in, so lifting the suspension brings them straight back. An account whose reason says "Came back from a backup" opens
  only on the server, once you know whose it is (docs/runbooks/BACKUP_RESTORE.md, "Accounts that stay closed").
- **Device limit:** each plan's devices per person; one more is refused with "Your plan signs in 2 devices. Sign one
  out (Account → Devices), or upgrade."

### Staff and their roles (since v1.6)

**Admin panel → Staff** lists who works on EchoLedger. **Add staff** gives an existing account a role (they open the
admin panel from their avatar menu); **Change role** and **Remove from staff** change it at once. The roles that come
ready:

| Role | May |
|---|---|
| Super admin | everything (the server's operator; needs no role) |
| Admin | customers (see, change plans and limits, notes, support actions, delete), plans, upgrade requests, usage, the activity log, device reports (with screen-share checks and missed recordings); not API keys, Settings or Staff |
| Support | see customers and their usage; the support actions (resend emails, reset two-step sign-in, sign out devices) |
| Billing | plans and upgrade requests; see customers and usage |
| Read-only | see customers, plans, usage and the activity log |

**New role** makes one of your own; the **Permissions** matrix below the list has a box per permission and role and
applies at once. Staff who may manage staff can give only what they have themselves and cannot change their own role.
**Every member of staff needs two-step sign-in** (Account → Password & sign-in methods in the app) before the admin panel opens;
without it /admin takes them to their profile. Workspace roles (owner, admin, member, viewer) are the customers' own:
the app's Workspace page shows what each may do.

**Confirm it's you.** Before it saves a change, the admin panel asks for a code from your authenticator app, or a
recovery code; without the right one nothing is saved. Once given, no page asks that browser again for 10 minutes. It
asks for API keys, staff and roles, plans, promo codes and storage add-ons, the prices and the budget alert on Server
usage, upgrade requests, a customer's plan, limits, account and devices, sign-up, notices, app versions, interface
flags, storage alerts, the Accuracy Lab's **Apply winners** and **Settings**. Two kinds of change in Settings need no
code: the wording (the From name, the bookmark tags, how unsure words are marked) and a feature turned off under
**Turn off now**. Since 2.2 it also asks before **Download CSV** in Customers and in Server usage, because those files
hold people's names and email addresses; the **Activity log** then says who downloaded which file. (It notes an exported
settings file too, without asking.) A recording's page in the app asks the super admin too before a change for every
recording on the server: **Make default for** a language in Engine results, and a word added to the vocabulary from a
recording in no project.

### The admin panel's frame (since v1.6)

The admin panel has the app's frame: its sidebar (the brand with ADMIN, **Find a page**, Customers, Plans, Usage and
System, then Help & shortcuts, Settings (the panel's own) and Collapse sidebar; the same width, rail and style as in the app) and a top
bar with help and the avatar menu (**Back to the app**, **My settings**, the theme, **Sign out**).

### Customers (since v1.6)

**Admin panel → Customers** lists every account: name and email, the plan badge, status (Active, Suspended, Not
confirmed, Being deleted), devices signed in, minutes and US dollars this month (per provider under the total), how
much of the plan's minutes is used, storage, last active and the sign-up date. Since 2.2 the **Trial** column says
"Trial, 5 days left" or "Trial ended Dec 24", with "Student price" under it while the student offer applies (or in
its place for someone who never had a trial). Search by name or
email, filter by plan, status, **Trial** (on a free trial, trial ended) or **Student offer** (student price, a link sent in
the last 24 hours and not confirmed), and select rows to **Change plan** (until a date or not), **Suspend**, **Restore** or **Download CSV**.
A click on a row opens a quick look on the right (this month's numbers, the plan, the latest devices; **Esc** closes
it); **Open** there, or the row's **Open**, shows the full page.

A customer's page has this month's numbers and a chart of the last 30 days, their devices (**Revoke** one), their
workspaces with roles, the plan with **Change plan** (with an end date: then the default plan) and **Features and
limits** (their own, on top of the plan), staff **Notes** (never shown to them), their activity log, and **Support**:
send the confirmation email again, reset two-step sign-in (when they lost their authenticator; make sure it is really
them), sign out every device, suspend or restore, and delete the account (as if they asked: 7 days, then erased).

**Storage** on a customer's page (since 2.2.0) shows sizes and counts only, never content:
- **Give bonus storage:** GB, an end date and a reason (in the activity log).
- **Change storage limit:** their own limit; empty means the plan's.
- **Send a storage reminder:** their storage alert by notification and email now, outside the usual counts. Nothing
  is sent when they are not near full.
- **End a storage add-on:** for a refund.

**Test accounts.** Our own test account is no customer. `php artisan echoledger:test-account <email> --apply` flags the
workspaces it owns (`workspaces.is_test`; without `--apply` it only says what it would change, `--off` takes the flag away),
and a workspace it makes later is flagged too. It works as before, but stands in no number about customers: the Dashboard,
Customers and its file, Server usage with its files, Call Assistant's numbers, the storage report, the workspaces of a plan,
add-ons, promo codes, app versions, missed recordings, screen-share checks, thumbs and the weekly numbers of the calls (what
was counted there before the flag stays in). Find it with the **Test accounts** filter on Customers, or pick its workspace on
Server usage. What guards the bill, the disk or your work still counts everybody: cost and spend alerts, limits, unusual
use, the live sessions given and refused on Settings (its rows know no person), the disk, and requests, feedback and reports
that wait for an answer.

**Changes that start with our test account.** A change of what people read has one row under Admin panel → Settings →
General → Vocabulary with three values: **Off** (as it starts), **Our test account only** (the workspaces flagged above) and
**Everyone**. A settings file never carries it. Turned off again, new texts are as before; a text that was changed meanwhile
stays as it is, with what the engine wrote beside it. The first one is **Write “riyals” where an engine wrote “reals”**:

- In a new finished English transcript "7,500 reals" becomes "7,500 riyals", only right after a number. The recording's page
  shows what the engine wrote, and a search finds both. "Reels" become riyals only from 1,000 on beside a word of a price, and
  in "a 60-reel repair"; else they are films.
- A call about Oman gets "rials". A call about Brazil, or about Oman and Saudi Arabia or Qatar, stays as it is.
- "4,000 Saudi reals" stays as it is, because a word stands between the number and the currency.
- Keyterms that are only a currency ("riyals", "SAR") are then not given to an engine, which would write them where rupees
  were said.

**Soniox first for live captions.** Two more of these changes stand where they belong, under Admin panel → Settings →
Captions → **Live captions**: one row for captions in Urdu and one for captions in Arabic, each **Off** (as it starts), **Our
test account only** or **Everyone**. Each row has the numbers that were measured, and says what is missing while it can do
nothing (Soniox's key, or **Move on before a speech engine is full**).

- Only a call whose language somebody chose in the app or on the project, never Auto. Dictation, practice and a call with
  the Call Assistant keep today's engine.
- Today's engine stands behind Soniox. When Soniox is full, down, slow to start or without credit, the call goes on with
  today's engine by itself, with the words said meanwhile, and keeps it for the rest of the call.
- The app must be new enough: older apps get today's engine, whatever the switch says.
- In Arabic, Soniox writes some numbers as they are spoken ("5 and 70,000" for 75,000), and the captions show them so.
- The Privacy Policy on the website names Soniox first for a language from the minute its row is not **Off**, our test account
  included, and shows that day as its last change.
- **Back to today's engine** turns both off at once. Calls that are on keep the engine they have until their stream
  ends; the next start is as before.

**Privacy.** The admin panel shows metadata and usage only, never recordings or transcripts. A customer who wants help
with a recording turns on **Support access** in their profile for 1 hour, 1 day or 7 days; until then their page lists
their recordings and **Open** shows a transcript. Every look is in the activity log (theirs too), and it ends by itself
or when they press **Stop now**.

### Time zones

Each person reads times in their own time zone. The console takes it from their browser on their first visit (only
while they have none), and they can change it in **Settings → Profile → Time zone**. Their tables, recording pages,
date filters, emails and exports use it; exports name the zone. Admin panel → Settings → **Time zone** is the site's:
people who have no zone of their own see it, and plan months, usage limits and staff statistics count in it.
Timestamps stay stored in UTC.

## 4. Plans (super admin)

**Admin panel → Plans.** Prices are only shown until billing comes (backlog): the apps show **Price a month** with its
**Currency** ("Rs 2,000 a month"), or **Price as shown** when you write your own text; **Price in US$** is for the
reports.

- **New plan** / **Edit:** name, badge (PRO) and its colour, price, description, order on the comparison, **On offer**
  (listed in the apps' plan comparison), **Default for sign-ups** (one plan; a plan that ends falls back to it), trial
  minutes, and the limits: minutes a month, storage (GB), devices per person, retention (days), seats, AI credits (US$
  a month), longest recording (minutes), recordings a day. An empty number means no limit. **Engines** says which
  speech engines the plan may use (the person's own Groq key and the computer's own transcription cost you nothing).
  Live captions and dictation need one that streams: AssemblyAI, Soniox or Azure Speech. A plan without
  any (Free: Groq, the person's own key and the computer) has neither, except captions during the person's own Live
  Assist session, within its minutes; the apps offer the upgrade. Captions take the first engine on the language's
  list that the plan has. ElevenLabs is for recordings only: it keeps live sessions and can't delete them. It hears nobody
  until **ElevenLabs may hear customers** is on (Settings → Recording → ElevenLabs, off by default): until then the next
  engine takes its place everywhere, also with its key saved, and "off now" stands behind its name here. Google Gemini
  hears nobody either until **Google Gemini may hear customers** is on (Settings → Recording → Google Gemini, off by
  default). The privacy page does not name Google; it has to before you switch this on.
- **Features** (since v1.6): every paid feature is a switch: transcription on EchoLedger, Roman Urdu/English/Urdu
  views, double-check, screen moments, Ask an AI assistant (the Claude and ChatGPT connector), team workspace, premium
  engines (ElevenLabs and Gemini; people read of them, on the pricing page, in the apps and in a plan's own description,
  only while one of the two is on), Live Translate, AI notes. People see each feature under the same plain name, never
  the providers' (since v1.8.1). Recording, organising, search, share links, export and the Ready check are free
  and in every plan. A new plan starts with every paid feature off.
- **Assign** puts a workspace on a plan, **until** a date if you like (then it goes back to the default plan; checked
  every hour). **Delete** works only for a plan no workspace uses, and not for the default one.
- **Duplicate** (since v1.6) makes a copy with every limit, feature and engine, not on offer and not the default, to
  change before you offer it. **Archive** takes a plan off offer and out of Assign and upgrade requests; workspaces on
  it keep it until you move them. **Show → Archived** lists them, with **Bring back**. Free and the default plan cannot
  be archived.
- **Features and plans** (since v1.6), under the list: a box per paid feature and plan. Ticking one changes the plan
  at once for every workspace on it, and goes in the activity log.
- **Overrides for a person:** for one person only, on top of their workspace's plan: a feature on or off, a limit
  higher, lower or `none` (no limit). Setting everything back to "The plan's" clears them. Retention counts for the
  workspaces the person owns.
- What a plan leaves out shows a lock in the apps, and its routes answer "… is not in your plan" with the plan that
  has it. At a limit people see a message in plain words (apps of v1.6 and later get one code for every limit).
- Retention of a plan applies only to recordings made after it was set; older recordings are never deleted by it.
- **Call Assistant** (since v2.0; Live Assist before the new name), in each plan: **Call Assistant minutes a month**
  and **Call Assistant AI budget** (US$ a month) for calls, and Practice's own minutes and budget, counted apart, each
  person their own. An empty box is the server's default for that plan. A
  change applies at once, to this month's allowance too, and goes in the activity log. People see what is left under
  **Settings › Plan & usage** (and on the Live Assist card in the apps): live minutes, then Practice's. The speech a
  practice is heard with (the desktop) comes off Practice's budget too, never the person's transcription minutes, so
  someone with no minutes left can still practise; Usage lists it as **Practice**, with its cost and no minutes. It
  counts so only for the computer that started the practice, with the speech token it was given for it, and only for
  as long as the practice ran; anything beyond that, or once Practice's budget is used up, counts as dictation. The
  server's monthly limit in US dollars (Settings › Monthly limit) counts it too, and stops it like dictation.
- **Screen help looks a month** (Live Assist section of each plan): how many pictures of a window each person may send
  to the Assistant in a month when they use Screen help. Nobody uses looks until `ca_screen_help` is on: at launch for
  everyone, once the new privacy page is live. Defaults: Free 5, Pro 60, Business 200 per person. A look
  counts when a new picture went to the Assistant and it answered (fully or in part). These don't count: a question
  without the screen, the same picture sent again, and a look that failed, was stopped or was replaced by a newer one
  before any words came. When the looks run out, questions without the screen still work. You (the super admin) have
  no limit. While **Interface flags › Call Assistant: screen help** is on for them, people see "Screen help: 55 of 60
  looks left" under **Settings › Account & plan › Plan & billing › This month**. The pictures are never saved; each one's cost is in the Live
  Assist usage like any other answer.
- **Get ready, Go deeper and the preparing budget** (since 2.3, the **Call Assistant** section of each plan), each person
  their own a month:
  - **Get ready a month**: how many times a person may prepare from their files and voice notes. Defaults: Free 3,
    Pro 30, Business 100, Personal 100. A Best build counts 2.5; when only a Standard one fits, the build runs on Standard.
  - **Go deeper a month**: fuller answers from a stronger model. Defaults: Free 0 (people see how to get it), Pro
    30, Business 100, Personal 100. A Best answer counts 2.5, and Screen help's Go deeper answers count here too.
    Answers that failed or were stopped before any words don't count.
  - **Preparing budget (US$ a month)**: the most preparing may cost a person a month. Defaults: Free 0.15, Pro 1.50,
    Business 2.00, Personal 5.00.

  At 90% of a person's month's money, Go deeper and Get ready run on the light model for the rest of the month, so
  the counts never cost more than the budget. **Light line** (at the top of the page) moves that point, from 50% to
  100%, once for live calls (of the live budget) and once for Get ready (of the preparing budget); it applies to
  every plan with Standard or Best, never to Practice or to you, and each change goes in the activity log. A call
  already running picks it up when its app next renews the call's token.

  Which models Go deeper and Get ready may use: Light on every plan; **Standard model** (on by default for Pro and up,
  and for a plan you make with **New plan**) and **Best model** (on by default for Business and Personal), switches in
  the same section. Both Go deeper and Get ready follow them, whatever the plan's live modes; they don't change those
  modes. You (the super admin) get every model and no counts.
  - **Screen help** and **Project folder** (switches in the same section): screen help is on for every plan by
    default (Free tries it with its 5 looks); the project folder is on for Business and Personal. A plan without
    screen help has no looks. People see the change the next time their app asks for a call. Each switch matters
    only once its flag is on: `ca_screen_help` at launch, `ca_project_folder` after the first week. A flag has only your
    lists or **Everyone**, never a plan, and the project folder is for Business only: before you turn
    `ca_project_folder` on, check here that **Project folder** is on for Business and off for every other plan.
  When the live minutes run out during a call, the Assistant answers on for up to 10 more minutes a month per person;
  then captions keep working without answers. Those 10 minutes are set in the server's config only (each plan's
  `grace_seconds` in `config/assist.php`, 10 minutes on every plan), not in Admin › Plans: the plan numbers CA-A10
  lists don't include them. Minutes lost to a provider outage or a relay restart are not
  counted (at most 30 minutes a call). **Trial** (at the top of the page) sets the free trial's own counts: Get ready 5,
  Go deeper 5 and screen looks 10 by default. A change goes in the activity log.
- **View as** (since 2.3, you only, in the console under **Settings › Plan › Call Assistant**): try the Assistant as
  Free, Pro or Business, with that plan's models, counts and minutes, in every app you sign in to. Your use is
  counted as anyone's while it is on, but kept out of every figure in Call Assistant stats (it shows only in a **Super
  admin** row and column of its own) and never sends the 80% budget alert. Each switch goes in the activity log. Choose **Super admin, no
  limits** to go back.
- **The counts in the plan comparisons** (since 2.3): **Interface flags › Call Assistant: Get ready, Go deeper, screen
  looks and models in the plan comparisons** (`ca_tiers`) is off until you turn it on. While it is off, Settings ›
  Plan's **See every feature** and the website's **Pricing** look as before. On a person's list, their plan page
  shows a **Call Assistant** group (Get ready, Go deeper, screen looks, Best model, project folder, each plan's own);
  Pricing shows the same rows only once it is on for everyone. The screen looks row shows in both only while
  **Call Assistant: screen help** (`ca_screen_help`) is on for everyone, and the project folder row only while
  `ca_project_folder` is, so no plan offers what people can't use yet. The counts themselves apply either way.
- **Show on my phone** (since 2.3): **Interface flags › Call Assistant: Show on my phone** (`ca_phone_view`) is off
  until you turn it on, and stays off at launch: the phone app's side comes after launch. On a person's list (or for
  everyone), the desktop offers **Show on my phone** during a call and the person's signed-in phone follows that call's
  card, read-only, with no cost of its own. Turning it off stops new phones and, within 15 minutes, any phone already
  following. It works only with the dedicated relay, once the relay reports that it supports the phone's view; on
  shared hosting the desktop doesn't offer it.
- **Launch values** (set on 16 Dec 2026):

  | Plan | Price | Minutes a month | People | Live Assist live | Practice |
  |---|---|---|---|---|---|
  | Free | free | 120 | 1 | 15 minutes in Fast, $0.25 | 30 minutes, $1 |
  | Pro | Rs 2,999 / US$ 12 a month; Rs 29,990 / US$ 108 a year | 600 | 1 | 5 hours, $3 | $1 |
  | Business | Rs 12,499 a month per team ("Contact us" outside Pakistan) | 3,000, shared by the team | up to 5 | 3 hours per person, $3 | $1 |

  A new server starts with these values (**Transcription on EchoLedger** is on for Free. Free's 120 minutes are made by
  the first engine on the language's list that is ready (Settings, Recording); a plan leaves out only ElevenLabs and
  Google Gemini there), and Free's description says so: "Record, organise, search and share. Transcription on
  EchoLedger: 120 minutes a month." (In the box it reads `{brand}` where the product's name goes; the apps and the
  website show the name.) A plan you set by hand keeps its values when the server is updated. Live Assist's
  minutes stop at whichever runs out first, the time or the AI budget; captions keep working. If the costs need to go
  back, the earlier values were: Free 0 minutes (own Groq key or on the computer, engines own Groq key and on the
  computer, Transcription on EchoLedger off, description "Record, organise, search and share. Transcripts with your
  own free Groq key, or on your computer.") and no live minutes; Pro 300 minutes, $15 live and $5 Practice; Business 10
  people, 900 minutes, 600 live minutes and $60, $10 Practice.
- **Payment instructions** (since v1.6): the text people read after **Request upgrade** (bank or JazzCash details and
  what to write as the reference), followed by "We'll activate it once confirmed".

### The website's Pricing and company pages (since 2.1)
`/pricing` is public: Free, Pro and Business as they are on offer here, with each plan's limits (minutes, Call Assistant,
storage, devices, people, retention, longest recording, features) read from this page, so a change here shows on the
website at once. The rupee price a month is the plan's own **Price a month**; the yearly prices, the US dollar prices
and the offers are in the server's `config/echoledger.php` under `site` (the plans table has no column for them). A
plan with no dollar price shows **Contact us** to visitors outside Pakistan (Business today). Visitors in Pakistan see
rupees, others US dollars, and either can switch.

`/refund`, `/contact`, `/about` and `/security` give the refund policy, the company's details and how recordings are
protected, and every site page's footer links them. `/support` and `/help` lead to Contact. Home, Downloads and these
pages read in English or Urdu (the visitor's browser, or the English · اردو switch in the footer); the Terms and the
Privacy Policy stay in English.

For search engines and shared links: `/sitemap.xml` lists the public pages, `/robots.txt` points to it (the app writes
it; delete an old `public/robots.txt` left on the server, or it wins), `/.well-known/security.txt` names the support
address for security reports, and every public page has a canonical address and a preview picture
(`public/og-image.png`). On shared hosting `/.well-known/` needs the rewrite line in `web/DEPLOY.md` ("Android App
Links"); check with `curl -s https://<server>/.well-known/security.txt` (text starting `Contact: mailto:`). The pages
ask search engines to stay away until `ECHOLEDGER_SITE_INDEXABLE=true`; invitation, invite link and account pages
never get indexed or previewed (their address can hold a secret token).

Server settings (`.env`):
- `ECHOLEDGER_SUPPORT_EMAIL`: the support address on Contact, Refund, Pricing, the Terms and the Privacy Policy
  (default contact@skillleo.com; set support@echoledger.app once that mailbox works).
- `ECHOLEDGER_SITE_PRICING=false` hides `/pricing` again.
- `ECHOLEDGER_CARD_PAYMENTS=true` once card payments in US dollars work: until then a paid plan in dollars leads to
  Contact, with "Card payments coming soon".
- The student offer and the 7-day trial are on (since 2.2). `ECHOLEDGER_STUDENT_OFFER_LIVE=false` or
  `ECHOLEDGER_TRIAL_LIVE=false` turns one off: Pricing then marks it "Coming soon" (the trial's switch on **Sign-up**
  wins over its setting). While on, Pro's card shows the student price under each price and "Try it free for 7 days",
  and the questions explain both.
- `/interview-coach` (since 2.2) presents the assistant, help in interviews and client calls: prepare, practise, get
  help live, what each plan gives, read from **Plans**, and the question "Can I use it in a job interview?" (you
  decide where; follow each company's rules). The home page has a section on it, and every site page links it in its
  header and footer. The Terms say that people are responsible for following the rules of every call, meeting and
  interview they use it in.
- **The assistant's name** (since 2.3): **Interface flags › Call Assistant: the new name** (`ca_names`) is off until
  you turn it on. While it is off for a person, their apps and the console call it **Live Assist**; on their list (or
  on for everyone), **Call Assistant**. The website, `/pricing`, the Terms and the Privacy Policy say **Call
  Assistant** (and the header's link) only once it is on for everyone; until then **Live Assist**, with the header's
  link **Interview coach**. Admin pages say Call Assistant either way.
- **The apps' Call Assistant switches** (since 2.3): five more flags under **Interface flags**, each off until you
  turn it on (for your lists or for everyone): `ca_project_folder` (screen help on the desktop may read the call's
  project folder, on plans with **Project folder**), `ca_mic_prompt_v2` (the desktop's "Record?" prompt names the app
  or website using the microphone), `ca_privacy_v2` (every EchoLedger window is private in calls by default, each with
  its own **Show in screen shares** switch, desktop and phone), `ca_card_v2` (the Call Assistant card v2, desktop and
  phone) and `ca_prep_v2` (the desktop Assistant page's three choices and Get ready's new result). People's apps pick
  up a change the next time they read their settings; "Switch back to classic" leaves these as they are. At launch
  all but `ca_project_folder` go on for everyone, `ca_mic_prompt_v2` and `ca_privacy_v2` after a check in a call on a
  Mac, `ca_privacy_v2` after one on Windows too (services/assist-relay/DEPLOY.md, "Step 3: the apps and the launch
  flags").
- **Their voice on Windows 10** (since 2.3): **Interface flags › Desktop on Windows 10: Their voice recorded from the
  speaker or headphones the call app plays on** (`aud_win10_follow`) is the one flag that is on until you turn it off.
  With it, the desktop on a Windows 10 computer records the other side of the call from the speaker or headphones the
  call app plays on, so a call heard on a headset that isn't the computer's default one still has both sides. If
  recordings on Windows 10 start missing the other side, set it to **Off — only the lists below**: the desktop goes
  back to the default speaker the next time it reads its settings, and the people and workspaces on your lists keep
  the fix, for testing. An older server that doesn't send it leaves the fix on. It isn't a Call Assistant flag:
  "Switch back to classic" leaves it as it is.
- **Small windows in calls** (since 2.3): **Interface flags › Desktop: the windows shown in calls (captions and the
  Call Assistant card) small by default, in sizes S, M and L** (`ui_compact_floating`) is off until you turn it on.
  With it, the desktop opens its captions window and Call Assistant card small, and people can pick S, M or L. Off
  keeps today's windows. Try it on your lists first, then set it to **Everyone**; "Switch back to classic" leaves it as
  it is.
- **Messages on request links** (since 2.0.0-cc): **Interface flags › Request links: the sender writes a message,
  records voice notes and adds screenshots and files, sent together** (`request_messages`) is off until you turn it on.
  It is decided for the person who made the link: with it, their link's page becomes a message page and what is sent
  arrives as one submission. Off keeps today's files page. Turn it on only once the server parts and the apps that
  show submissions are released; "Switch back to classic" leaves it as it is.
- **Rows with one menu** (since 2.3): **Interface flags › Desktop: rows with one menu (an arrow and a right-click), kept
  inside the window, and selection mode** (`row_menu_v2`) is off until you turn it on. With it, the desktop's rows lose
  their hover buttons and tick box: an arrow under the time and a right-click open one menu that always stays inside
  the window, the row shows when it is pinned, unread, important or labelled, and Select ticks several rows. Off keeps
  today's rows. Try it on your lists first, then set it to **Everyone**; "Switch back to classic" leaves it as it is.
- **Customize the sidebar**: **Interface flags › Apps and console: hide, show and reorder the sidebar's items and
  choose the phone's bottom-bar tabs, kept for the person** (`sidebar_custom`) is off until you turn it on. With it,
  people can hide, show and reorder the sidebar of the Mac and Windows apps and the web console, show it as icons only,
  and pick the phone's bottom-bar tabs; Reset to default puts it back. It is kept for the person on the server, so it
  is the same on every device. Off, the sidebar is as before and nothing a person chose is lost: it comes back when the
  flag is on again. Try it on your lists first; "Switch back to classic" leaves it as it is.
- **The redesigned Projects**: **Interface flags › Apps and console: the redesigned Projects (the sidebar list, All
  projects, the project page and the New project dialog)** (`projects_v2`) is off until you turn it on. With it, the
  apps and the web console show projects in the sidebar with each project's newest items, an All projects page of
  cards, a project page with Overview, Recordings, Files and Settings, and a simpler New project dialog. Until the
  server keeps each project's icon, colour and description, a project shows its initials on a colour picked from its
  name. Off keeps today's Projects. Try it on your lists first; "Switch back to classic" leaves it as it is.
- **Labels v2** (since 2.0.0-ce): **Interface flags › Labels: suggested labels, the label editor with icons and more
  colours, at most 100 labels, and Undo after a delete** (`labels_v2`) is off until you turn it on. With it, the apps
  offer five suggested labels (Urgent, Pending, In progress, Follow up and Done, in the person's language), a new label
  name is at most 30 characters (longer names made before stay), a person has at most 100 labels in a workspace
  (someone with more keeps them all and can add none), and a deleted label can be brought back with **Undo** for a
  minute, from any of their devices. Labels take an icon and any colour whatever the flag. Off keeps today's labels.
  Try it on your lists first, then set it to **Everyone**: from then on every new account starts with the five
  suggested labels. "Switch back to classic" leaves it as it is.
  - **The suggested labels for the accounts there are:** once it is on for everyone, run
    `php artisan echoledger:default-labels --dry-run` on the server to see how many people would get them, then
    `php artisan echoledger:default-labels`. People with no labels at all get the five, in their language, in every
    workspace they belong to; people with labels are left as they are. Each account is looked at once, so running it
    again changes nothing for them. It is never part of an update, and it refuses to run (except `--dry-run`) until the
    flag is on for everyone.
- **At launch**, **Interface flags** are set as the table in docs/runbooks/LAUNCH_DAY.md, step 4, says: which go on for
  everyone, which wait for a check, and which stay off.

### Student offer (since 2.2)
A person adds a university email in **Settings › Plan & billing › Student offer**; we email a link there (it works 24
hours; at most 3 an hour per person and 3 a day per address, whoever asks). The email names the account that asked
(masked) and says to ignore it if that wasn't them. The link works only signed in to that account: signed out it
asks to sign in first, and another account is refused. Opening it shows a page whose button confirms the address. From then on, for 12 months,
every Pro price they see is 30% less (Rs 2,099 instead of Rs 2,999 a month), and a request for Pro is priced so: it
reaches **Upgrade requests** with **Student** in the Code column and the amount after the discount. A promo code, when
they type one, is used instead. Addresses are kept lower case and without their `+` part, and one university address counts for one account at a
time: only opening the link claims it, so whoever opens theirs first gets it, and a later account is told it is in
use. Asking for a link holds nothing. The percent, the plan and
the months are `site.student_offer` in `config/echoledger.php`.

**Card payments and the student offer:** card checkout (Freemius, see Card payments below) sells only the full price.
A request priced with the student offer or a promo code shows no card button and is paid by bank transfer or JazzCash
at its lower amount, as before. `PADDLE_STUDENT_DISCOUNT_ID` is not used.

### Promo codes (since v1.6.2)
**Admin panel → Promo codes** (staff who can see plans; making and changing them needs the Plans permission). Customers
never see this page or the list of codes.

1. **New promo code:** type the code (for example `SAVE50`; 6–24 letters, digits or `-`, case does not matter), choose
   the **one plan** it is for (Pro or Business), the **discount** (1–100 %), and optionally an **end date**, a **maximum
   number of uses**, **once per person** (on by default) and **how many months** the plan lasts once it is switched on.
2. Give the code to whoever should have it. In the upgrade sheet they press **Have a promo code?**, type it and press
   **Apply**: the price becomes, for example, "Rs 2,999 → Rs 1,500 / month with SAVE50". A code for another plan says
   which plan it is for and offers that plan; it never works for any other plan.
3. **Below 100 %:** the request reaches **Upgrade requests** with the code and the amount to pay; approve it once the
   payment is in (the end date is filled in from the code's months). **At 100 %:** nothing is paid and the plan switches
   on at once for the code's months.
4. **Uses** lists who used each code and when. **Switch off** stops a code at once; a declined request gives its code
   back to that person. Guessing codes is slowed down (10 tries a minute per person, 30 an hour per network).

### Storage add-ons

**Admin panel → Plans → Storage add-ons** lists the packs people can buy on top of their plan, without changing it:
name, size (GB), price a month and, if you like, a year, currency, the plans that may buy it (none chosen: every plan
with **Allow storage add-ons** on, under Plans → Edit), on or off, and the order shown. **Switch off** stops new
requests; storage already bought keeps running. Staff who see plans see the page; making and changing a pack needs
"Make and change plans". Every change here, switching a pack on or off too, asks **Confirm it's you**.

A person asks for a pack under **Settings → Storage → Get more storage** on the website (or from the apps). It is paid
like a plan, with its own reference code, and arrives in **Upgrade requests** as "+5 GB storage". **Approve** adds the
storage at once until the end of its month or year (change the date if you like); the plan does not change.
**Decline** needs a reason. The person gets an email and a notification either way, in English or Urdu. Only staff
with the upgrade-requests permission approve or decline.

Nothing renews by itself: payment is by bank transfer, so there are no automatic payments and no part-period charges.
3 days before an add-on ends, and again on the end day, the person gets an email and a notification with a **Renew**
button (Get more storage with the same pack and period). Renewing is a new request: approve it before the end and the
new period starts exactly when the old one ends (the approve form shows the start and fills in the end); approved later,
it starts then. Not renewing is how a person cancels: the add-on simply ends.

When an add-on's date passes it stops counting by itself (the hourly `storage:expire-addons` sends the reminders and
writes the end in the activity log). To refund one, open the customer, then **Storage → End a storage add-on**. Nothing
the person stored is ever deleted: if they are over their storage, new recordings wait until they free up space. A
pack's prices are at least 1.

**Admin panel → Storage alerts** (since 2.2.0) sets when people are told their storage is filling up:
- the levels: Notice, Warning and Urgent in %, and Full, which is always the limit;
- how many notifications and emails each level sends;
- quiet hours and their time zone;
- the email texts in English and Urdu;
- **Alert at (%)** for the server's own disk: super admins hear when it fills up.

**Admin panel → Storage** lists the people above each level, add-on sales and the total stored.

### Upgrade requests (since v1.6)

**Admin panel → Upgrade requests** lists the waiting requests first: who asked, the plan they are **On now**, the plan
they ask for and their message (the badge counts the waiting ones; the bell tells you too; **Status** shows the
approved and declined ones). **Customer** opens their page. Once the payment is confirmed press **Approve**: choose the
plan (archived plans are not offered), until when (then it goes back to the default plan), and an optional word to
them. **Decline** needs a reply. Either way the person gets an email and a notification in the apps, with your words.
One request waits at a time per person.

**The end date.** A plan with a price always gets one: **Until** is filled in at one month from when the plan starts
(or the promo code's months) and cannot be left empty. Change it if they paid for longer. Only staff who may change
customers' plans (the Admin role and the super admin) see **No end date**, for a plan you give on purpose; the plan
then stays on until someone changes it, and the activity log records who chose it ("Paid plan given with no end
date"). A free plan needs no end date.

**Receipts (since v1.7).** Each request has a reference code (EL-7K2Q9M) the customer writes in the bank transfer's
note, and the amount due in rupees (the plan's **Price by bank transfer**, after a promo code). After paying, the
customer adds up to 3 screenshots or PDFs of the receipt and/or the bank's transaction ID and presses Send; the request
is then **In review**. Staff with the upgrade-requests permission hear of each step at once, by a notice in the bell
and an email to their address: a new upgrade or storage request, its receipt (and a new one after you asked), and a
plan a 100% promo code switched on by itself. Requests in review are at
the top of the list, the oldest receipt first, with the reference, the amount, the transaction ID, the name the money
came from and the receipts as small pictures: a picture opens full size in a new tab, a PDF always downloads (opening
a receipt in full is written in the activity log). Pictures are stored again without their metadata, a PDF with a
password or scripts is refused, and everything is encrypted on the server. Check the money in the bank or wallet app,
then:
- **Approve** as before (it works at every stage, also before a receipt arrives).
- **Decline** with a reason the person reads; a promo code comes back to them.
- **Ask for a new receipt** with a note ("The receipt is cut off, so we can't see the amount and the date."): the
  request stays open, the person gets an email and a notice with the note, and can send up to 3 more files. Sent
  files stay with the request; at most 10 on one request.

A customer may also cancel a request that is still open ("Cancelled by you"; a promo code comes back). If they had said
they paid, or had added a receipt, the staff who answer upgrade requests get **Refund may be due: Pro** (the plan or
the storage) in the bell and by email, with the amount, the reference and the transaction ID. Nobody has confirmed that
payment yet: look whether the money came and, if it did, send it back by hand. The request is in the list under
**Declined**.

The same staff get **Refund may be due** when an account is being deleted (by its person or by staff) while such a
request is open, because the request goes with the account 7 days later. The notice has the plan or the storage, the
amount, the day, the reference and the transaction ID, but no name and no address: you still have it when the account is
gone, and for a refund we keep only the payment's reference and amount then (the Privacy Policy). Until the day it names
the request stays in the list with the receipts and the person's address: decide on it as usual. If the account is kept,
the notice leaves the bell. It comes once for each deletion; if it could not be sent, the hourly run sends it.

Receipts are seen only by the person and staff with the upgrade-requests permission, never by a workspace's owners or
support staff, and erased 90 days after the request is decided or cancelled (the request itself stays; the list then
says "Receipts deleted on …"). The daily `echoledger:prune-payment-proofs` does that.

**Plan changes that wait (since 2.2.0).** A workspace owner or admin may move to a lower plan while a paid plan
still runs. The lower plan then starts only when the paid one ends:
- The list shows the request as "Lower plan, from Mar 12, 2027"; once approved, "Starts Mar 12, 2027" (and its end, if
  any). The customer sees the same date and can **Cancel this change** until then.
- **Cancel the change** (staff with the upgrade-requests permission) calls it off before it starts. The workspace stays
  on its plan. A **Reason** is required: the customer gets it by email and in their apps. Refund any payment for it by
  hand.
- When a **customer** cancels a change they paid for, the staff who answer upgrade requests get **Refund due: Pro**
  (the plan) in the bell and by email. It names who it was, the amount and the reference code. Refund it from the
  bank by hand; nothing is paid back by itself.
- **Change plan** on a customer and **Plans → Assign** take a waiting change into account (the form says so):
  - the same plan with a new end date: the waiting change moves to the new end, its start and its own end together,
    and the customer gets an email;
  - another plan, or no end date: the waiting change is cancelled and the customer is told.

  The notice after saving says which happened.
- A workspace with a change waiting cannot ask for another one: the customer cancels the waiting one first.

**Payment details (since v1.7).** Admin panel → Plans → **Payment details** (staff who may change server settings):
the bank, branch, account title (exactly as the bank shows it), account number, IBAN (PK and 22 letters and digits,
checked) and an optional note, where `{reference}` becomes the request's code. The apps and the console show them with
each request; apps older than v1.7 get the same as text. While all of them are empty, the older **Payment
instructions** text is shown instead, as before.

**JazzCash (since 2.0.0-bw).** In the same form, under **JazzCash (optional)**: the account's name (exactly as JazzCash
shows it) and its number (03 and 9 more digits; spaces, dashes or +92 in front are fine). Once the number is set, the
Pay screens in the apps and the console show **Pay by JazzCash** under **Pay by bank transfer**, each with Copy; with
no bank account set, JazzCash alone. Leave both empty and customers see only the bank. The receipt, the transaction ID
and your approval work the same for both. The activity log keeps only the number's last 4 digits.

### Card payments (Freemius)

People can pay for a plan by card through **Freemius**, which sells as the merchant of record: Freemius charges the
card, handles the tax and sends the receipt, and pays the money out to the company. It is behind the **card_payments**
interface flag, off for everyone; while it is off nothing changes anywhere, and the apps never read it.

**Setting it up (super admin, once):**
1. In the Freemius Developer Dashboard, make the product and one plan for each paid plan sold by card, priced in US
   dollars: **Pro** at US$ 12 a month (US$ 108 a year; EchoLedger's checkout sells the month). **Business** has no card
   price at launch: give it no Freemius plan ID, so it stays bank transfer and JazzCash. Give these plans **no free
   trial** in Freemius: a trial license would switch a plan on before anything is paid (EchoLedger's own free trial is
   separate). The card price lives only in Freemius; the rupee price on **Plans** stays the bank transfer price.
2. **Admin panel → API Credentials → Freemius (card payments, optional):** **Product ID**, **Public key** and
   **Secret key**, from the product's settings in the Freemius dashboard. They are stored encrypted and never shown
   again; card payments count as set up only with all three.
3. **Admin panel → Plans → Card payments** (staff who may change server settings): the **Freemius plan ID** of each
   paid plan (digits, as Freemius shows it; two plans cannot share one), and **Test mode (Freemius sandbox)** while you
   try it with Freemius's test cards. A plan with no ID is paid by bank transfer only. A checkout opened in test mode
   stays a test one: its payments give a plan only while test mode is on. Turn test mode off here before customers
   pay (saving notes when). For 30 days after that, and always for someone who opened a test checkout, a card payment
   Freemius does not mark as live waits for you instead of switching a plan on (you are told), and so do that
   license's later payments until one is marked live.
4. In the Freemius dashboard's webhooks, add the address shown on **API Credentials → Webhook URLs** under "Freemius
   webhook (card payments)" (it ends in `/api/webhooks/freemius`) and send these events: `license.created`,
   `license.updated`, `license.extended`, `license.shortened`, `license.plan.changed`, `license.cancelled`,
   `license.expired`, `license.deleted`, `payment.created`, `payment.refund` and `payment.dispute.created`.
5. In the Freemius checkout's settings, set the address people go back to after paying to the one shown under it,
   "Freemius return address after checkout" (it ends in `/app/settings/plan/card-payment`).
6. **Admin panel → Interface flags → card_payments:** opt in yourself or a few people first; **Everyone** when a test
   purchase has gone through from start to end (the steps and checks: docs/runbooks/CARD_SANDBOX_TEST.md).

**What people see.** On **Pay for Pro** (the step after asking), **Pay by card** comes above the bank details: only
for a plan with a Freemius plan ID, and not for a lower plan nor a price with a promo code or the student offer (those
are paid by bank transfer). It opens Freemius's checkout with the account's email filled in and locked; the price
there is in US dollars. After paying they come back to **Payment received**, which turns into **You're on Pro** when
the payment is confirmed (usually within seconds). That page never switches a plan on by itself; only the signed
webhook does.

**What a card payment does.** The first payment approves the request exactly as **Approve** does for a bank transfer,
until the end date Freemius gives the license and one day more, so a renewal whose news comes a little late never
drops anyone: the person gets the same email and notice, and the activity log says "approved … by Card payment
(Freemius)". It always gives the plan the request asked for: if the Freemius plan IDs were changed after the checkout,
you are told instead. Then the plan follows the license: a renewal moves the end date (no email from us; Freemius sends
the receipt), even one that comes after the plan ended (a charge Freemius tried again); a plan change at Freemius moves
the plan, a cancelled renewal keeps the plan until its end, and an expired or deleted license ends it at once, the way
an expiring bank plan ends. If another card license of the same workspace still runs, the workspace goes on that one's
plan until its end instead.

**Refunds and disputes.** Refunds are made by staff in the Freemius dashboard (the policy: 14 days on the first
payment), never by this server. A **full refund** of the last payment, or a **dispute** with the bank, ends the card plan
at once, as a deleted license does; a plan paid since by bank transfer or JazzCash stays. A **partial refund** keeps the
plan running. You are told each time.

**When you are told** (a notice in the bell and an email to each member of staff who answers upgrade requests). In
each case below nothing changes until you change it by hand:
- a card payment for an email with no account here, for a Freemius plan with no plan ID here, or by someone with no
  request that went to card checkout for that plan;
- a card payment that was not applied because the plan was changed since the license last set it (by staff, a bank
  transfer or another license), its request was already decided another way, or a plan change waits to start;
- a card payment for another plan than the request asked for (the Freemius plan IDs changed since the checkout);
- a card payment from a checkout opened in test mode, after test mode was turned off: check in Freemius whether it was
  a real payment;
- a refund whose amount could not be matched to the license's last payment: end the plan on their page if it was a
  full refund (full refunds and disputes are told too, but those end the card plan by themselves);
- a card payment event that could not be applied after five tries: check the person's plan against Freemius.

**Safety.** Every event must carry Freemius's signature, made with the secret key over the exact body; one without it
or with a wrong one is refused and kept nowhere, and one for another product too. Each event is applied once, however
often it is sent, and only in the order Freemius sent them: an older event never undoes a newer one, and an ended
license comes back only with a newer event that grants it for longer than it ran (a renewal). An event without its
time, or older than **Settings → Delete recordings & transcripts after** (the days webhook events are kept), is
refused, so an old event sent again cannot change anything. The keys, and what an event holds, are never written to
the log. Never roll back the card licenses migration once card payments are live: it drops each license's link to
its account, and every renewal after that would come to you.

## 5. Usage and costs

- **Admin panel → Server usage** (staff who see usage): minutes, tokens and the estimated cost at the top, each
  compared with the period just before (**Compare with the period before**); a bar per day; per plan; the **Top
  customers** by cost (each opens their page); per provider (Groq, AssemblyAI, ElevenLabs, Soniox, Anthropic with its
  uses, Gemini), per workspace and per person; the last six months; **Period** (this month, last month, the last 7 or
  30 days, this year, or your own dates) and a workspace filter; **Download CSV**. The dollars come from **Prices** on
  the same page (edit one when a provider changes theirs). Azure MAI counts at US$ 0.54 an hour (Microsoft's price
  for MAI-Transcribe-2, a promotion until 31 Dec 2026; a saved 0.10 moved to it with the update): check Azure's price
  in January and, if it went up, change it in **Settings → Monthly limit → Prices**, which the monthly limit counts by.
  Gemini has a price for each model, some with the day they start (3.6 Flash costs twice as much from 1 January 2027),
  and each transcript counts by the tokens Google reports: leave its price at 0.23, or type your own price an hour.
- **Budget alert** (since v1.6): a monthly budget in US$. Staff who see usage get a notice in the bell and an email when
  this month's estimated cost passes 80% of it, and again at 100%, once each a month. It only warns; the monthly limit
  in Settings is what stops transcription.
- **Money left**: AssemblyAI and Soniox are paid in advance. Read the balance on the company's billing page and write it
  down here with the time that you read it, also after you added money. What customers use is taken off by itself. At
  US$20 (AssemblyAI) and US$8 (Soniox) the alarms send one mail (section 7d), and one more when a new balance above that
  is written down. The mail says so when the last number is older than 14 days: the counted sum is an estimate, by the
  prices in Settings. `BALANCE_WARN_ASSEMBLYAI_USD` and `BALANCE_WARN_SONIOX_USD` in `web/.env` move the two marks.
- **Call Assistant budget alert:** when one person's Call Assistant spend this month passes 80% of their plan's budget (live
  calls, or Practice, each against its own), staff who see usage get a notice in the bell: who it is and how much of
  the budget they used. Once per person a month, whichever passed first. It only warns; the plan's allowance is what
  stops Call Assistant. The notice opens the person's page (or Server usage for staff who don't see customers). Never
  about a super admin, View as included.
- **Admin panel → Usage → Call Assistant stats** (super admin only; numbers and codes, never anything said): since 2.3 also
  - **Speed and cost by route**: for each route (Answer, Shorter, Go deeper, Other rewrites, Automatic upgrade, Screen
    help, Screen help Go deeper, Opening, Prepared answer, Practice, and the background calls), p50 / p90 of the first
    word as the relay times it (end of their question to the first word) and as the apps time it (to the first word
    on screen, from the computer and phone apps that send it), how many were measured by each, the calls and the
    cost. Opening and Prepared answer make no model call: they are counted from the suggestions shown, cost nothing
    and have only the apps' time. **First word by day** has the relay's times per day and route, and the apps' times
    for every route together. The times come from the newest 50,000 calls; when a period has more, a note under the
    table names the day from which they may be incomplete, and the days before it are left out of the table.
  - **Cost by route and plan**, and what each budget paid: **Live calls**, **Practice** and **Get ready**. A super
    admin's own use (View as too) is only in a **Super admin** column and row: never a plan's, and left out of the
    totals, the models, the modes, the routes, the counters, Get ready and the times.
  - **Counted this period**: Go deeper, on a card or in screen help (one on Best counts 2.5; from an older relay that
    sent no units, one answered by Go deeper's Best model counts 2.5), screen looks (answered
    ones) and Get ready (a build on Best counts 2.5), with the part used on a free trial beside them (a trial ends at
    its planned end, or earlier when it was ended).
  - **Get ready**: builds, model calls that failed, the wait on the prep queue (p50 / p90; a wait of minutes means the
    queue's worker is behind), and the preps that stand failed, by reason code (deleted ones are left out).
  - **Refusals and errors**: the share of automatic upgrades thrown away, the models' refusals by category (`cyber`,
    `unspecified`, …) and the error codes the apps got.
  Rows from a relay before 2.3 have no route: the page reads it from their kind (a screen help answer counts as Screen
  help then).
- **Usage** (owners and admins): their workspace per person. A member sees only their own. Since v1.8.1 it shows the
  totals of every engine together and its CSV one line per use: which provider did what is only here, in **Server
  usage** (choose the workspace).
- Activity shows "at 80 %" and "reached" once a month for minutes, storage and AI credits.

**Limits on a server with customers.** Use each plan's minutes, not only the server-wide monthly budget in Settings. The
server-wide budget stops transcription for everyone once it is reached, and streaming minutes are reported by the devices.
A report can no longer claim more than the time since the server granted that device a stream, but a device with a real
grant can still report up to that time on two channels, so one account can use up a small server-wide budget.

**Spend limits (since 2.3).** Each one is a setting you can change at any time; a change applies to the next thing that
starts, never to one already running.

- **Ask the backup model after (ms)** (Settings → Call Assistant connection, empty by default): when the answer model
  has said nothing after this long during a call, the backup model is asked too and the first to answer is used; both
  are paid for. Empty, it is worked out each hour from the answer model's first words over the last 7 days, so about
  1 answer in 20 asks both, between 800 and 2,200 ms (1,200 until 200 answers are counted). 0 never asks the backup
  early. **Call Assistant stats** shows the value in use and where it comes from.
- **Monthly limit (minutes and US$)** (Settings → Storage → Monthly limit): besides what the usage ledger has counted, it
  counts the recordings whose final transcript is still being made, on every workspace, at their estimated length and
  price. A recording that would pass the limit with those sent before it fails with "budget exceeded" (Retry once there
  is room), and live captions and dictation get only what is left after them, so many uploads at once near the limit
  cannot together pass it. The usage figures show only what was counted.

- **AI stops at (% of the US$ limit)** (Settings → Storage → Monthly limit, 90 by default, 1 to 100): when this month's
  cost reaches this share of the **Monthly limit (US$)**, new AI work pauses for everyone: views, screen descriptions,
  project AI (notes, briefs, memory, Ask, suggested fixes, reading PDFs), automatic titles (a recording keeps its first words as its title),
  Get ready, new Live Assist and Practice sessions, suggestions and Ask during a call, and call reports. Recording,
  captions, dictation and transcripts go on until the limit itself, so the end of the month is kept for them. An answer
  already on its way finishes. A screen shared during the pause is not described later: it keeps the text the device
  read on it. People see "… is paused for now: this month's AI limit is reached. Try again later."
  (during a call: "Suggestions are paused for now … Captions continue."). Raise the limit or the share to resume at
  once. 100 stops AI with transcription. Live Translate pauses too: its cost counts in the US$ limit (not in the
  minutes), on top of each workspace's own Live Translate budget. Without a limit in US$ nothing pauses.
- **Turn off now** (Settings → Storage → Monthly limit, nothing ticked by default): stops any of transcription,
  dictation, Live Translate, project AI, views and automatic titles at once for everyone, whatever the limits say. Use
  it when a cost jumps or a provider has a problem. New work is refused when it starts and what is on its way finishes;
  recording goes on, and a person's own Groq key is not affected. People see "… is turned off for now. Try again
  later."; a recording waits in Failed uploads with its audio kept, and Retry sends it once transcription is back on.
  Turning a feature back on asks **Confirm it's you**, as raising a limit does; turning one off never waits for it.
  The Call Assistant, screen help, live captions and screen descriptions have their own switches, which ask for it
  both ways. Every paid feature, with its switch and its budget stops, is listed in docs/runbooks/AI_SPEND_SWITCHES.md.
- **Screens described per workspace (a month)** (Settings → Recording → Screen moments, empty by default: no limit):
  after this many screen descriptions in a month, a workspace's new screens keep only the text the person's computer
  read on them (still found by search) until the next month. A copy saved with "Save to my library" takes its
  original's description and does not count.
- **Live sessions open per person** (same section, 6 by default, 1 to 50): captions, dictation and Live Translate one
  person may have started whose usage report has not come yet. A device's first two of one kind count as one (a start
  and a retry); each one more counts (since 2.0.0-bx). The apps send a report for every start that never connected, so
  a dropped network locks nobody out. One more is refused until a report comes or one runs out (its longest length and
  5 minutes); the computer app asks again by itself.
- **Live sessions started per hour, free plan** and **paid plans** (same section, 20 and 60 by default, 10 to 500;
  since 2.0.0-bx): the live sessions one person may start in any hour, on all their devices. One more waits until the
  oldest of them is an hour old. You get an alert (the error alert's webhook or email) when someone reaches 80% of it:
  look them up in **Customers**. Each live session is also given
  at most what the person has left this month (minutes, or Practice's budget for a practice) and what the server's
  monthly limit has left, plus 5 minutes, never more than 3 hours, or 15 minutes with **End each live session after 15
  minutes** on (same section, since 2.0.0-bz; off by default): the engine ends it there. With it on, the apps move to the
  next session without losing words; apps built before that release reconnect, so their captions pause a few seconds
  every 15 minutes. Turn it on on release day, once the Mac, Windows and phone apps that switch without a pause are out,
  together with **Only apps that report every live session** (below). The steps are in docs/runbooks/RELEASE_DAY_COSTS.md.
- **Only apps that report every live session** (same section, since 2.0.0-ca; off by default): on, live captions,
  dictation, a practice's speech and Live Translate start only in apps that send the usage of every session. An older
  app is told "Update EchoLedger to keep using live captions" (or dictation, Live Translate); recording and uploading go
  on as before. This closes the way an old app could stream without ever being counted. Turn it on with **End each live
  session after 15 minutes**, once the new apps are out; turn it off again if many people are still on an older app.
- **Live sessions given and refused** (same section, since 2.0.0-ca; read-only): how many times the apps asked for live
  captions, dictation, a practice's speech or Live Translate in the last hour and the last 24 hours. It shows how many
  were given and how many refused, by reason: **Update needed** (the switch above), **Hourly limit**, **Too many open**,
  **Monthly limit**, **Not in the plan** (a plan without live captions or dictation on the server's engines, such as
  Free), **Busy (app retries)** and **Other**. It also counts the accounts and the paying accounts refused,
  and shows the last 24 hours by app and version. Counts only, no names; each answer is kept 7 days. A red banner says
  when more than 5 paying accounts were asked to update within 30 minutes: then turn **Only apps that report every live
  session** off until the update reaches them (docs/runbooks/RELEASE_DAY_COSTS.md, section 3).
- **Count a live session that never sends its usage** (same section, on by default since 2.0.0-bx): a live session whose
  app never reported how long it streamed counts, 30 minutes after it ran out, as 10 minutes on each channel (less if it
  could last less; Usage shows it as "unreported session"). Only apps that report every session count this way: they
  report a start that never connected, and a session a crash cut short when they open again, so a crash costs what was
  streamed. Older apps' sessions never count. When the app's report comes later, only what goes beyond the 10 minutes is
  added. Off: those sessions count nothing, and turning it on later does not count the ones in between. Whatever this
  says, each open session counts in the server's **Monthly limit (US$)** at the most it could cost until it reports or
  runs out, so sessions that never report cannot pass the limit; nobody is charged for that.
- **Live captions an app did not report** (always on, nothing to set): when a recording's live lines show clearly more
  time than its app reported, the difference counts too; Usage shows it as "captions not reported". A report that comes
  later takes it off again. Many of these from one person or one app version are worth a look: the app reports wrongly.
- **Views budget per workspace (US$ a month)** (Settings → Recording → Engine per language, beside Show as; US$15 by
  default, empty for none): a workspace's views stop for the month when they cost this much. People see "This month's
  views are used up for this workspace. They start again next month; the transcript is here in its own words."
- **Longest transcript for views (characters)** (120,000 by default, about two hours of call): a longer transcript is
  read in its own words only ("This transcript is too long for views. Read and search it in its own words.").
- **Wait after an edit (seconds)** (120 by default, 0 to 600): views are made again once a transcript has not been
  edited for this long, so many edits in a row make them once. 0 makes them after every edit. Each run of the views is
  counted in Usage before it asks the model, at its worst case, and set right after, so a run that stopped half way is
  counted too.
- An AI answer that came but cannot be used (the model declined, stopped at its output limit, or did not answer in the
  asked form) is paid for all the same, so Usage counts it against the same limits: views, screen descriptions and
  project AI. Each project AI request asks for no more than its purpose needs, with room for the model's thinking,
  which counts in the same limit: Ask 5,500 output tokens, suggested fixes 6,000, notes, a brief and a PDF's text
  16,000. An Ask answer cut at its limit is not shown: the person is asked for a narrower question. Like the views,
  each one is counted in Usage at its worst case before it is sent, and set right after, so requests made at the same
  moment cannot together go past a workspace's AI credits; one that was lost on its way counts at its worst case.
- Plan minutes count the transcripts still being made: when several recordings are uploaded at once near the limit,
  the ones that would pass it stop with "The monthly transcription limit was reached." (Retry once there is room)
  instead of all going through.

**New live sessions per minute.** Settings → AssemblyAI → **New live sessions per minute**: how many live sessions your
AssemblyAI account may start in a minute, from 2 to 10,000, 5 by default (a free account's limit).

- A free AssemblyAI account needs **5**; a paid one starts at 200. Set what your AssemblyAI dashboard shows; past it,
  AssemblyAI refuses new sessions for the rest of the minute.
- Past it, the newer apps stream from **Soniox** instead (with a Soniox key in API Credentials), in English, Urdu,
  Arabic and the More languages, so a busy minute never holds a call back. Older apps wait their turn and show
  "Starting…". Soniox's minutes count in each person's minutes just as AssemblyAI's do, and cost its own price
  (Settings → Monthly limit, Soniox · Live captions).
- Soniox has its own limit of new sessions a minute: 4 per device, 6 per person, 30 per workspace and 120 for the
  whole server (`ECHOLEDGER_STT_FALLBACK_DEVICE_PER_MINUTE`, `…_USER_…`, `…_WORKSPACE_…`, `…_SITE_PER_MINUTE` in the
  server's environment; never below 2, since one start of captions is two sessions). Past it, that start waits for
  the next minute. Only a device whose start was just held back
  gets a Soniox key, and the key must open its stream within a minute.
- Live captions open one session for each side of a call, so one start counts two. One device, or one person, may take
  half of the minute and at most 10, so nobody can shut the others out.
- The count is per clock minute and it is a soft queue, not a hard cap: a start past it waits its turn (the app shows
  "Connecting…" and asks again when the server says), and nothing fails. Sessions started outside this server, with the
  same AssemblyAI key, count only at AssemblyAI.
- The server log keeps the counts only, never anything said.

**Move on before a speech engine is full.** Settings → Storage → Monthly limit → **Move on before a speech engine is
full**, off by default. An engine takes only so many live sessions at the same time; one more is refused there, and the
person waits without captions or loses a dictation.

- On, this server counts the live sessions that are open (captions, dictation, practice, Live Translate and Madad, for
  everyone together), and a new one goes to the next engine before the first is full. The next engine is AssemblyAI or
  Soniox, whichever was not first, and only where the plan has it and it takes the language. Which one is first stays
  your engine setting.
- **Soniox: live sessions at the same time** and **AssemblyAI: live sessions at the same time**: what your account
  there allows. Change the number on the day the account changes. Empty for AssemblyAI means no such limit.
- A call uses one session for each side, a dictation or a practice one. **Kept for calls that are on** holds some back
  for calls that already run, 2 by default. So 70 at Soniox, the default, are 34 calls at the same time; the next
  one goes to AssemblyAI. Our account has 100 since 28 December 2026: the other 30 are for our own tests, below.
- No engine has room: the newer apps keep up to a minute of what is said, in memory only, and show "Captions come back
  as soon as there is room. Your recording goes on and will have every word." Older apps show "Starting…". The recording
  is never touched.
- A session counts until its app reports the end. An app that is gone (a closed laptop, no network) frees its places
  about 15 minutes after its last sign.
- Sessions started with the same key outside this server (a test, another server) are not counted. Lower the number while
  such a test runs.
- A server for our own tests gets `ECHOLEDGER_SONIOX_STREAMS_AT_MOST=30` in its environment. Then it never has more than 30
  sessions open at Soniox, whatever stands on this page, and 70 stay free for customers. Two servers do not see each other's
  sessions, so the numbers of all of them together stay at 100 or less. Never set it on the customers' server.

### Where AssemblyAI hears our sound (since 2.4.1)

Settings → Recording → AssemblyAI → **Data region** is Europe, and the privacy page says so to every customer. All sound for
AssemblyAI follows this one setting: recordings, live captions, dictation and every second hearing.

- Choose **United States**, and a warning stands under the field at once. **Save settings** then asks before anything is
  saved; **Keep Europe** puts the field back. Change the privacy page first.
- While the page says Europe and the setting does not, super admins see a red line on every page of the admin panel, with a
  link to the field. It goes as soon as Europe is saved.
- A settings file never changes the region away from Europe: everything else in it is imported, and a message says so.
- A recording that was sent before a change stays with the servers that have it: its text and its deletion go there.

### When AssemblyAI refuses live sessions (since 2.1)

Live captions, dictation, Call Assistant and the phone's live sessions all run on the AssemblyAI account. When it has no
credit left, or does not accept the server's key, every new live session is refused. So you hear of it before people
complain:

- **The red banner** on **Overview** and on **Settings** (staff who manage settings): "Live sessions refused: no
  AssemblyAI credit" (or "AssemblyAI does not accept the key", or both), with how many were refused and when the first
  and the last one were, in the console's time zone (Settings → Time zone). It stays while there was such a refusal
  in the last 24 hours.
- **Who reported it:** "Reported by N accounts". Super admins also see the accounts (the first 10, then "and N more"),
  each a link to its page: one report is enough to raise the alert, so if one account keeps it up without a real outage,
  open it and suspend it. The list is kept two days and never in the database. An app's report counts for 4 hours and
  a minute after the server gave it a live-session token: one live session lasts at most 3 hours, and a recording can
  still get a token for 4 hours.
- **No credit** reaches only the apps: AssemblyAI gives the server a token and then closes the app's live session with
  code 1008, so the banner says the server can't see it itself. For a **bad key** the server's own request is refused
  too, and the banner says whether it was or only the apps reported it so far.
- **Open AssemblyAI dashboard** opens AssemblyAI's dashboard: add credit under **Workspace › Settings › Billing**.
  **API Credentials** (for staff who manage the credentials) is where the server's key goes; it is the main button when
  only the key is refused.
- **I've added credit** (or **I've fixed the key**, or **I've added credit and fixed the key**) hides the banner once it
  is fixed. It comes back with the next refused session, counting from then. The activity log keeps who pressed it
  ("Refused live sessions alert hidden").
- **The email:** the super admins (not suspended ones) get one mail with three lines, however many sessions are refused,
  and one more when it is over (section 7d): one for the credit and one for the key. It goes to the super admins' own
  addresses, so it needs mail set up (Settings → Email). When it can't be sent, it is tried again every ten minutes, and
  meanwhile each super admin finds it in their Activity (the bell), as a server problem, until it is sent or the alert ends.
- Where the counts come from: the apps report each refused live session (no credit, a bad key, too many at once,
  other), and the server counts its own refused token requests. Only a count per day, kind and source is kept, for 90
  days: never the device or AssemblyAI's words. Live Translate runs on another engine and is not part of this alert.
  "Too many at once" is not in the banner: on the Free plan AssemblyAI allows about 5 new live sessions a minute. It is a
  problem of its own for the alarms, "no room" (section 7d).

### System pages (since v1.6)

- **Sign-up:** who may sign up (on, off, invite only), the allowed email domains, new accounts and free trials a day
  from one network, the anti-bot check's switch (it works once its keys are under API Credentials → Turnstile), the plan new accounts get, and the
  payment instructions shown after **Request upgrade**.
- **App versions:** the lowest version of the phone, Windows and Mac apps (empty: any). An older app shows "Please
  update" with a link to the downloads page; tick **Refuse older apps** to stop it working until it is updated. The
  page says how many of each are signed in and the oldest version among them.
- **Announcement:** a line at the top of the app and in the apps for everyone, information or warning, until a time.
- **Maintenance:** while it is on, customers see "EchoLedger will be back soon" with your message in the app and their
  apps wait (they ask again after the time you give); staff keep working and see a red reminder. Share links,
  webhooks and the public pages keep working. Remember to turn it off.
- **Settings → Storage → Keep deleted recordings in Trash (hours)** (since v2.0): how long a deleted recording can be
  restored before its audio and transcript are erased for good, 1 to 720 hours, 168 (7 days) by default. The apps read
  the same value (`trash.keep_hours`), so their Trash says the same time. A change is in the activity log.
- **Activity log:** everything the audit log keeps for the whole platform (sign-ins, devices, sharing, settings, plans,
  staff and support actions, every look under Support access) with filters by what happened, who did it and the date,
  and search.

## 6. Deleting an account, exporting data

- A person deletes their account in the app, in the console or on the public page `/account/delete`. They have
  7 days to change their mind (sign in, **Keep my account**). After that the server erases everything only they own.
  An owner of a team with other people hands the team over first. Their own entries in the security log stay 90 days
  with only the event, its time and a random id (no name, email, address or device), then `model:prune` deletes them.
  Other people's bells lose what was about them: unusual use, a budget alert, a recording they sent. A notice about a
  payment stays, with the amount, the reference and the transaction ID, for "Somebody (account deleted)". Emails that
  were sent already stay where they are.
- **Export my data** makes a ZIP of everything the person owns, the finished runs of **Compare engines** on their
  recordings included. The download link is valid for 24 hours.
- Both need the hourly commands below.

## 7. The server's scheduled commands

Next to the ones in [web/DEPLOY.md](../web/DEPLOY.md):

- `php artisan echoledger:erase-accounts` hourly: erases accounts whose 7 days are over.
- `php artisan echoledger:forget-erased`, by hand, once after the update that brought it (web/DEPLOY.md, "Updating") and
  again if that update reported an error: takes the people of accounts erased before it out of other people's bells. The
  update does this by itself too; again changes nothing.
- `php artisan echoledger:prune-exports` hourly: removes export ZIPs after 24 hours.
- `php artisan model:prune --model="App\Models\AiFeedback"` daily at 04:15: deletes ratings and reports of AI answers
  90 days after they arrived (see "Reported answers").
- `php artisan echoledger:default-labels`, by hand, once, when `labels_v2` goes on for everyone (since 2.0.0-ce): gives
  the five suggested labels to people with no labels at all (see "Labels v2" under Interface flags). `--dry-run` only
  counts. Deleted labels kept for **Undo** are removed by the daily `model:prune` once their minute is over.
- `php artisan recordings:check-storage`, by hand, only when recordings are moved to a bucket
  ([DEPLOY_VPS.md](DEPLOY_VPS.md)): it tries a write, a read and a delete on the bucket and warns if it keeps old versions.
- `php artisan recordings:retention` daily at 03:00 Pakistan time: recordings past their **Keep recordings for** go to
  Trash, after a warning 3 days before. A dry run until real moves are turned on (see "Retention and storage" below).
  `--dry-run` forces a dry run by hand.
- `php artisan recordings:empty-trash` hourly: Trash erases what has waited its time (7 days unless changed under
  **Settings → Storage**).
- `php artisan storage:alerts` hourly (since 2.2.0): tells people whose storage is filling up, within the counts and
  quiet hours of **Storage alerts**, and the super admins when the server's disk is filling up. Prints how many people
  were checked and how many notifications and emails went.
- `php artisan storage:recount` daily at 02:30 (since 2.2.0): counts everyone's storage again from the stored files and
  corrects a counter that drifted. The log keeps only the person's id and the two numbers.
- `php artisan storage:expire-addons` hourly at :20 (since 2.2.0): reminds people 3 days before an add-on ends (with
  **Renew**), marks the ones whose period is over as ended, and tells them. Nothing stored is deleted.
- `php artisan stt:charge-unreported` every 5 minutes (since 2.3): counts each live session whose app never sent its
  usage (at most 10 minutes, from apps that report every session), 30 minutes after it ran out (see "Spend limits").
  Prints how many it counted; with **Count a live session that never sends its usage** off it only closes them.
- `php artisan stt:refusal-alert` every 15 minutes (since 2.1): one mail when AssemblyAI refuses live sessions for
  no credit or a bad key, and one when it is over (see "When AssemblyAI refuses live sessions").
- `php artisan calls:alarm` every hour at :25: emails the super admins when more than 2 of 100 lines of a language that
  were sent to be translated got no translation, or when a clear fact was wrong and had no mark. It looks at this week and
  the one before, says a thing once and once more when it is over, and switches nothing off. The numbers are under
  **Usage → Calls: how well we hear**.
- `php artisan echoledger:health --report` every 5 minutes (since W-INC-1124): checks that PHP has every extension the
  server needs and that recordings can still be encrypted. When it fails, the admin panel's Overview shows a red
  banner naming what is missing (for the web PHP and for the PHP of the scheduled tasks), the log gets one critical
  line, and one mail goes out, and one more when it is fixed. Only super admins see the banner. Uploads
  that fail meanwhile keep their parts and finish by themselves once PHP is fixed, for up to 48 hours (then the device
  is asked to send the file again). Without `--report` it only prints the result; `php artisan about` shows it too.
- `php artisan echoledger:backup` daily at 02:00 Pakistan time: the database, and to an off-site target
  the recordings too (see "Backups" below).
- `php artisan echoledger:heartbeat` every minute: marks the scheduler alive for `/healthz` and pings
  `HEALTHCHECK_PING_URL` when it is set (see "Uptime and error alerts" below).
- `php artisan echoledger:preflight --report` every hour at :45 (since 2.3): the checks of "Before turning on flags"
  (section 7e), run as the workers run. A check that still fails a minute later goes to the alarms (section 7d): one
  mail, one more when another check fails later, and one when they pass again. The log gets only the failing checks' names.
- `php artisan echoledger:alarms` every minute: sends the alarms' mails that wait and says what is over. By hand it lists
  the open problems with their technical words, for whoever repairs them (section 7d).
- `php artisan echoledger:mail-check` every 5 minutes (since 2.4.1), and within a minute after the mail settings were saved:
  signs in at the mail server and hangs up, without sending a mail. When that fails, super admins see it in red (section 2,
  **Email**). After three refused sign-ins in a row it comes only every 30 minutes, so that the provider does not lock the
  mailbox. By hand it looks at once. The log says which kind of error it was, never an address or what the server said.
- `php artisan usage:balances` every hour at :35: looks whether the money at AssemblyAI or Soniox gets low (section 5,
  **Money left**). By hand it says what is left; `usage:balances assemblyai --is=39.76 --at="2026-12-28 09:08"` writes a
  balance down, and `--tests=3.71` takes off what our own tests spent there since, all of them together. As long as nobody
  wrote a balance down for a company in use, the log says so every hour and nobody can be warned.

## 7b. Retention and storage (since 2.2.0)

**The retention dry run.** **Admin panel → Settings → Storage → Retention dry run** is on, and stays on until the
owner decides otherwise. While it is on:
- the 03:00 run only counts what it would move and moves nothing;
- nobody is warned or emailed;
- each run writes one **Activity log** record, **Retention run**, for example "Retention dry run: 42 recordings of 7
  people would move to Trash; nothing was moved". It holds the counts (audio only, everything) and up to 200
  recording ids, never content. Filter the activity log by **Retention run** to read the week's runs.

**Turning real moves on (owner decision only).** Only the owner decides this, after reading the dry runs. Then:
1. Take a backup of the database and the recordings ([DEPLOY_VPS.md, Backups](DEPLOY_VPS.md#backups)).
2. Turn **Retention dry run** off and save (it goes in the activity log).
3. The next run only warns: each person gets one Activity item ("will lose their audio in 3 days"), a notification
   and an email.
4. Recordings move to Trash 3 days later. Trash keeps them for its time (7 days unless changed) before they are erased
   for good.

The same Activity log record then reads "Retention moved 42 recordings of 7 people to Trash". To stop moves again,
turn the switch back on.

What retention never touches:
- recordings marked **Keep forever**;
- recordings in a project kept forever;
- recordings still transcribing or waiting to upload.

**Duplicate files (`ECHOLEDGER_DEDUPE_RECORDINGS`).** When the switch is on, the same person uploading the very same
file twice stores it once, and both recordings read that copy. **It is `false` in production now:** every upload stores
its own file. What was already shared stays shared until `recordings:unshare` runs. Change it in the server's `.env`,
then `php artisan config:cache`.

**Before rolling the server back past 2.2.0**, older code cannot read a shared file. Run this first:
1. Set `ECHOLEDGER_DEDUPE_RECORDINGS=false` in `.env` and run `php artisan config:cache`. The command refuses to run
   while sharing is on, because new uploads would share again; `--force` skips that check.
2. Run `php artisan recordings:unshare`. Every recording that reads a shared file gets its own file again. It is safe
   to run again: a stopped run carries on, and files it left behind are erased.
3. It ends with "N recordings given their own file; 0 still share one." Roll back only when it says 0.
4. If it says some recordings read a file that is no longer stored, their audio is already lost. Run
   `php artisan recordings:unshare --forget-missing` to mark them as having no audio, then roll back.

## 7c. Backups

`php artisan echoledger:backup` runs every night at 02:00 Pakistan time:

- **The database** is dumped (`mysqldump --single-transaction`, so nothing is locked), gzipped and, with
  `BACKUP_ENCRYPTION_KEY` set, encrypted. The newest 7 stay on the server in `storage/app/backups/db/`
  (`BACKUP_LOCAL_KEEP`; `0` turns the local copy off; `BACKUP_LOCAL_PATH` puts them elsewhere).
- **Off the server**, once a target is set: the same database file (only encrypted: without the key it is not sent and
  the run fails), kept 30 days (`ECHOLEDGER_BACKUP_DAYS`), and the stored recordings, screens, project files,
  payment receipts, profile pictures, the Call Assistant's saved documents and prep files, and the files of request
  messages that are in no project (once sent), which are encrypted already with the recordings key. Only those encrypted files go: upload parts
  still arriving (plaintext until the whole file is in), exports and temp files never leave the server. Each night copies only
  what is new or changed. A file erased here moves in the copy to `removed/<date>/` and goes 30 days later, so one
  erased by mistake can still be brought back. A run never moves more than a fifth of the copy at once (at least 50
  files): if it would, it leaves them, fails, and says to run `php artisan echoledger:backup --allow-removals` once if
  they were really erased.
- **What is deleted after a backup** (since launch) is kept in a list of its own: the kind of thing, an internal number
  and a time, never a name. It is on the server in `storage/app/private/deletions/` and within a minute in the bucket's
  `deletions/`, encrypted with the same key, for 60 days (`ECHOLEDGER_DELETIONS_DAYS`) and never shorter than the oldest
  database backup. A site restored from a backup stays closed until `php artisan echoledger:after-restore` has deleted
  these things again (docs/runbooks/BACKUP_RESTORE.md, "After a restore").
- A run that fails exits with an error, writes one critical line in the log and sends an error alert (section 7d).
  `/healthz` shows `"backup": "fail"` when the last finished run is more than 36 hours old.

By hand: `php artisan echoledger:backup` (everything), `--database-only`, and `--check` (writes, reads and removes one
small file on the off-site target).

### Owner steps: an off-site target (Cloudflare R2, free up to 10 GB)

Any S3-compatible storage works (Backblaze B2, Wasabi, Amazon S3 too). Use a different company from the hosting.

1. Sign in at dash.cloudflare.com → **R2 Object Storage** → **Create bucket**. Name it `echoledger-backups`, location
   **Automatic**. Do not make it public.
2. **R2** → **Manage R2 API Tokens** → **Create API token**: permission **Object Read & Write**, only the
   `echoledger-backups` bucket, no expiry. Copy the **Access Key ID**, the **Secret Access Key** and the
   **S3 endpoint** (`https://<account id>.r2.cloudflarestorage.com`). They are shown once.
3. Make the backup key on your Mac: `openssl rand -base64 32`. Save it in your password manager **first**, with
   `APP_KEY` and `ECHOLEDGER_RECORDINGS_KEY` from the server's `.env`. Without these three, a backup cannot be opened.
4. On the server, add to `web/.env`:

   ```
   BACKUP_ENCRYPTION_KEY=base64:<the key from step 3>
   BACKUP_S3_BUCKET=echoledger-backups
   BACKUP_S3_KEY=<Access Key ID>
   BACKUP_S3_SECRET=<Secret Access Key>
   BACKUP_S3_ENDPOINT=https://<account id>.r2.cloudflarestorage.com
   BACKUP_S3_REGION=auto
   ```

   Then `php artisan config:cache` (the deploy does it too).
5. `php artisan echoledger:backup --check` must say **The off-site target works.** Then run
   `php artisan echoledger:backup` once by hand (the first run copies every recording, so it takes a while) and check
   the bucket has `db/` and `recordings/`.

`BACKUP_PREFIX=<folder>` puts everything in a folder of the bucket. `BACKUP_DISK=<name>` uses a disk of
`config/filesystems.php` instead of the `BACKUP_S3_*` settings (for example SFTP, once its Flysystem adapter is
installed).

### Restore (do it once now, then every few months)

1. Download the newest `db/db-<date>.sql.gz.enc` from the bucket (or take it from `storage/app/backups/db/`), and the
   bucket's `deletions/` folder.
2. On a machine with the code and the same `BACKUP_ENCRYPTION_KEY` in its `.env`, but none of the `BACKUP_S3_…` lines (a
   test copy must never write to the live bucket):
   `php artisan echoledger:backup-decrypt db-<date>.sql.gz.enc` writes `db-<date>.sql.gz`.
3. Into a scratch database, never the live one: `gunzip < db-<date>.sql.gz | mysql -u <user> -p <scratch database>`.
4. Recordings: copy the bucket's `recordings/` folder into `storage/app/private/recordings/` of that copy.
5. The copy is closed until what was deleted since is deleted in it too:
   `php artisan echoledger:after-restore --list <the deletions folder> --apply`.
6. With the same `APP_KEY` and `ECHOLEDGER_RECORDINGS_KEY` in its `.env`, open one recording in the console: if it plays,
   the backup works. Write down the date and how long it took.

## 7d. Uptime and error alerts

Every alert the server sends itself stops when the server stops. The relay's server watches the website and mails you then
(docs/runbooks/MONITORING.md, "The two servers watch each other"). The next two reach you from outside of both.

### /healthz for an outside monitor

`https://<your domain>/healthz` answers `200 {"status":"ok"}` when everything works and `503 {"status":"fail"}` when
not, with one word per check: `database`, `cache`, `storage` (can write a file), `scheduler` (the cron ran in the last
10 minutes), `queue` (no job waiting more than 15 minutes) and `backup` (`ok`, `waiting` before the first run, `off`,
or `fail`). It starts no session and shows no error text.

Owner steps (UptimeRobot, free: 50 monitors, a check every 5 minutes):

1. Sign up at uptimerobot.com and install the **UptimeRobot** app on your phone; sign in there and allow notifications.
2. **+ New monitor** → **HTTP(s)** → URL `https://<your domain>/healthz` → interval **5 minutes** → under **How will
   we notify you?** tick your email and the phone app → **Create monitor**.
3. A second one the same way for the relay: `https://<relay host>/healthz`.
4. Test it: on the server, `php artisan down` for a minute shows the monitor going red and the push arriving, then
   `php artisan up`.

### A dead cron (healthchecks.io, free: 20 checks)

1. Sign up at healthchecks.io → **Add Check** → name `EchoLedger scheduler`, **Period 5 minutes**, **Grace 10 minutes**.
2. **Integrations**: add your email, and the phone through the free **ntfy** or **Pushover** integration (or Telegram).
3. Copy the check's ping URL (`https://hc-ping.com/<uuid>`) into `web/.env` as `HEALTHCHECK_PING_URL=…`, then
   `php artisan config:cache`. The scheduler's `echoledger:heartbeat` (every minute) pings it at most every 4 minutes;
   when the pings stop, healthchecks.io alerts you.

### Error alerts

An error the app reports (a 500), a queued job that failed for good, a backup that did not finish, the list of deletions
not reaching the backup bucket for 10 minutes (section 7c) and a preflight check that fails (the hourly run, section 7e)
go to:

- `ERROR_ALERT_WEBHOOK_URL`: a webhook. Easiest on a phone: install the free **ntfy** app, subscribe to a long random
  topic name (for example `echoledger-` and 20 random letters; anyone who knows the name can read it), and set
  `ERROR_ALERT_WEBHOOK_URL=https://ntfy.sh/<that topic>`. A Discord or Slack channel's incoming webhook works too; any
  other address gets JSON (`title`, `text`, `lines`).
- `ERROR_ALERT_EMAIL`: an email address, which gets every problem. Each super admin also gets those about the relay, a
  company's credit or key, money that gets low, PHP, a disk that fills up and calls that go wrong; with no address set, nobody hears of the
  others. Keep the mail settings in `web/.env` too: those from Admin › Settings are in the database, and are gone when the
  database is. Since 2.4.1 an alarm also goes through the mailbox of `web/.env` when the one from Admin › Settings does not
  take it; a mail to a customer never does. While both refuse the sign-in, the alarms wait, and go as soon as one of the two
  works again.

Each problem is one mail with three lines (what is broken, what the customer sees, what we do), and one more when it is
over; nothing in between. Broken again soon after, it is told an hour after the last mail at the earliest
(`ERROR_ALERT_REPEAT_MINUTES`, 60). At most 10 mails go in an hour (`ERROR_ALERT_PER_HOUR`); the others wait for the next
hour. The mail has no technical words: `php artisan echoledger:alarms` on the server lists the open problems (and with
`--done=<number>` closes one that you repaired) with the kind of error, a short message with email addresses, links and long numbers taken out, the file and line and the route; never
what anyone typed or uploaded. The webhook gets the same words, and the log has the rest.

Also in `web/.env`: `LOG_STACK=daily` and `LOG_DAILY_DAYS=14`, so the log is a file a day kept two weeks instead of one
file that grows forever.

## 7e. Before turning on flags

After a deploy, and before you turn on a flag (Admin › Interface flags), run it on the server in the app folder (the
one that holds `artisan`), as the user the workers run as and with the same PHP the cron entry uses, so it sees what the
workers see.

On shared hosting, where the server runs today: over SSH as the hosting account, with the PHP path from the cron entry
(hPanel › Cron Jobs):

```bash
cd <the app folder> && /opt/alt/php84/usr/bin/php artisan echoledger:preflight
```

On a VPS ([DEPLOY_VPS.md](DEPLOY_VPS.md)), as the web user:

```bash
cd /var/www/echoledger/web && sudo -u www-data php artisan echoledger:preflight
```

It prints one line per check, `OK` or `MISSING` with what to do, and ends with `Ready` (exit 0) or `Not ready`
(exit 1), so a deploy script can stop there. The scheduler also runs it every hour with `--report`, which sends a check
that fails to the error alerts (section 7d), so a server that stops being ready between deploys says so. It says whether a key is set, never the key itself, and never prints a
file's contents. A check that can't run (the database or the cache not answering) says "could not be checked"; the log
gets only the kind of error.

| Check | What it needs |
|---|---|
| PDF reader (qpdf) | qpdf installed in `/usr/bin` or `/bin` (cron's PATH, where a worker the scheduler starts looks), or `ASSIST_QPDF_BINARY` in `web/.env` set to its full path. Shared hosting, with no sudo: the official Linux build in the account's home, as in [web/DEPLOY.md](../web/DEPLOY.md) "qpdf on shared hosting (no sudo)". |
| Relay prompt pack | Read from the relay's `/etc/assist-relay/relay.env` when it is on this server (the last `RELAY_PACK_DIR` line counts, as for systemd), else from `web/.env`. Not set is fine: the relay uses the pack it carries. Set, it must name a 2.x pack with nothing wrong in it. Then check the relay itself: its start line in the journal (`journalctl -u assist-relay -o cat \| grep '"listening"' \| tail -n 1`) names the pack it runs, which must be a 2.x one: `"pack":"2.2.0"`, say. |
| Voice notes and voice words | ffmpeg installed (or `FFMPEG_PATH`), and a speech engine that hears a short clip (Soniox or Groq) with its key in Admin › API Credentials. |
| Soniox key | Admin › API Credentials › Soniox: the captions fallback. |
| AssemblyAI new live sessions per minute | Admin › Settings set to what the AssemblyAI plan allows: 5 on the Free plan (`PREFLIGHT_ASSEMBLYAI_STARTS` if the plan changes). |
| Database migrations | None pending (`php artisan migrate --force`). |
| Database locks | MariaDB 11.6.2 or newer: `innodb_snapshot_isolation` is off for the app's own connection. `config/database.php` switches it off on every connect; the line shows what the connection really has. With it on, two people who save at the same moment can get an error (1020, "Record has changed since last read"). The isolation is `READ-COMMITTED`, set there too: with another one a change can be decided from older rows. When the line says one of them is wrong, run `php artisan config:cache`. A server without the setting needs nothing. |
| Anti-bot check (Turnstile) | In production and on any public address, whatever `APP_ENV` says: its site key and secret in Admin › API Credentials › Turnstile, and its switch on in Admin › Sign-up. Without it a script can sign up, and start free trials, at will. Elsewhere the line only says whether it is on. |
| Session cookie (Secure) | In production and on any public address, whatever `APP_ENV` says: the session cookie goes over HTTPS only. That is the default in production; elsewhere, or when `SESSION_SECURE_COOKIE=false` in `web/.env` turns it off, set it to `true`, then `php artisan config:cache`. |
| Debug mode (APP_DEBUG) | Off in production and on any public address, whatever `APP_ENV` says: `APP_DEBUG=false` in `web/.env`, then `php artisan config:cache`. Its error pages would show code and settings to anyone. |
| Environment (APP_ENV) | `production`, spelled exactly so: "Production", "prod" or "production " leave Laravel's production behaviour off. `local`, `dev` or `testing` only on a machine of your own (localhost, a `.test` name); `staging` is fine on an address of its own, where the checks above and below still count it as production. |
| Sessions in the database | In production and on any public address: `SESSION_DRIVER=database` in `web/.env` and the `sessions` table (`php artisan migrate --force`). Only there can "Sign out everywhere", a password change or a staff sign-out end a browser's session. |
| Queue retry window | One line for the default queue and one for each queue with a connection of its own. Each gives a job back to another worker only a minute after its longest job could have finished, else a second worker takes the job over while it still runs. The default queue's longest job runs 900 s: `DB_QUEUE_RETRY_AFTER=960` (or `REDIS_QUEUE_RETRY_AFTER=960` on Redis). The others are set in `config/queue.php` (a transcript's views, the longest at 1800 s, are given back after 1860 s). |
| Scheduler | A heartbeat in the last 10 minutes (the cron entry, section 7). |
| Queue workers | A heartbeat from a worker of each queue: the default one, `assist-reports`, `assist-prep`, `ai-exports` and `transcript-views`, and `madad-reading` while Madad is open (the cron entry starts one of each; docs/DEPLOY_VPS.md runs one of each). Each worker writes one while it waits for jobs; one busy with a job writes none, so a queue may go 10 minutes without one, or its retry window and a minute when that is longer (17 minutes for the default queue and `ai-exports`, 32 for `transcript-views`). Right after a deploy, wait a minute and run it again. |
| mpdf/mpdf, filament/filament | The versions `composer.lock` names (`composer install --no-dev`). |

## 7f. After a release: the downloads check (since 2.3)

Each build goes on the server with `php artisan echoledger:publish-release` (desktop/RELEASE.md has the steps for each
platform). It stores only what installed apps will take: an APK signed with the release key (set
`ECHOLEDGER_ANDROID_FINGERPRINTS` to the release key's SHA-256 first; App Links and phone passkeys need it too), with
the version code and name the APK itself carries, and a desktop updater signature made with the apps' key for that
file and version. Anything else is refused with the reason, and nothing is stored. Until it has, the Downloads page offers no build, and the desktop apps read the missing update manifest as
"up to date". After publishing, run on the server in the app folder:

```bash
php artisan echoledger:check-downloads --app-version=2.2.0
```

It prints one line per check, `OK` or `MISSING` with what to do, and ends with `Ready` (exit 0) or `Not ready` (exit 1):

| Check | What it needs |
|---|---|
| Android phone, Windows, Mac (Apple silicon), Mac (Intel) | The newest build of each is on the Downloads page with its file there; with `--app-version`, it is that release. The page names the Macs "Mac with Apple chip, M1 or newer" and "Mac with Intel chip". |
| Desktop updater (desktop.json) | One version offered to Windows and both Macs, with their files there. A desktop build published without `--signature` is on the page but never offered as an update. |
| The downloads page, the update manifests, the files | Fetched over `APP_URL` as visitors and the apps get them: the page links each newest build, `desktop.json` and `android.json` answer with the newest versions, and every file downloads (no 404). `APP_URL` must reach the server from itself, as for the PHP health check. |

Without `--app-version` it checks each platform's newest build, whatever its version.

## 8. Claude and ChatGPT

People can connect Claude or ChatGPT to their own recordings; the steps are in [CONNECTOR.md](CONNECTOR.md). It only
reads, and sees only what that person can open in the apps.

- **Turn it on or off** per plan: Admin panel → Plans → the **Ask an AI assistant** feature.
- **Once on the server:** `php artisan passport:keys`, then `chmod 600 storage/oauth-private.key storage/oauth-public.key`,
  run as the user PHP runs as. Until then `/mcp` and its sign-in page answer with a server error. [DEPLOY.md](../web/DEPLOY.md)
  has checks you can run with curl.
- **Connecting:** the person confirms it is them (password, two-step code or a code by email) before **Allow**, and is
  emailed when an app connects.
- **What a person controls:** Account → Devices → Connected apps lists each app with its last use and Disconnect. **Sign out
  everywhere** disconnects them too.
- **What a workspace owner controls:** Workspace → **AI apps** turns them off for everyone else in that workspace: Allow
  is refused and the tools answer "Your workspace owner turned off AI apps.", also for apps connected before, and leave
  out what was sent from that workspace when the person works in another. On unless the owner turns it off; each change
  is in **Security**.
- **What you can see:** every tool call is in **Security** (the tool, the arguments without content, the size of the
  answer). "App disconnected: used token came back" means a sign-in token was used twice, so the connection was ended; the
  person connects again. If it keeps happening with one app, check that app first.

## 9. Device reports

**Admin panel → Device reports** (super admin) lists what people chose to send from **Send to my admin** on the phone's Device
check or the Mac's Run Mac check: the maker, model, system version, app version and each check's result. Nothing is sent
unless the person taps it. Use it to see what works on your team's phones. The list of checks a teammate should run is in
[MANUAL_QA.md](MANUAL_QA.md), "Teammate phone check". A report goes 90 days after its device last sent one, and at once
with its device.

## 9b. Screen-share checks (since v1.8.1)

**Admin panel → Diagnostics → Screen-share checks** (staff with the device-reports permission) shows whether
EchoLedger's windows stayed out of screen share, from the results of **Check screen-share privacy** that people's apps
sent with **Send diagnostics** on. Results never carry pictures, window titles or window contents, and the page never
shows who sent them. A result only counts for the system of the device that sent it, and its versions hold only version
characters (letters, digits, spaces and `. ( ) _ + -`).

- **One row per group:** the system and its OS build, the app version and the way of checking (Windows Graphics
  Capture, Desktop Duplication, ScreenCaptureKit, the flag read-back, a guided test with a meeting app, or the phone's
  screen recording signal). A guided test also names the meeting app, its version and what was shared (whole screen,
  one window or a tab).
- **Pass** = the test window was not in the capture (people would see the app behind it). **Fail** = it was visible.
  **Error** = the check could not run (no Screen Recording permission, the capture failed, or the control window was
  missing), so it says nothing about privacy. **Last check** is the newest result of the row.
- **Filters:** the system, and a result (the rows with at least one result of that kind; their other counts stay).
- **How long it is kept:** each result is deleted 180 days after it arrived (the daily `model:prune`), so the matrix
  shows the last half year; it goes at once with its person.
- **What to do with it:** a Fail on a system or meeting app that the [screen-share matrix](SCREEN_SHARE_MATRIX.md) marks
  Hidden means something changed (a system or meeting-app update); test it by hand and update the matrix and the
  privacy text in the apps. Many Errors on one build usually mean a permission or capture problem in that app version.

### The sharing-bar patterns

The desktop app recognises a screen share that is running by the windows meeting apps show while sharing (Zoom's share
toolbar, Teams' sharing bar, the browsers' "is sharing your screen" bar, Slack, WhatsApp). The patterns are in
[web/resources/data/share-bars.json](../web/resources/data/share-bars.json), served to the apps at
`GET /api/config/share-bars`, so a meeting app's new bar needs no app release:

1. Edit the file: each pattern has an `id` (unique), the `app`, the `platform` (`macos` or `windows`), and `owner` and
   `title`, regular expressions for the window's owner name and title (both must match), with `"flags": "i"` for
   case-insensitive. No look-behind, look-ahead or inline flags such as `(?i)`: the same text runs in the desktop app's
   Rust and JavaScript.
2. Raise `"version"` by one and set `"updated_at"`.
3. Run the web tests (`ScreenSharePrivacyTest` checks the file's shape and that every pattern compiles), commit and
   deploy. The apps pick it up on their next look (the answer can be kept for 5 minutes); no app release is needed.
   The desktop app's fallback is this same file, so the next desktop release carries the new version too.

## 9c. Missed recordings (since v1.8)

**Admin panel → Diagnostics → Missed recordings** (staff with the device-reports permission) counts the calls that
people's phones and computers saw but did not record. An app counts one when its check finds a call with no recording;
the person also gets **Missed recording** in Activity, under **Needs action** and counted on the bell, with the reason,
and the app shows them the fix.

- **One row per device, reason, system and app version**, over the last 30 days: the device's name with, under it, the
  system and the app version that reported the calls (not the version it signed in with, so a device that was updated
  gets a row per version and you see whether the update helped), its person, the reason, how many in the **last 7
  days** and in the **last 30 days**, and when the last one was. The rows with the most in the last 7 days come first. A
  device that was removed shows as "A removed device"; its counts stay.
- **The reasons:** *Helper not connected* (the phone's capture helper was not running when the call started),
  *Permission off* (a permission recording needs was turned off), *Call not detected* (the app did not notice the call
  in time), *Microphone busy* (another app had the microphone), *App stopped* (the app stopped during the call), *Plan
  did not allow it* (the person's plan or one of its limits), *Not known*.
- **Filters:** the reason and the system (the one shown under the device's name).
- **What it never shows:** names, phone numbers or recordings, nor which app the call was in or how long it lasted. The
  apps send no free text, and the page only counts.
- **How long it is kept:** each missed call is deleted 90 days after the call (the daily `model:prune`), with its
  Activity item, and at once with its person or workspace.
- **What to do with it:** many of one reason on one device: help that person with the fix their app shows (turn the
  permission back on, start the capture helper again). One reason growing on many devices after an app update usually
  means a fault in that version: give the developers the system and the app version.

## 9c2. Reported answers

**Admin panel → Diagnostics → Reported answers** (staff with the device-reports permission) lists the AI answers people
reported with **Report this answer** in Ask, Call Assistant or a practice interview, on the phone, the computer or the web
console. Google Play requires apps that make AI content to offer this.

- **Each row:** when it was reported, the person, where (Ask, Call Assistant or Practice, and which app), the reason
  (*Wrong*, *Harmful*, *Offensive* or *Other*), the start of the answer they sent with their note under it, and whether
  it was reviewed and by whom. Newest first. The menu badge counts the reports not reviewed yet.
- **Read** opens one report in full. **Mark reviewed** records you as the reviewer (**Not reviewed** undoes it).
- **Filters:** the reason, and Not reviewed or Reviewed.
- The heading counts the thumbs up and down of the last 30 days. A thumbs up or down alone is not listed.
- **What it never shows:** the recording or the conversation around the answer, only what the person chose to send.
- **How long it is kept:** each report and rating is deleted 90 days after it arrived (`model:prune` for this model, daily
  at 04:15), and at once with its person. People find them in **Export my data** (`answer-feedback.json`).
- **What to do with it:** a *Harmful* or *Offensive* report first. Read the answer, and if a prompt or a setting caused
  it, tell the developers with the date and where it was; nothing here is used to train a model.

## 9c3. Feedback

**Admin panel → Diagnostics → Feedback** (staff with the device-reports permission) lists what people wrote with
**Send feedback** in the phone and computer apps and in the web console's account menu.

- **Each row:** when it was sent, the person, where it came from (Android, Windows, Mac or Web) with the app version, the
  kind they picked (*Idea*, *Problem* or *Other*) and their words. Newest first. Unread rows are in bold, and the menu
  badge counts them.
- **Mark read** records that someone read it (**Mark unread** undoes it). **Delete** removes it for good; the person is
  not told.
- **Filters:** the kind, and Unread or Read.
- **Limits:** one person can send 10 an hour, the apps and the console together. The audit log keeps only that feedback
  was sent (`feedback_sent`), never the words.
- **How long it is kept:** until you delete it, and at once with its person. People find theirs in **Export my data**
  (`feedback.json`).
- **WhatsApp support:** the number behind **WhatsApp support** in the apps and the console's account menu is the server
  setting `SUPPORT_WHATSAPP` (default `+92 310 1111571`); leave it empty to hide the item everywhere.

## 9d. Why a transcript failed (since v1.8.1)

People read why a transcript failed in plain words chosen by its error code: on the recording page, in Activity and
the bell, in the apps (and the system notifications they show) and in the API's `error`. The engine's own words, which
can name the provider ("Gemini could not read the audio."), stay with the transcript for you: as the super admin you
see them on the recording page under **Details** (**Error**, next to **Transcribed by**), and under the plain words in
**Engine results** and **Compare versions**.

When you update to v1.8.1, the update rewrites the "Transcription failed" notifications already sent in plain words.
After `php artisan queue:restart`, run `php artisan echoledger:plain-failure-notifications` once more: it also
rewrites any notification a worker still running the old code sent in between. It leaves alone the ones already in
plain words, so running it again is safe (`--dry-run` only counts them).

## 10. Security at a glance

- Sign-in attempts are limited (5 a minute per address, 5 failures per 15 minutes per email, on the console's sign-in
  page as in the apps); two-step codes and recovery codes are under Account → Password & sign-in methods.
- Clicks and saves in the console and here are limited too: 600 a minute per signed-in person, and 300 per network for
  signed-out visitors. When a large office behind one address gets "Too Many Requests" while signing in, raise the
  second one: `ECHOLEDGER_CONSOLE_GUEST_ACTIONS_PER_MINUTE` in `.env` (the first is
  `ECHOLEDGER_CONSOLE_ACTIONS_PER_MINUTE`), then `php artisan config:cache`. A wrong line counts as none; never below 60. The public website has a limit of its own,
  300 pages a minute for one network: `ECHOLEDGER_SITE_REQUESTS_PER_MINUTE`.
- The server answers only the address in `APP_URL` and builds every link from it: a wrong `APP_URL` makes every request
  fail with 400 (see `web/DEPLOY.md`).
- **Forgot password?** signs the account out everywhere: browsers, devices and connected apps. It also
  removes every passkey of the account and unlinks Google (staff too), and emails the account holder, naming them.
- Adding a passkey, linking Google or unlinking it, turning on two-step sign-in and choosing a first password in the
  console ask for the password first (a two-step code when two-step is
  on; a code by email for an account with neither), as the apps do. A confirmation counts 10 minutes, in that browser
  and for that account only, and the account holder gets an email about each passkey or Google change. Changing the password
  on the profile ends other browsers and leaves devices signed in. A new email address counts once the link sent to it is
  opened; a Google account links only to a confirmed address.
- An account in its 7-day deletion grace serves no share or request link until it cancels.
- Only the super admin changes the server's engine order (**Make default** in Engine results, Settings). Since v1.8.1
  the recording page's engine tools that pick an engine by name (**Compare engines**, **Engine results**, **Transcribe
  with another engine**, the Accuracy Lab reference) and which engine wrote a version are the super admin's alone;
  everyone else re-transcribes by language and the server picks the engine.
- Usage reports count only for streaming the server granted that device, so nobody can use up the monthly limit by
  reporting made-up minutes. Only an owner or admin can continue over Live Translate's budget, up to twice the budget.
- **Security** in the console lists sign-ins, failed bursts, shares, deletions and admin actions (the audit log).
- Nobody's password, token or key is shown again after it is saved.
