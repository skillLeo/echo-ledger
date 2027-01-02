@extends('site.frame')

@section('title', 'Privacy Policy · '.\App\Support\Brand::name())
@section('description', 'What '.\App\Support\Brand::name().' keeps, how your recordings are protected, who processes them, how long we keep them, and your rights.')

@php
    $company = \App\Support\Company::legalName();
    $email = \App\Support\Company::supportEmail();
    $host = config('echoledger.site.hosting_provider');
    // The assistant's name: the new one once the ca_names flag is on for everyone (AssistName::onSite), the old one until then.
    $assist = \App\Support\AssistName::onSite() ? 'Call Assistant' : 'Live Assist';
    // The sound of a checked call: said from the moment a call can send it (CallSoundOnSite), and the date with it.
    $callSound = \App\Support\CallSoundOnSite::shown();
    // Live captions that Soniox hears first: said while a switch for it is on (SonioxFirstOnSite), and the date with it.
    // The United States: that is where the address of App\Stt\SonioxFallback::WS_URL stands.
    $sonioxFirst = \App\Support\SonioxFirstOnSite::languages();
    $sonioxFirstText = $sonioxFirst === '' ? '' : " When you choose {$sonioxFirst} as the spoken language, live captions can go to Soniox first, because it hears "
        .(str_contains($sonioxFirst, ' or ') ? 'them' : $sonioxFirst).' better, and to AssemblyAI when Soniox is busy or down. Soniox hears them on servers in the United States.';
    $text = \Illuminate\Support\Carbon::parse('2026-12-28');
    $changed = collect([$text, \App\Support\CallSoundOnSite::changedOn(), \App\Support\SonioxFirstOnSite::changedOn()])->filter()->max();
@endphp

@section('content')
    <div class="legal">
        @include('legal.draft')
        <h1>Privacy Policy</h1>
        <p class="muted">Last changed {{ $changed->format('F j, Y') }}</p>

        <p>@brand keeps a complete written record of your meetings, interviews and voice notes. Those conversations are often confidential, so protecting them is the most important thing we do. This policy explains, in plain words, what we keep, how it is protected, who processes it and what you control. </p>

        <h2>Who we are</h2>
        <p>@brand is provided by {{ $company }}, a private limited company registered in Pakistan (SECP CUIN {{ \App\Support\Company::cuin() }}), {{ \App\Support\Company::addressLine() }}. We decide how the data described here is used and are responsible for it. You can reach us at <a href="mailto:{{ $email }}">{{ $email }}</a>.</p>

        <h2>Our promises</h2>
        <ul>
            <li><strong>Your recordings are yours.</strong> We use them only to provide the service to you.</li>
            <li><strong>We never sell your data</strong> and never use it for advertising.</li>
            <li><strong>Nobody sees your recordings unless you share them</strong>: not other people in your workspace, not its owners or admins, not our staff.</li>
            <li><strong>They are encrypted</strong> on your phone, on the way to our server, and in storage.</li>
            <li><strong>You can export or delete everything</strong> at any time.</li>
        </ul>

        <h2>How your recordings are protected</h2>
        <ul>
            <li><strong>On your phone:</strong> a recording is stored encrypted until it has been uploaded.</li>
            <li><strong>On your computer:</strong> a recording waits as a normal file in your own user folder until it has been uploaded. Then it is deleted there. A copy of a recording you play can stay there until you sign out.</li>
            <li><strong>On the way:</strong> the apps and the website talk to our server only over encrypted connections (TLS). The content-delivery network in front of our site (our hosting provider's, or Cloudflare's) carries this traffic to deliver the site and block attacks; it does not keep what it carries.</li>
            <li><strong>In storage:</strong> the audio is encrypted on our server with a key kept separately from the server's own login details; transcripts, notes and project files are kept on the same server behind your account.</li>
            <li><strong>Access:</strong> only you, and the people you choose to share a recording with, can open it. The admin panel of @brand shows how much each account uses, never what it recorded. If you ask for help with a recording, you can let support look for a limited time (Settings → Privacy & data → Support access); every look is logged and shown to you.</li>
            <li><strong>Your sign-in:</strong> passwords are stored only as a one-way hash, two-step sign-in is available for every account, and each phone or computer has its own sign-in that you can end at any time. When you choose a password, we check that it is not on Have I Been Pwned's list of leaked passwords: only the first 5 characters of a one-way hash of it are sent, never the password.</li>
        </ul>

        <h2>What we keep</h2>
        <ul>
            <li><strong>Your account:</strong> your name, email, password (as a one-way hash), two-step and passkey details, a linked Google account's id, when you accepted the Terms and said that you are 18 or older, and your settings.</li>
            <li><strong>Your recordings:</strong> the audio, encrypted on the server with a key that is not the server's own login key; transcripts, views, notes, screens and project files, stored with them.</li>
            <li><strong>Screen moments:</strong> during a recorded meeting the desktop app keeps a picture of the shared screen whenever it changes (you can pause this, or turn it off in Settings). The pictures are stored encrypted with the recording, and Anthropic reads them to describe what was on the screen.</li>
            <li><strong>Devices and sign-ins:</strong> the phones and computers signed in to your account, the browsers you sign in from, their addresses, and an audit log of sign-ins, shares, deletions and settings changes, kept for a year.</li>
            <li><strong>Usage:</strong> how many minutes each engine transcribed and what it cost, per workspace.</li>
            <li><strong>Payment receipts:</strong> the receipts you send with an upgrade request are encrypted, seen only by our payments team, and deleted 90 days after we decide on the request. For a refund we keep the payment's reference and amount, and the account the money went back to.</li>
            <li><strong>{{ $assist }}:</strong> the text of the call while {{ $assist }} runs, the preparation notes and files you give it, and the suggestions it made, kept with the session in your account until you delete them; a meeting's preparation is deleted 180 days after the meeting unless you keep it. Unless you make it visible, its card is private in screen shares: only you can see it.</li>
            <li><strong>Device checks:</strong> when your app sends its device check, or you attach it to a message to support: the app's version, the phone or computer's make, model and system version, and which recording and permission checks pass. No recordings and no words.</li>
            <li><strong>Messages to us:</strong> feedback and support messages you send from the apps or the website, with your name and email; if you ask for the student offer, your university email.</li>
            <li><strong>From the desktop app:</strong> the results of its share check (whether your screen shares show the parts you keep private), kept 180 days, and the names of the people in a call, read from the meeting window's title to label the speakers.</li>
            <li><strong>Answers you rate or report:</strong> when you give an AI answer a thumbs up or down, or report it, we keep where it was (Ask, {{ $assist }} or practice), your rating, the reason and any note you write. With a thumbs down or a report we also keep the answer's text, so our staff can review it. This is encrypted, used only to review and improve answers, never to train an AI model, and deleted after 90 days.</li>
        </ul>

        <h2>Calls on the Android app from our website</h2>
        <p>The Android app you download from our website (not the Google Play version) can record phone calls. To label each call, and only with the permissions you allow, it reads from your phone: the call log (who a call was with, their number, and how long the call lasted), the name a contact has in your contacts, and the caller's name shown in a call app's notification. For the calls you asked it to record, it can also bring in the recording your phone's own call app made of them. These details are kept with the call's recording in your account, are never used for anything else, and go when you delete the recording. The Google Play version asks for none of these permissions.</p>

        <h2>Transcription and translation</h2>
        <p>A transcript is made by sending the recording's audio to a speech-recognition engine; the readable versions in Roman Urdu, Urdu and English, the titles, the notes and the summaries are made by sending the transcript's text to a language engine. These engines are the only ones that receive your recordings, and only for the task you asked for. Any speech engine may also receive the words you added to your vocabulary.</p>
        <p><strong>Live audio.</strong> Live captions, dictation and {{ $assist }} usually send live audio straight from your app to AssemblyAI, or to Soniox when AssemblyAI is busy, with a key that works for a few minutes.{{ $sonioxFirstText }} When we choose another engine, live captions and dictation can go to Microsoft Azure Speech. Live Translate for games and videos sends the sound your phone plays straight from your phone to Soniox in the same way. Soniox does not store live audio or the words it hears, and does not use them to train its models. AssemblyAI handles live audio under its own <a href="https://www.assemblyai.com/docs/data-retention-and-model-training" rel="noopener">data retention and model training policy</a>. Since 28 December 2026, AssemblyAI may not use new sound from us to train its models.</p>
        @if ($callSound)
            <p><strong>Calls that are checked.</strong> While the call window checks a call, your app also sends the sound of the call to our own server in India, rented from Hostinger. The server never saves the sound. It has the last 90 seconds of each side in its memory, and each piece is gone after 90 seconds at the latest, also when the connection is lost. Every line of the call, what you say and what the other people say, goes from there to AssemblyAI, which hears it a second time{{ \App\Support\CallSoundOnSite::inEurope() ? ' on servers in Europe' : '' }}.{{ \App\Support\CallSoundOnSite::learningOff() ? ' Since 28 December 2026, AssemblyAI may not use new sound from us to train its models.' : '' }} When you ask to hear an older line again, your app sends that one line once more.</p>
        @endif
        @if (($free = \App\Support\SitePricing::minutesThenOwnKey(\App\Models\Plan::free())) !== null)
            <p><strong>Free plan:</strong> {{ $free }}.</p>
        @endif
        <p><strong>On a plan without included transcription</strong> your recordings are transcribed by Groq under your own Groq key, which we keep encrypted and use only for your transcripts; Groq's own terms with you apply.</p>

        <h2>Who processes recordings</h2>
        <p>To transcribe and work with your recordings, the server sends them to the engines below. Which ones are used depends on the language and on what we set up. Each receives only what is listed, only for that task, under its own terms; the server asks each to delete its copy once it has answered, where the engine allows it.</p>
        <div class="table">
            <table>
                <thead><tr><th scope="col">Processor</th><th scope="col">What it receives</th><th scope="col">What for</th></tr></thead>
                <tbody>
                    <tr><td>{{ \App\Support\SoundInEurope::ON_PAGE }}</td><td>The audio of a recording, or the live audio while captions, dictation or {{ $assist }} run; {{ $callSound ? 'while the call window checks a call, every line of it, in short pieces, with the names of the call; ' : '' }}the vocabulary you added.</td><td>Transcripts, live captions, dictation, and the live text {{ $assist }} reads.</td></tr>
                    <tr><td>Groq</td><td>The audio of a recording, in parts of up to ten minutes (on a plan without included transcription, under your own Groq key); for {{ $assist }}, when Anthropic does not answer in time, the text of the call so far and your preparation notes and files.</td><td>Transcripts (Whisper large-v3), mostly for Urdu; {{ $assist }} suggestions as the second choice.</td></tr>
                    <tr><td>ElevenLabs</td><td>The audio of a recording; the vocabulary you added.</td><td>Transcripts, when chosen.</td></tr>
                    <tr><td>Soniox</td><td>The audio of a recording; the live audio while captions, dictation or {{ $assist }} run, when AssemblyAI is busy{{ $sonioxFirst === '' ? '' : ', and first for captions in '.$sonioxFirst }}; for Live Translate, the sound your phone plays, sent by the phone itself with a key valid for minutes; the vocabulary you added. It does not keep live audio or its words.</td><td>Transcripts, live captions, dictation, the live text {{ $assist }} reads, and Live Translate.</td></tr>
                    <tr><td>Microsoft Azure Speech</td><td>The audio of a recording, or the live audio while captions or dictation run; the vocabulary you added.</td><td>Transcripts, live captions and dictation, when we chose it.</td></tr>
                    <tr><td>Anthropic (Claude)</td><td>The text of a transcript; for projects, the text of the project's files and notes and your questions; for screen moments, the pictures of the screen; for {{ $assist }}, the text of the call so far and your preparation notes and files; for screen help, the one picture you send and what goes with it (see Screen help below). Anthropic does not use any of it to train its models.</td><td>The Roman Urdu, Urdu and English views, titles, suggested fixes, call notes, briefs and Ask, reading the text on shared screens, and {{ $assist }}'s suggestions, screen help, practice interviews and reports.</td></tr>
                    <tr><td>{{ filled($host) ? $host.', our hosting provider' : 'Our hosting provider' }}</td><td>Everything the server stores, encrypted where described above, on its machines; the emails the server sends, where it sends them through the same provider; while its content-delivery network is in front of our site, every request to it, with your internet address.</td><td>Running the server and its backups, and delivering the site.</td></tr>
                    <tr><td>Our {{ $assist }} server: a virtual server we rent from Hostinger</td><td>The connection your app keeps open while {{ $assist }} runs: the call's text{{ $callSound ? ', a screen help picture and, while the call window checks a call, the sound of the call,' : ', and a screen help picture,' }} on their way to the engines above and their suggestions on the way back. {{ $callSound ? 'It saves none of it: a picture stays in its memory for that one answer, the sound for at most 90 seconds, the text until the call is over.' : 'It keeps none of it: a picture stays in its memory for that one answer.' }}</td><td>{{ $assist }} during calls and practice.</td></tr>
                    <tr><td>Cloudflare</td><td>When it is in front of our site, every request to the website, the console and the apps, with your internet address, as our content-delivery network; on the sign-in and sign-up pages, when the check is on, details of your browser (Cloudflare Turnstile).</td><td>Delivering the site, blocking attacks, and telling people from automated sign-up attempts.</td></tr>
                    <tr><td>Cloudflare R2 (backup storage)</td><td>Encrypted copies of the database and of the stored files; never a key that opens them.</td><td>Off-site backups, kept {{ (int) config('echoledger.site.backup_days', 30) }} days.</td></tr>
                    <tr><td>Sentry (EU)</td><td>Error reports from our server and our {{ $assist }} server: what went wrong, where in our code, the page's route and your account number. Never transcripts, audio, what you typed or uploaded, your name, email or internet address, or request contents, and no recordings of your screen or session.</td><td>Finding and fixing faults.</td></tr>
                    <tr><td>Have I Been Pwned</td><td>When you choose a password: the first 5 characters of a one-way hash of it, never the password.</td><td>Warning you when a password is on a list of leaked passwords.</td></tr>
                    <tr><td>Freemius (card payments, when offered)</td><td>Your email, the plan, and the card and billing details you enter on its checkout.</td><td>It takes card payments as the seller.</td></tr>
                    @if (config('filesystems.disks.recordings.driver') === 's3-compatible')
                        <tr><td>The storage company we use</td><td>The encrypted files of recordings, screens, projects, exports and uploads under way, with their sizes and dates; never a key that opens them.</td><td>Keeping the files and their backups.</td></tr>
                    @endif
                </tbody>
            </table>
        </div>
        {{-- One line a company, each added with its own approved sentence. --}}
        <h3 id="how-long-companies">How long these companies keep it</h3>
        <ul>
            <li><strong>Groq</strong> normally keeps nothing. To find a fault or look into misuse, it can keep a request for up to 30 days. It does not train on it.</li>
            <li><strong>Soniox</strong> keeps no live sound and no live text. We delete its copy of a recording as soon as the transcript is back. It never trains on it.</li>
            <li><strong>Microsoft Azure Speech</strong> keeps nothing after it has sent the transcript.</li>
            <li><strong>Anthropic (Claude)</strong> keeps the text and pictures we send for up to 30 days, and up to 2 years if its safety system finds a break of its rules. We cannot delete them earlier. It does not train on them.</li>
        </ul>
        <p id="app-error-reports"><strong>Error reports from the apps.</strong> The @brand apps can send error reports to Sentry too, for crashes and errors only: the kind of error, where in the app it happened, the app's version, the operating system and the device model. They are cleaned first, so they never include transcripts, audio, names, email addresses or internet addresses. You can switch them off at any time in the app's Settings › Privacy › Send error reports; the switch is for that device, and while it is off the app sends none.</p>
        <p>Engines we run ourselves (whisper.cpp, Parakeet) run on our own servers and send audio nowhere else. Engines not listed here are not used.</p>
        <p>Other services see less: Google, when you sign in with Google, learns that you signed in; our email provider carries the emails we send you (confirmations, sign-in alerts, invitations and the like).</p>

        <h2>Screen help</h2>
        <p>{{ $assist }} can look at your screen during a call when you ask it to. This is what happens:</p>
        <ul>
            <li><strong>What is sent:</strong> one picture: on a computer, of one window, the one named on the card (never an app you keep out of screen shares); on Android, of your whole screen. Your question, the last 30 seconds of the call's text and your preparation notes go with it. If you connect a project folder, the text of the files it needs to answer goes too.</li>
            <li><strong>When:</strong> only when you press Look at screen (or its shortcut), Look closer or Help me now. The buttons that change an answer, such as Go deeper, send the same picture once more. While screen help is on, the desktop app looks at the window once a second, in memory on your computer, only to notice when it changes; none of that leaves your computer. On Android, the phone asks for your permission each time.</li>
            <li><strong>Where it goes:</strong> through our {{ $assist }} server to Anthropic, which writes the answer. Anthropic does not use it to train its models.</li>
            <li><strong>What is kept:</strong> The picture is saved only if you press Keep: on a computer with your recording, on Android in the phone's Screenshots folder. Our server has it in memory only while the answer is written, and the app for 5 minutes after you send it. Anthropic deletes it within 30 days, or keeps it for up to 2 years if its safety system finds a break of its rules. On a computer, the app never sends a test or exam page that it recognises, and it asks you first if the picture, your question or the folder's files look like they hold a password or a secret key. On Android the app cannot check the picture, so it asks you before it sends the first one of each call, and again when your OK is more than 10 minutes old.</li>
        </ul>

        <h2>Connecting Claude or ChatGPT</h2>
        <p>If you connect @brand to Claude or ChatGPT, that service can read the recordings and projects you allow, under its own terms. You start this yourself, and you can disconnect it at any time in your account settings.</p>

        <h2>Who sees your recordings</h2>
        <p>Your recordings, transcripts, screens and projects are yours alone, in your personal workspace and in a team workspace too: nobody else in the workspace sees them, its owners and admins included, until you share them with a share link or Send to a teammate. A team's owners and admins see who is in it and each person's minutes and costs, never what they recorded. If you leave a team or are removed from it, what you recorded there stays yours and seen by nobody else. We see each workspace's members and usage, and can reach the stored data only as hosting it requires.</p>

        <h2>How long we keep it</h2>
        <ul>
            <li>Recordings: for as long as your plan keeps them (shown on <a href="{{ route('site.pricing') }}">Pricing</a>), unless you keep them forever or delete them sooner. Deleted ones wait {{ \App\Models\CaptureSession::binDuration() }} in Trash, then they are erased. The speech engines' copies are deleted as soon as the transcript comes back, where the engine allows it.</li>
            <li>Your account: until you delete it; 7 days later it is erased with everything only it owns. {{ __('A recording you sent that a teammate saved stays with that teammate.') }} {{ __('A message you wrote on a teammate\'s request link stays with that teammate.') }} Security records of what happened in your account (for example a sign-in or a deleted recording) are kept 90 days after that with your name, email and internet address removed, so only a random number and the event remain, and are then deleted.</li>
            <li>Device reports you send from Help: 90 days after your phone or computer last sent one.</li>
            <li>The free trial: we keep a keyed hash of your email address (and of your Google account, if you sign in with it), never the address itself, also after your account is erased, so the free trial is given only once per person.</li>
            <li>An export of your data: 24 hours.</li>
            <li>Answers you rated or reported, with the answer's text: 90 days, then they are deleted automatically.</li>
            <li>Backups: the server's backups hold copies of what is stored, encrypted where described above, and are replaced as they age; a deleted recording leaves the backups within {{ (int) config('echoledger.site.backup_days', 30) }} days of being erased.</li>
        </ul>

        <h2>Your choices</h2>
        <ul>
            <li>Download everything you keep here: Settings → Privacy & data → Export my data.</li>
            <li>Delete your account: Settings → Privacy & data, or the <a href="{{ route('account.delete') }}">Delete your account</a> page.</li>
            <li>See where you are signed in and sign out everywhere: Settings → Devices.</li>
        </ul>

        <h2>Recording other people</h2>
        <p>{{ \App\Support\RecordingConsent::TEXT }} {{ \App\Support\RecordingConsent::apps() }}</p>
        <p>In some places everyone on a call must agree to be recorded, and in the European Union and the United Kingdom people must be told when they are. Tell the other people on a call before you record it, for example: "I'm recording this call to take notes. Tell me if you'd rather I didn't." The voices and words of the people you record are kept in your account like the rest of the recording; if one of them asks you to delete a recording, you can delete it at any time.</p>

        <h2>Why we may use your data</h2>
        <ul>
            <li><strong>To provide the service you asked for</strong> (our contract with you): your account, your recordings and everything made from them, {{ $assist }}, sharing and support.</li>
            <li><strong>To keep it safe and working</strong> (our legitimate interest): sign-in records, the audit log, abuse and fraud checks, and backups.</li>
            <li><strong>Because the law requires it</strong>: payment records and answering lawful requests from the authorities of Pakistan.</li>
            <li><strong>With your consent</strong>: support looking at a recording when you allow it, for the time you choose; you can take consent back at any time.</li>
        </ul>

        <h2>Your rights</h2>
        <p>You can ask to see the data we hold about you, to correct it, to get a copy of it, to have it deleted, or to stop a use of it you object to. Most of this you can do yourself in the app (export, delete, devices); for the rest write to <a href="mailto:{{ $email }}">{{ $email }}</a>, and we answer within 30 days. If you live in the European Union or the United Kingdom, you may also complain to your data-protection authority.</p>

        <h2>Data sent outside Pakistan</h2>
        <p>The server and the processors listed above may be outside Pakistan, most of them in the United States or the European Union. They receive only what is listed, only for the task, under their own terms, which protect the data in transit and at rest.</p>

        <h2>Cookies</h2>
        <p>The website and the console use only the cookies they need: one that keeps you signed in, one against forged requests, ones that remember the language and the currency you chose on the website, and one that recognises browsers you have signed in from, so we can warn you of a sign-in from a new one. There are no advertising or tracking cookies.</p>

        <h2>Children</h2>
        <p>@brand is not for children. You must be 18 or older to use it.</p>

        <h2>Questions</h2>
        <p>Write to <a href="mailto:{{ $email }}">{{ $email }}</a> about anything in this policy or about your data, or by post to {{ $company }}, {{ \App\Support\Company::addressLine() }}. When this policy changes, the date above changes and signed-in people are told in the app.</p>

        <p class="muted">See also the <a href="{{ route('legal.terms') }}">Terms of Service</a>.</p>
    </div>
@endsection
