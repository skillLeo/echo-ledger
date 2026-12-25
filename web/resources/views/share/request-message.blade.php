@extends('share.layout')

@section('title', $link->title)

@section('footer', __('Sent with :app', ['app' => \App\Support\Brand::name()]))

{{-- A request link's page as a message (flag request_messages): a formatted message, voice notes, screenshots and files,
     the sender's name and email, then Review and send. The scripts are resources/js/request/*.js; without them the page
     says sending needs JavaScript. Words the scripts show come from here, so they follow the visitor's language. --}}
@php
    // What the link takes now (the server lists documents while it takes them: with a project, or with this flag on).
    $takesDocuments = ($config['documents'] ?? []) !== [];
    $voiceMinutes = intdiv((int) ($config['voiceMaxSeconds'] ?? 1800), 60);
    $words = [
        'message' => [
            'placeholder' => __('Add instructions or details (optional)'),
            'draftSaved' => __('Draft saved in this browser for 7 days'),
            'draftRestored' => __('Your draft is back'),
            'nearLimit' => __(':left characters left.'),
            'nearLimitOne' => __('1 character left.'),
            'atLimit' => __('The message is at its limit of :limit characters.'),
        ],
        'files' => [
            'notTaken' => $takesDocuments ? __('This type of file is not taken here.') : __('Only sound and video files are taken here.'),
            'empty' => __('This file is empty.'),
            'tooLarge' => __('Larger than :size.'),
            'documentTooLarge' => __('Documents and pictures can be at most :size.'),
            'tooMany' => __('This link takes up to :count files, voice notes included.'),
            'screenshotName' => __('Screenshot :n'),
            'screenshotFailed' => __('The screenshot could not be taken. Try again, or paste one with Ctrl+V.'),
            'added' => __(':name added.'),
            'remove' => __('Remove :name'),
            'removed' => __(':name removed.'),
        ],
        'steps' => [
            'nothing' => __('Add a message, a voice note or a file first.'),
            'stillRecording' => __('Finish your voice note first: tap the tick to keep it.'),
            'nameRequired' => __('Add your name.'),
            'emailRequired' => __('Add your email address.'),
            'emailInvalid' => __('Check your email address.'),
            'message' => __('Message'),
            'noMessage' => __('No message'),
            'voiceNotes' => __('Voice notes'),
            'screenshots' => __('Screenshots'),
            'files' => __('Files'),
            'from' => __('Sent by'),
            'noName' => __('No name given'),
            'total' => __(':count files, :size in all'),
            'totalOne' => __('1 file, :size in all'),
            'waiting' => __('Waiting'),
            'sendingTitle' => __('Sending…'),
            'stoppedTitle' => __('Sending stopped'),
            'stopped' => __('Stopped'),
            'sending' => __('Sending… :percent'),
            'sent' => __('Sent'),
            'sentAll' => __(':owner has your message and :count files.'),
            'sentAllOne' => __(':owner has your message and 1 file.'),
            'sentMessage' => __(':owner has your message.'),
            'sentFiles' => __(':owner has your :count files.'),
            'sentFilesOne' => __(':owner has your file.'),
            'offline' => __('The connection was lost. What was sent is kept: check your connection and choose Try again.'),
            'serverTrouble' => __('The server could not finish this now. What was sent is kept: choose Try again in a while.'),
            'storageFull' => __('This link cannot take more files right now.'),
            'rateLimited' => __('Too many messages from here for now. Try again in a while.'),
            'tooLong' => __('The message is longer than :limit characters. Shorten it and send again.'),
            'voiceTooLong' => __('A voice note is longer than :minutes minutes.'),
            'humanCheck' => __('The check that you are a person did not pass. Try again.'),
            'humanWait' => __('One moment: the check that you are a person is not finished yet.'),
            'voiceUnreadable' => __('A voice note could not be read. Delete it and record it again.'),
            'reopen' => __('Open the page again to send.'),
            'gone' => __('This link is no longer available.'),
            'alreadySent' => __('This message was already sent.'),
            'failed' => __('This could not be sent. Try again.'),
        ],
        'voice' => [
            'record' => __('Record a voice note'),
            'keep' => __('Stop and keep this voice note'),
            'pause' => __('Pause recording'),
            'resume' => __('Resume recording'),
            'noteName' => __('Voice note :n'),
            'play' => __('Play :name'),
            'pauseNote' => __('Pause :name'),
            'remove' => __('Delete :name'),
            'kept' => __(':name kept, :length.'),
            'removed' => __(':name deleted.'),
            'dropped' => __('Recording deleted.'),
            'tooShort' => __('That was too short to keep. Tap the microphone to start, and tap it again when you are done.'),
            'limit' => __('Voice notes can be up to :minutes minutes. This one stopped there and was kept.'),
            'missing' => __('No microphone was found. Connect one and try again, or attach a recording below.'),
            'busy' => __('Another app is using the microphone. Close it and try again.'),
            'unsupported' => __('This browser cannot record here. You can attach a recording below instead.'),
            'blocked' => [
                'chrome' => __('The microphone is blocked for this page. Click the icon at the start of the address bar, turn on Microphone, then try again.'),
                'safari' => __('The microphone is blocked for this page. In the Safari menu choose Settings for This Website, set Microphone to Allow, then try again.'),
                'firefox' => __('The microphone is blocked for this page. Click the microphone icon in the address bar, remove the block, then try again.'),
                'iphone' => __('The microphone is blocked for this page. Tap the page settings button in the address bar, choose Website Settings, set Microphone to Allow, then try again.'),
                'android' => __('The microphone is blocked for this page. Tap the icon at the start of the address bar, choose Permissions, turn on Microphone, then try again.'),
            ],
        ],
    ];
@endphp

@section('content')
    <div class="card rq" id="request" data-config='@json($config)' data-words='@json($words)'>
        <h1 dir="auto">{{ $link->title }}</h1>
        <div data-step="compose">
            <p class="facts">
                {{ trans_choice('Up to :count file, :size each.|Up to :count files, :size each.', $link->max_files, ['count' => $link->max_files, 'size' => $link->max_mb.' MB']) }}
                @if ($link->expires_at) {{ __('Open until :date.', ['date' => \App\Filament\Support\ConsoleDates::format($link->expires_at->copy()->setTimezone(app(\App\Services\SettingsRepository::class)->displayTimezone()), 'j M Y, H:i T', 'j F Y، H:i T')]) }} @endif
            </p>

            <section class="rq-part rq-part-first" aria-labelledby="rq-message-title">
                <h2 class="rq-part-title" id="rq-message-title">{{ __('Your message') }} <span class="rq-optional">{{ __('optional') }}</span></h2>
                <div class="rq-editor">
                    <div class="rq-toolbar" role="toolbar" aria-label="{{ __('Formatting') }}">
                        <details class="rq-pick">
                            <summary class="rq-tool" aria-label="{{ __('Text style') }}" title="{{ __('Text style') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7V4h16v3M9 20h6M12 4v16"/></svg><svg class="rq-chev" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></summary>
                            <div class="rq-menu">
                                <button type="button" data-format="paragraph:none">{{ __('Normal text') }}</button>
                                <button type="button" data-format="heading:2" class="rq-m-h2">{{ __('Heading') }}</button>
                                <button type="button" data-format="heading:3" class="rq-m-h3">{{ __('Subheading') }}</button>
                            </div>
                        </details>
                        <details class="rq-pick">
                            <summary class="rq-tool" aria-label="{{ __('Text size') }}" title="{{ __('Text size') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m2 18 5-12 5 12M3.8 14h6.4M14 18l3.5-8 3.5 8M15.2 15.5h4.6"/></svg><svg class="rq-chev" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></summary>
                            <div class="rq-menu">
                                <button type="button" data-format="textSize:small" class="rq-m-small">{{ __('Small') }}</button>
                                <button type="button" data-format="textSize:normal">{{ __('Normal') }}</button>
                                <button type="button" data-format="textSize:large" class="rq-m-large">{{ __('Large') }}</button>
                            </div>
                        </details>
                        <span class="rq-sep" aria-hidden="true"></span>
                        <button type="button" class="rq-tool" data-format="bold" aria-label="{{ __('Bold') }}" title="{{ __('Bold') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 12h8a4 4 0 0 1 0 8H7V4h7a4 4 0 0 1 0 8"/></svg></button>
                        <button type="button" class="rq-tool" data-format="italic" aria-label="{{ __('Italic') }}" title="{{ __('Italic') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19 4h-9M14 20H5M15 4 9 20"/></svg></button>
                        <button type="button" class="rq-tool" data-format="underline" aria-label="{{ __('Underline') }}" title="{{ __('Underline') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 4v6a6 6 0 0 0 12 0V4M4 20h16"/></svg></button>
                        <button type="button" class="rq-tool" data-format="strike" aria-label="{{ __('Strikethrough') }}" title="{{ __('Strikethrough') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16 4H9a3 3 0 0 0-2.83 4M14 12a4 4 0 0 1 0 8H6M4 12h16"/></svg></button>
                        <details class="rq-pick">
                            <summary class="rq-tool" aria-label="{{ __('Text colour') }}" title="{{ __('Text colour') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 16 6-12 6 12M8 12h8"/><path class="rq-bar" d="M4 20h16"/></svg><svg class="rq-chev" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></summary>
                            <div class="rq-menu rq-swatches">
                                <button type="button" data-format="textColor:none" aria-label="{{ __('Default colour') }}" title="{{ __('Default colour') }}"><span class="rq-swatch"></span></button>
                                @foreach (['gray' => __('Gray'), 'red' => __('Red'), 'amber' => __('Amber'), 'green' => __('Green'), 'blue' => __('Blue'), 'purple' => __('Purple')] as $colour => $name)
                                    <button type="button" data-format="textColor:{{ $colour }}" aria-label="{{ $name }}" title="{{ $name }}"><span class="rq-swatch" data-color="{{ $colour }}"></span></button>
                                @endforeach
                            </div>
                        </details>
                        <span class="rq-sep" aria-hidden="true"></span>
                        <button type="button" class="rq-tool" data-format="bulletList" aria-label="{{ __('Bulleted list') }}" title="{{ __('Bulleted list') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h.01M3 12h.01M3 18h.01M8 6h13M8 12h13M8 18h13"/></svg></button>
                        <button type="button" class="rq-tool" data-format="orderedList" aria-label="{{ __('Numbered list') }}" title="{{ __('Numbered list') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 6h11M10 12h11M10 18h11M4 6h1v4M4 10h2M6 18H4c0-1 2-2 2-3s-1-1.5-2-1"/></svg></button>
                        <button type="button" class="rq-tool" data-format="blockquote" aria-label="{{ __('Quote') }}" title="{{ __('Quote') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 7h4v5c0 3-2 5-4 5M14 7h4v5c0 3-2 5-4 5"/></svg></button>
                        <button type="button" class="rq-tool" data-format="link" aria-label="{{ __('Link') }}" title="{{ __('Link') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg></button>
                        <span class="rq-sep" aria-hidden="true"></span>
                        <button type="button" class="rq-tool" data-history="undo" aria-label="{{ __('Undo') }}" title="{{ __('Undo') }}"><svg class="rq-flip" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 14 4 9l5-5M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/></svg></button>
                        <button type="button" class="rq-tool" data-history="redo" aria-label="{{ __('Redo') }}" title="{{ __('Redo') }}"><svg class="rq-flip" viewBox="0 0 24 24" aria-hidden="true"><path d="m15 14 5-5-5-5M20 9H9.5a5.5 5.5 0 0 0 0 11H13"/></svg></button>
                    </div>
                    <form class="rq-linkbar" hidden>
                        <input type="text" inputmode="url" autocomplete="off" spellcheck="false" dir="ltr" aria-label="{{ __('Link address') }}" placeholder="{{ __('Paste or type a link') }}">
                        <button type="submit" class="rq-small">{{ __('Save link') }}</button>
                        <button type="button" class="rq-small rq-quiet" data-link="remove">{{ __('Remove link') }}</button>
                    </form>
                    <div class="rq-text"></div>
                    <div class="rq-editor-foot">
                        <span class="rq-draft"></span>
                        <span class="rq-count" id="rq-count" data-state="ok" dir="ltr">0 / {{ number_format((int) ($config['messageMaxChars'] ?? 20000)) }}</span>
                    </div>
                </div>
            </section>

            <p class="rq-said rq-message-said" aria-live="polite"></p>

            <section class="rq-part rq-voice-part" aria-labelledby="rq-voice-title" @if (($config['voiceNotes'] ?? true) === false) hidden @endif>
                <h2 class="rq-part-title" id="rq-voice-title">{{ __('Voice notes') }} <span class="rq-optional">{{ __('optional') }}</span></h2>
                <div class="rq-rec" data-mode="idle">
                    <div class="rq-rec-idle">
                        <span class="rq-rec-lead">{{ __('Tap the microphone to record') }}</span>
                        <span class="rq-rec-sub">
                            {{ __('Up to :minutes minutes each.', ['minutes' => $voiceMinutes]) }}
                            <span class="rq-touch-only">{{ __('Or hold it: slide up to lock, slide back to delete.') }}</span>
                        </span>
                    </div>
                    <div class="rq-rec-live">
                        <button type="button" class="rq-icon rq-drop-note" data-voice="drop" aria-label="{{ __('Delete this recording') }}">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                        </button>
                        <span class="rq-dot" aria-hidden="true"></span>
                        <span class="rq-time" role="timer" aria-label="{{ __('Recording time') }}">0:00</span>
                        <canvas class="rq-wave" aria-hidden="true"></canvas>
                        <span class="rq-slide" aria-hidden="true">{{ __('Slide back to delete') }}</span>
                        <span class="rq-lock" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg></span>
                        <button type="button" class="rq-icon" data-voice="pause" aria-label="{{ __('Pause recording') }}" aria-pressed="false">
                            <svg class="rq-i-pause" viewBox="0 0 24 24" aria-hidden="true"><rect x="7" y="5" width="3.5" height="14" rx="1"/><rect x="13.5" y="5" width="3.5" height="14" rx="1"/></svg>
                            <svg class="rq-i-resume" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="6"/></svg>
                        </button>
                    </div>
                    <button type="button" class="rq-mic" aria-label="{{ __('Record a voice note') }}" aria-pressed="false">
                        <svg class="rq-i-mic" viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="2" width="6" height="12" rx="3"/><path d="M19 10v1a7 7 0 0 1-14 0v-1M12 18v4"/></svg>
                        <svg class="rq-i-keep" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>
                    </button>
                </div>
                <p class="rq-alert rq-voice-alert" role="alert" hidden></p>
                <ul class="rq-notes" aria-label="{{ __('Voice notes') }}"></ul>
                <p class="rq-said rq-voice-said" aria-live="polite"></p>
                <template id="rq-note">
                    <li class="rq-note">
                        <button type="button" class="rq-icon rq-play" data-note="play">
                            <svg class="rq-i-play" viewBox="0 0 24 24" aria-hidden="true"><path d="M7 4.5v15l12-7.5z"/></svg>
                            <svg class="rq-i-pause" viewBox="0 0 24 24" aria-hidden="true"><rect x="7" y="5" width="3.5" height="14" rx="1"/><rect x="13.5" y="5" width="3.5" height="14" rx="1"/></svg>
                        </button>
                        <span class="rq-note-body">
                            <span class="rq-note-name"></span>
                            <span class="rq-note-wave" aria-hidden="true"></span>
                        </span>
                        <span class="rq-note-time"></span>
                        <button type="button" class="rq-icon" data-note="delete">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                        </button>
                    </li>
                </template>
            </section>

            <section class="rq-part" aria-labelledby="rq-files-title">
                <h2 class="rq-part-title" id="rq-files-title">{{ __('Screenshots and files') }} <span class="rq-optional">{{ __('optional') }}</span></h2>
                <label class="rq-dropzone">
                    <input type="file" class="rq-pick-files" multiple hidden>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 16V4M7 9l5-5 5 5M5 20h14"/></svg>
                    <span class="rq-drop-lead">{{ __('Choose files') }}</span>
                    <span class="rq-drop-sub">{{ __('or drop them here. Paste a screenshot with Ctrl+V.') }}</span>
                </label>
                <div class="rq-file-actions">
                    <button type="button" class="rq-secondary" data-files="screenshot" hidden>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 21h8M12 17v4"/></svg>
                        {{ __('Take screenshot') }}
                    </button>
                    <span class="rq-types">{{ $takesDocuments ? __('Sound, video, PDF, Word, text and pictures.') : __('Sound and video files.') }}</span>
                </div>
                <p class="rq-alert rq-files-alert" role="alert" hidden></p>
                <ul class="rq-files" aria-label="{{ __('Screenshots and files') }}"></ul>
                <template id="rq-x"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg></template>
                <p class="rq-said rq-files-said" aria-live="polite"></p>
            </section>

            <section class="rq-part" aria-labelledby="rq-you-title">
                <h2 class="rq-part-title" id="rq-you-title">{{ __('About you') }}</h2>
                <div class="rq-fields">
                    <label class="rq-field">
                        <span>{{ __('Your name') }} @unless ($config['nameRequired'] ?? false)<span class="rq-optional">{{ __('optional') }}</span>@endunless</span>
                        <input type="text" name="sender_name" autocomplete="name" maxlength="120" dir="auto" @if ($config['nameRequired'] ?? false) required @endif>
                    </label>
                    <label class="rq-field">
                        <span>{{ __('Your email, for a reply') }} @unless ($config['emailRequired'] ?? false)<span class="rq-optional">{{ __('optional') }}</span>@endunless</span>
                        <input type="email" name="sender_email" autocomplete="email" maxlength="255" dir="ltr" @if ($config['emailRequired'] ?? false) required @endif>
                    </label>
                </div>
                <p class="rq-alert rq-you-alert" role="alert" hidden></p>
            </section>

            <p class="rq-alert rq-compose-alert" role="alert" hidden></p>
            <div class="rq-actions">
                <button type="button" class="rq-primary" data-act="review">{{ __('Review and send') }}</button>
            </div>
        </div>

        <div data-step="review" hidden>
            <h2 class="rq-step-title" tabindex="-1">{{ __('Check before sending') }}</h2>
            <dl class="rq-review"></dl>
            <div class="rq-turnstile"></div>
            <p class="rq-alert rq-review-alert" role="alert" hidden></p>
            <div class="rq-actions">
                <button type="button" class="rq-secondary" data-act="edit">{{ __('Edit') }}</button>
                <button type="button" class="rq-primary" data-act="send">{{ __('Send') }}</button>
            </div>
        </div>

        <div data-step="sending" hidden>
            <h2 class="rq-step-title" tabindex="-1">{{ __('Sending…') }}</h2>
            <p class="rq-step-sub">{{ __('Keep this page open until it says Sent.') }}</p>
            <ul class="rq-progress"></ul>
            <template id="rq-progress-row"><li><span class="rq-progress-name" dir="auto"></span><span class="rq-progress-state"></span><span class="rq-bar"><span></span></span></li></template>
            <p class="rq-alert rq-sending-alert" role="alert" hidden></p>
            <div class="rq-actions rq-sending-actions" hidden>
                <button type="button" class="rq-secondary" data-act="edit">{{ __('Edit') }}</button>
                <button type="button" class="rq-primary" data-act="retry">{{ __('Try again') }}</button>
            </div>
        </div>

        <div data-step="sent" hidden>
            <div class="rq-done">
                <span class="rq-done-mark" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M20 6 9 17l-5-5"/></svg></span>
                <h2 class="rq-step-title" tabindex="-1">{{ __('Sent.') }}</h2>
                <p class="rq-sent-line" dir="auto"></p>
                <button type="button" class="rq-secondary" data-act="more">{{ __('Send more') }}</button>
            </div>
        </div>
        <noscript><p class="error">{{ __('Sending a message needs JavaScript.') }}</p></noscript>
    </div>
    @include('partials.sha256')
    <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
        {!! file_get_contents(resource_path('js/size-core.cjs')) !!}
    </script>
    @vite(['resources/css/request.css', 'resources/js/request/page.js'])
@endsection
