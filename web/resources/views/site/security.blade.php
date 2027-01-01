{{--
    Security (since v2.1, PR-H05): how recordings are protected, where they are kept, who processes them, sign-in
    safety, export and delete, and how to report a security problem (also /.well-known/security.txt). Every line
    says what the Privacy Policy says, in fewer words.
--}}
@extends('site.frame')

@section('title', __('Security').' · '.\App\Support\Brand::name())
@section('description', __('How :name protects your recordings: encryption, private by default, two-step sign-in and passkeys, export and delete.', ['name' => \App\Support\Brand::name()]))
@section('languages', 'en ur')

@php
    $name = \App\Support\Brand::name();
    $email = \App\Support\Company::supportEmail();
    $host = (string) config('echoledger.site.hosting_provider');
    $privacy = fn (string $words): string => '<a href="'.e(route('legal.privacy')).'">'.e($words).'</a>';
@endphp

@section('content')
    @include('site.partials.page-style')
    @push('head')
        <style>
            .points { display: grid; gap: 12px; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); margin: 0 0 8px; padding: 0 !important; list-style: none; }
            .points li { margin: 0; padding: 18px; border: 1px solid var(--line); border-radius: 14px; background: var(--card); }
            .points strong { display: block; margin-bottom: 4px; }
            .points span { color: var(--muted); font-size: 15px; }
        </style>
    @endpush
    <div class="page">
        <h1>{{ __('Security') }}</h1>
        <p class="lead">{{ __('Calls and meetings are often private. Here is how we keep yours safe, in plain words.') }}</p>

        <ul class="points" aria-label="{{ __('In short') }}">
            <li><strong>{{ __('Private by default') }}</strong><span>{{ __('Only you see your recordings until you share them. Team owners and our staff don\'t.') }}</span></li>
            <li><strong>{{ __('Encrypted') }}</strong><span>{{ __('On your phone, on the way to our server, and stored on it.') }}</span></li>
            <li><strong>{{ __('Never sold, never for ads') }}</strong><span>{{ __('We don\'t sell your data, and we don\'t train AI on your recordings.') }}</span></li>
            <li><strong>{{ __('Yours to take or delete') }}</strong><span>{{ __('Export everything, or delete your account, at any time.') }}</span></li>
        </ul>

        <h2>{{ __('Encryption') }}</h2>
        <ul>
            <li>{{ __('On your phone, a recording is stored encrypted until it has been uploaded.') }}</li>
            <li>{{ __('On your computer, a recording waits as a normal file in your own user folder until it has been uploaded. Then it is deleted there. A copy of a recording you play can stay there until you sign out.') }}</li>
            <li>{{ __('The apps and the website talk to our server only over encrypted connections (TLS).') }}</li>
            <li>{{ __('On the server, the audio is encrypted with a key kept apart from the server\'s own login details.') }}</li>
        </ul>

        <h2>{{ __('Who can see your recordings') }}</h2>
        <ul>
            <li>{{ __('You, and the people you share a recording with. In a team, the owners and admins see each person\'s minutes and costs, never what they recorded.') }}</li>
            <li>{{ __('Our staff see how much an account uses, never what it recorded. If you ask for help with a recording, you can let support look for a limited time; every look is logged and shown to you.') }}</li>
        </ul>

        <h2>{{ __('Screen shares') }}</h2>
        <p>{{ __("Like a presenter's notes, the live help is for you.") }} {{ \App\Support\AssistName::site('In the Mac and Windows apps, the Call Assistant card and captions stay out of the screen you share; each window has its own switch in Settings.') }}</p>

        <h2>{{ __('Recording and consent') }}</h2>
        <p>{{ __('You choose what :name records, on your own phone and computer.', ['name' => \App\Support\Brand::name()]) }} {{ __(\App\Support\RecordingConsent::TEXT) }} {{ __('The simplest way is to say so at the start of the call.') }}</p>

        <h2>{{ __('Where your data is kept') }}</h2>
        <p>{{ filled($host)
            ? __('Your account and recordings are kept on our server, hosted by :host. Its backups keep the audio encrypted too.', ['host' => $host])
            : __('Your account and recordings are kept on our server. Its backups keep the audio encrypted too.') }}</p>

        <h2>{{ __('AI and the engines we use') }}</h2>
        <p>{!! \App\Support\AssistName::site('To write a transcript, notes or Call Assistant suggestions, the server sends only what that task needs to a speech or language engine. Each one is named in the :privacy, with what it receives. The server asks each to delete its copy once it has answered, where the engine allows it.', null, ['privacy' => $privacy(__('Privacy Policy'))]) !!}</p>
        <p>{{ __('We never use your recordings to train AI models.') }}</p>

        <h2>{{ __('Signing in') }}</h2>
        <ul>
            <li>{{ __('Two-step sign-in and passkeys are available for every account.') }}</li>
            <li>{{ __('Passwords are stored only as a one-way hash.') }}</li>
            <li>{{ __('Each phone and computer has its own sign-in. See them all and sign any of them out in Settings › Devices.') }}</li>
            <li>{{ __('Sign-ins, shares, deletions and settings changes go in your account\'s activity log.') }}</li>
        </ul>

        <h2>{{ __('Export and delete') }}</h2>
        <ul>
            <li>{{ __('Download everything you keep here in Settings › Privacy & data › Export my data.') }}</li>
            <li>{!! __('Delete your account in the app, or on the :page page. It is erased 7 days later, with everything only it owns.', [
                'page' => '<a href="'.e(route('account.delete')).'">'.e(__('Delete your account')).'</a>',
            ]) !!}</li>
        </ul>

        <h2>{{ __('Found a security problem?') }}</h2>
        <p>{!! __('Please write to :email with the steps to see it. We reply as soon as we can and keep you posted until it is fixed. Please don\'t look at other people\'s data or share the problem before it is fixed.', [
            'email' => '<a href="mailto:'.e($email).'">'.e($email).'</a>',
        ]) !!}</p>
        <p class="note">{!! __('Our :file is there too. More in the :privacy and on :contact.', [
            'file' => '<a href="'.e(route('site.security-txt')).'" dir="ltr">security.txt</a>',
            'privacy' => $privacy(__('Privacy Policy')),
            'contact' => '<a href="'.e(route('site.contact')).'">'.e(__('Contact us')).'</a>',
        ]) !!}</p>
    </div>
@endsection
